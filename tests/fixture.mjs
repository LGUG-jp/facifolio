import assert from 'node:assert/strict'
import { spawn, execFileSync } from 'node:child_process'
import { once } from 'node:events'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

export function hidden(body, name) {
  const value = body.match(new RegExp(`name="${name}"\\s+value="([a-f0-9]+)"`))?.[1]
  if (!value) throw Error(`${name} がありません`)
  return value
}

export function client() {
  let cookie = ''
  return async (host, page, fields) => {
    const response = await fetch(`${host}/?page=${page}`, {
      method: fields ? 'POST' : 'GET', redirect: 'manual', headers: { cookie },
      body: fields && new URLSearchParams(fields), signal: AbortSignal.timeout(8000),
    })
    const next = response.headers.get('set-cookie')
    if (next) {
      assert.ok(/HttpOnly/i.test(next) && /SameSite=Strict/i.test(next))
      cookie = next.split(';')[0]
    }
    return { status: response.status, body: await response.text(), location: response.headers.get('location') }
  }
}

export function fixture() {
  const dir = mkdtempSync(join(tmpdir(), 'facifolio-web-'))
  const env = Object.fromEntries(Object.entries(process.env).filter(([k]) => !/^FACIFOLIO_/i.test(k)))
  const php = (...args) => execFileSync('php', args, { env, encoding: 'utf8' }).trim()
  const servers = new Map()
  const root = join(dir, 'data')
  const token = php('bin/console.php', 'init', root, '--local').split(/\r?\n/).at(-1)
  env.FACIFOLIO_CONFIG_PATH = join(root, 'config', 'config.json')
  const sql = query => php('-r', `require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config);
    $result=$db->query($argv[1]); if ($result->columnCount()) echo $result->fetchColumn();`, '--', query)
  async function serve() {
    const server = spawn('php', ['-S', '127.0.0.1:0', '-t', 'public'], { env, stdio: ['ignore', 'ignore', 'pipe'] })
    const message = await new Promise((resolve, reject) => {
      server.once('error', reject)
      server.once('exit', () => reject(Error('PHP 起動失敗')))
      server.stderr.once('data', chunk => resolve(chunk.toString()))
    })
    const host = message.match(/http:\/\/127\.0\.0\.1:\d+/)?.[0]
    if (!host) {
      server.kill()
      throw Error('検証サーバーのポートを確認できません')
    }
    servers.set(host, server)
    return host
  }
  async function stop(host) {
    const server = servers.get(host)
    const exited = once(server, 'exit')
    server.kill()
    await exited
    servers.delete(host)
  }
  async function dispose() {
    await Promise.all([...servers.keys()].map(stop))
    rmSync(dir, { recursive: true, force: true, maxRetries: 3 })
  }
  async function withLock(mode, action) {
    const lock = spawn('php', ['-r', `require 'src/bootstrap.php'; $db=connectDb(loadConfig());
      $db->exec('BEGIN ${mode}'); $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
      echo "ready"; fgets(STDIN); $db->exec('ROLLBACK');`], { env })
    const exited = once(lock, 'exit')
    const ready = await Promise.race([once(lock.stdout, 'data'), exited])
    if (String(ready[0]) !== 'ready') throw Error('テスト用ロックを取得できません')
    try {
      return await action()
    } finally {
      lock.stdin.end('\\n')
      await exited
    }
  }
  return { token, php, sql, serve, stop, dispose, env, withLock, root }
}
