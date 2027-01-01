import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 0)
const { sql, actors: [{ request: admin }, { request }, { request: viewer }] } = app
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
async function grant(allow) {
  const { body } = await admin('csv-settings')
  const action = 'facility-report-grant'
  const form = body.split('value="' + action + '"')[1]
  return admin('csv-settings', { action, allow, csrf: hidden(body, 'csrf'), revision: hidden(form, 'revision'),
    user_id: '3', department_id: '1', confirm: '1', reason: '架空帳票', end_condition: '担当終了' })
}
try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    UPDATE users SET is_admin=1 WHERE id=1;
    UPDATE departments SET name='架空課' WHERE id=1;
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture');
    UPDATE user_department_roles SET role='viewer' WHERE user_id=3;
    UPDATE park_report_grants SET allowed=1 WHERE user_id=3;
    INSERT INTO departments(name,effective_from) VALUES ('他課','2020-01-01');
    INSERT INTO memberships VALUES (2,2,1);
    INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',2,'fixture');
    INSERT INTO master_items(domain,template_key,category,name) VALUES
      ('common','common.east','area','東部'),('common','common.north','area','北部');
    INSERT INTO user_department_roles VALUES (2,1,'facility','staff'),(3,1,'facility','viewer'),(2,2,'facility','staff');
    INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,created_by,created_at) VALUES
      (101,'facility',1,'中央','中央',1,'0012',2,'2025-04-01'),
      (102,'facility',1,'中央','中央',1,'12',2,'2025-04-01'),
      (103,'facility',1,'東','東',1,'13',2,'2025-04-01'),
      (104,'facility',2,'中央','中央',1,'14',2,'2025-04-01'),
      (105,'park',1,'中央','中央',1,'15',2,'2025-04-01');
    UPDATE facilities SET area_master_id=1 WHERE id IN (101,103,104,105);
    UPDATE facilities SET area_master_id=2 WHERE id=102;
    INSERT INTO custom_field_definitions(id,domain,template_key,target_entity,label,data_type) VALUES
      (21,'facility','sign','facility','案内','text'),(22,'park','park.sign','facility','公園専用','text'),
      (23,'facility','other','facility','他の項目','text');
    INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw) VALUES
      (101,21,'entered','東, "緑"\n入口'),(102,21,'entered','=1+2'),(101,23,'entered','別の値');
    INSERT INTO park_report_columns(user_id,department_id,columns_json,revision)
      VALUES (2,1,'{"name":"公園用"}','original');`)
  const url = 'facility-report&department_id=1&q=中央&back_status=active'
  const park = 'park-report&department_id=1'
  check((await viewer(park)).status === 200 && (await viewer(url)).status === 403, '公園の許可で施設を出力できない')
  const list = await request('facilities&department_id=1&q=中央&status=active')
  check(list.body.includes('page=facility-report') && list.body.includes('back_status=active'), '台帳から絞込条件を引き継ぐ')
  const page = await request(url)
  const [navigation, report] = page.body.split('<main ')
  check(page.status === 200 && navigation.includes('page=facilities&amp;') && report.includes('施設種別')
    && report.includes('0012') && report.includes('すべて（2件）') && !report.includes('公園')
    && !page.body.includes('公園専用') && !page.body.includes('公園用'), '施設の列と絞込2件に公園の項目や列設定が混ざらない')
  const input = { csrf: hidden(page.body, 'csrf'), department_id: '1', q: '中央', back_status: 'active', scope: 'all',
    purpose: '架空帳票', order_management_no: '1', heading_management_no: '番号', order_field_21: '2',
    heading_field_21: '@案内,"欄"', revision: '', action: 'export' }
  const post = patch => request('facility-report', { ...input, ...patch })
  const selected = { scope: 'selected', row_101: '1' }
  const first = "番号,\"'@案内,\"\"欄\"\"\"\r\n0012,\"東, \"\"緑\"\"\n入口\"\r\n"
  const all = first + "12,'=1+2\r\n"
  const filtered = await request(url + '&back_area=1.2')
  check(filtered.status === 200 && filtered.body.includes('name="back_area" value="1.2"')
    && filtered.body.includes('すべて（2件）') && (await post({ back_area: '1.2' })).body === all
    && (await post({ back_area: '1' })).body === first, '複数地域でも検索語・所管・施設領域を維持し単一地域にも戻せる')
  sql('INSERT INTO master_hidden VALUES (2,1)')
  const unavailable = await request('facilities&department_id=1&q=中央&area=1.2&suggest=1')
  check(unavailable.status === 200 && JSON.parse(unavailable.body).parks.length === 0
    && (await post({ back_area: '1.2' })).status === 422, '非表示の地域が混じった施設の候補と帳票は対象なし')
  sql('DELETE FROM master_hidden WHERE master_id=2')
  const sample = readFileSync(new URL('./report-samples/facility.csv', import.meta.url))
  async function compare() {
    const exported = await post()
    check(sample.equals(exported.rawCsv), '施設の実機確認用CSVと応答がバイト単位で一致')
    check(exported.body === all, '全件の順序・引用符・改行・式・先頭ゼロ')
    check((await post(selected)).body === first, '選択した管理番号0012だけを出力')
  }
  await compare()
  const outside = await post({ ...selected, action: 'save', row_104: '1' })
  check(outside.status === 403 && !outside.body.includes('name="row_104"'), '列保存でも別所管の行を拒否')
  sql("UPDATE facilities SET name='南',search_name='南' WHERE id=102")
  const changed = await post({ ...selected, action: 'save', row_102: '1' })
  check(changed.status === 403 && changed.body.includes('現在の一覧で対象を確認')
    && changed.body.includes('name="row_101" value="1" checked') && !changed.body.includes('name="row_102"')
    && changed.body.includes('name="order_field_21" value="2"') && changed.body.includes('@案内,&quot;欄&quot;')
    && changed.body.includes('value="架空帳票"'), '保存時に絞込から外れた行を除いて入力を保持')
  sql("UPDATE facilities SET name='中央',search_name='中央' WHERE id=102")
  check((await post({ heading_field_21: '改行\n見出し' })).status === 422, '単一行の列名では改行を拒否')
  const saved = await post({ ...selected, action: 'save' })
  check(saved.status === 303 && saved.location.startsWith('/?page=facility-report&'), '施設の設定保存')
  const resumed = (await request(saved.location.slice('/?page='.length))).body
  check(resumed.includes('value="selected" checked') && resumed.includes('name="row_101" value="1" checked')
    && !resumed.includes('name="row_102" value="1" checked') && resumed.includes('value="架空帳票"')
    && resumed.includes('すべて（2件）'), '保存後も選択行、絞込、目的を保持')
  sql("UPDATE custom_field_definitions SET label='旧案内',is_active=0 WHERE id=21")
  sql("UPDATE custom_field_definitions SET label='案内' WHERE id=23")
  const reopened = (await request(url)).body
  check(reopened.includes('name="order_field_21" value="2"') && reopened.includes('@案内,&quot;欄&quot;')
    && reopened.includes('name="order_field_23" value=""'), '改名と無効化後、同名の別項目に移らない')
  await compare()
  const audit = JSON.parse(sql("SELECT details FROM audit_events WHERE action='facility.report_export' ORDER BY id DESC LIMIT 1"))
  check(audit.domain === 'facility' && audit.count === 1 && audit.ids.join() === '101' && audit.scope === 'selected'
    && audit.department_id === 1 && audit.purpose === '架空帳票', '出力範囲・件数・目的の監査')
  check((await post({ action: 'save' })).status === 409, '旧版で上書きしない')
  check(!(await request('facility-report&department_id=2')).body.includes('@案内'), '別所管に設定を混ぜない')
  check((await request(park)).body.includes('公園用') && sql('SELECT revision FROM park_report_columns') === 'original',
    '公園の列設定を保持')
  const parkCsv = await request('park-report', { csrf: input.csrf, department_id: '1', action: 'export',
    scope: 'all', order_name: '1', heading_name: '公園用', purpose: input.purpose })
  check(parkCsv.body === '公園用\r\n中央\r\n', '同名の公園だけを出力')
  for (const patch of [{ domain: 'park' }, { row_104: '1' }, { row_105: '1' }, { row_103: '1' },
    { order_field_22: '3' }, { order_park: '3' }]) {
    check((await post({ ...selected, ...patch })).status === 403, '不正な領域・行・列を拒否 ' + Object.keys(patch))
  }
  sql('UPDATE app_settings SET parks_enabled=0')
  sql('UPDATE departments SET parks_enabled=0')
  check((await request(park)).status === 404 && (await request(url)).status === 200, '施設だけで利用できる')
  await compare()
  check((await grant('1')).status === 303, '施設のみ有効な環境で許可')
  const permitted = await viewer(url)
  check(permitted.status === 200 && !permitted.body.includes('@案内'), '別利用者の設定を表示しない')
  const viewerPost = action => viewer('facility-report', { ...input, csrf: hidden(permitted.body, 'csrf'), action })
  const viewerSaved = await viewerPost('save')
  check(viewerSaved.status === 303 && (await viewerPost('export')).body === all, '施設閲覧者の保存と出力')
  const viewerForm = (await viewer(viewerSaved.location.slice('/?page='.length))).body
  check(viewerForm.includes('value="all" checked') && viewerForm.includes('すべて（2件）')
    && viewerForm.includes('name="order_field_21" value="2"'), '全件を選んで保存した場合も範囲と列順を保持')
  check((await grant('0')).status === 303 && (await viewerPost('export')).status === 403, '許可失効後は出力を拒否')
  const revoked = await viewerPost('save')
  check(revoked.status === 403 && !revoked.body.includes('name="row_101"'), '許可失効後は列保存も一覧の再表示も拒否')
  check((await grant('1')).status === 303, '施設閲覧者に再許可')
  const settings = (await admin('domain-settings')).body
  const change = await admin('domain-settings', { csrf: hidden(settings, 'csrf'), revision: hidden(settings, 'revision'),
    action: 'role', domain: 'facility', role: 'none', department_id: '1', user_id: '3', confirm: '1', reason: '担当終了' })
  check(change.status === 303 && (await viewerPost('export')).status === 404, '閲覧権限の失効')
  check(sql("SELECT count(*) FROM audit_events WHERE action='facility.report_grant' AND json_extract(details,'$.cause')='domain.role'") === '1'
    && sql('SELECT allowed FROM park_report_grants WHERE user_id=3') === '1'
    && sql("SELECT count(*) FROM audit_events WHERE action='park.report_grant'") === '0', '施設の失効だけを監査')
  for (const failure of ['IGNORE', "ABORT,'stop'"]) {
    sql(`CREATE TRIGGER fail_report BEFORE INSERT ON audit_events WHEN NEW.action='facility.report_export'
      BEGIN SELECT RAISE(${failure}); END`)
    const failed = await post()
    check(failed.status >= 500 && !failed.body.includes(first), '監査失敗時にCSVを返さない ' + failure)
    sql('DROP TRIGGER fail_report')
  }
  sql("INSERT INTO feature_limits VALUES ('facility','ledger',1)")
  check((await post()).status === 404, '所管の機能停止後は出力不可')
  console.log(`facility-report: ${checks} 件検証`)
} finally {
  await app.dispose()
}
