import { editFixture, hidden } from './fixture.mjs'

let count = 0
function check(ok, reason) {
  if (!ok) throw Error(reason)
  count++
}
const a = await editFixture(2, 1)
const b = await editFixture(2, 1)
try {
  for (const db of [a, b]) {
    db.sql('UPDATE users SET is_admin=1 WHERE id=1')
    db.sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',0,'fixture'),('common',1,'2026-01-01','setup',0,'fixture')")
    db.sql("INSERT INTO master_items(domain,category,template_key,name) VALUES ('park','facility_type','park.ftype.block','街区公園')")
  }
  a.sql("UPDATE app_settings SET municipality_name='架空あお市'")
  b.sql("UPDATE app_settings SET municipality_name='架空みどり町'")
  a.sql("INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('架空点検者','external',1,1)")
  a.sql("INSERT INTO vendors(name) VALUES ('架空委託先')")
  a.sql("INSERT INTO master_items(domain,category,template_key,name,department_id) VALUES ('common','work_type','common.local.private','部署作業',1)")
  a.sql("INSERT INTO master_items(domain,category,template_key,name,transfer_rule) VALUES ('park','equipment_type','park.local.light','照明器具','optional')")
  a.sql(`INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type)
    VALUES ('park.local.timer','equipment',3,'タイマー','select'), ('park.local.area','facility',1,'面積','number')`)
  a.sql("INSERT INTO custom_field_options(field_id,label) VALUES (1,'夜間'),(1,'常時')")
  a.sql("UPDATE facilities SET type_master_id=1 WHERE id=1")
  a.sql("INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw) VALUES (2,1,'entered','00123.0')")
  b.sql("UPDATE master_items SET name='小公園',version=2 WHERE id=1")
  b.sql("INSERT INTO master_items(domain,category,template_key,name) VALUES ('common','area','common.local.east','東地区')")
  b.sql("INSERT INTO master_items(domain,category,template_key,name) VALUES ('common','area','common.local.west','西地区')")
  const page = 'sharing'
  const from = a.actors[0].request
  const to = b.actors[0].request
  check((await a.actors[1].request(page)).status === 403, '職員には設定を表示しない')
  const exportForm = await from(page)
  const choices = [...exportForm.body.matchAll(/name="(include_[a-f0-9]+)"/g)].map(m => m[1])
  check(choices.length === 4, '共有対象だけを表示')
  const select = { action: 'export', csrf: hidden(exportForm.body, 'csrf') }
  check((await from(page, select)).status === 422, '未選択の一括書出しを禁止')
  const only = JSON.parse((await from(page, { ...select, [choices[0]]: 'on' })).body)
  check(only.items.length === 1 && only.items[0].key === 'park.ftype.block', '選んだ分類だけを書き出す')
  for (const key of choices) select[key] = 'on'
  const reply = await from(page, select)
  check(reply.status === 200 && !/架空|部署作業|00123|department|value_raw|created_by|user_id|facility_id/.test(reply.body), '内部情報・個人・台帳値・部署独自を除外')
  const data = JSON.parse(reply.body)
  const csrf = hidden((await to(page)).body, 'csrf')
  async function preview(pkg) {
    const body = new FormData()
    body.set('csrf', csrf)
    body.set('action', 'preview')
    body.set('package', new Blob([JSON.stringify(pkg)], { type: 'application/json' }), 'settings.json')
    return to(page, body)
  }
  for (const bad of [
    { ...data, schema_version: 99 }, { ...data, users: [] }, { ...data, items: [] },
    ...[{ name: [] }, { kind: 'person' }, { can_work: 1 }, { semantic_role: 'direct' },
      { department_id: 1 }, { options: ['a', 'a'] }, { unit: 'm' }, { target: 3 }, { data_type: 'blob' },
    ].map(patch => ({ ...data, items: [data.items[0], { ...data.items[2], ...patch }] })),
  ]) check((await preview(bad)).status === 422, '不正パッケージを全件拒否')
  b.sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-10 WHERE user_id=1')
  b.sql('CREATE TRIGGER revoke_share AFTER UPDATE OF last_seen_at ON auth_sessions BEGIN UPDATE users SET is_admin=0 WHERE id=1; END')
  const denied = await preview(data)
  check(denied.status === 403 && !denied.body.includes('小公園') && !denied.body.includes('夜間'), 'プレビュー直前の権限失効で差分を開示しない')
  b.sql('DROP TRIGGER revoke_share')
  b.sql('UPDATE users SET is_admin=1 WHERE id=1')
  const required = await preview({ ...data, items: [{ ...data.items[3], target: null, is_required: 1 }] })
  check(required.body.includes('閲覧範囲の未入力 1 件'), '必須項目の新設前に対象件数を確認')
  b.sql("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES ('park',1,'増設','増設',1,'2026-01-01')")
  check((await to(page, { action: 'apply', csrf, nonce: hidden(required.body, 'nonce'), take_0: 'on' })).status === 409,
    '必須項目の事前件数が変わった場合は再確認')
  const confirm = await preview(data)
  check(confirm.body.includes('小公園') && confirm.body.includes('名称だけ更新') && confirm.body.includes('夜間'), '同一キーの改名差分と選択肢')
  const commit = { action: 'apply', csrf, nonce: hidden(confirm.body, 'nonce'), take_1: 'on', take_2: 'on', take_3: 'on' }
  check((await to(page, { ...commit, csrf: '' })).status === 403, '確認後のCSRF')
  b.sql("UPDATE master_items SET version=version+1 WHERE id=1")
  check((await to(page, commit)).status === 409 && b.sql('SELECT count(*) FROM custom_field_definitions') === '0', '確認後の版競合')
  commit.nonce = hidden((await preview(data)).body, 'nonce')
  check((await to(page, { ...commit, nonce: 'x' })).status === 409, '別タブの確認を拒否')
  const noParent = { action: 'apply', csrf, nonce: commit.nonce, take_0: 'on', take_2: 'on' }
  const failed = await to(page, noParent)
  check(failed.body.includes('href="#take-2"') && failed.body.includes('name="take_2" checked') && hidden(failed.body, 'nonce') === commit.nonce, '入力エラーでも選択を維持')
  check(failed.status === 422 && b.sql('SELECT name FROM master_items WHERE id=1') === '小公園', '参照先がなければ名称更新も取消')
  b.sql("CREATE TRIGGER fail_import BEFORE INSERT ON audit_events WHEN NEW.action='settings.import' BEGIN SELECT RAISE(ABORT,'fail'); END")
  const failure = await to(page, commit)
  check(/<dialog[^>]*>[\s\S]*?role="alert" autofocus>[^<]*保存結果を確認[^<]*障害識別子 <code>[0-9a-f]{32}/.test(failure.body),
    '障害時は差分画面内でも識別子と復旧案内を提示')
  check(failure.status === 500 && b.sql('SELECT count(*) FROM master_items') === '3', '監査失敗で全件取消')
  b.sql('DROP TRIGGER fail_import')
  check((await to(page, commit)).status === 303, '選択した設定を追加')
  check((await to(page, commit)).status === 409 && b.sql('SELECT count(*) FROM custom_field_options') === '2', '再送でも重複しない')
  check(b.sql('SELECT name FROM master_items WHERE id=1') === '小公園' && b.sql('SELECT count(*) FROM custom_field_values') === '0', '選択外の改名をせず値を移さない')
  check(b.sql("SELECT target_type_id FROM custom_field_definitions WHERE label='タイマー'") === '4'
    && b.sql('SELECT transfer_rule FROM master_items WHERE id=4') === 'optional', '異なる内部IDへ再対応付けし移設設定を反映')
  check(a.sql('SELECT target_type_id FROM custom_field_definitions WHERE id=1') === '3'
    && a.sql('SELECT value_raw FROM custom_field_values') === '00123.0', '別自治体には影響しない')
  const local = await preview({ ...data, items: [
    { ...data.items[1], transfer_rule: 'none' },
    { ...data.items[2], name: '点灯設定', options: ['早朝'], is_required: 1, value_state_mode: 'extended' },
    { ...data.items[3], unit: '㎡', sort_order: 17 },
  ] })
  check(local.body.includes('現在の設定を維持') && local.body.includes('移設元の記録は任意') && local.body.includes('移設元の記録は不要'),
    '移設元記録の現行設定とファイルの違いを明示')
  const diff = local.body.split('<dialog').at(-1)
  check(['夜間、常時', '早朝', '必須', '任意', '不明・なしも使用', '単位なし', '㎡', '表示順 17', '名称だけ更新'].every(s => diff.includes(s)),
    '改名でも残る選択肢や項目の設定とファイルを比較')
  const collision = { ...data, items: [{ ...data.items[1], key: 'park.local.different' }] }
  check((await preview(collision)).body.includes('同名の別の設定'), '別IDの同名に割り当てない')
  const areas = { ...data, items: [
    { kind: 'area', key: 'common.local.east', name: '東地区', sort_order: 0, parent: null },
    { kind: 'area', key: 'common.local.west', name: '西部', sort_order: 0, parent: null },
    { kind: 'area', key: 'common.local.north', name: '北地区', sort_order: 0, parent: null },
    { kind: 'area', key: 'common.local.child', name: '北一丁目', sort_order: 0, parent: 'common.local.north' },
  ] }
  const mixed = await preview(areas)
  check(!mixed.body.includes('name="take_0"') && mixed.body.includes('変更しない') && mixed.body.includes('西地区')
    && mixed.body.includes('西部') && mixed.body.includes('親地域 common.local.north'), '変更なし・改名・親子地域を比較')
  const partial = { csrf, nonce: hidden(mixed.body, 'nonce'), take_2: 'on', take_3: 'on', action: 'apply' }
  check((await to(page, { ...partial, action: 'revise' })).status === 200 && (await to(page, partial)).status === 409
    && b.sql("SELECT count(*) FROM master_items WHERE category='area'") === '2', '取消後は未適用で再確認が必要')
  partial.nonce = hidden((await preview(areas)).body, 'nonce')
  check((await to(page, partial)).status === 303 && (await to(page)).body.includes('2 件の設定を取り込みました')
    && b.sql("SELECT p.name FROM master_items c JOIN master_items p ON p.id=c.parent_id WHERE c.name='北一丁目'") === '北地区'
    && b.sql("SELECT name FROM master_items WHERE template_key='common.local.west'") === '西地区', '選択した親子だけを追加し件数を通知')
  const rename = { action: 'apply', csrf, nonce: hidden((await preview(only)).body, 'nonce'), take_0: 'on' }
  b.sql('UPDATE users SET is_admin=0 WHERE id=1')
  check((await to(page, rename)).status === 403 && b.sql('SELECT name FROM master_items WHERE id=1') === '小公園', '確定時に再認可')
  b.sql('UPDATE users SET is_admin=1 WHERE id=1')
  rename.nonce = hidden((await preview(only)).body, 'nonce')
  check((await to(page, rename)).status === 303 && b.sql('SELECT name FROM master_items WHERE id=1') === '街区公園', '明示選択時のみ同じIDで改名')

  // 共有先の職員が保存した帳票を、管理者による項目の改名と旧名の再利用後に開く。
  const report = b.actors[1].request
  const reportPage = 'park-report&department_id=1'
  const area = data.items.find(item => item.key === 'park.local.area')
  const fieldId = key => b.sql(`SELECT id FROM custom_field_definitions WHERE template_key='${key}'`)
  const original = fieldId(area.key)
  b.sql("UPDATE facilities SET type_master_id=1,management_no='0012' WHERE id=1")
  b.sql(`INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw) VALUES (${original},1,'entered','125.5')`)
  const selection = { csrf: hidden((await report(reportPage)).body, 'csrf'), department_id: '1',
    scope: 'selected', row_1: '1', purpose: '架空帳票' }
  const saved = await report('park-report', { ...selection, action: 'save', revision: '',
    order_management_no: '2', heading_management_no: '番号',
    [`order_field_${original}`]: '1', [`heading_field_${original}`]: '帳票面積' })
  check(saved.status === 303, '共有で追加した公園項目を含む列設定を保存')
  const reused = 'park.local.other-area'
  for (const item of [{ ...area, name: '公園面積' }, { ...area, key: reused }]) {
    const nonce = hidden((await preview({ ...data, items: [item] })).body, 'nonce')
    check((await to(page, { action: 'apply', csrf, nonce, take_0: 'on' })).status === 303, '共有で改名後に旧名を再利用')
  }
  const other = fieldId(reused)
  b.sql(`INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw) VALUES (${other},1,'entered','999')`)
  const reopened = (await report(reportPage)).body
  const columns = Object.fromEntries([...reopened.matchAll(/name="((?:order|heading)_\w+)"[^>]* value="([^"]*)"/g)]
    .map(([, key, value]) => [key, value]))
  check(reopened.includes(`公園面積（項目ID ${original}）`) && reopened.includes(`面積（項目ID ${other}）`)
    && columns[`order_field_${original}`] === '1' && columns[`heading_field_${original}`] === '帳票面積'
    && columns[`order_field_${other}`] === '' && columns.order_management_no === '2', '項目IDで列順と出力名を復元')
  const csv = await report('park-report', { ...selection, ...columns, action: 'export', revision: hidden(reopened, 'revision') })
  check(csv.status === 200 && csv.body === '帳票面積,番号\r\n125.5,0012\r\n', '復元した設定で旧名の別項目を混ぜずに選択行だけ出力')

  for (const db of [a, b]) db.sql("INSERT INTO feature_limits VALUES ('park','equipment',NULL)")
  check((await from(page)).status === 200 && (await from(page, select)).status === 200, '設備停止中も設定の共有と書出しが可能')
  const additional = { ...data, items: [{ ...data.items[2], key: 'park.local.extra', name: '追加タイマー', is_required: 1 }] }
  const limited = await preview(additional)
  check(limited.body.includes('台帳の閲覧権限がないため件数は非表示') && !limited.body.includes('閲覧範囲の未入力'),
    '設備停止時に共有する必須項目の未入力件数を非表示')
  const apply = { action: 'apply', csrf, nonce: hidden(limited.body, 'nonce'), take_0: 'on' }
  check((await to(page, apply)).status === 303, '設備停止中も設定を取り込める')
  apply.nonce = hidden((await preview({ ...data, items: [{ ...additional.items[0], name: '停止後の名称' }] })).body, 'nonce')
  for (const db of [a, b]) db.sql("INSERT INTO feature_limits VALUES ('park','ledger',NULL)")
  check((await from(page)).status === 403 && (await from(page, select)).status === 403
    && (await to(page, apply)).status === 403 && b.sql("SELECT label FROM custom_field_definitions WHERE template_key='park.local.extra'") === '追加タイマー',
    '公園停止後は設定の表示・書出し・取込確定を拒否')
  console.log(`sharing: ${count} 件検証`)
} finally {
  await Promise.all([a.dispose(), b.dispose()])
}
