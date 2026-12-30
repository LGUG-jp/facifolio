import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 0)
const { sql, actors: [{ request: admin }, { request }] } = app
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}
const page = 'park-csv'
const url = page + '&department_id=1&create=1'
const csv = '元番号,公園名,種別,面積,設置日,旧案内板,台数\n0012,中央公園,1,0,2024-02-29,"東口, ""緑""",0\n12,中央公園,1,,,西口,8'
const column = label => 'column_' + createHash('sha256').update(label).digest('hex')
const mapping = Object.fromEntries(Object.entries({ 元番号: 'management_no', 公園名: 'name', 種別: 'type_master_id',
  面積: 'area_sqm', 設置日: 'installed_on', 旧案内板: 'field_31', 台数: 'field_23' }).map(([label, key]) => [column(label), key]))
const origin = { department_id: '1', q: '中央', layout: '11-130', back_group: 'type', back_status: 'active' }
function link(body, expected) {
  return [...body.matchAll(/href="(\/\?[^"#]+)/g)].some(([, href]) => {
    const params = new URLSearchParams(href.slice(2).replaceAll('&amp;', '&'))
    return Object.entries(expected).every(([key, value]) => params.get(key) === value)
  })
}
async function grant(allow) {
  const { body } = await admin('csv-settings')
  const action = 'park-import-grant'
  const form = body.split('value="' + action + '"')[1].split('</form>')[0]
  return { csrf: hidden(body, 'csrf'), action, revision: hidden(form, 'revision'), user_id: '2', department_id: '1',
    allow, reason: '架空台帳の移行', end_condition: '移行終了', confirm: '1' }
}
const state = () => sql(`SELECT json_array((SELECT count(*) FROM facilities), (SELECT count(*) FROM custom_field_values),
  (SELECT count(*) FROM field_value_history), (SELECT count(*) FROM park_import_mappings), (SELECT count(*) FROM park_imports),
  (SELECT count(*) FROM audit_events WHERE action='park.create'), (SELECT count(*) FROM audit_events WHERE action='park.csv_create'))`)
const rejected = r => [409, 422].includes(r.status)

