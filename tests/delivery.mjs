import assert from 'node:assert/strict'
import { spawn, spawnSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { once } from 'node:events'
import { mkdtempSync, readdirSync, readFileSync, rmSync, statSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { createServer, isIPv4 } from 'node:net'
import { isAbsolute, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { extractPackage } from '../scripts/iis-package.mjs'
import { setTimeout as delay } from 'node:timers/promises'
import { client, hidden } from './fixture.mjs'
import { sizedJpeg } from './attachment-image.mjs'

const [mode, path, tag, ...extra] = process.argv.slice(2)
const docker = mode === 'docker'
const iis = mode === 'fastcgi'
// IIS 本体の作業領域とプロセスは iis-local.ps1 が所有する。
const local = mode === 'iis-local'
assert.ok(!extra.length && (local ? process.platform === 'win32' && /^FF[0-9a-f]{16}$/.test(path) && /^\d{1,5}$/.test(tag)
  : iis ? process.platform === 'win32' && path === undefined
  : path && (docker ? /^facifolio:git-[a-f0-9]{40}$/.test(tag)
    : mode === 'zip' && isAbsolute(path) && tag === undefined)),
'node tests/delivery.mjs zip <展開先絶対パス> | docker <出力先> <イメージタグ> | fastcgi')
const env = Object.fromEntries(Object.entries(process.env).filter(([key]) =>
  !/^(FACIFOLIO_|COMPOSE_|PHP_CLI_SERVER_WORKERS$|DOCKER_HOST$|DOCKER_CONTEXT$)/i.test(key)))
const project = `facifolio-${randomUUID()}`
const dir = local ? join(process.env.LOCALAPPDATA, path) : mkdtempSync(join(tmpdir(), 'facifolio-delivery-'))
const data = join(dir, 'data')
const cwd = iis || local ? join(dir, 'app') : resolve(path)
let express, port
let server, container
let composeStarted = false

// init の標準出力には一時認証情報がある。失敗時も子プロセスの出力は転記しない。
function run(command, ...args) {
  const result = spawnSync(command, args, { cwd, env, encoding: 'utf8', timeout: 60000 })
  if (result.status !== 0) throw Error(`${command} ${args[0]} に失敗しました (${result.status})`)
  return result.stdout.trim()
}
const compose = (...args) => run('docker', 'compose', '-p', project, '-f', 'compose.yml', ...args)

async function prepareIis() {
  extractPackage(join(dir, 'archive/facifolio-iis.zip'), cwd)
  const socket = createServer()
  socket.listen(0, '127.0.0.1')
  await once(socket, 'listening')
  port = socket.address().port
  socket.close()
  await once(socket, 'close')
  env.FACIFOLIO_CONFIG_PATH = join(data, 'config/config.json')
  const script = fileURLToPath(new URL('./fastcgi.ps1', import.meta.url))
  const prepared = spawnSync('pwsh', ['-NoProfile', '-File', script, '-Root', join(cwd, 'public'),
    '-Work', dir, '-Port', String(port)], { env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
  assert.equal(prepared.status, 0, 'IIS Express 専用設定の生成')
  express = prepared.stdout.trim()
  env.PHPRC = join(dir, 'php.ini')
  console.log('FastCGI 用の拡張:', run('php', '-m').split(/\s+/).join(' '))
}

function stopServer() {
  if (!server || server.exitCode !== null || server.signalCode !== null) return
  if (iis) run('taskkill.exe', '/T', '/F', '/PID', String(server.pid))
  else server.kill()
}

function init() {
  if (local) {
    env.FACIFOLIO_CONFIG_PATH = join(data, 'config', 'config.json')
    return readFileSync(0, 'utf8').trim()
  }
  if (!docker) {
    const output = run('php', 'bin/console.php', 'init', data, '--local')
    env.FACIFOLIO_CONFIG_PATH = join(data, 'config', 'config.json')
    return output
  }
  assert.ok(process.platform === 'linux' && process.getuid() !== 0 && process.getgid() !== 0, 'Linux の非特権ユーザーで実行してください')
  Object.assign(env, {
    DOCKER_HOST: 'unix:///var/run/docker.sock', COMPOSE_DISABLE_ENV_FILE: '1',
    FACIFOLIO_DATA: data,
    FACIFOLIO_UID: String(process.getuid()), FACIFOLIO_GID: String(process.getgid()),
  })
  assert.ok(compose('config', '--images') === tag, 'Compose の版が一致しません')
  run('docker', 'run', '--rm', '--pull=never', '--network', 'none', tag, 'php', '-r', `
    if (ini_get('log_errors') || ini_get('open_basedir') !== '/app:/state:/tmp:/db'
        || @file_get_contents('/etc/passwd') !== false) exit(1);
    foreach (['exec','passthru','shell_exec','system','proc_open','popen','pcntl_exec'] as $fn) {
      if (function_exists($fn)) exit(1);
    }
  `)
  return run('docker', 'run', '--rm', '--pull=never', '--network', 'none', '--log-driver=none',
    '--user', `${env.FACIFOLIO_UID}:${env.FACIFOLIO_GID}`, '-v', `${dir}:/state`, tag,
    'php', '/app/bin/console.php', 'init', '/state/data')
}

let worker
async function startLocal() {
  const appcmd = (...args) => run(join(process.env.SystemRoot, 'System32/inetsrv/appcmd.exe'), ...args)
  assert.equal(appcmd('list', 'vdir', `${path}/`, '/text:physicalPath'), join(cwd, 'public'))
  assert.equal(appcmd('list', 'app', `${path}/`, '/text:applicationPool'), path)
  if (worker) {
    appcmd('stop', 'apppool', `/apppool.name:${path}`)
    for (let i = 0; i < 150; i++) {
      if (appcmd('list', 'apppool', path, '/text:state') === 'Stopped') break
      await delay(100)
    }
    assert.equal(appcmd('list', 'apppool', path, '/text:state'), 'Stopped')
    assert.throws(() => process.kill(Number(worker), 0), { code: 'ESRCH' }, '旧ワーカーの終了')
    appcmd('start', 'apppool', `/apppool.name:${path}`)
  }
  const host = await ready(`http://127.0.0.1:${tag}`)
  const pid = appcmd('list', 'wp', `/apppool.name:${path}`, '/text:WP.NAME')
  assert.match(pid, /^\d+$/)
  assert.notEqual(pid, worker, 'IIS ワーカーの再起動')
  worker = pid
  return host
}

async function start() {
  if (local) return startLocal()
  if (!docker) {
    if (server && server.exitCode === null && server.signalCode === null) {
      const exited = once(server, 'exit')
      stopServer()
      await exited
    }
    if (iis) {
      server = spawn(express, [`/config:${join(dir, 'applicationhost.config')}`, '/site:FaciFolio', '/systray:false'],
        { cwd, env, stdio: 'ignore' })
      return ready(`http://127.0.0.1:${port}`)
    }
    server = spawn('php', ['-d', 'file_uploads=On', '-d', 'upload_max_filesize=32M', '-d', 'post_max_size=36M',
      '-S', '127.0.0.1:0', '-t', 'public'], { cwd, env, stdio: ['ignore', 'ignore', 'pipe'] })
    const [message] = await Promise.race([once(server.stderr, 'data'), once(server, 'exit')])
    const host = String(message).match(/http:\/\/127\.0\.0\.1:\d+/)?.[0]
    assert.ok(host, 'PHP 起動失敗')
    return host
  }
  composeStarted = true
  compose('up', '-d', '--no-build', '--pull', 'never', '--force-recreate', 'web')
  const id = compose('ps', '-q', 'web')
  assert.ok(id && id !== container, 'コンテナが起動・再作成されていません')
  container = id
  const address = run('docker', 'inspect', '-f', '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}', id)
  assert.ok(isIPv4(address), '内部ネットワークのアドレスを確認できません')
  return ready(`http://${address}:8080`)
}

async function ready(host) {
  for (let i = 0; i < 100; i++) {
    if (iis && server.exitCode !== null) throw Error(`IIS Express 起動失敗: ${server.exitCode}`)
    try {
      const response = await fetch(host, { redirect: 'manual', signal: AbortSignal.timeout(2000) })
      await response.body.cancel()
      assert.equal(response.status, 200, `${mode} の初期応答`)
      if (docker) assert.ok(/;\s*Secure(?:;|$)/i.test(response.headers.get('set-cookie')), 'Docker の Secure 属性')
      return host
    } catch (error) {
      if (!['ECONNREFUSED', 'ECONNRESET', 'UND_ERR_SOCKET'].includes(error.cause?.code)) throw error
      await delay(100)
    }
  }
  throw Error(`${mode} 起動待ちが時間切れになりました`)
}

function session(host) {
  const request = client()
  return async (page, fields, status = fields ? 303 : 200) => {
    const response = await request(host, page, fields)
    assert.equal(response.status, status, `${page}: HTTP ${response.status}`)
    return response
  }
}
const csrf = response => hidden(response.body, 'csrf')
const staff = { login: 'member', password: randomUUID() }
const name = '架空ひまわり公園'

async function register(host, token) {
  const setup = session(host)
  await setup('setup', { csrf: csrf(await setup('setup')), token })
  await setup('organization', { csrf: csrf(await setup('organization')), municipality: '架空市',
    department: '公園課', admin: 'manager', staff: staff.login, grant: '1' })
  await setup('standard', { csrf: csrf(await setup('standard')), domain: 'park' })
  const confirm = await setup('confirm')
  const done = await setup('confirm', { csrf: csrf(confirm), key: hidden(confirm.body, 'key') }, 200)
  const codes = [...done.body.matchAll(/<code>([a-f0-9]+)<\/code>/g)]
  assert.ok(codes.length === 2 && codes[0][1] !== codes[1][1], '個別の初回認証情報')
  const user = session(host)
  await user('activate', { ...staff, csrf: csrf(await user('activate')), token: codes[1][1] })
  await user('login', { ...staff, csrf: csrf(await user('login')) })
  const form = await user('new')
  const saved = await user('new', { name, department_id: '1', csrf: csrf(form), key: hidden(form.body, 'key') })
  const id = saved.location?.match(/^\/\?page=parks&department_id=1&id=(\d+)$/)?.[1]
  assert.ok(id, '登録した公園の台帳ID')
  const detail = await user(`parks&department_id=1&id=${id}`)
  checkDetail(detail.body, id)
  const formPage = await user(`attachments&department_id=1&id=${id}`)
  const upload = new FormData()
  for (const [key, value] of Object.entries({ csrf: csrf(formPage), key: hidden(formPage.body, 'key'),
    department_id: '1', id, action: 'create', attachment_kind: 'drawing' })) upload.set(key, value)
  const jpeg = run('php', '-r', 'ob_start(); imagejpeg(imagecreatetruecolor(64, 64)); echo base64_encode(ob_get_clean());')
  const drawing = sizedJpeg(Buffer.from(jpeg, 'base64'), 30000000)
  upload.set('file', new Blob([drawing], { type: 'image/jpeg' }), 'drawing.jpg')
  await user('attachments', upload)
  await user('logout', { csrf: csrf(detail) })
  return id
}

function checkDetail(body, id) {
  assert.ok(body.includes(`<h3>${name}</h3>`) && body.includes(`<dt>台帳ID</dt><dd><code>${id}</code>`), '詳細の公園名と台帳ID')
}

async function checkAssets(host) {
  const files = [
    'tokens.css', 'controls.css', 'app.css',
    'brand/FaciFolio-A5-dark.svg', 'brand/FaciFolio-A5-light.svg', 'brand/FaciFolio-A5-favicon.svg', 'brand/town.svg',
    'icons/ok.svg', 'icons/error.svg', 'icons/plus.svg', 'icons/search.svg', 'icons/ui.svg',
  ]
  for (const file of files) {
    const asset = await fetch(`${host}/assets/${file}`, { redirect: 'manual', signal: AbortSignal.timeout(8000) })
    assert.equal(asset.status, 200, `${file} の配信`)
    // ZIP の PHP 組み込みサーバーでは Apache / IIS の設定が適用されない。
    if (docker || iis || local) {
      assert.equal(asset.headers.get('x-content-type-options'), 'nosniff', file)
      assert.equal(asset.headers.get('x-frame-options'), 'DENY', file)
      assert.equal(asset.headers.get('referrer-policy'), 'no-referrer', file)
    }
    const type = asset.headers.get('content-type')?.split(';', 1)[0].trim().toLowerCase()
    assert.equal(type, file.endsWith('.css') ? 'text/css' : 'image/svg+xml', `${file} の応答形式`)
    const expected = readFileSync(new URL(`../public/assets/${file}`, import.meta.url), 'utf8')
    const body = await asset.text()
    assert.ok(body.trim() && body.replaceAll('\r\n', '\n') === expected.replaceAll('\r\n', '\n'), `${file} の配信内容`)
  }
}

async function checkStorage(host) {
  for (const path of ['/', '/index.php']) {
    const response = await fetch(host + path, { redirect: 'manual', signal: AbortSignal.timeout(8000) })
    assert.ok(response.status === 200 && response.headers.has('content-security-policy'), `${path} のアプリ応答`)
    await response.body.cancel()
  }
  const originals = readdirSync(join(data, 'storage')).filter(file => /^[a-f0-9]{32}\.bin$/.test(file))
  assert.equal(originals.length, 1, '図面の原本')
  const original = `storage/${originals[0]}`
  assert.equal(statSync(join(data, original)).size, 30000000, '既定上限の図面を切り詰めずに保持')
  for (const file of ['config/config.json', 'db/facifolio.sqlite', 'logs/security.log', original, original.replace(/\.bin$/, '.png')]) {
    const saved = statSync(join(data, file))
    assert.ok(saved.isFile() && saved.size > 0, `${file} の保存`)
    const response = await fetch(`${host}/${file}`, { redirect: 'manual', signal: AbortSignal.timeout(8000) })
    await response.body.cancel()
    assert.ok([403, 404].includes(response.status), `${file} の公開拒否: HTTP ${response.status}`)
  }
  const log = readFileSync(join(data, 'logs/security.log'), 'utf8')
  assert.ok(log.includes('migration.completed') && log.includes('login_success'), '初期化・ログインのログ保持')
}

function cleanup() {
  try {
    stopServer()
    if (composeStarted) compose('down')
  } finally {
    if (!local) rmSync(dir, { recursive: true, force: true, maxRetries: 3 })
  }
}
process.once('exit', cleanup)
process.once('SIGINT', () => process.exit(130))
process.once('SIGTERM', () => process.exit(143))
try {
  if (iis) await prepareIis()
  const token = init().split(/\r?\n/).at(-1)
  const versions = docker
    ? compose('run', '--rm', '--no-deps', '-T', 'web', 'php', '/app/bin/console.php', 'check')
    : run('php', 'bin/console.php', 'check')
  assert.match(versions, /^PHP \d+\.\d+\.\d+.* \/ SQLite \d+\.\d+\.\d+$/)
  console.log(`${mode}: ${versions}`)
  const host = await start()
  await checkAssets(host)
  const id = await register(host, token)
  await checkStorage(host)
  const restarted = await start()
  await checkStorage(restarted)
  const user = session(restarted)
  await user('login', { ...staff, csrf: csrf(await user('login')) })
  const search = `parks&q=${encodeURIComponent('ひまわり')}`
  const list = await user(search)
  assert.ok(list.body.includes(name) && list.body.includes(`&amp;id=${id}#detail`), '再検索した公園と台帳ID')
  checkDetail((await user(`${search}&id=${id}`)).body, id)
} finally {
  process.off('exit', cleanup)
  cleanup()
}
const environment = local ? 'IIS 本体 / 専用プール再起動' : docker ? 'Docker 再作成'
  : iis ? 'IIS Express / FastCGI 再起動' : 'ZIP（PHP 組み込みサーバー再起動、IIS 未確認）'
console.log(`${environment}: 初期設定・登録・再検索 1 件、図面 30 MB の添付 1 件、非公開ファイル 5 件を確認`)
