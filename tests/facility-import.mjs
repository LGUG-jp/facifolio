import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 0)
const { sql, actors: [{ request: admin }, { request }, { request: viewer }] } = app
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}
const page = 'facility-csv'
const url = page + '&department_id=1&create=1'
const csv = '元番号,施設名,種別,備考,旧座席数,面積\n0012,中央,1,"東口, ""緑""",0,0\n12,中央,1,,8,'
const column = name => 'column_' + createHash('sha256').update(name).digest('hex')
const mapping = Object.fromEntries(Object.entries({ 元番号: 'management_no', 施設名: 'name', 種別: 'type_master_id',
  備考: 'note', 旧座席数: 'field_21', 面積: 'area_sqm' }).map(([label, key]) => [column(label), key]))
const state = () => sql(`SELECT json_array((SELECT count(*) FROM facilities WHERE domain='facility' AND department_id=1),
  (SELECT count(*) FROM custom_field_values),(SELECT count(*) FROM field_value_history),
  (SELECT count(*) FROM facility_import_mappings),(SELECT count(*) FROM facility_imports),
  (SELECT count(*) FROM audit_events WHERE action='facility.create'),
  (SELECT count(*) FROM audit_events WHERE action='facility.csv_create'))`)
async function grant(allow) {
  const { body } = await admin('csv-settings')
  const action = 'facility-import-grant'
  const form = body.split('value="' + action + '"')[1].split('</form>')[0]
  return admin('csv-settings', { csrf: hidden(body, 'csrf'), action, revision: hidden(form, 'revision'), user_id: '2',
    department_id: '1', allow, reason: '架空台帳の移行', end_condition: '移行完了', confirm: '1' })
}