try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO departments(name,effective_from) VALUES ('他課','2020-01-01');
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture'),('facility',1,'2026-01-01','setup',0,'fixture');
    INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,created_by,created_at) VALUES
      (101,'park',2,'非公開公園','非公開公園',3,'0013',1,'2025-04-01');
    INSERT INTO master_items(domain,template_key,category,name) VALUES
      ('park','park.first','facility_type','街区公園'),('park','park.second','facility_type','児童公園'),
      ('facility','facility.office','facility_type','庁舎');
    INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type,value_state_mode,is_required) VALUES
      (23,'bench','facility','ベンチ数','integer','standard',1), (31,'sign','facility','旧案内板','text','standard',0),
      (45,'other','facility','別の案内','text','standard',0), (46,'equipment','equipment','設備専用','text','standard',0);
    INSERT INTO park_csv_mappings(user_id,department_id,columns_json,revision) VALUES (2,1,'{"旧案内板":"field_45"}','update');
    INSERT INTO park_report_columns(user_id,department_id,columns_json,revision) VALUES (2,1,'{}','report');`)
  const empty = state()
  check((await request(url)).status === 403 && (await admin(url)).status === 403, '編集者・管理者とも追加許可が必要')
  const allow = await grant('1')
  check((await admin('csv-settings', { ...allow, user_id: '1' })).status === 403, '自分自身に許可できない')
  check((await admin('csv-settings', { ...allow, reason: '' })).status === 422, '理由のない付与を拒否')
  check((await admin('csv-settings', allow)).status === 303 && (await admin('csv-settings', allow)).status === 409,
    '新規取込を許可し、古い設定からの変更を拒否')
  check((await request(page + '&department_id=1')).status === 403, '新規取込だけでは更新できない')
  const ledger = 'parks&department_id=1&q=中央&layout=11-130&group=type&status=active'
  check(link((await request(ledger)).body, { page, create: '1', ...origin }), '一覧から新規取込へ検索条件を引き継ぐ')
  const start = await request(page + '&create=1&' + new URLSearchParams(origin))
  check(start.status === 200 && start.body.includes('name="create" value="1"'), '新規取込のフォームを表示')
  const input = { ...origin, create: '1', csrf: hidden(start.body, 'csrf'), csv, ...mapping, remember: '1', revision: '' }
  const post = (action, patch = {}) => request(page, { ...input, action, ...patch })
  const preview = async (patch = {}) => {
    const r = await post('preview', patch)
    assert.equal(r.status, 200, r.body.match(/role="alert"[^>]*>([\s\S]*?)<\/div>/)?.[1] ?? r.status)
    return hidden(r.body, 'key')
  }
  check((await post('preview', { csrf: '' })).status === 403, 'CSRFなしの確認を拒否')
  check((await post('preview', { department_id: '2' })).status === 404, '所管外を指定できない')
  const columns = await post('columns', { csv: '\uFEFF' + csv.replaceAll('\n', '\r\n') })
  check(columns.status === 200 && columns.body.includes('value="name" selected') && !columns.body.includes('設備専用')
    && !columns.body.includes('value="field_45" selected'), 'BOM・CRLFを読み、設備項目や更新用の列対応を使わない')
  for (const header of ['台帳ID', '出力時の版', '所管', '所管部署', '所管部署ID', '領域']) {
    const r = await post('preview', { csv: csv.replace('元番号', header), [column(header)]: 'note' })
    check(rejected(r) && r.body.includes('value="field_31" selected') && r.body.includes('name="remember" value="1" checked'),
      `${header}を備考に割り当てても拒否し、他の列の手動対応と保存指定を保持`)
  }
  const reread = await post('columns')
  check(reread.body.includes('value="field_31" selected') && reread.body.includes('value="management_no" selected'),
    '見出しを修正して読み直しても元の手動対応を維持')
  for (const [reason, bad] of [
    ['重複見出し', csv.replace('台数', '面積')], ['引用符の閉じ忘れ', csv.replace('"東口', '東口')],
    ['列不足', csv.slice(0, -2)], ['名称欠落', csv.replace('中央公園', '')], ['必須項目の空欄', csv.slice(0, -1)],
    ['不正な整数', csv.replace('西口,8', '西口,1.5')], ['明示消去', csv.replace('西口', '__CLEAR__')],
    ['負の面積', csv.replace(',0,2024', ',-1,2024')], ['存在しない日', csv.replace('2024', '2023')],
    ['別領域の分類', csv.replaceAll('公園,1,', '公園,3,')], ['種別混在', csv.replace('公園,1,,,', '公園,2,,,')],
    ['同一ファイル内の番号重複', csv.replace('0012', '12')], ['他所管との番号重複', csv.replace('0012', '0013')],
  ]) {
    const r = await post('preview', { csv: bad })
    check(rejected(r) && r.body.includes('textarea') && !r.body.includes('非公開公園'), `${reason}を拒否して修正可能`)
  }
  check(rejected(await post('preview', { [column('台数')]: 'field_45' })), '必須の追加項目を列対応から外しても拒否')
  const collision = await post('preview', { csv: csv.replace('台数', 'ベンチ数'), [column('ベンチ数')]: 'field_45' })
  check(collision.status === 422 && collision.body.includes('href="#columns">2行目「ベンチ数」（列の対応なし）')
    && !collision.body.includes('2行目の7列目'), '未割当の必須項目は同名の別列でなく列対応へ案内')
  check(rejected(await post('preview', { [column('旧案内板')]: 'field_23' })), '同じ追加項目への二重割当を拒否')
  const invalid = await post('preview', { csv: csv.replace('東口', '東口\r\n北側').replace('西口,8', '西口,誤り') })
  check(rejected(invalid) && /2行目[^\n]*旧案内板/.test(invalid.body) && /3行目[^\n]*台数/.test(invalid.body)
    && invalid.body.includes('東口\n北側') && invalid.body.includes('西口,誤り') && invalid.body.includes('value="field_31" selected'),
  '引用セル内の改行は別レコードにせず、個別登録で禁止される値を行・列別に示し入力と列対応を保持')
  const plan = await post('preview')
  check(plan.status === 200 && plan.body.includes('東口, &quot;緑&quot;') && plan.body.includes('西口')
    && plan.body.includes('0012') && state() === empty, '修正後の全行を確認しても未登録')
  const cancelled = hidden(plan.body, 'key')
  const cancel = await post('cancel', { key: cancelled })
  const back = new URL(cancel.location, app.actors[1].host).searchParams
  check(cancel.status === 303 && back.get('page') === 'parks' && back.get('q') === '中央' && back.get('group') === 'type'
    && back.get('status') === 'active' && back.get('layout') === origin.layout && (await post('save', { key: cancelled })).status === 409,
  '取消で絞り込みと配置を復元し確認キーを無効化')
  const edited = await preview()
  const edit = await post('edit', { key: edited })
  check(edit.status === 200 && edit.body.includes('西口,8') && edit.body.includes('value="field_31" selected')
    && (await post('save', { key: edited })).status === 409, '修正に戻ると入力を保ち、元の確認は失効')
  const changed = await preview()
  check(changed !== edited && (await post('save', { key: changed, csv: csv.replace('西口', '南口') })).status === 409,
    '再確認は別キーを発行し確認後の改変を拒否')
  const stale = await preview()
  sql("UPDATE custom_field_definitions SET label='案内表示',version=version+1 WHERE id=31")
  check(rejected(await post('save', { key: stale })), '確認後の定義変更で再確認が必要')
  const mandatory = await preview()
  sql('UPDATE custom_field_definitions SET is_required=1,version=version+1 WHERE id=45')
  check(rejected(await post('save', { key: mandatory })), '確認後に列外の追加項目が必須になれば全件拒否')
  sql('UPDATE custom_field_definitions SET is_required=0,version=version+1 WHERE id=45')
  const race = await preview()
  sql("UPDATE facilities SET management_no='12' WHERE id=101")
  const conflict = await post('save', { key: race })
  check(rejected(conflict) && !conflict.body.includes('非公開公園') && conflict.body.includes('西口,8') && state() === empty
    && sql("SELECT count(*) FROM facilities WHERE id=101 AND name='非公開公園' AND management_no='12' AND version=3") === '1',
  '後続行の番号先取りで先行行も未登録、既存行に変更・情報開示なし')
  sql("UPDATE facilities SET management_no='0013' WHERE id=101")
  const denied = await preview()
  check((await admin('csv-settings', await grant('0'))).status === 303 && (await post('save', { key: denied })).status === 403,
    '確定時に許可撤回を再確認')
  check((await admin('csv-settings', await grant('1'))).status === 303 && (await post('save', { key: denied })).status === 409,
    '許可し直しても撤回前の確認は無効')
  const otherTab = { csv: csv.replace('0012', '1001').replace('\n12,', '\n1002,') }
  const otherKey = await preview(otherTab)
  const key = await preview()
  check((await post('save', { key, csrf: '' })).status === 403 && state() === empty, '確定時にもCSRFを検査')
  sql("CREATE TRIGGER stop_import BEFORE INSERT ON audit_events WHEN NEW.action='park.csv_create' BEGIN SELECT RAISE(ABORT,'stop'); END")
  check((await post('save', { key })).status === 500 && state() === empty, '監査失敗で台帳・値・履歴・列設定・受付・成功監査を全件取消')
  sql('DROP TRIGGER stop_import')
  const busy = await app.withLock('EXCLUSIVE', () => post('save', { key }))
  check(busy.status === 503 && hidden(busy.body, 'create') === '1' && hidden(busy.body, 'key') === key
    && busy.body.includes('name="back_group" value="type"') && state() === empty, 'ロック時にも新規登録のまま同じキーで再試行')
  const saved = await post('save', { key })
  const complete = '[3,4,4,1,1,2,1]'
  check(saved.status === 200 && state() === complete && link(saved.body, { page: 'parks', q: '中央', status: 'active', group: 'type', layout: origin.layout }),
    '二件の登録・履歴・監査を一体で確定し検索条件へ復帰可能')
  const ids = JSON.parse(sql(`SELECT ids_json FROM park_imports WHERE created_by=2 AND department_id=1 AND idempotency_key='${key}'`))
  check(ids.length === 2 && ids[0] !== ids[1] && sql(`SELECT count(*) FROM facilities WHERE domain='park' AND department_id=1
    AND created_by=2 AND type_master_id=1 AND name='中央公園' AND ((id=${ids[0]} AND management_no='0012' AND area_sqm=0
    AND installed_on='2024-02-29') OR (id=${ids[1]} AND management_no='12' AND area_sqm=''))`) === '2',
  '同名を管理番号の原文で区別し、面積0と空欄を区別')
  for (const [index, number, sign, count] of [[0, '0012', '東口, &quot;緑&quot;', '0'], [1, '12', '西口', '8']]) {
    const result = await request('parks&department_id=1&suggest=1&q=' + number)
    const id = ids[index]
    check(result.status === 200 && JSON.parse(result.body).parks.some(row => Number(row.id) === id && row.management_no === number),
      `管理番号${number}で登録した公園を検索`)
    const detail = await request('parks&department_id=1&id=' + id)
    check(detail.status === 200 && detail.body.includes(sign) && detail.body.includes('街区公園')
      && sql(`SELECT value_raw FROM custom_field_values WHERE facility_id=${id} AND field_id=23`) === count, `${number}の詳細・追加項目を照合`)
  }
  check((await post('save', { key })).status === 200 && state() === complete, '応答消失時の同一再送で登録・履歴・監査を重複させない')
  check((await post('save', { key, csv: csv.replace('西口', '南口') })).status === 409 && state() === complete,
    '受付済みキーに別内容を送れない')
  check(sql("SELECT revision FROM park_csv_mappings WHERE user_id=2") === 'update'
    && sql("SELECT revision FROM park_report_columns WHERE user_id=2") === 'report', '更新・帳票の列設定から独立')
  check((await post('save', { ...otherTab, key: otherKey })).status === 409 && state() === complete,
    '別タブの古い列設定を保存せず、番号が重複しなくても全件拒否')
  const latest = await post('columns', { ...otherTab, [column('旧案内板')]: 'field_45' })
  check(latest.status === 200 && latest.body.includes('value="field_31" selected')
    && !latest.body.includes('value="field_45" selected') && !latest.body.includes('name="remember" value="1" checked')
    && hidden(latest.body, 'revision') === sql('SELECT revision FROM park_import_mappings WHERE user_id=2'),
  '競合後の再読込は最新の対応と版をそろえ、上書き保存を再選択させる')
  sql("UPDATE custom_field_definitions SET label='案内表示（改名後）',version=version+1 WHERE id=31")
  sql("UPDATE custom_field_definitions SET label='旧案内板' WHERE id=45")
  const reorder = '旧案内板,台数,元番号,公園名\n北,0,新1,北公園'
  const reuse = await request(page, { ...origin, create: '1', csrf: input.csrf, action: 'columns', csv: reorder })
  check(reuse.status === 200 && reuse.body.includes('value="management_no" selected') && reuse.body.includes('value="field_31" selected')
    && !reuse.body.includes('value="field_45" selected'), '列順変更・改名・旧名再利用後も元見出しを固定キーと項目IDで復元')
  const next = { csv: reorder, remember: '0', revision: hidden(reuse.body, 'revision') }
  const activeKey = await preview(next)
  sql('UPDATE custom_field_definitions SET is_active=0,version=version+1 WHERE id=31')
  const inactive = await request(page, { ...origin, create: '1', csrf: input.csrf, action: 'columns', csv: reorder })
  check(!inactive.body.includes('value="field_45" selected') && rejected(await post('preview', next))
    && rejected(await post('save', { ...next, key: activeKey })), '無効化した取込先を同名項目に移さず確認・確定とも拒否')
  // 施設側で予約した見出しも、従来の公園取込では元の列名として利用できる。
  const legacy = { csv: 'facility_id,公園名,台数\n0999,旧台帳,0', [column('facility_id')]: 'management_no',
    revision: hidden(reuse.body, 'revision') }
  const oldKey = await preview(legacy)
  check((await post('save', { ...legacy, key: oldKey })).status === 200, '公園では移行元のfacility_idを管理番号に対応付けられる')
  const restored = await request(page, { ...origin, create: '1', csrf: input.csrf, action: 'columns', csv: legacy.csv })
  check(restored.body.includes('value="management_no" selected') && (await post('save', { ...legacy, key: oldKey })).status === 200
    && sql("SELECT count(*) FROM facilities WHERE management_no='0999'") === '1', '公園の旧見出しを再利用し同一要求を再送')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2 AND domain='park'")
  const revoked = state()
  check((await post('save', { key })).status === 403 && state() === revoked, '再送にも現在の登録権限が必要')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=2 AND domain='park'")
  check((await request(url)).status === 403, '編集資格を戻しても新規取込の許可は復活しない')
  console.log(`park-import: ${checks} 件検証`)
} finally {
  await app.dispose()
}
