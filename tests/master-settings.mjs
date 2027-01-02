import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3)
const { sql, actors: [{ request: admin }, { request: staff }, { request: second }] } = app
const page = 'master-settings'
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}

try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture'), ('common',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('緑地課','2000-01-01')")
  sql('UPDATE users SET is_admin=1 WHERE id IN (1,3)')
  sql('UPDATE memberships SET active=0 WHERE user_id=3')
  const csrf = hidden((await admin(page)).body, 'csrf')
  const other = hidden((await second(page)).body, 'csrf')
  const base = { csrf, action: 'preview', kind: 'facility_type', name: '緑地', sort_order: '1', active: '1' }
  const prepare = (values, request = admin) => request(page, { ...base, ...values })
  const commit = (response, action = 'apply') => ({ csrf: hidden(response.body, 'csrf'), nonce: hidden(response.body, 'nonce'), action })
  const save = async values => {
    const preview = await prepare(values)
    if (preview.status !== 200 || !preview.body.includes('この内容で確定')) throw Error('確認画面が開けない ' + values.kind)
    const response = await admin(page, commit(preview))
    if (response.status !== 303) throw Error('設定を保存できない ' + values.kind)
  }
  check((await staff(page)).status === 403 && (await staff(page, { ...base, csrf: hidden((await staff('parks')).body, 'csrf') })).status === 403,
    '業務権限だけでは設定を開けず直接投稿も不可')
  check((await prepare({ csrf: '' })).status === 403, 'CSRF を検証')
  check((await prepare({ kind: 'unknown' })).status === 404, '分類の許可リスト')
  check((await prepare({ name: '　' })).body.includes('href="#name"'), '空白の名称を拒否しエラーから入力に移動')
  const invalidOrder = await prepare({ sort_order: '-1' })
  check(invalidOrder.status === 422 && invalidOrder.body.includes('id="menu-toggle"')
    && invalidOrder.body.includes('href="/?page=master-settings" aria-current="page"'), '負の表示順を拒否し管理メニューと現在地を保つ')
  check((await prepare({ department_id: '1' })).status === 422, '公園種別の部署独自追加をサーバーで拒否')
  const stale = await prepare({ name: '先の入力' })
  const first = await app.withLock('IMMEDIATE', () => prepare({ name: '<緑地>' }))
  const expired = await admin(page, { ...base, ...commit(stale), name: '先の入力' })
  check(expired.status === 409 && expired.body.includes('先の入力'), '無効な確認画面は入力を保ち、現在の確認を失効させない')
  check(first.body.includes('&lt;緑地&gt;') && sql('SELECT count(*) FROM master_items') === '0', '確認でHTMLをエスケープし、未確定のまま')
  check((await admin(page, commit(first, 'revise'))).body.includes('&lt;緑地&gt;')
    && (await admin(page, commit(first))).status === 409, '戻った入力は保持し古い確認は失効')
  const pending = commit(await prepare({}))
  const busy = await app.withLock('IMMEDIATE', () => admin(page, pending))
  check(busy.status === 503 && hidden(busy.body, 'nonce') === pending.nonce, '競合と書込待ち超過を区別し同じ確認を再送可能')
  check((await admin(page, { ...pending, name: '差し替え', kind: 'area' })).status === 303
    && sql("SELECT count(*) FROM master_items WHERE category='facility_type' AND name='緑地'") === '1', '確定時に確認済みの内容だけを使う')
  check((await admin(page, pending)).status === 409 && sql('SELECT count(*) FROM master_items') === '1', '同じ操作の再送で重複しない')
  check((await prepare({})).error === 'BUSINESS_DUPLICATE', '同一範囲で同名の登録を拒否')
  const edit = { id: '1', expected_version: '1', name: '森林公園' }
  check((await prepare({ ...edit, active: '0' })).status === 422, '最後の種別を無効化できない')
  check((await prepare({ ...edit, kind: 'area' })).status === 404, '別の分類のIDを拒否')
  sql('UPDATE facilities SET type_master_id=1 WHERE id=1')
  const before = await prepare(edit)
  check(before.body.includes('登録済み台帳</dt><dd>1 件') && before.body.includes('分類履歴</dt><dd>1 件'), '登録済み台帳と履歴の件数')
  sql('UPDATE facilities SET type_master_id=1 WHERE id=2')
  check((await admin(page, commit(before))).error === 'VERSION_CONFLICT', '影響件数が増えたら再確認')
  const restricted = await prepare({ ...edit, csrf: other }, second)
  check(restricted.body.includes('閲覧権限がないため') && !restricted.body.includes('登録済み台帳</dt>'), '管理者だけでは台帳件数を開示しない')
  const revoked = commit(await prepare(edit))
  sql('UPDATE users SET is_admin=0 WHERE id=1')
  check((await admin(page, revoked)).status === 403 && sql('SELECT version FROM master_items') === '1', '管理資格失効後に更新できない')
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql("CREATE TRIGGER audit_failure BEFORE INSERT ON audit_events WHEN NEW.action='master.save' BEGIN SELECT RAISE(ABORT,'失敗'); END")
  check((await admin(page, commit(await prepare(edit)))).status === 500 && sql('SELECT version FROM master_items') === '1', '監査失敗は全件取消')
  sql('DROP TRIGGER audit_failure')
  await save(edit)
  check((await second(page, commit(restricted))).error === 'VERSION_CONFLICT'
    && (await prepare({ ...edit, name: '別名' })).error === 'VERSION_CONFLICT'
    && sql("SELECT count(*) FROM audit_events WHERE action='master.conflict' AND target_id=1") === '3', '確認前後の版競合を監査')
  check(sql('SELECT type_name FROM classification_history WHERE facility_id=1') === '緑地', '改名前の履歴を保持')
  await save({ ...edit, expected_version: '2', scope_department: '1', hidden: '1' })
  check(sql('SELECT department_id FROM master_hidden WHERE master_id=1') === '1', '部署だけを非表示')
  await save({ kind: 'area' })
  await save({ kind: 'area', name: '東', parent_id: '2' })
  await save({ kind: 'area', name: '東', parent_id: '3' })
  check((await prepare({ kind: 'area', name: '南', parent_id: '4' })).status === 422, '4階層目を拒否')
  const moved = await prepare({ kind: 'area', id: '3', name: '東', parent_id: '', expected_version: '1' })
  check(moved.status === 422 && moved.body.includes('href="#parent_id"')
    && (moved.body.match(/class="master-difference"/g) ?? []).length === 1
    && /親地域<\/th>\s*<td>緑地（ID 2）<\/td>\s*<td>上位の地域なし<\/td>/.test(moved.body),
    '変更できない親地域の現在値と入力を区別し、欄へ戻れる')
  check((await prepare({ kind: 'area', id: '2', expected_version: '1', active: '0' })).status === 422, '有効な子地域を孤立させない')
  await save({ kind: 'work_type', department_id: '1', name: '巡回' })
  await save({ kind: 'work_type', department_id: '2', name: '巡回' })
  check(sql("SELECT count(DISTINCT id) FROM master_items WHERE name='巡回'") === '2'
    && (await prepare({ kind: 'work_type', name: '巡回' })).status === 422, '別部署で同名別ID、共通との重複は拒否')
  const person = { kind: 'person', person_type: 'external', name: '架空 一郎', can_work: '1', can_inspect: '1', note: '外部' }
  await save(person)
  await save({ ...person, department_id: '2', person_type: 'internal', can_inspect: '0' })
  check(sql('SELECT count(*) FROM persons') === '2' && sql('SELECT count(*) FROM users') === '3'
    && sql("SELECT count(*) FROM audit_events WHERE details LIKE '%架空 一郎%'") === '0', '同姓同名の人物は別IDで登録し認証と分離、監査に氏名を複製しない')
  check((await prepare({ ...person, can_work: '0', can_inspect: '0' })).status === 422, '人物の用途が必要')
  await save({ ...person, id: '1', expected_version: '1', scope_department: '2', hidden: '1' })
  check(sql('SELECT department_id FROM person_hidden WHERE person_id=1') === '2', '人物の利用部署を制限')
  await save({ kind: 'vendor', name: '架空組合' })
  check((await prepare({ kind: 'vendor', name: '架空組合' })).status === 422, '委託先名重複を拒否')
  const field = { kind: 'field', name: '面積', target_entity: 'facility', target_type_id: '1', data_type: 'number',
    unit: '㎡', is_required: '0', value_state_mode: 'extended' }
  for (const patch of [{ data_type: 'text' }, { unit: 'm'.repeat(21) }, { data_type: 'invalid' }, { target_entity: 'equipment' },
    { target_type_id: '2' }, { value_state_mode: 'other' }, { name: '字'.repeat(61) }]) {
    check((await prepare({ ...field, ...patch })).status === 422, '項目定義の不正値 ' + Object.keys(patch)[0])
  }
  const pendingField = commit(await prepare(field))
  sql('UPDATE master_items SET active=0 WHERE id=1')
  const unavailable = await admin(page, pendingField)
  check(unavailable.status === 422 && unavailable.body.includes('<option value="1" selected>利用不可（ID 1）</option>')
    && !unavailable.body.includes('<option value="" selected>すべての種別</option>'), '確認中に無効になった種別を保持し全種別に戻さない')
  check((await prepare(field)).status === 422 && sql('SELECT count(*) FROM custom_field_definitions') === '0',
    '利用不可の種別を選択したままでは再確認できない')
  sql('UPDATE master_items SET active=1 WHERE id=1')
  await save(field)
  const required = { ...field, id: '1', expected_version: '1', is_required: '1' }
  const warning = await prepare(required)
  check(warning.body.includes('うち未入力</dt><dd>2 件') && warning.body.includes('消せません'), '必須化前に未入力の件数と挙動を確認')
  sql("INSERT INTO custom_field_values(field_id,facility_id,value_state) VALUES (1,1,'unknown')")
  check((await admin(page, commit(warning))).status === 409, '必須化の確認中に未入力件数が変わったら拒否')
  check((await prepare({ ...required, value_state_mode: 'standard' })).status === 422, '不明のまま通常に縮小できない')
  await save({ ...required, name: '敷地面積', unit: 'm²' })
  check(sql('SELECT label FROM field_value_history') === '面積', '改名・単位表記の統一後も記録時の名称を保持')
  sql('DELETE FROM custom_field_values')
  for (const patch of [{ data_type: 'integer' }, { unit: 'cm' }, { target_type_id: '' }]) {
    check((await prepare({ ...required, expected_version: '2', ...patch })).status === 422, '消去後も型・単位・対象を保持')
  }
  const select = { ...field, name: '地盤', data_type: 'select', unit: '' }
  check((await prepare(select)).status === 422 && (await prepare({ ...select, options: '砂\n砂' })).status === 422, '選択肢なし・重複を拒否')
  await save({ ...select, options: '砂\r\n土' })
  const option = { kind: 'option', field_id: '2', id: '1', name: '砂質', expected_version: '1', active: '0' }
  sql("INSERT INTO custom_field_values(field_id,facility_id,value_state,option_id) VALUES (2,1,'entered',1)")
  await save(option)
  check(sql('SELECT option_label FROM field_value_history WHERE field_id=2') === '砂'
    && sql('SELECT option_id FROM custom_field_values') === '1'
    && sql('SELECT version FROM custom_field_definitions WHERE id=2') === '2', '選択肢の改名・無効化で値と履歴を保持し親の版を加算')
  check((await prepare({ ...option, id: '2', name: '土', expected_version: '2' })).status === 422, '選択肢は1件以上有効')
  const conflict = await prepare({ ...option, active: '1' })
  check(conflict.status === 409 && /利用状態<\/th>\s*<td>無効<\/td>\s*<td>有効<\/td>/.test(conflict.body)
    && conflict.body.includes('kind=field&amp;id=2#add'), '親の版競合で選択肢の利用状態を比較し、親項目へ戻れる')
  await save({ kind: 'inspection_type', name: '日常点検' })
  await save({ kind: 'inspection_type', name: '定期点検' })
  const inspection = sql("SELECT id FROM master_items WHERE name='日常点検'")
  await save({ kind: 'inspection_type', id: inspection, name: '通常点検', expected_version: '1', active: '0' })
  check(sql("SELECT count(*) FROM master_items WHERE name='通常点検' AND category='inspection_type' AND active=0 AND domain='park'") === '1',
    '点検種別の登録・改名・無効化')
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.etype.fixture','equipment_type','外灯')")
  const equipment = sql("SELECT id FROM master_items WHERE name='外灯'")
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,status,registration_kind,created_by,created_at)
    VALUES (1,'移設元',${equipment},1,'retired','new',1,'2026-01-01'),(2,'移設先',${equipment},1,'active','new',1,'2026-01-02')`)
  const impact = await prepare({ ...field, target_entity: 'equipment', name: '灯数', target_type_id: equipment, is_required: '1' })
  check(impact.body.includes('うち未入力</dt><dd>1 件'), '是正できない撤去済みを未入力に数えない')
  await save({ kind: 'equipment_type', id: equipment, expected_version: '1', scope_department: '1', hidden: '1' })
  check(sql("SELECT count(*) FROM master_hidden h JOIN master_items m ON m.id=h.master_id WHERE h.department_id=1 AND m.name='外灯' AND m.version=2") === '1'
    && !(await staff('equipment&mode=new&id=1&department_id=1')).body.includes('外灯'), '設備種別の編集は分け、部署別の候補表示だけを反映')
  await save({ kind: 'playground_type', name: 'すべり台' })
  const playground = sql("SELECT id FROM master_items WHERE category='playground_type'")
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role)
    VALUES ('park','park.etype.play','equipment_type','遊具','playground_target')`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,playground_type_id,quantity,status,registration_kind,created_by,created_at)
    SELECT id,'すべり台',(SELECT id FROM master_items WHERE name='遊具'),${playground},1,'active','new',1,'2026-01-02' FROM facilities`)
  sql(`INSERT INTO inspection_batches(created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
    SELECT 1,1,id,'batch-'||id,'fixture','2026-01-03' FROM facilities`)
  sql(`INSERT INTO inspections(batch_id,facility_id,inspection_type_id,inspector_person_id,inspector_name,inspected_on,
      result_code,finding,action_taken,department_id_at_event,inspection_type_name,snapshot_source,created_by,created_at)
    SELECT id,facility_id,${inspection},1,'架空 一郎','2026-01-03','normal','','',1,'通常点検','historical',1,'2026-01-03'
    FROM inspection_batches`)
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  for (const [change, label] of [
    [{ kind: 'inspection_type', id: inspection, expected_version: '2', name: '日常巡回' }, '点検実績'],
    [{ ...person, id: '1', expected_version: '2', name: '架空 二郎' }, '点検実績'],
    [{ kind: 'playground_type', id: playground, expected_version: '1', name: '滑り台' }, '登録済み設備'],
  ]) {
    const visible = await prepare(change)
    check(visible.body.includes(`${label}</dt><dd>1 件`), `${change.kind} の影響件数は閲覧できる現所管のみ`)
    const privateView = await prepare({ ...change, csrf: other }, second)
    check(privateView.body.includes('閲覧権限がないため') && !privateView.body.includes(`${label}</dt>`),
      `管理資格だけでは ${change.kind} の影響件数を開示しない`)
  }
  sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,type_id_at_event,inspection_type_id,inspector_person_id,
      inspector_name,inspected_on,result_code,finding,action_taken,department_id_at_event,inspection_type_name,snapshot_source,created_by,created_at)
    SELECT batch_id,facility_id,1,${equipment},inspection_type_id,inspector_person_id,inspector_name,inspected_on,
      result_code,finding,action_taken,department_id_at_event,inspection_type_name,snapshot_source,created_by,created_at
    FROM inspections WHERE facility_id=1`)
  const typeChange = { kind: 'equipment_type', id: equipment, expected_version: '2', scope_department: '1', hidden: '0' }
  const personChange = { ...person, id: '1', expected_version: '2', name: '架空 二郎' }
  check((await prepare(typeChange)).body.includes('点検実績</dt><dd>1 件')
    && (await prepare(personChange)).body.includes('点検実績</dt><dd>2 件'), '設備・点検が有効なら設備点検を含める')
  sql("INSERT INTO feature_limits VALUES ('park','inspection',1)")
  const noInspection = await prepare(typeChange)
  check(noInspection.body.includes('登録済み台帳</dt><dd>1 件') && !noInspection.body.includes('点検実績</dt>'),
    '点検停止時は設備種別の影響に点検件数を出さない')
  sql("UPDATE feature_limits SET feature='equipment' WHERE department_id=1")
  for (const change of [personChange, { kind: 'inspection_type', id: inspection, expected_version: '2', name: '日常巡回' }]) {
    check((await prepare(change)).body.includes('点検実績</dt><dd>1 件'), `${change.kind} は設備停止部署で公園全体の点検だけ集計`)
  }
  const noEquipment = await prepare(typeChange)
  check(!noEquipment.body.includes('登録済み台帳</dt>') && !noEquipment.body.includes('分類履歴</dt>')
    && !noEquipment.body.includes('点検実績</dt>') && noEquipment.body.includes('閲覧権限がないため'), '設備停止部署の設備種別の件数を非表示')
  check((await admin(page + '&kind=equipment_type')).body.split('<main ')[1].includes('href="/?page=equipment-settings"'),
    '自治体で設備管理が有効なら分類設定から設備種別の編集に移れる')
  sql("UPDATE feature_limits SET department_id=NULL WHERE feature='equipment'")
  const settings = await admin(page + '&kind=equipment_type')
  const [navigation, classification] = settings.body.split('<main ')
  check(settings.status === 200 && classification.includes('href="/?page=domains"') && !classification.includes('href="/?page=equipment-settings"'),
    '設備停止中も分類を開け、設備設定へのリンクは表示しない')
  check(navigation.includes('href="/?page=equipment-settings">原資料確認の設定</a>') && !navigation.includes('設備種別・移設'),
    '設備停止中は共通管理メニューから点検の原資料確認の設定だけに移れる')
  const fieldPreview = await prepare({ ...field, target_entity: 'equipment', name: '灯数', target_type_id: equipment })
  check(fieldPreview.body.includes('閲覧権限がないため') && !fieldPreview.body.includes('対象台帳</dt>')
    && (await admin(page, commit(fieldPreview))).status === 303, '設備の台帳件数を開示せず項目定義を保存可能')
  sql("INSERT INTO template_applications VALUES ('facility',1,'2026-01-01','setup',1,'fixture')")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at,area_master_id)
    VALUES ('facility',1,'会館','会館',1,'2026-01-01',2)`)
  const region = { kind: 'area', id: '2', expected_version: '1', name: '地区' }
  const parkOnly = await prepare(region)
  check(parkOnly.body.includes('登録済み台帳</dt><dd>0 件'), '公園だけの閲覧者に同じ部署の施設件数を開示しない')
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','viewer')")
  const both = await prepare(region)
  check(both.body.includes('登録済み台帳</dt><dd>1 件') && both.body.includes('分類履歴</dt><dd>1 件'),
    '共通分類の影響件数に閲覧できる施設と履歴を含める')
  sql("UPDATE facilities SET area_master_id=NULL WHERE domain='facility'")
  check((await admin(page, commit(both))).error === 'VERSION_CONFLICT', '施設側での利用変更も確定前に照合')
  const parkPreview = commit(await prepare({ name: '公園停止前' }))
  sql("INSERT INTO feature_limits VALUES ('park','ledger',NULL)")
  check((await admin(page)).status === 403 && (await admin(page, parkPreview)).status === 403
    && sql("SELECT count(*) FROM master_items WHERE name='公園停止前'") === '0', '公園停止時は分類の表示と確定を拒否')
} finally {
  await app.dispose()
}
console.log(`master-settings: ${checks} 件検証`)
