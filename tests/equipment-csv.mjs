import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(1, 3)
const { sql, actors: [{ request }] } = app
let checks = 0
function check(condition, message) {
  if (!condition) throw Error(message)
  checks++
}
const entry = 'equipment-batch&department_id=1&id=1'
const post = (data, action = 'preview') => request('equipment-batch', { ...data, action })
const save = data => post(data, 'save')
const count = () => Number(sql('SELECT count(*) FROM equipments'))
const csv = '\uFEFF公園ID,管理番号,設備名,設備種別ID,数量,field_1,備考\r\n1,001,遊具,1,2,0,"東,西"\r\n2,001,遊具,1,1,不明,\r\n'
async function payload() {
  const { body } = await request(entry)
  return { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), department_id: '1', id: '1', csv }
}

try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',2,'fixture')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.slide','equipment_type','滑り台'),('park','park.light','equipment_type','照明')`)
  sql(`INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type,unit,value_state_mode,is_required,sort_order)
    VALUES ('steps','equipment',1,'段数','integer','段','extended',1,1)`)
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='所管外公園' WHERE id=3")
  check(!(await request(entry)).body.includes('id="switch-csv"'), '許可なしではCSV操作を表示しない')
  const data = await payload()
  sql('UPDATE park_import_grants SET allowed=1')
  check((await post(data)).status === 403, '公園の新規登録権限のみでは設備CSVを使えない')
  sql('UPDATE equipment_import_grants SET allowed=1')
  const page = (await request(entry)).body
  check(page.includes('id="switch-csv"') && page.includes('field_1') && page.includes('公園ID,管理番号'), 'CSVの入力方法と項目IDを表示')
  check((await save(data)).status === 409 && !count(), '全件確認前の確定を拒否')
  for (const [bad, label] of [
    [csv.replace('2,001', '1,001'), '同一公園での番号重複'],
    [csv.replace('2,001', '99,001'), '存在しない公園'],
    [csv.replace('2,001', '3,001'), '別所管の公園'],
    [csv.replace('2,001', '2,'), '個体の管理番号なし'],
    [csv.replace('遊具,1', '遊具,8'), '未知の設備種別'],
    [csv.replace('field_1', 'field_3'), '未知の追加項目'],
    [csv.replace('field_1', '設備ID'), '内部IDの上書き'],
    [csv.replace('不明', '__CLEAR__'), '明示消去'],
    [csv.replace('不明', '小'), '数値の型違い'],
  ]) {
    const response = await post({ ...data, csv: bad })
    check([404, 422].includes(response.status) && !response.body.includes('所管外公園') && !count(), label)
  }
  const denied = await save({ ...data, csv: csv.replace('1,001', '3,001').replace('2,001', 'x,001') })
  const deniedMessage = JSON.parse(denied.body).message
  check(denied.status === 404 && deniedMessage.includes('2行目') && deniedMessage.includes('3行目')
    && !deniedMessage.includes('所管外公園') && !count(), '後続の公園ID形式エラーより所管外を優先し全行を案内')
  check(sql(`SELECT count(*) FROM audit_events WHERE action='equipment.batch_denied' AND target_id=1
    AND json_extract(details,'$.status')=404`) === '1', '公園IDの複数エラーでも確定拒否を監査')
  sql("UPDATE facilities SET status='retired' WHERE id=2")
  const conflict = await post({ ...data, csv: csv.replace('1,001', '1,') })
  const { message, reason } = JSON.parse(conflict.body)
  check(conflict.status === 409 && message.includes('2行目') && message.includes('3行目')
    && reason === 'DELETED_CONFLICT' && !count(), '先行の管理番号エラーより後続の廃止競合を優先')
  sql("UPDATE facilities SET status='active' WHERE id=2")
  const preview = JSON.parse((await post(data)).body)
  check(preview.checked === 2 && preview.summary[0].park.includes('公園1') && preview.summary[1].park.includes('公園2')
    && preview.summary[0].parkId === '1' && preview.summary[1].parkId === '2'
    && preview.summary[0].cells[0] === '001' && preview.summary[0].cells[5] === '東,西' && !count(), '修正後は同じ管理番号を別公園に確認')
  check((await post(data, 'cancel')).status === 200 && (await save(data)).status === 409 && !count(), '取消で確定不可')
  await post(data)
  sql('UPDATE facilities SET version=version+1 WHERE id=2')
  check((await save(data)).status === 409 && !count(), '起点以外の公園で版競合しても全件未保存')
  await post(data)
  sql('UPDATE equipment_import_grants SET allowed=0')
  check((await save(data)).status === 403 && !count(), '確定時の権限失効')
  sql('UPDATE equipment_import_grants SET allowed=1')
  await post(data)
  sql("UPDATE park_import_grants SET revision='changed'")
  check((await save(data)).status === 409 && !count(), '公園取込権限の変更')
  await post(data)
  sql("UPDATE custom_field_definitions SET version=version+1")
  check((await save(data)).status === 409 && !count(), '追加項目の版変更')
  await post(data)
  check((await save({ ...data, csv: csv.replace('遊具', '設備') })).status === 409 && !count(), '確認後の入力改変')
  await post(data)
  check(JSON.parse((await save(data)).body).saved === 2 && count() === 2, '数量にかかわらず1行1個体')
  check(sql(`SELECT count(*) FROM equipments WHERE facility_id IN (1,2) AND name='遊具' AND management_no='001'
    AND registration_kind='new' AND transferred_from_equipment_id IS NULL AND quantity=3-facility_id`) === '2', '別公園の同名個体に移設履歴なし')
  check(sql("SELECT value_raw FROM custom_field_values WHERE equipment_id=1") === '0'
    && sql("SELECT value_state FROM custom_field_values WHERE equipment_id=2") === 'unknown', 'ゼロと不明を別の個体に登録')
  check(JSON.parse((await save(data)).body).saved === 2 && count() === 2, '確定の再送で二重登録しない')
  check((await save({ ...data, csv: csv.replace('001', '003') })).status === 409 && count() === 2, '同一キーの内容違いを拒否')
  check((await post(await payload())).status === 422 && count() === 2, '別キーでも既存の管理番号を拒否')
  console.log(`equipment-csv: ${checks} 件検証`)
} finally {
  await app.dispose()
}