try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture');
    UPDATE departments SET name='架空課';
    INSERT INTO departments(name,effective_from) VALUES ('別部署','2020-01-01');
    INSERT INTO user_department_roles VALUES (2,1,'facility','staff'),(3,1,'facility','viewer');
    UPDATE facility_report_grants SET allowed=1;
    UPDATE park_import_grants SET allowed=1;
    INSERT INTO park_import_mappings(user_id,department_id,columns_json,revision) VALUES (2,1,'{"元番号":"note"}','original');
    INSERT INTO park_report_columns(user_id,department_id,columns_json,revision) VALUES (2,1,'{}','park');
    INSERT INTO facility_report_columns(user_id,department_id,columns_json,revision) VALUES (2,1,'{}','facility');
    INSERT INTO facilities(id,domain,department_id,name,search_name,management_no,created_by,created_at) VALUES
      (101,'facility',2,'非公開施設','非公開施設','0013',1,'2026-01-01'),(102,'park',1,'中央','中央','0012',1,'2026-01-01');
    INSERT INTO master_items(domain,template_key,category,name) VALUES
      ('facility','hall','facility_type','会館'),('facility','office','facility_type','庁舎'),('park','park','facility_type','街区公園');
    INSERT INTO custom_field_definitions(id,domain,template_key,target_entity,label,data_type,is_required,target_type_id) VALUES
      (21,'facility','seat','facility','座席数','integer',1,1),(22,'facility','other','facility','別項目','integer',0,2),
      (23,'park','bench','facility','公園専用','integer',0,NULL);`)
  check((await request(url)).status === 403 && (await viewer(url)).status === 403, '公園取込や施設帳票の許可で代用不可')
  sql('UPDATE app_settings SET parks_enabled=0')
  sql('UPDATE departments SET parks_enabled=0')
  check((await grant('1')).status === 303, '公園が無効でも施設新規取込だけを許可')
  const list = await request('facilities&department_id=1&q=中央')
  check(list.body.includes('page=facility-csv&amp;create=1') && !list.body.includes('page=park-csv'), '施設一覧から新規取込')
  const start = await request(url)
  check(start.status === 200 && start.body.includes('会館') && !start.body.includes('街区公園'), '施設種別のみ提示')
  check((await request('facility-csv&department_id=1')).status === 403, '施設新規登録の許可では既存施設を更新できない')
  const base = { csrf: hidden(start.body, 'csrf'), department_id: '1', create: '1', import_type: '1', q: '中央', csv }
  const post = (action, patch = {}) => request(page, { ...base, ...mapping, action, remember: '1', revision: '', ...patch })
  const columns = patch => request(page, { ...base, action: 'columns', ...patch })
  const preview = async patch => {
    const r = await post('preview', patch)
    assert.equal(r.status, 200, r.body.match(/role="alert"[^>]*>([\s\S]*?)<\/div>/)?.[1] ?? r.status)
    return hidden(r.body, 'key')
  }
  const form = (await request('facility-new&department_id=1')).body
  check(form.includes('座席数') && !form.includes('公園専用'), '個別登録でも領域に合う追加項目のみ表示')
  const single = values => request('facility-new', { csrf: base.csrf, department_id: '1', name: '中央',
    type_master_id: '1', key: hidden(form, 'key'), revision_21: '1', ...values })
  for (const fields of [{}, { field_21: '1.5' }, { field_21: '0', management_no: '0013' }, { type_master_id: '3' }]) {
    check((await single(fields)).status === 422, '個別登録の必須・型・重複・分類 ' + JSON.stringify(fields))
  }
  const empty = state()
  check(empty === '[0,0,0,0,0,0,0]', '個別登録失敗で未保存')
  const options = (await columns({ csv: '\uFEFF' + csv.replaceAll('\n', '\r\n') })).body
  check(options.includes('value="name" selected') && options.includes('座席数') && !options.includes('別項目')
    && !options.includes('公園専用') && !options.split(column('元番号'))[1].split('</select>')[0].includes(' selected'), '種別専用項目と列対応の分離')
  for (const [patch, status] of [[{ csrf: '' }, 403], [{ department_id: '2' }, 404], [{ domain: 'park' }, 400],
    [{ import_type: '3' }, 422], [{ [column('備考')]: 'field_23' }, 422], [{ [column('備考')]: 'field_22' }, 422]]) {
    check((await post('preview', patch)).status === status, '対象外の要求を拒否 ' + Object.keys(patch))
  }
  for (const header of ['台帳ID', '施設ID', 'facility_id', 'park_id', '出力時の版', '所管', '領域']) {
    check((await post('preview', { csv: csv.replace('元番号', header), [column(header)]: 'management_no' })).status === 422,
      header + 'を別項目として持ち込めない')
  }
  for (const [from, to] of [['8,', ','], ['8,', '1.5,'], ['8,', '__CLEAR__,'], ['0012', '0013'], ['0012', '12'],
    ['中央,1,', '中央,3,'], ['中央,1,', '中央,2,'], ['中央,1,', ',1,']]) {
    const bad = await post('preview', { csv: csv.replace(from, to) })
    check(bad.status === 422 && bad.body.includes('textarea') && !bad.body.includes('非公開施設'), '入力を保持して拒否 ' + to)
  }
  const invalid = await post('preview', { csv: csv.replace('東口', '東口\n北').replace('8,', '誤り,') })
  check(invalid.status === 422 && invalid.body.includes('2行目の4列目「備考」') && invalid.body.includes('3行目の5列目「旧座席数」')
    && invalid.body.includes('東口\n北') && invalid.body.includes('value="field_21" selected'), '引用内改行と整数エラーを行・列別に表示')
  const fifty = '施設名,旧座席数\n' + Array(50).fill('中央,0').join('\n')
  check((await post('preview', { csv: fifty })).status === 200 && (await post('preview', { csv: fifty + '\n中央,0' })).status === 422,
    '種別列省略時は選択種別を適用、50件まで')
  const wide = n => Array.from({ length: n }, (_, i) => '列' + i).join(',') + '\n' + ','.repeat(n - 1)
  check((await columns({ csv: wide(50) })).status === 200 && (await columns({ csv: wide(51) })).status === 422, '50列境界')
  const limit = '施設名\n' + 'a'.repeat(262144 - Buffer.byteLength('施設名\n'))
  check((await columns({ csv: limit })).status === 200 && (await columns({ csv: limit + 'a' })).status === 422, '256 KiB境界')
  const plan = await post('preview')
  check(plan.status === 200 && plan.body.includes('東口, &quot;緑&quot;') && plan.body.includes('3行目')
    && plan.body.includes('会館') && state() === empty, '全行確認では未登録')
  const cancelled = hidden(plan.body, 'key')
  const back = await post('cancel', { key: cancelled })
  check(back.location.startsWith('/?page=facilities&') && (await post('save', { key: cancelled })).status === 409, '取消して台帳に戻る')
  const old = await preview()
  const edit = await post('edit', { key: old })
  check(edit.body.includes('value="field_21" selected') && edit.body.includes('12,中央,1,,8,')
    && (await post('save', { key: old })).status === 409, '修正時の入力保持とキー失効')
  const stale = await preview()
  sql("UPDATE custom_field_definitions SET label='客席',version=version+1 WHERE id=21")
  check(stale !== old && (await post('save', { key: stale })).status === 409, '再確認の新キーと定義変更の検出')
  const race = await preview()
  sql("UPDATE facilities SET management_no='12' WHERE id=101")
  const conflict = await post('save', { key: race })
  check(conflict.status === 422 && !conflict.body.includes('非公開施設') && state() === empty, '確認後の番号先取りで全件拒否')
  sql("UPDATE facilities SET management_no='0013' WHERE id=101")
  const implicit = { csv: '元番号,施設名,旧座席数\n0012,中央,0' }
  const retained = body => body.includes('送信した施設種別：ID 1') && body.includes(implicit.csv)
    && body.includes('<dt>元番号</dt><dd>管理番号</dd>') && body.includes('<dt>旧座席数</dt><dd>項目ID 21</dd>')
    && !body.includes('客席') && !body.includes('会館')
  const obsolete = await preview(implicit)
  sql('UPDATE master_items SET active=0 WHERE id=1')
  const unavailable = await post('save', { ...implicit, key: obsolete })
  check(unavailable.status === 422 && retained(unavailable.body) && state() === empty
    && unavailable.body.includes('value="1" selected>利用できない種別') && !unavailable.body.includes('value="preview"'),
    '種別失効時は未設定に変えず送信済みの対応を保持し、再選択を求める')
  const reselect = await columns({ ...implicit, import_type: '2' })
  check(reselect.status === 200 && reselect.body.includes('別項目') && !reselect.body.includes('value="field_21"'),
    '再選択した種別の列を読み直す')
  sql('UPDATE master_items SET active=1 WHERE id=1')
  const denied = await preview(implicit)
  check((await grant('0')).status === 303, '取込許可を撤回')
  const revoked = await post('save', { ...implicit, key: denied })
  check(revoked.status === 403 && retained(revoked.body) && state() === empty, '許可撤回後は送信済みの種別と対応だけを表示')
  check((await grant('1')).status === 303 && (await post('save', { ...implicit, key: denied })).status === 409, '再許可後も旧確認は無効')
  const other = { csv: csv.replace('0012', '1012').replace('\n12,', '\n112,') }
  const tab = await preview(other)
  const key = await preview()
  sql("CREATE TRIGGER skip BEFORE INSERT ON audit_events WHEN NEW.action='facility.csv_create' BEGIN SELECT RAISE(IGNORE); END")
  const failed = await post('save', { key })
  check(failed.status === 500 && state() === empty && failed.body.includes('送信した施設種別：ID 1')
    && failed.body.includes('<dt>旧座席数</dt><dd>項目ID 21</dd>'), '監査失敗で全件取消し、送信した列対応を表示')
  sql('DROP TRIGGER skip')
  const busy = await app.withLock('EXCLUSIVE', () => post('save', { key }))
  check(busy.status === 503 && busy.body.includes('action="/?page=facility-csv"') && hidden(busy.body, 'key') === key
    && hidden(busy.body, 'import_type') === '1', 'ロック時の再送先・種別・キーを保持')
  const saved = await post('save', { key })
  const complete = '[2,2,2,1,1,2,1]'
  check(saved.status === 200 && saved.body.includes('2件の新規登録') && state() === complete, '同名2件・値・履歴・監査の確定')
  const results = JSON.parse((await request('facilities&department_id=1&suggest=1&q=中央')).body).parks
  check(results.map(row => row.management_no).join() === '0012,12', '同名公園を含めず管理番号を保持')
  for (const row of results) {
    const detail = await request('facilities&department_id=1&id=' + row.id)
    const first = row.management_no === '0012'
    check(detail.body.includes('客席') && detail.body.includes(first ? '<dd>0</dd>' : '<dd>8</dd>')
      && sql('SELECT area_sqm FROM facilities WHERE id=' + row.id) === (first ? '0' : ''), '詳細の実測値と空欄 ' + row.management_no)
  }
  check((await post('save', { key })).status === 200 && state() === complete, '応答消失後の再送でも重複なし')
  check((await post('save', { key, ...other })).status === 409 && state() === complete, '受付済みキーの別内容を拒否')
  check((await post('save', { key: tab, ...other })).status === 409 && state() === complete, '他タブの設定変更で上書きしない')
  check(sql('SELECT revision FROM park_import_mappings') === 'original' && sql('SELECT revision FROM park_report_columns') === 'park'
    && sql('SELECT revision FROM facility_report_columns') === 'facility', '公園取込と両帳票を維持')
  sql("INSERT INTO custom_field_definitions(domain,template_key,target_entity,label,data_type) VALUES ('facility','new','facility','旧座席数','integer')")
  const reuse = await columns(other)
  check(reuse.body.includes('value="field_21" selected') && reuse.body.includes('value="management_no" selected'), '元の見出しとIDで復元')
  sql("INSERT INTO memberships VALUES (2,2,1)")
  sql("INSERT INTO user_department_roles VALUES (2,2,'facility','staff'),(1,1,'facility','staff')")
  sql("UPDATE facility_import_grants SET allowed=1 WHERE user_id=1 OR department_id=2")
  const otherUser = await admin(page, { ...base, csrf: hidden((await admin(url)).body, 'csrf'), action: 'columns' })
  for (const response of [otherUser, await columns({ department_id: '2' }), await columns({ import_type: '2' })]) {
    check(response.status === 200 && !response.body.includes('value="management_no" selected')
      && response.body.includes('name="revision" value=""'), '別利用者・別所管・別種別の列設定は独立')
  }
  const changed = await post('preview', { ...other, import_type: '2', mapping_type: '1' })
  check(!changed.body.includes('value="management_no" selected') && !changed.body.includes('name="remember" value="1" checked')
    && changed.body.includes('別項目'), '種別変更時は別設定を読み込み保存指定を解除')
  const current = { ...other, remember: '0' }
  const disabled = await preview(current)
  sql('UPDATE custom_field_definitions SET is_active=0 WHERE id=21')
  const inactive = await columns(other)
  check(inactive.body.includes('利用できない項目です') && !inactive.body.includes('value="field_24" selected')
    && (await post('preview', current)).status === 422 && (await post('save', { ...current, key: disabled })).status === 422, '無効化後も同名項目へ振り替えない')
  check((await grant('0')).status === 303 && (await post('save', { key })).status === 403 && state() === complete, '再送時も再認可')
  sql('UPDATE custom_field_definitions SET is_active=1 WHERE id=21')
  const registered = await single({ field_21: '0', revision_21: '2', management_no: '0099' })
  check(registered.status === 303 && sql(`SELECT v.value_raw FROM custom_field_values v
    JOIN facilities f ON f.id=v.facility_id WHERE f.management_no='0099' AND v.field_id=21`) === '0',
  '取込許可を外しても施設を個別登録でき、実測0を保持')
  console.log(`facility-import: ${checks} 件検証`)
} finally {
  await app.dispose()
}
