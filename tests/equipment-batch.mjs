import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(1, 3)
const { sql, actors: [{ request }] } = app
let checks = 0
function check(condition, message) {
  if (!condition) throw Error(message)
  checks++
}
const entry = 'equipment-batch&department_id=1&id=1'
async function payload(rows) {
  const { body } = await request(entry)
  return { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), department_id: '1', id: '1', rows: JSON.stringify(rows) }
}
const post = (data, action = 'preview') => request('equipment-batch', { ...data, action })
const save = data => post(data, 'save')
const count = () => Number(sql('SELECT count(*) FROM equipments'))
const bench = { name: 'ベンチ', quantity: '2', type_master_id: '1', type_version: '1', management_no: '001',
  installed_on: '2024-02-29', note: '南口<入口>', field_1: '007', revision_1: '1', datatype_1: 'text' }
const lamp = { name: '外灯', quantity: '1', type_master_id: '2', type_version: '1', management_no: '002',
  field_2: '0', revision_2: '1', datatype_2: 'integer', field_3: 'false', revision_3: '1', datatype_3: 'boolean' }
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',2,'fixture')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.bench','equipment_type','ベンチ'),('park','park.light','equipment_type','照明'),
    ('park','park.block','facility_type','街区公園')`)
  sql(`INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type,unit,value_state_mode,is_required,sort_order) VALUES
    ('model','equipment',1,'型番','text','','standard',1,1),
    ('bulbs','equipment',2,'電球数','integer','個','extended',0,1),
    ('timer','equipment',2,'タイマー','boolean','','standard',0,2)`)
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='所管外公園' WHERE id=3")
  const table = (await request(entry)).body
  check(table.includes('新設する設備（最大50件）') && table.includes('aria-label="新設する設備の一括操作"')
    && table.includes('id="count" role="status"') && table.includes('id="preview" disabled'),
    '入力表に上限と全件の確認操作、件数の通知欄を表示')
  check(table.includes('data-label="設備名 必須"') && table.includes('data-label="設備種別 必須"')
    && table.includes('data-label="数量 必須"') && table.includes('用） 必須"') && table.includes('用）（個）"'),
    '入力欄の読み上げに必須と単位を含めるための見出し')
  const initial = await payload([bench, lamp])
  check((await save(initial)).status === 409 && !count(), '確認を省いて確定できない')
  check((await post({ ...initial, csrf: '' })).status === 403, '確認時のCSRF対策')
  const retiring = await payload([bench])
  check((await post(retiring)).status === 200, '廃止前の登録内容を確認')
  sql("UPDATE facilities SET status='retired' WHERE id=1")
  check((await save(retiring)).error === 'DELETED_CONFLICT' && (await post(initial)).status === 409 && !count(),
    '確認後に廃止された公園では一括確定も再確認も不可')
  sql("UPDATE facilities SET status='active' WHERE id=1")
  for (const department_id of ['1', '2']) {
    const outside = { ...initial, department_id, id: '3' }
    const responses = [await request(`equipment-batch&department_id=${department_id}&id=3`), await post(outside), await save(outside)]
    check(responses.every((r, index) => r.status === 404
      && !(index === 0 ? r.body : JSON.stringify(JSON.parse(r.body))).includes('所管外公園')), `所管外の公園を開示しない 部署${department_id}`)
  }
  const invalid = async rows => post({ ...initial, rows: JSON.stringify(rows) })
  for (const [patch, field] of [
    [{ name: '　' }, 'name'], [{ quantity: '0' }, 'quantity'], [{ quantity: '1.5' }, 'quantity'],
    [{ installed_on: '2025-02-29' }, 'installed_on'], [{ field_2: '1.5' }, 'field_2'], [{ field_3: '0' }, 'field_3'],
  ]) {
    const response = await invalid([bench, { ...lamp, ...patch }])
    const error = JSON.parse(response.body)
    check(response.status === 422 && error.field === 'row_2_' + field && error.message.includes('2') && error.key && error.key !== initial.key,
      `修正対象の行・列と新しいキー ${JSON.stringify(patch)}`)
  }
  for (const [patch, reason] of [
    [{ type_master_id: '3' }, '設備以外の種別'], [{ equipment_id: '1' }, '移設元の混入'], [{ quantity: 1 }, '文字列以外の値'],
    [{ field_2: '1', state_2: 'none' }, '値となしの併記'], [{ field_1: '他種別', revision_1: '1', datatype_1: 'text' }, '他種別の追加項目'],
  ]) check((await invalid([bench, { ...lamp, ...patch }])).status === 422, reason)
  check((await invalid([lamp, { ...bench, field_1: '' }])).status === 422, '必須の追加項目を空欄にできない')
  const repeated = Array(50).fill({ ...lamp, management_no: '' })
  check((await invalid([])).status === 422 && (await invalid([...repeated, lamp])).status === 422, '空の表と51件を拒否')
  check((await invalid(repeated)).status === 200 && !count(), '番号なしの同名設備50件を確認しても登録しない')
  const middle = await invalid(repeated.with(24, { ...repeated[24], installed_on: '2025-02-29' }))
  const correctionKey = JSON.parse(middle.body).key
  check(middle.status === 422 && JSON.parse(middle.body).field === 'row_25_installed_on' && correctionKey
    && correctionKey !== initial.key && !count(), '50件中25行目の日付を特定し全件未保存')
  const fixed = repeated.with(24, { ...repeated[24], installed_on: '2025-02-28' })
  const corrected = await post({ ...initial, key: correctionKey, rows: JSON.stringify(fixed) })
  check(corrected.status === 200 && JSON.parse(corrected.body).checked === 50 && !count(), '日付を直して全50件を再確認し、未確定を維持')
  const duplicate = await invalid([bench, { ...lamp, management_no: bench.management_no }])
  check(duplicate.status === 422 && duplicate.error === 'BUSINESS_DUPLICATE' && JSON.parse(duplicate.body).field === 'row_2_management_no',
    '表内で種別をまたぐ番号重複')

  const draft = await payload([bench, lamp])
  sql("UPDATE facilities SET name='中央公園',version=version+1 WHERE id=1")
  const preview = await post(draft)
  const result = JSON.parse(preview.body)
  check(preview.status === 200 && result.checked === 2 && result.park === '中央公園' && result.department === '公園課' && !count(),
    '確認時の公園名・所管・対象件数を返す')
  check((await save({ ...draft, csrf: 'bad' })).status === 403, '確定時のCSRF対策')
  check((await save({ ...draft, rows: JSON.stringify([bench, { ...lamp, field_2: '3' }]) })).status === 409 && !count(),
    '確認後に追加項目だけ変更した場合も全件拒否')
  const renamed = await payload([bench, lamp])
  check((await post(renamed)).status === 200, '種別改名前の確認')
  sql("UPDATE master_items SET name='街路灯',version=2 WHERE id=2")
  const typeConflict = await save(renamed)
  check(typeConflict.status === 409 && typeConflict.error === 'VERSION_CONFLICT' && !count(), '確認後の2行目の種別変更で全件取消')
  check((await post(await payload([bench, lamp]))).error === 'VERSION_CONFLICT', '確認時にも表示時の種別版を照合')
  const current = { ...lamp, type_version: '2' }
  const stale = await payload([bench, current])
  check((await post(stale)).status === 200, '追加項目変更前の確認')
  sql("UPDATE custom_field_definitions SET unit='灯',version=2 WHERE id=2")
  const fieldConflict = await save(stale)
  const correction = JSON.parse(fieldConflict.body)
  check(fieldConflict.status === 409 && fieldConflict.error === 'VERSION_CONFLICT' && correction.field === 'row_2_field_2'
    && correction.key && correction.key !== stale.key && !count(), '2行目の単位変更で全件取消し、修正用キーを返す')

  const updated = { ...current, revision_2: '2' }
  check(sql(`SELECT count(*) FROM audit_events WHERE action='equipment.batch_conflict' AND target_id=1 AND user_id=1
    AND json_extract(details,'$.department_id')=1 AND json_extract(details,'$.field')='row_2_field_2'`) === '1',
    '設定競合を公園・部署・職員・対象列とともに監査')
  const removed = await payload([bench, updated])
  check((await post(removed)).status === 200, '無効化前の確認')
  sql('UPDATE custom_field_definitions SET is_active=0, version=2 WHERE id=3')
  const outdated = await save(removed)
  check(outdated.status === 409 && outdated.error === 'VERSION_CONFLICT'
    && JSON.parse(outdated.body).field === 'row_2_field_3' && !count(), '無効になった列への確定は全件取消')
  const { field_3, revision_3, datatype_3, ...withoutTimer } = updated
  const beforeRequired = await payload([bench, withoutTimer])
  check((await post(beforeRequired)).status === 200, '無効列を外して再確認')
  sql(`INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type,is_required)
    VALUES ('color','equipment',2,'色','text',1)`)
  const missingColumn = await save(beforeRequired)
  check(missingColumn.status === 409 && missingColumn.error === 'VERSION_CONFLICT'
    && JSON.parse(missingColumn.body).field === 'row_2_field_4' && !count(), '新しい必須列が旧表にないときは設定競合')
  const revised = await payload([bench, { ...withoutTimer, field_4: '白', datatype_4: 'text', revision_4: '1' }])
  check((await post(revised)).status === 200 && !count(), '新しい必須列を含めて全件を再確認')
  sql('UPDATE custom_field_definitions SET is_active=0,version=2 WHERE id=4')
  sql('UPDATE custom_field_definitions SET is_active=1,version=3 WHERE id=3')
  updated.revision_3 = '3'
  const empty = { ...updated, field_2: '', management_no: '' }
  const rows = [bench, updated, { ...empty, state_2: 'unknown' }, { ...empty, state_2: 'none' }, empty]
  const batch = { ...stale, key: correction.key, rows: JSON.stringify(rows) }
  check(JSON.parse((await post(batch)).body).checked === 5 && !count(), '新しいキーで全件再確認')
  const locked = await app.withLock('IMMEDIATE', () => save(batch))
  check(locked.status === 503 && locked.error === 'DB_BUSY_RETRYABLE' && !count(), '書込みロック超過は全件未保存')
  sql(`CREATE TRIGGER stop_second BEFORE INSERT ON equipments WHEN NEW.management_no='002'
    BEGIN SELECT RAISE(ABORT,'登録途中の障害'); END`)
  check((await save(batch)).status === 500 && !count() && sql('SELECT count(*) FROM custom_field_values') === '0'
    && sql('SELECT count(*) FROM field_value_history') === '0', '途中失敗で設備・追加項目・履歴を巻き戻す')
  sql('DROP TRIGGER stop_second')
  for (const reason of ['障害復旧後の同一要求', '応答消失後の再送']) {
    const response = await save(batch)
    check(response.status === 200 && JSON.parse(response.body).saved === 5 && count() === 5, reason)
  }
  check((await save({ ...batch, rows: JSON.stringify([{ ...bench, note: '別内容' }, ...rows.slice(1)]) })).error === 'IDEMPOTENCY_CONFLICT',
    '保存済みキーで内容を変えた再送を拒否')
  check(sql(`SELECT count(*) FROM equipments e JOIN custom_field_values v ON v.equipment_id=e.id
    WHERE e.facility_id=1 AND e.registration_kind='new' AND e.management_no='001' AND e.installed_on='2024-02-29'
      AND e.quantity=2 AND e.note='南口<入口>' AND e.type_master_id=1 AND v.field_id=1 AND v.value_raw='007'`) === '1',
    '対象公園に新設として保存し、日付・数量・先頭ゼロを維持')
  check(sql(`SELECT count(*) FROM equipments e JOIN custom_field_values v ON v.equipment_id=e.id
    WHERE e.facility_id=1 AND e.type_master_id=2 AND v.field_id=3 AND v.value_raw='false'`) === '4', '照明だけにタイマーなしを保存')
  const values = JSON.parse(sql(`SELECT json_group_array(coalesce(v.value_raw,v.value_state)) FROM equipments e
    LEFT JOIN custom_field_values v ON v.equipment_id=e.id AND v.field_id=2 WHERE e.type_master_id=2`))
  check(values.length === 4 && ['0', 'none', null, 'unknown'].every(value => values.includes(value)), 'ゼロ・なし・未入力・不明を区別')
  const existing = await post(await payload([empty, bench]))
  check(existing.status === 422 && existing.error === 'BUSINESS_DUPLICATE' && JSON.parse(existing.body).field === 'row_2_management_no',
    '別キーで既存の管理番号を登録できない')
  const remapped = await payload([empty])
  check((await post(remapped)).status === 200, '種別の適用先変更前に確認')
  sql("UPDATE custom_field_definitions SET target_type_id=1,label='別種別に移った列',version=4 WHERE id=3")
  const movedField = await save(remapped)
  const conflictData = JSON.parse(movedField.body)
  check(movedField.error === 'VERSION_CONFLICT' && conflictData.field === 'row_1_field_3'
    && !JSON.stringify(conflictData).includes('別種別に移った列') && count() === 5,
    '別の種別へ移った追加項目は新しい列名を開示せず全件取消')
  sql("UPDATE custom_field_definitions SET target_type_id=2,label='タイマー',version=5 WHERE id=3")
  empty.revision_3 = updated.revision_3 = '5'
  const pending = await payload([empty])
  check((await post(pending)).status === 200, '失効前は1件でも確認可能')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1")
  check((await request(entry)).status === 403 && (await save(pending)).status === 403 && (await save(batch)).status === 403,
    '閲覧者への変更後は確定・再送ともに拒否')
  check(sql(`SELECT count(*) FROM audit_events WHERE action='equipment.batch_denied' AND target_id=1 AND user_id=1
    AND json_extract(details,'$.department_id')=1 AND json_extract(details,'$.status')=403`) === '2',
    '権限失効時の確定と再送の拒否を要求した公園・部署で監査')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=1")
  for (const department of ['1', 'NULL']) {
    sql(`INSERT INTO feature_limits VALUES ('park','equipment',${department})`)
    check((await request(entry)).status === 404 && (await post(pending)).status === 404 && (await save(pending)).status === 404
      && (await save(batch)).status === 404 && count() === 5, `設備停止後は確認・確定・再送ともに拒否 ${department}`)
    sql("DELETE FROM feature_limits WHERE feature='equipment'")
  }
  const race = await payload([empty, { ...updated, management_no: '003' }])
  check((await post(race)).status === 200, '他の登録に先立って番号を確認')
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,management_no,quantity,registration_kind,created_by,created_at)
    VALUES(1,'先行登録',2,'003',1,'new',1,'fixture')`)
  const collision = await save(race)
  check(collision.status === 422 && collision.error === 'BUSINESS_DUPLICATE' && count() === 6
    && sql("SELECT name FROM equipments WHERE management_no='003'") === '先行登録', '確認後に番号が使われた場合も先行登録だけを残す')
  console.log(`equipment-batch: ${checks} 件検証`)
} finally {
  await app.dispose()
}
