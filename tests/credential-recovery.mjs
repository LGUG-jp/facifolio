import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { copyFileSync, mkdirSync, readFileSync, renameSync } from 'node:fs'
import { join } from 'node:path'
import { fixture } from './fixture.mjs'

const app = fixture()
const { root, env, sql, php } = app
const source = join(root, 'logs/credentials.sqlite')
const backup = root + '-backup.sqlite'
const stale = root + '-old-journal.sqlite'
const digest = path => createHash('sha256').update(readFileSync(path)).digest('hex')
function change(id, status = 0) {
  const result = spawnSync('php', ['-r', `require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config);
    try {
      transaction($db, function () use ($db) {
        $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash(newKey(),PASSWORD_DEFAULT),${id}]);
        writeCredentialEvent($db,${id},'password.change');
      });
    } catch (RuntimeException) { exit(1); }`], { env })
  assert.equal(result.status, status)
}
let checks = 0
function recover(name, journal, success, expected = digest(source), legacy = false) {
  const target = root + '-' + name
  mkdirSync(join(target, 'logs'), { recursive: true })
  const path = join(target, 'data.sqlite')
  if (legacy) {
    php('-r', `require 'src/bootstrap.php'; $db=new PDO('sqlite:'.$argv[1]);
      foreach (glob('migrations/*.sql') as $file) {
        if (basename($file) >= '0023') break;
        $db->exec(file_get_contents($file));
      }
      $db->exec("INSERT INTO app_settings VALUES (1,'Test',1,1,'test');
        INSERT INTO users(login,is_admin,password_hash) VALUES ('manager',1,'old')");`, path)
  } else {
    copyFileSync(backup, path)
  }
  if (journal) copyFileSync(journal, join(target, 'logs/credentials.sqlite'))
  const result = spawnSync('php', ['bin/console.php', 'restore-revoke'], {
    env: { ...env, FACIFOLIO_DB_PATH: path, FACIFOLIO_LOG_PATH: join(target, 'logs'), FACIFOLIO_CREDENTIAL_SHA256: expected },
    encoding: 'utf8',
  })
  assert.equal(result.status, success ? 0 : 1, name)
  if (!success) assert.match(result.stderr, /保守を解除せず/)
  const query = text => php('-r', `echo (new PDO('sqlite:'.$argv[1]))->query($argv[2])->fetchColumn();`, path, text)
  assert.equal(query('SELECT count(*) FROM setup_access'), '0')
  assert.equal(query('SELECT count(*) FROM users WHERE active=0 AND password_hash IS NOT NULL'), '0')
  if (!success) assert.equal(query('SELECT count(*) FROM users WHERE active=1 AND is_admin=1'), '0', name)
  if (!success && name !== 'manager-changed') assert.equal(query('SELECT count(*) FROM users WHERE active=1'), '0', name)
  checks++
  return query
}

try {
  sql("INSERT INTO app_settings VALUES (1,'Test',1,1,'test')")
  sql("INSERT INTO users(login,is_admin,password_hash) VALUES ('manager',1,'old-admin'), ('editor',0,'old-editor')")
  change(1)
  copyFileSync(join(root, 'db/facifolio.sqlite'), backup)
  copyFileSync(source, stale)
  assert.equal(recover('matching', source, true)('SELECT count(*) FROM users WHERE active=1'), '2')
  renameSync(source, source + '.saved')
  try {
    change(2, 1)
    assert.equal(sql("SELECT count(*) FROM users WHERE password_hash='old-editor'"), '1')
    assert.equal(sql('SELECT count(*) FROM credential_events'), '1')
    checks++
  } finally {
    renameSync(source + '.saved', source)
  }
  change(2)
  const changed = recover('changed', source, true)
  assert.equal(changed('SELECT id FROM users WHERE active=1'), '1')
  assert.equal(changed('SELECT reset_required FROM account_states WHERE user_id=2'), '1')
  assert.equal(changed("SELECT target_id FROM audit_events WHERE action='restore.stop'"), '2')
  assert.equal(sql('SELECT count(*) FROM users WHERE active=1'), '2')
  const record = JSON.parse(php('-r', `echo json_encode((new PDO('sqlite:'.$argv[1]))
    ->query('SELECT * FROM changes ORDER BY seq DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC));`, source))
  assert.deepEqual(Object.keys(record).sort(), ['event', 'id', 'occurred_at', 'seq', 'user_id'])
  assert.equal(record.event, 'password.change')
  assert.equal(record.user_id, 2)
  assert.ok(Number.isFinite(Date.parse(record.occurred_at)))
  assert.match(record.id, /^[0-9a-f]{32}$/)
  recover('missing', null, false)
  recover('stale', stale, false)
  recover('unverified', source, false, '')
  recover('legacy', source, false, digest(source), true)
  const incomplete = root + '-incomplete.sqlite'
  copyFileSync(source, incomplete)
  php('-r', `(new PDO('sqlite:'.$argv[1]))->exec('DELETE FROM changes WHERE seq=2');`, incomplete)
  recover('incomplete', incomplete, false, digest(incomplete))
  sql("INSERT INTO users(login,is_admin) VALUES ('pending',0)")
  copyFileSync(join(root, 'db/facifolio.sqlite'), backup)
  php('-r', `require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config);
    $token=transaction($db,fn()=>issueActivation($db,3));
    activate($db,'pending',$token,newKey());
    transaction($db,function() use ($db,$config) {
      $id=createUser($db,'later',false,nextStaffId($db,$config));
      writeCredentialEvent($db,$id,'account.create');
    });`)
  const old = recover('before-activation', source, true)
  assert.equal(old('SELECT reset_required FROM account_states WHERE user_id=3'), '1')
  const restored = root + '-before-activation'
  assert.equal(php('-r', `require 'src/bootstrap.php'; $config=loadConfig(); $config['db_path']=$argv[1];
    $config['log_path']=$argv[2]; $db=connectDb($config);
    echo transaction($db,fn()=>createUser($db,'newcomer',false,nextStaffId($db,$config)));`,
  join(restored, 'data.sqlite'), join(restored, 'logs')), '5', '退避後に発行された職員のIDを復元先で別人に渡さない')
  change(1)
  const blocked = recover('manager-changed', source, false)
  assert.equal(blocked('SELECT group_concat(id) FROM users WHERE active=1'), '2', '管理者の変更時も差分がない職員は停止しない')
  console.log(`credential-recovery: ${checks} 件検証`)
} finally {
  await app.dispose()
}
