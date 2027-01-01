import { editFixture, hidden } from './fixture.mjs'

const a = await editFixture(2, 2)
const { sql, actors: [{ request }, { request: second }] } = a
let checks = 0
const check = (condition, message) => {
  if (!condition) throw Error(message)
  checks++
}
const base = 'department_id=1&id=3'
const edit = 'fields&' + base
const detail = 'parks&' + base
const setup = app => {
  app.sql("INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',2,'fixture'),('park',1,'2026-01-01','setup',3,'fixture')")
  app.sql(`INSERT INTO master_items(domain, template_key, category, name) VALUES
    ('park','park.first','facility_type','街区公園'),('park','park.second','facility_type','児童公園'),
    ('common','common.area','area','東'),('common','common.direct','management_type','直営'),
    ('park','park.toilet','equipment_type','トイレ')`)
}
const credentials = r => ({ csrf: hidden(r.body, 'csrf'), key: hidden(r.body, 'key') })
const post = fields => request('fields', fields)
const audited = (id, expected, version, entity) => {
  const details = sql(`SELECT details FROM audit_events WHERE action='fields.definition_conflict' AND target_id=${id} ORDER BY rowid DESC LIMIT 1`)
  if (!details) return false
  const event = JSON.parse(details)
  return event.field_id === id && event.entity === entity && event.expected_version === expected && event.version === version
    && Object.keys(event).every(key => ['field_id', 'entity', 'expected_version', 'version'].includes(key))
}
try {
  setup(a)
  sql(`INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type,unit,value_state_mode,is_required,sort_order) VALUES
    ('one','facility',NULL,'備考','text','','standard',0,20),
    ('two','facility',1,'面積','number','㎡','standard',1,1),
    ('three','facility',1,'基数','integer','基','extended',0,2),
    ('four','facility',1,'基準日','date','','standard',0,3),
    ('five','facility',1,'開門時刻','time','','standard',0,4),
    ('six','facility',1,'防災拠点','select','','standard',0,5),
    ('seven','facility',1,'タイマー','boolean','','standard',0,6),
    ('eight','facility',2,'駐車台数','integer','台','standard',1,1),
    ('nine','equipment',5,'便器数','integer','基','extended',1,1),
    ('ten','equipment',NULL,'型番','text','','standard',0,2)`)
  sql("INSERT INTO custom_field_options(field_id,label,is_active) VALUES (6,'広域',1),(6,'廃止候補',0),(6,'区域',1)")
  const form = await request('new&department_id=1')
  check(form.status === 200 && form.body.includes('街区公園') && form.body.includes('直営') && !form.body.includes('便器数')
    && form.body.indexOf('for="field_2">面積') >= 0 && form.body.indexOf('for="field_2">面積') < form.body.indexOf('for="field_1">備考')
    && !form.body.includes('廃止候補'), '公園の分類、順序と有効な候補')
  const park = {
    ...credentials(form), fields_start: '1', fields_end: '1', department_id: '1', name: '中央', type_master_id: '1', area_master_id: '3', management_category_id: '4',
    field_1: '南<口>', field_2: '123456789012345678.123', field_3: '0', field_4: '2024-02-29', field_5: '00:00', field_6: '1', field_7: 'false',
  }
  for (let id = 1; id <= 7; id++) park['revision_' + id] = hidden(form.body, 'revision_' + id)
  for (const patch of [
    { field_1: 'a\nb' }, { field_1: 'あ'.repeat(501) }, { field_2: '' }, { field_2: 'NaN' }, { field_2: '1e1000' },
    { field_3: '1.0' }, { field_4: '2025-02-29' }, { field_5: '24:00' }, { field_6: '2' }, { field_6: '99' }, { field_7: '0' },
    { field_1: '', state_1: 'unknown' }, { state_3: 'none' }, { area_master_id: '4' }, { type_master_id: '5' },
    { management_category_id: '3' }, { field_8: '12', revision_8: '1' }, { field_9: '5', revision_9: '1' },
  ]) {
    const r = await request('new', { ...park, ...patch })
    check(r.status === 422 && r.body.includes('中央'), '形式・範囲の検証と入力保持 ' + Object.keys(patch)[0])
  }
  const draft = { ...credentials(form), department_id: '1', type_master_id: '2', field_8: '12', datatype_8: 'integer', revision_8: hidden(form.body, 'revision_8') }
  sql("UPDATE custom_field_definitions SET unit='台分',version=2 WHERE id=8")
  const badName = await request('new', { ...draft, name: 'あ'.repeat(101) })
  check(badName.status === 422 && hidden(badName.body, 'revision_8') === '1' && badName.body.includes('value="12"'), '入力エラーでも送信時の単位の版と値を保持')
  const newUnit = await request('new', { ...draft, ...credentials(badName), name: '中央', revision_8: hidden(badName.body, 'revision_8') })
  check(newUnit.status === 409 && newUnit.body.includes('href="#field_8"') && newUnit.body.includes('台分')
    && hidden(newUnit.body, 'revision_8') === '2' && sql('SELECT COUNT(*) FROM facilities') === '2', '設定変更を明示してから新版を再提示')
  check(newUnit.body.includes('value="12"') && audited(8, 1, 2, 'facility'), '公園登録で同型の値は保持し、設定競合の監査には含めない')
  const incomplete = { ...park }
  delete incomplete.fields_end
  check((await request('new', incomplete)).status === 422, '入力途中で打ち切られたフォームは保存しない')
  sql('INSERT INTO master_hidden VALUES (1,1)')
  check(!(await request('new&department_id=1')).body.includes('name="field_2"') && (await request('new', park)).status === 422,
    '表示後に部署非表示となった種別の新規使用を拒否')
  sql('DELETE FROM master_hidden')
  check((await request('new', { ...park, revision_2: '2' })).error === 'VERSION_CONFLICT', '設定版の照合')
  check((await request('new', park)).status === 303 && (await request('new', park)).status === 303
    && (await request('new', { ...park, field_3: '1' })).error === 'IDEMPOTENCY_CONFLICT', '追加項目を含む要求の照合')
  check(sql('SELECT COUNT(*) FROM facilities') === '3' && sql('SELECT COUNT(*) FROM custom_field_values WHERE facility_id=3') === '7',
    '異常時は全件取消、正常時だけ保存')
  const current = await request(detail)
  check(['南&lt;口&gt;', '123,456,789,012,345,678.123㎡', '0基', '2024-02-29', '00:00', '広域', 'いいえ', '直営'].every(s => current.body.includes(s)),
    '台帳から7型と分類を再表示')
  sql("UPDATE master_items SET name='改名後',active=0 WHERE id=1")
  sql("UPDATE custom_field_options SET label='新名称',is_active=0 WHERE id=1")
  sql("UPDATE custom_field_definitions SET version=2 WHERE id=6")
  const fields = await request(edit)
  check(fields.body.includes('改名後') && fields.body.includes('新名称（無効・現在値）')
    && !(await request('new&department_id=1')).body.includes('改名後'), '無効分類・無効選択肢は既存値に限って保持')
  const change = { ...credentials(fields), department_id: '1', id: '3', expected_version: '1', state_3: 'unknown', revision_3: '1',
    field_6: '1', revision_6: '2', type_master_id: '1' }
  const stale = { ...change, ...credentials(await second(edit)), field_3: '1', state_3: 'entered' }
  const unchanged = await post({ ...change, field_3: '0', state_3: 'entered' })
  check(unchanged.status === 422 && unchanged.error === 'VALIDATION_ERROR' && unchanged.body.includes('変更する内容を入力')
    && !unchanged.body.includes('role="status">未保存') && !unchanged.body.includes('data-retained-input'),
  '保存済みと同じ値では未保存表示と離脱警告を出さない')
  check((await post({ ...change, field_6: '2' })).status === 422 && (await post({ ...change, state_2: 'clear', revision_2: '1' })).status === 422,
    '別の無効選択肢と必須消去を拒否')
  const definitionConflict = await post({ ...change, revision_6: '1' })
  check(definitionConflict.status === 409 && audited(6, 1, 2, 'facility')
    && sql('SELECT version FROM facilities WHERE id=3') === '1' && sql('SELECT value_raw FROM custom_field_values WHERE field_id=3') === '0',
    '追加項目編集の設定競合では監査だけを確定し、先に検証した変更も保存しない')
  check(/<td>0<\/td><td>不明<\/td>/.test(definitionConflict.body)
    && definitionConflict.body.includes('value="unknown" selected>不明'),
    '値欄を送らなくても競合時の比較と再入力欄に選んだ状態を残す')
  check((await post(change)).status === 303 && (await post(change)).status === 303
    && sql('SELECT version FROM facilities WHERE id=3') === '2' && sql('SELECT value_state FROM custom_field_values WHERE field_id=3') === 'unknown',
    '不明を区別、変更と再送で親版は1回だけ進む')
  const conflict = await second('fields', stale)
  check(conflict.error === 'VERSION_CONFLICT' && conflict.body.includes('不明') && conflict.body.includes('あなたの入力')
    && sql("SELECT COUNT(*) FROM audit_events WHERE action='fields.conflict'") === '1', '競合と監査')
  check(/<th scope="row">\s*<a [^>]*href="#field_3">基数<\/a>[^<]*<\/th>\s*<td>不明<\/td><td>1<\/td>/.test(conflict.body)
    && conflict.body.includes('id="reviewed" required'), '項目単位で保存済みと入力値を並べ、該当欄と再確認に誘導')
  const none = { ...credentials(await request(edit)), department_id: '1', id: '3', expected_version: '2', field_3: '', state_3: 'none', revision_3: '1' }
  check((await post(none)).status === 303 && sql('SELECT value_state FROM custom_field_values WHERE field_id=3') === 'none', 'なしを区別')
  const clear = { ...none, ...credentials(await request(edit)), expected_version: '3', state_3: 'clear' }
  check((await post(clear)).status === 303 && sql('SELECT COUNT(*) FROM custom_field_values WHERE field_id=3') === '0'
    && sql('SELECT COUNT(*) FROM field_value_history WHERE field_id=3') === '4', '未入力は行なし、消去履歴は維持')
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at,type_master_id,status)
    VALUES ('park',1,'旧広場','旧広場',1,'2026-01-01',1,'retired')`)
  sql("UPDATE custom_field_definitions SET version=2,is_required=1 WHERE id=3")
  check((await request(edit)).body.includes('必須項目未入力') && (await request(detail)).body.includes('必須項目未入力（1件）'),
    '既存の空欄は是正対象として表示し、同じ種別でも廃止済みの公園は除く')
  const pending = { ...credentials(await request(edit)), department_id: '1', id: '3', expected_version: '4',
    field_3: '', revision_3: '2', field_1: '是正待ち', revision_1: '1' }
  check((await post(pending)).status === 303, '未入力を維持した他項目変更')
  const reclassify = { ...credentials(await request(edit)), department_id: '1', id: '3', expected_version: '5', type_master_id: '2' }
  check((await post(reclassify)).status === 422, '種別変更で新たに対象となる必須項目は入力必須')
  check((await post({ ...reclassify, field_8: '12', revision_8: '2', field_6: '1', revision_6: '2' })).status === 303,
    '別種別へ変更、旧種別の読み込み済み項目は再保存しない')
  sql('UPDATE custom_field_definitions SET is_active=0 WHERE id=2')
  const changed = await request(detail)
  check(changed.body.includes('123,456,789,012,345,678.123㎡') && changed.body.includes('旧種別') && changed.body.includes('街区公園')
    && changed.body.includes('広域') && changed.body.includes('新名称') && !changed.body.includes('必須項目未入力'), '旧分類・旧値・履歴の保持')
  check((await post({ ...reclassify, key: hidden((await request(edit)).body, 'key'), expected_version: '6', field_2: '1', revision_2: '1' })).status === 422,
    '無効化した旧項目を更新不可')
  const eqForm = await request('equipment&mode=new&' + base)
  const equipment = { ...credentials(eqForm), id: '3', department_id: '1', mode: 'new', name: '便所', quantity: '1', type_master_id: '5' }
  check(eqForm.body.includes('便器数') && (await request('equipment', equipment)).status === 422, '設備の新設でも必須を検証')
  const create = { ...equipment, field_9: '0', revision_9: '1', field_10: '007', revision_10: '1' }
  check((await request('equipment', { ...create, revision_10: '版ではない', datatype_10: 'text' })).status === 409
    && audited(10, null, 1, 'equipment') && sql('SELECT COUNT(*) FROM equipments') === '0',
    '設備登録の設定競合では項目値と数値以外の送信版を監査に残さない')
  check((await request('equipment', create)).status === 303 && (await request('equipment', { ...create, field_9: '1' })).status === 409,
    '設備の再送も追加項目を照合')
  const eqEdit = edit + '&equipment_id=1'
  const eqFields = { ...credentials(await request(eqEdit)), department_id: '1', id: '3', equipment_id: '1', expected_version: '1', field_9: '2', revision_9: '1' }
  const layout = '11-30-ledger-equipment.' + Buffer.from('便所').toString('hex')
  const locked = await a.withLock('EXCLUSIVE', () => post({ ...eqFields, layout }))
  check(locked.status === 503 && locked.body.includes(`name="layout" value="${layout}"`) && hidden(locked.body, 'key') === eqFields.key,
    '設備の追加項目を再試行するときも同じ検索語と登録キーを保つ')
  sql("CREATE TRIGGER audit_fail BEFORE INSERT ON audit_events WHEN NEW.action='fields.update' BEGIN SELECT RAISE(ABORT, 'audit'); END")
  check((await post(eqFields)).status === 500 && sql("SELECT COUNT(*) FROM field_value_history WHERE field_id=9") === '1'
    && sql('SELECT version FROM equipments WHERE id=1') === '1', '監査失敗なら親と値と履歴を巻き戻す')
  sql('DROP TRIGGER audit_fail')
  check((await post(eqFields)).location?.endsWith('#equipment-1') && sql('SELECT version FROM equipments WHERE id=1') === '2'
    && sql('SELECT version FROM facilities WHERE id=3') === '6', '設備の版は公園と独立')
  const draftEquipment = { ...eqFields, ...credentials(await request(eqEdit)), expected_version: '2', field_9: '8' }
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  const limited = await request(detail)
  check(limited.body.includes('広域') && !limited.body.includes('便器数') && !limited.body.includes('便所'),
    '設備停止後も公園の履歴だけを表示')
  check((await request(eqEdit)).status === 404 && (await request(edit)).status === 200, '設備停止中は公園の追加項目だけ編集可能')
  check((await post(draftEquipment)).status === 404 && (await post(eqFields)).status === 404
    && sql('SELECT version FROM equipments WHERE id=1') === '2', '設備停止後は編集中の保存も成功済みの再送も拒否')
  sql("DELETE FROM feature_limits WHERE feature='equipment' AND department_id=1")
  sql("UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id=1")
  sql("UPDATE master_items SET transfer_rule='required' WHERE id=5")
  const move = { ...credentials(await request('equipment&mode=move&equipment_id=1&' + base)), mode: 'move', id: '3', department_id: '1',
    equipment_id: '1', expected_version: '2', type_version: '1', destination_id: '2', reason: '再配置', confirm: '1', record_source: '1' }
  sql('INSERT INTO master_hidden VALUES (5,1)')
  check(!(await request('equipment&mode=new&' + base)).body.includes('トイレ')
    && (await request('equipment', move)).status === 409 && (await request('equipment', { ...create, key: move.key })).status === 422,
    '部署非表示の設備種別で新設・移設不可')
  sql('DELETE FROM master_hidden')
  check((await request('equipment', move)).status === 422 && (await request('equipment', { ...move, field_9: '1', revision_9: '1' })).status === 303,
    '移設先でも必須項目を検証')
  check((await request(detail)).body.includes('2基') && (await request('parks&department_id=1&id=2')).body.includes('1基')
    && (await post({ ...eqFields, key: move.key })).error === 'DELETED_CONFLICT', '移設前の値を保持し撤去済みの更新は拒否')
  sql('UPDATE custom_field_definitions SET is_required=1 WHERE id=10')
  check((await request(detail)).body.includes('必須項目未入力（1件）'), '移設先の未入力設備を一覧に表示')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  check(!(await request(detail)).body.includes('必須項目未入力'), '設備停止中は設備の未入力件数も非表示')
  sql("DELETE FROM feature_limits WHERE feature='equipment' AND department_id=1")
  const busy = await a.withLock('IMMEDIATE', () => post(pending))
  check(busy.status === 503 && busy.body.includes('是正待ち') && hidden(busy.body, 'key') === pending.key, 'ロック時は入力と元のキーを保持')
  sql('UPDATE memberships SET active=0 WHERE user_id=2')
  const denied = await second('fields', stale)
  check(denied.status === 404 && !denied.body.includes('是正待ち') && !denied.body.includes('中央')
    && denied.body.includes('data-retained-input'), '編集開始後の失効で最新値を返さず、送信控えの離脱を警告')
  check(sql("SELECT count(*) FROM audit_events WHERE action='fields.denied' AND user_id=2 AND target_id=3") === '1'
    && sql("SELECT count(*) FROM audit_events WHERE action='fields.conflict' AND target_id=1 AND details LIKE '%DELETED_CONFLICT%'") === '1',
  '権限失効と撤去済みの拒否も値を残さず監査')
  const b = await editFixture(1)
  try {
    setup(b)
    b.sql("UPDATE master_items SET name='照明' WHERE id=5")
    b.sql("INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type) VALUES ('one','equipment',5,'タイマー有無','boolean')")
    const other = b.actors[0].request
    const r = await other('equipment&mode=new&department_id=1&id=1')
    const result = await other('equipment', { ...equipment, ...credentials(r), id: '1', name: '外灯', field_1: 'true', revision_1: '1' })
    check(result.status === 303 && (await other('parks&department_id=1&id=1')).body.includes('はい')
      && sql("SELECT label FROM custom_field_definitions WHERE id=1") === '備考' && (await request(detail)).body.includes('トイレ'),
      '別の架空自治体で同じIDの分類と項目を独立して設定・利用')
    b.sql("INSERT INTO custom_field_definitions(template_key,target_entity,label,data_type) VALUES ('two','facility','区分','integer')")
    const original = await other('new&department_id=1')
    const old = { ...credentials(original), department_id: '1', name: '北', field_2: '1', revision_2: hidden(original.body, 'revision_2'),
      datatype_2: original.body.match(/name="datatype_2" value="([^"]+)"/)?.[1] }
    b.sql("UPDATE custom_field_definitions SET data_type='select',version=2 WHERE id=2")
    b.sql("INSERT INTO custom_field_options(field_id,label) VALUES (2,'市内')")
    const invalid = await other('new', { ...old, name: '' })
    check(old.datatype_2 === 'integer' && invalid.status === 422 && invalid.body.includes('name="datatype_2" value="integer"')
      && invalid.body.includes('name="field_2" id="field_2" value="1"') && !invalid.body.includes('市内'),
      '他の入力エラーが先でも旧整数を選択肢として表示しない')
    const retry = await other('new', { ...old, ...credentials(invalid) })
    const options = retry.body.match(/name="field_2"[^>]*>([\s\S]*?)<\/select>/)?.[1]
    check(retry.status === 409 && retry.body.includes('送信時の値：1') && hidden(retry.body, 'revision_2') === '2'
      && retry.body.includes('name="datatype_2" value="select"') && options?.includes('value="1">市内') && !options.includes('selected'),
      '旧整数と同じIDの選択肢は再入力するまで未選択にし、旧値は転記できる')
  } finally {
    await b.dispose()
  }
} finally {
  await a.dispose()
}
console.log(`fields: ${checks} 件検証`)
