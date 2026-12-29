import assert from 'node:assert/strict'
import { spawn, spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { once } from 'node:events'
import { cpSync, existsSync, mkdirSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(1, 1)
const { root, env, sql } = app
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
function command(...args) {
  return spawnSync('php', ['bin/console.php', 'attachment-maintenance', ...args], { env, encoding: 'utf8' })
}

try {
  const [{ host, request }] = app.actors
  sql("INSERT INTO attachment_delete_grants(user_id,department_id,granted_by,granted_at) VALUES (1,1,1,'2026-01-01')")
  const images = JSON.parse(app.php('-r', `
    $image=imagecreatetruecolor(4,4); $images=[];
    foreach ([0xff0000,0x00ff00,0x0000ff] as $color) {
      imagefill($image,0,0,$color); ob_start(); imagepng($image); $images[]=base64_encode(ob_get_clean());
    }
    echo json_encode($images);`)).map(data => Buffer.from(data, 'base64'))
  async function save(action, fields, image) {
    const csrf = hidden((await request('attachments&department_id=1&id=1')).body, 'csrf')
    const form = new FormData()
    const values = { csrf, key: randomBytes(16).toString('hex'), department_id: 1, id: 1, action, ...fields }
    for (const [name, value] of Object.entries(values)) form.set(name, value)
    if (image) form.set('file', new Blob([image], { type: 'image/png' }), '公園.png')
    assert.equal((await request('attachments', form)).status, 303, action)
  }
  await save('create', { attachment_kind: 'photo' }, images[0])
  await save('replace', { attachment_id: 1, version: 1 }, images[1])
  await save('create', { attachment_kind: 'drawing' }, images[2])
  await save('delete', { attachment_id: 2, version: 1, reason: '図面の取違え' })
  await app.stop(host)

  const target = root + '-restored'
  const backup = root + '-backup'
  for (const path of ['db/facifolio.sqlite', 'config', 'storage']) cpSync(join(root, path), join(backup, path), { recursive: true })
  const keys = sql('SELECT group_concat(storage_key) FROM (SELECT storage_key FROM attachment_versions ORDER BY attachment_id,revision)').split(',')
  unlinkSync(join(root, 'storage', keys[0] + '.bin'))
  sql("UPDATE facilities SET name='退避後'")
  cpSync(backup, target, { recursive: true })
  mkdirSync(join(target, 'logs'))
  const dir = join(target, 'storage')
  Object.assign(env, { FACIFOLIO_CONFIG_PATH: join(target, 'config/config.json'),
    FACIFOLIO_DB_PATH: join(target, 'db/facifolio.sqlite'), FACIFOLIO_STORAGE_PATH: dir,
    FACIFOLIO_LOG_PATH: join(target, 'logs') })
  check(sql(`SELECT count(*) FROM attachments a JOIN facilities f ON f.id=a.facility_id WHERE f.name='公園1' AND
    ((a.id=1 AND current_revision=2 AND deleted_at IS NULL) OR (a.id=2 AND current_revision=1 AND deleted_at IS NOT NULL
    AND delete_reason='図面の取違え'))`) === '2', '公園・現行版・論理削除と理由を同時点に復元')
  const original = i => join(dir, keys[i] + '.bin')
  const thumbnail = i => join(dir, keys[i] + '.png')
  const intact = () => images.every((image, i) => readFileSync(original(i)).equals(image)
    && readFileSync(thumbnail(i)).equals(readFileSync(join(backup, 'storage', keys[i] + '.png'))))
  check(command().status === 0 && intact(), '復元した旧版・現行版・削除版の原本と縮小画像が一致')

  const orphans = ['bin', 'png', 'bin.tmp', 'png.tmp'].map(ext => 'a'.repeat(32) + '.' + ext)
  for (const name of orphans) writeFileSync(join(dir, name), '未確定')
  const unrelated = join(dir, '保守用.bin')
  writeFileSync(unrelated, '対象外')
  mkdirSync(join(dir, 'b'.repeat(32) + '.bin'))
  const dry = command()
  const token = dry.stdout.match(/確認値: ([a-f0-9]{64})/)?.[1]
  const retained = () => orphans.every(name => existsSync(join(dir, name)))
  check(dry.status === 0 && token && orphans.every(name => dry.stdout.includes(name)) && retained()
    && !keys.some(key => dry.stdout.includes(key)), '未確定ファイルだけを列挙し明示操作まで保持')
  check(command('--delete').status === 2 && retained(), '確認値なしの削除を拒否')
  const clean = () => command('--delete', token)
  const lock = spawn('php', ['-r', `
    $fp=fopen($argv[1], 'c'); if (!flock($fp,LOCK_SH)) exit(1); echo 'ready'; fgets(STDIN);`, '--', join(dir, '.attachments.lock')], { env })
  const exited = once(lock, 'exit')
  try {
    assert.equal(String((await Promise.race([once(lock.stdout, 'data'), exited]))[0]), 'ready')
    check(clean().status === 1 && retained(), '配置から確定までの共有ロック中は清掃不可')
  } finally {
    lock.stdin.end()
    await exited
  }
  const extra = join(dir, 'c'.repeat(32) + '.bin')
  writeFileSync(extra, '追加')
  check(clean().status === 1 && retained() && existsSync(extra), 'ドライラン後に候補が変われば全件保持')
  unlinkSync(extra)
  unlinkSync(original(0))
  const broken = clean()
  check(broken.status === 1 && broken.stderr.includes('原本') && broken.stderr.includes('復元') && retained(), '旧版参照切れは復旧を案内し清掃停止')
  writeFileSync(original(0), images[0])
  const altered = Buffer.from(images[1])
  altered[0] ^= 1
  writeFileSync(original(1), altered)
  check(clean().status === 1 && retained(), '同じサイズの現行版破損も検出')
  writeFileSync(original(1), images[1])
  cpSync(thumbnail(0), thumbnail(2))
  check(clean().status === 1 && retained(), '別の正常な縮小画像への入替えも検出')
  writeFileSync(thumbnail(2), '破損')
  check(clean().status === 1 && retained(), '論理削除版の縮小画像破損も検出')
  cpSync(join(backup, 'storage', keys[2] + '.png'), thumbnail(2))
  check(clean().status === 0 && orphans.every(name => !existsSync(join(dir, name))) && existsSync(unrelated)
    && intact(), '確認した孤立ファイルだけを削除し全版と無関係なファイルを保持')
  console.log(`attachment-recovery: ${checks} 件検証`)
} finally {
  await app.dispose()
}
