import assert from 'node:assert/strict'
import { spawn, spawnSync } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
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
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',1,'fixture'),
      ('park',3,'2026-01-01','setup',1,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture');
    INSERT INTO user_department_roles VALUES (1,1,'facility','staff');
    INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('架空 一郎','internal',1,1);
    INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
      VALUES ('facility',1,'公園1','公園1',1,'2025-01-01');
    INSERT INTO master_items(domain,template_key,category,name,semantic_role) VALUES
      ('common','common.cut','work_type','草刈り',NULL),('park','park.itype.daily','inspection_type','日常点検',NULL),
      ('park','park.etype.playground','equipment_type','遊具','playground_target');
    INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
      VALUES (1,'遊具',3,1,'new',1,'2025-01-01');
    INSERT INTO inspection_batches(id,created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
      VALUES (1,1,1,1,'batch1','hash','2026-01-01');
    INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,
      inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
      VALUES (1,1,1,2,1,'架空 一郎','2026-01-01','observe','点検例','清掃','日常点検','historical',1,'2026-01-01');
    INSERT INTO repairs(facility_id,repaired_on,amount_yen,target_name,reason,content,
      facility_name,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
      VALUES (2,'2026-01-01',100,'塗装','劣化','修繕例','公園1',1,'unknown','active',1,'2026-01-01',1);
    INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation) VALUES (1,1,2,2025,'correct');
    UPDATE work_correction_grants SET allowed=1,facility_id=1,fiscal_year=2025 WHERE user_id=1;
    INSERT INTO work_logs(facility_id,work_on,work_type_id,status,content,created_by,created_at,updated_by,updated_at,
      department_name,facility_name,work_type_name,classification,snapshot_source)
      VALUES (1,'2026-01-01',1,'ongoing','作業例',1,'2026-01-01',1,'2026-01-01','公園課','公園1','草刈り','{}','historical');`)
  const images = JSON.parse(app.php('-r', `
    $image=imagecreatetruecolor(4,4); $images=[];
    foreach ([0xff0000,0x00ff00,0x0000ff,0xffff00,0xff00ff,0x00ffff,0x112233,0x445566,0x778899] as $color) {
      imagefill($image,0,0,$color); ob_start(); imagepng($image); $images[]=base64_encode(ob_get_clean());
    }
    echo json_encode($images);`)).map(data => Buffer.from(data, 'base64'))
  const park = { id: 1, department_id: 1, domain: 'park', target_type: 'ledger' }
  const facility = { ...park, id: 2, domain: 'facility' }
  const targets = [park, park, facility, { ...park, target_type: 'equipment', target_id: 1 },
    { ...park, target_type: 'inspection', target_id: 1 }, { ...facility, target_type: 'repair_before', target_id: 1 },
    { ...facility, target_type: 'repair_after', target_id: 1 }, { ...park, target_type: 'work_log', target_id: 1 }]
  const page = scope => `attachments&${new URLSearchParams(scope)}`
  async function save(scope, action, fields, image) {
    const { body } = await request(page(scope))
    const csrf = hidden(body, 'csrf')
    const form = new FormData()
    const values = { csrf, key: randomBytes(16).toString('hex'), ...scope, action, ...fields }
    if (scope.target_id) {
      assert.ok(body.includes(`ID ${scope.target_id}　`), `対象番号の表示 ${scope.target_type}`)
      values.target_version = hidden(body, 'target_version')
    }
    for (const [name, value] of Object.entries(values)) form.set(name, value)
    if (image) form.set('file', new Blob([image], { type: 'image/png' }), '公園.png')
    assert.equal((await request('attachments&domain=' + scope.domain, form)).status, 303, `${action} ${scope.target_type}`)
  }
  await save(park, 'create', { attachment_kind: 'photo' }, images[0])
  await save(park, 'replace', { attachment_id: 1, version: 1 }, images[1])
  await save(park, 'create', { attachment_kind: 'drawing' }, images[2])
  await save(park, 'delete', { attachment_id: 2, version: 1, reason: '図面の取違え' })
  for (let i = 2; i < targets.length; i++) {
    await save(targets[i], 'create', { attachment_kind: 'photo' }, images[i + 1])
  }
  await save(targets[7], 'delete', { attachment_id: 8, version: 1, reason: '日誌の取違え' })
  await app.stop(host)
  const password = app.php('-r', `require 'src/bootstrap.php'; $password=newKey();
    connectDb(loadConfig())->prepare('UPDATE users SET password_hash=? WHERE id=1')
      ->execute([password_hash($password,PASSWORD_DEFAULT)]); echo $password;`)

  const target = root + '-restored'
  const backup = root + '-backup'
  for (const path of ['db/facifolio.sqlite', 'config', 'storage']) cpSync(join(root, path), join(backup, path), { recursive: true })
  const keys = sql('SELECT group_concat(storage_key) FROM (SELECT storage_key FROM attachment_versions ORDER BY attachment_id,revision)').split(',')
  unlinkSync(join(root, 'storage', keys[0] + '.bin'))
  sql("UPDATE facilities SET name='退避後'")
  cpSync(backup, target, { recursive: true })
  mkdirSync(join(target, 'logs'))
  const journal = join(root, 'logs/credentials.sqlite')
  env.FACIFOLIO_CREDENTIAL_SHA256 = createHash('sha256').update(readFileSync(journal)).digest('hex')
  cpSync(journal, join(target, 'logs/credentials.sqlite'))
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
  const mappings = JSON.parse(sql(`SELECT json_group_array(json_array(a.facility_id,a.target_type,a.target_id,
    a.current_revision,a.delete_reason,v.revision,v.original_filename) ORDER BY a.id,v.revision)
    FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id`))
  assert.deepEqual(mappings, targets.flatMap(({ id, target_type, target_id }, i) =>
    (i === 0 ? [1, 2] : [1]).map(revision => [id, target_type, target_id ?? null, i === 0 ? 2 : 1,
      i === 1 ? '図面の取違え' : i === 7 ? '日誌の取違え' : null, revision, '公園.png'])))
  app.php('bin/console.php', 'restore-revoke')
  const restored = await app.serve()
  const get = page => request(page, undefined, restored)
  const file = (i, attachment = i + 1) => `${page(targets[i])}&attachment_id=${attachment}&file=original`
  check((await get('parks')).status === 401, '復元前のセッションを拒否')
  const csrf = hidden((await get('login')).body, 'csrf')
  assert.equal((await request('login', { login: 'staff1', password, csrf }, restored)).status, 303)
  for (const [i, scope] of targets.entries()) {
    const response = await get(file(i))
    if (i === 1 || i === 7) check(response.status === 404, `削除版を非開示 ${scope.target_type}`)
    else check(response.status === 200 && response.body.equals(images[i + 1]), `同名原本の復元 ${scope.domain} ${scope.target_type}`)
  }
  check((await get(file(5, 7))).status === 404, '同じ修繕の前後を取り違えない')
  const exportFile = (i, revision = 1) => `${page(targets[i])}&attachment_id=${i + 1}&revision=${revision}&file=export`
  const previous = `${page(park)}&attachment_id=1&revision=1&file=previous`
  check((await get(previous)).body.equals(images[0]) && (await get(exportFile(0))).status === 409
    && (await get(exportFile(1))).status === 404, '旧版確認と現行版の持出しを区別し、削除版を拒否')
  for (const i of [0, 2, 3, 4, 5, 6]) {
    const revision = i === 0 ? 2 : 1
    const { domain, id, target_type, target_id } = targets[i]
    const result = await get(exportFile(i, revision))
    const name = `${domain}-${id}_${target_type}-${target_id ?? id}_attachment-${i + 1}_v${revision}.png`
    check(result.status === 200 && result.body.equals(images[i + 1])
      && result.headers.get('content-disposition') === `attachment; filename*=UTF-8''${name}`, '持出しの対象・版・内容 ' + name)
  }
  const stale = new FormData()
  for (const [name, value] of Object.entries({ ...targets[5], action: 'replace', csrf: hidden((await get(page(targets[5]))).body, 'csrf'),
    key: randomBytes(16).toString('hex'), target_version: 1, attachment_id: 6, version: 1 })) stale.set(name, value)
  stale.set('file', new Blob([images[0]], { type: 'image/png' }), '公園.png')
  sql("UPDATE repairs SET content='訂正', version=2 WHERE id=1")
  const conflict = await request('attachments&domain=facility', stale, restored)
  check(conflict.status === 409 && JSON.parse(conflict.body).latest.target_version === 2
    && JSON.parse(conflict.body).latest.label.startsWith('修繕前 ID 1　'),
    '添付が同じ版でも修繕の訂正が先なら更新せず、再編集用に新しい対象版を返す')
  check((await get(file(5))).body.equals(images[6]) && (await get(file(6))).body.equals(images[7]), '修繕訂正後も前後の原本を維持')
  sql("UPDATE repairs SET record_status='void',voided_at='2026-01-02',void_reason='誤記',version=3 WHERE id=1")
  check((await get(file(5))).body.equals(images[6]) && (await get(exportFile(6))).status === 403
    && !(await get(page(targets[5]))).body.includes('data-attachment>'), '取消後は閲覧のみ')
  sql(`INSERT INTO inspection_batches(id,created_by,department_id,facility_id,idempotency_key,request_hash,created_at) VALUES (2,1,1,1,'batch2','hash','2026-01-02')`)
  sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,
    inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
    VALUES (2,1,1,2,1,'架空 一郎','2026-01-02','normal','','','日常点検','historical',1,'2026-01-02')`)
  const second = { ...targets[4], target_id: 2 }
  const add = new FormData()
  for (const [name, value] of Object.entries({ ...second, csrf: hidden((await get(page(second))).body, 'csrf'), key: randomBytes(16).toString('hex'),
    target_version: 1, action: 'create', attachment_kind: 'photo' })) add.set(name, value)
  add.set('file', new Blob([images[1]], { type: 'image/png' }), '公園.png')
  assert.equal((await request('attachments', add, restored)).status, 303)
  check((await get(page(second) + '&attachment_id=9&file=original')).body.equals(images[1])
    && (await get(file(4, 9))).status === 404 && (await get(file(4))).body.equals(images[5]), '連続点検の同名写真を分離')
  const impact = JSON.parse(app.php('-r', `require 'src/bootstrap.php'; echo json_encode(featureImpact(connectDb(loadConfig()),1));`))
  check(impact.park[1].equipment.設備添付 === 3 && impact.park[1].inspection.点検添付 === 2
    && impact.facility[1].repair.修繕添付 === 2 && impact.park[1].work_log.作業添付 === 0,
    '各機能の停止で見えなくなる添付だけを集計し、設備経由の履歴も含める')
  sql("UPDATE inspections SET record_status='void' WHERE id=2")
  const report = (await get('inspection-history&department_id=1&id=1')).body
  check(report.includes('取消済み点検の写真・図面（1件') && report.includes('target_type=inspection&amp;target_id=2')
    && report.includes('点検履歴（1件）') && (await get(page(second) + '&attachment_id=9&file=original')).body.equals(images[1]),
    '取消済み点検は点検実績に含めず添付への導線を残す')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  check((await get(file(4))).status === 404 && (await get(file(0))).status === 200, '設備管理停止で設備付き点検写真を拒否')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  sql("INSERT INTO feature_limits VALUES ('park','inspection',1)")
  check((await get(file(4))).status === 404 && (await get(file(3))).status === 200, '点検停止後は設備を閲覧できても点検写真を拒否')
  sql("UPDATE user_department_roles SET role='viewer' WHERE domain='facility'")
  check((await get(file(2))).status === 200 && (await get(exportFile(2))).status === 403, '閲覧資格だけでは持ち出せない')
  sql("DELETE FROM user_department_roles WHERE domain='facility'")
  check((await get(file(2))).status === 404 && (await get(file(6))).status === 404
    && (await get(file(0))).status === 200, '施設権限の解除後は同名公園の権限で施設・修繕写真を取得できない')
  sql("INSERT INTO departments(name,effective_from) VALUES ('移設先','2020-01-01')")
  sql("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES ('park',2,'公園1','公園1',1,'2025-01-01')")
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'遊具',3,1,'new',1,'2025-01-01')`)
  const equipmentFile = (id, department_id, target_id) => `${page({ ...targets[3], id, department_id, target_id })}&attachment_id=4&file=original`
  check((await get(equipmentFile(1, 1, 2))).status === 404, '同名の別個体に混入しない')
  sql("UPDATE equipments SET status='retired',retired_on='2026-02-01',version=2 WHERE id=1")
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,transferred_from_equipment_id,transferred_on,created_by,created_at)
    VALUES (3,'遊具',3,1,'transfer',1,'2026-02-01',1,'2026-02-01')`)
  const moved = equipmentFile(3, 2, 3)
  check((await get(file(3))).status === 404 && (await get(moved)).status === 404, '移設元の権限では取得できない')
  sql('INSERT INTO memberships VALUES (1,2,1)')
  sql("INSERT INTO user_department_roles VALUES (1,2,'park','staff')")
  sql("DELETE FROM user_department_roles WHERE department_id=1")
  check((await get(moved)).body.equals(images[4]) && sql('SELECT facility_id||\':\'||target_id FROM attachments WHERE id=4') === '1:1',
    '移設先だけの権限で原本を確認し登録時のIDを保持')
  sql("UPDATE equipments SET status='retired',retired_on='2026-03-01',version=2 WHERE id=3")
  check((await get(moved)).body.equals(images[4]) && (await get(moved.replace('file=original', 'file=export&revision=1'))).status === 403,
    '撤去後は参照だけを残す')
  await app.stop(restored)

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
  for (const i of [3, 4, 5, 6, 7, 8]) {
    unlinkSync(original(i))
    const missing = command()
    check(missing.status === 1 && missing.stderr.includes(`添付 ID ${i} 第1版`) && retained(),
      `復元不合格: ${targets[i - 1].target_type} の原本欠落`)
    writeFileSync(original(i), images[i])
  }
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
  // 別領域の復元データだけで、対象行を失った DB を再現する。
  app.php('-r', `require 'src/bootstrap.php'; connectDb(loadConfig())->exec(
    'DROP TRIGGER attached_work_log_delete; DELETE FROM work_logs WHERE id=1');`)
  const unlinked = command()
  check(unlinked.status === 1 && unlinked.stderr.includes('添付 ID 8: 台帳と添付対象') && intact(),
    '原本が揃っていても削除済み添付の対象履歴がなければ復元不合格')
  console.log(`attachment-recovery: ${checks} 件検証`)
} finally {
  await app.dispose()
}
