import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { isAbsolute, join } from 'node:path'

const [, , out] = process.argv
assert.ok(out && isAbsolute(out) && process.platform === 'linux' && process.getuid() && process.getgid(),
  'Linux の非 root ユーザーで node tests/manage-docker.mjs <配布先絶対パス>')
const dir = mkdtempSync(join(tmpdir(), 'facifolio-manage-'))
const root = join(dir, 'site')
const data = join(root, 'data')
const project = 'facifolio-' + createHash('sha256').update(root).digest('hex').slice(0, 24)
const filter = `label=com.docker.compose.project=${project}`
const env = { ...process.env, DOCKER_HOST: 'unix:///var/run/docker.sock', COMPOSE_DISABLE_ENV_FILE: '1', FACIFOLIO_DATA: data }
delete env.DOCKER_CONTEXT
delete env.COMPOSE_ENV_FILES
const docker = (...args) => execFileSync('docker', args, { env, encoding: 'utf8' }).trim()
const containers = () => docker('ps', '-aq', '--no-trunc', '--filter', filter)
const networks = () => docker('network', 'ls', '-q', '--filter', filter)
const expected = readFileSync(join(out, 'image-id.txt'), 'utf8').trim().split('\n')
const image = JSON.parse(readFileSync(join(out, 'manifest.json'), 'utf8')).docker.image
assert.match(image, /^facifolio:git-[0-9a-f]{40}$/)
const loaded = () => docker('image', 'ls', '-q', image)
function manage(action, success, site = root, bundle = out) {
  // init の一時認証情報を子プロセスの例外・CI ログにも残さない。
  const result = spawnSync('bash', [join(bundle, 'manage.sh'), action, site], {
    cwd: dir, stdio: 'ignore', env: { ...env, DOCKER_CONTEXT: 'unavailable', DOCKER_HOST: 'unix:///missing.sock' },
  })
  assert.equal(result.status, success ? 0 : 1, `${action}: ${success ? '成功' : '拒否'}を期待`)
}
function running() {
  const id = containers()
  assert.match(id, /^[0-9a-f]{64}$/)
  const [web] = JSON.parse(docker('inspect', id))
  assert.equal(web.State.Running, true)
  assert.ok(expected.includes(web.Image))
  assert.equal(web.Config.User, `${process.getuid()}:${process.getgid()}`)
  assert.equal(web.Mounts.find(m => m.Source === join(data, 'config'))?.RW, false)
  assert.ok(web.Mounts.every(m => !m.Source || m.Source.startsWith(`${data}/`)))
  return id
}
const backups = () => readdirSync(root).filter(name => name.startsWith('backup-'))
const hash = path => createHash('sha256').update(readFileSync(path)).digest('hex')
let dedicated = false
try {
  assert.equal(containers(), '')
  assert.equal(networks(), '')
  assert.equal(loaded(), '', '未搬入の専用タグで実行してください')
  dedicated = true
  mkdirSync(root, { mode: 0o700 })
  const other = join(dir, 'other')
  mkdirSync(other, { mode: 0o700 })
  writeFileSync(join(other, '.keep'), 'existing')
  manage('install', false, other)
  assert.equal(readFileSync(join(other, '.keep'), 'utf8'), 'existing')
  manage('install', true)
  const first = running()
  const id = docker('image', 'inspect', '-f', '{{.Id}}', image)
  assert.ok(expected.includes(id))
  // 搬入した版を別プロジェクトでも起動し、実際の台帳の登録と再検索まで確認する。
  execFileSync(process.execPath, ['tests/delivery.mjs', 'docker', out, image], { stdio: ['ignore', 2, 2] })
  manage('install', false)
  manage('uninstall', false, other)
  const alias = join(dir, 'alias')
  symlinkSync(root, alias)
  manage('uninstall', false, alias)
  const damaged = join(dir, 'damaged')
  mkdirSync(damaged)
  for (const name of ['manage.sh', 'compose.yml', 'SHA256SUMS', 'image-id.txt']) symlinkSync(join(out, name), join(damaged, name))
  writeFileSync(join(damaged, 'facifolio-linux.tar'), 'invalid')
  manage('update', false, root, damaged)
  assert.equal(running(), first)

  const db = 'db/facifolio.sqlite'
  const files = [db, 'config/config.json', 'storage/example-journal']
  writeFileSync(join(data, 'storage/example-journal'), 'attachment')
  const sqlite = 'new PDO("sqlite:/state/data/db/facifolio.sqlite")'
  docker('exec', first, 'php', '-r', `(${sqlite})->exec("CREATE TABLE sample AS SELECT 42 AS value");`)
  mkdirSync(join(data, 'db/sessions'), { recursive: true })
  writeFileSync(join(data, 'db/sessions/example'), 'excluded')
  const before = files.map(file => hash(join(data, file)))
  manage('update', true)
  const second = running()
  assert.equal(docker('image', 'inspect', '-f', '{{.Id}}', image), id)
  assert.notEqual(second, first)
  assert.equal(docker('exec', second, 'php', '-r', `echo (${sqlite})->query("SELECT value FROM sample")->fetchColumn();`), '42')
  assert.equal(backups().length, 1)
  const backup = join(root, backups()[0])
  assert.equal(statSync(backup).mode & 0o077, 0)
  assert.deepEqual(readdirSync(join(backup, 'db')), ['facifolio.sqlite'])
  assert.ok(!existsSync(join(backup, 'logs')))
  const old = readFileSync(join(backup, 'image.txt'), 'utf8').trim().split(' ')
  assert.match(old[0], /^facifolio:git-[0-9a-f]{40}$/)
  assert.ok(expected.includes(old[1]))
  assert.deepEqual(files.map(file => hash(join(backup, file))), before)
  assert.deepEqual(files.slice(1).map(file => hash(join(data, file))), before.slice(1))
  assert.ok(existsSync(join(data, 'db/sessions/example')))

  for (const suffix of ['-wal', '-journal']) {
    const pending = join(data, db + suffix)
    writeFileSync(pending, 'pending')
    manage('update', false)
    assert.equal(docker('inspect', '-f', '{{.State.Status}}', second), 'exited')
    assert.equal(backups().length, 1)
    rmSync(pending)
  }
  const config = join(data, 'config/config.json')
  const original = readFileSync(config)
  writeFileSync(config, JSON.stringify({ ...JSON.parse(original), storage_path: '/state/data/logs' }))
  manage('update', false)
  assert.equal(backups().length, 1)
  writeFileSync(config, original)
  // 移行できない DB でも退避を保持し、旧コンテナを自動再開しない。
  writeFileSync(join(data, db), 'invalid SQLite')
  manage('update', false)
  assert.equal(backups().length, 2)
  assert.equal(docker('inspect', '-f', '{{.State.Status}}', second), 'exited')
  const retained = [...files, 'logs/security.log', 'db/sessions/example']
  const hashes = retained.map(file => hash(join(data, file)))
  manage('uninstall', true)
  assert.equal(containers(), '')
  assert.equal(networks(), '')
  assert.deepEqual(retained.map(file => hash(join(data, file))), hashes)
  assert.deepEqual(files.map(file => hash(join(backup, file))), before)
  manage('install', false)
  assert.equal(docker('image', 'inspect', '-f', '{{.Id}}', image), id)
} finally {
  if (dedicated && (containers() || networks())) {
    docker('compose', '-p', project, '-f', join(out, 'compose.yml'), 'down')
  }
  if (dedicated && loaded() && expected.includes(docker('image', 'inspect', '-f', '{{.Id}}', image))) {
    docker('image', 'rm', image)
  }
  rmSync(dir, { recursive: true, force: true })
}
console.log('manage-docker: 1 件検証')
