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
  return async (host, page, fields, headers) => {
    const response = await fetch(`${host}/?page=${page}`, {
      method: fields ? 'POST' : 'GET', redirect: 'manual', headers: { ...headers, cookie },
      body: fields instanceof FormData ? fields : fields && new URLSearchParams(fields),
      signal: AbortSignal.timeout(fields instanceof FormData && fields.has('file') ? 120000 : 8000),
    })
    const next = response.headers.get('set-cookie')
    if (next) {
      assert.ok(/HttpOnly/i.test(next) && /SameSite=Strict/i.test(next))
      cookie = next.split(';')[0]
    }
    // response.text() が取り除く UTF-8 BOM も含め、実機に渡す CSV とバイト単位で照合する。
    const type = response.headers.get('content-type') ?? ''
    const binary = response.headers.has('content-disposition') && /^(image\/|application\/pdf)/.test(type)
    const rawCsv = type.startsWith('text/csv') ? Buffer.from(await response.arrayBuffer()) : undefined
    const body = rawCsv ? new TextDecoder().decode(rawCsv)
      : binary ? Buffer.from(await response.arrayBuffer()) : await response.text()
    return {
      rawCsv,
      status: response.status, headers: response.headers, location: response.headers.get('location'),
      body,
      error: response.headers.get('x-facifolio-error'),
    }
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
    const server = spawn('php', ['-d', 'upload_max_filesize=32M', '-d', 'post_max_size=36M',
      '-S', '127.0.0.1:0', '-t', 'public'], { env, stdio: ['ignore', 'ignore', 'pipe'] })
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

// 編集試験だけの架空データ。各職員が別プロセスの HTTP 接続で同じ DB を利用する。
export async function editFixture(users = 2, parks = 2) {
  const app = fixture()
  try {
    const passwords = JSON.parse(app.php('-r', `
      require 'src/bootstrap.php';
      $config=loadConfig();
      $db=connectDb($config);
      transaction($db, function () use ($db, $argv) {
        $db->exec("DELETE FROM setup_access");
        $db->exec("INSERT INTO app_settings VALUES (1,'架空市',1,1,'fixture')");
        $db->exec("INSERT INTO departments(id,name,effective_from) VALUES (1,'公園課','2020-01-01')");
        $passwords=[];
        for ($i=1; $i<=$argv[1]; $i++) {
          $id=createUser($db,'staff'.$i,false);
          $passwords[]=$password=newKey();
          $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
          $db->prepare('INSERT INTO memberships VALUES (?,1,1)')->execute([$id]);
          $db->prepare("INSERT INTO user_department_roles VALUES (?,1,'park','staff')")->execute([$id]);
        }
        $insert=$db->prepare("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
          VALUES ('park',1,?,?,1,?)");
        for ($i=1; $i<=$argv[2]; $i++) {
          $insert->execute(['公園'.$i,'公園'.$i,nowJst()]);
        }
        echo json_encode($passwords,JSON_THROW_ON_ERROR);
      });`, '--', String(users), String(parks)))
    const actors = []
    for (const [index, password] of passwords.entries()) {
      const host = await app.serve()
      const session = client()
      const request = (page, fields, server = host, headers) => session(server, page, fields, headers)
      const id = index + 1
      const csrf = hidden((await request('login')).body, 'csrf')
      assert.equal((await request('login', { login: `staff${id}`, password, csrf })).status, 303)
      actors.push({ host, request, id })
    }
    return { ...app, actors }
  } catch (error) {
    await app.dispose()
    throw error
  }
}
