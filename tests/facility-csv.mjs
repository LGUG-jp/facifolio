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
const url = page + '&department_id=1'
const csv = '台帳ID,出力時の版,管理番号,施設名,席数,案内\n101,3,0012,中央,,\n205,3,12,中央,0,__CLEAR__'
const column = name => 'column_' + createHash('sha256').update(name).digest('hex')
const mapping = Object.fromEntries(Object.entries({ 台帳ID: 'id', 出力時の版: 'version', 管理番号: 'management_no',
  施設名: 'name', 席数: 'field_21', 案内: 'field_22' }).map(([label, key]) => [column(label), key]))
const value = (id, field) => sql(`SELECT value_raw FROM custom_field_values WHERE facility_id=${id} AND field_id=${field}`)
const state = () => sql(`SELECT json_array((SELECT version FROM facilities WHERE id=101),
  (SELECT version FROM facilities WHERE id=205), (SELECT count(*) FROM facility_csv_updates),
  (SELECT count(*) FROM facility_csv_mappings), (SELECT count(*) FROM audit_events WHERE action='fields.update'))`)
async function grant(allow) {
  const { body } = await admin('csv-settings')
  const action = 'facility-csv-grant'
  const form = body.split('value="' + action + '"')[1].split('</form>')[0]
  return admin('csv-settings', { csrf: hidden(body, 'csrf'), action, revision: hidden(form, 'revision'), user_id: '2',
    department_id: '1', allow, reason: '架空施設の移行', end_condition: '移行完了', confirm: '1' })
}

try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture');
    INSERT INTO departments(name,effective_from) VALUES ('別部署','2020-01-01');
    INSERT INTO user_department_roles VALUES (2,1,'facility','staff'),(3,1,'facility','viewer');
    UPDATE facility_report_grants SET allowed=1;
    UPDATE park_csv_grants SET allowed=1;
    INSERT INTO master_items(domain,template_key,category,name) VALUES
      ('facility','hall','facility_type','会館'),('facility','office','facility_type','庁舎');
    INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,type_master_id,created_by,created_at) VALUES
      (101,'facility',1,'中央','中央',3,'0012',1,2,'2026-01-01'),(205,'facility',1,'中央','中央',3,'12',1,2,'2026-01-01'),
      (306,'facility',2,'別部署施設','別部署施設',3,'13',1,1,'2026-01-01'),(407,'park',1,'中央','中央',3,'12',NULL,1,'2026-01-01');
    INSERT INTO custom_field_definitions(id,domain,template_key,target_entity,label,data_type,is_required,target_type_id) VALUES
      (21,'facility','seat','facility','座席数','integer',1,1),(22,'facility','guide','facility','案内','text',0,NULL),
      (23,'park','park.guide','facility','案内','text',0,NULL);
    INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw) VALUES
      (101,21,'entered','40'),(205,21,'entered','32'),(101,22,'entered','北'),(205,22,'entered','南');`)
  check((await request(url)).status === 403 && (await viewer(url)).status === 403, '公園更新や施設帳票の許可で代用不可')
  sql('UPDATE app_settings SET parks_enabled=0')
  check((await grant('1')).status === 303, '施設更新のみ許可')
  check((await request(url + '&create=1')).status === 403, '施設更新権限で新規登録できない')
  const list = await request('facilities&department_id=1')
  check(list.body.includes('page=facility-csv&amp;department_id=1') && !list.body.includes('page=park-csv'), '施設台帳から施設更新へ')
  const csrf = hidden((await request(url)).body, 'csrf')
  const post = (action, patch = {}) => request(page, { csrf, department_id: '1', import_type: '1', csv, ...mapping,
    remember: '1', revision: '', action, ...patch })
  const preview = async patch => {
    const r = await post('preview', patch)
    assert.equal(r.status, 200, r.body.match(/role="alert"[^>]*>([\s\S]*?)<\/div>/)?.[1] ?? r.status)
    return hidden(r.body, 'key')
  }
  const columns = await post('columns')
  check(columns.status === 200 && columns.body.includes('value="name" selected') && !columns.body.includes('value="field_23"'),
    '施設名を照合列にし公園の同名項目を表示しない')
  for (const [patch, status] of [[{ csrf: '' }, 403], [{ domain: 'park' }, 400], [{ department_id: '2' }, 404],
    [{ [column('案内')]: 'field_23' }, 422], [{ [column('案内')]: 'field_21' }, 422],
    [{ csv: csv.replace('205', '101') }, 422], [{ csv: csv.replace('205', '306') }, 404],
    [{ csv: csv.replace('205', '407') }, 404], [{ csv: csv.replace('0012', '12') }, 422],
    [{ csv: csv.replace(',0,', ',__CLEAR__,') }, 422]]) {
    const rejected = await post('preview', patch)
    check(rejected.status === status && !rejected.body.includes('別部署施設'), '対象・権限・必須項目の検証 ' + JSON.stringify(patch))
  }
  const wrongType = await post('preview', { import_type: '2', csv: '台帳ID,出力時の版,管理番号,施設名,案内\n205,3,12,中央,西' })
  check(wrongType.status === 422, '共通項目だけでも選択した施設種別と台帳の不一致を拒否')
  const multiline = await post('preview', { csv: csv.replace('中央,,', '中央,,"東' + '\n'.repeat(49) + '西"') })
  check(multiline.status === 422 && multiline.body.includes('2行目の6列目'), '引用内改行を件数超過でなく該当セルの誤りとして表示')
  const invalid = await post('preview', { csv: csv.replace(',0,', ',1.5,') })
  check(invalid.status === 422 && invalid.body.includes('3行目の5列目') && invalid.body.includes('1.5')
    && invalid.body.includes('value="field_21" selected'), '入力と対応を保持し訂正箇所を表示')
  const plan = await post('preview')
  check(plan.status === 200 && plan.body.includes('台帳ID 101') && plan.body.includes('変更なし')
    && plan.body.includes('台帳ID 205') && plan.body.includes('項目ID 21') && plan.body.includes('「32」')
    && plan.body.includes('「0」') && plan.body.includes('>消去</strong>') && state() === '[3,3,0,0,0]', '確定前の差分')
  const cancelled = hidden(plan.body, 'key')
  check((await post('cancel', { key: cancelled })).location.startsWith('/?page=facilities&')
    && (await post('save', { key: cancelled })).status === 409, '取消後は再利用不可')
  const old = await preview()
  check((await post('edit', { key: old })).body.includes('value="field_21" selected')
    && (await post('save', { key: old })).status === 409, '入力を修正すると旧確認が失効')
  const denied = await preview()
  assert.equal((await grant('0')).status, 303)
  const deniedSave = await post('save', { key: denied })
  check(deniedSave.status === 403 && deniedSave.body.includes('<dt>台帳ID</dt><dd>台帳ID</dd>')
    && deniedSave.body.includes('<dt>出力時の版</dt><dd>出力時の版</dd>') && deniedSave.body.includes('<dt>席数</dt><dd>項目ID 21</dd>')
    && !deniedSave.body.includes('座席数'), '確定前の失効で送信済みの照合列と項目IDだけを控える')
  check((await grant('1')).status === 303 && (await post('save', { key: denied })).status === 409, '再付与後も再確認が必要')
  const both = csv.replace('中央,,', '中央,8,')
  const stale = await preview({ csv: both })
  sql('UPDATE facilities SET version=4 WHERE id=205')
  check((await post('save', { key: stale, csv: both })).status === 409 && state() === '[3,4,0,0,0]'
    && value(101, 21) === '40', '後続行の版競合で先行行も未更新')
  const latest = { csv: csv.replace('205,3', '205,4') }
  const submit = { ...latest, key: await preview(latest) }
  const saved = await post('save', submit)
  check(saved.status === 200 && saved.body.includes('1件の更新') && state() === '[3,5,1,1,1]'
    && value(101, 21) === '40' && value(101, 22) === '北' && value(205, 21) === '0' && value(205, 22) === '',
    '再確認後に指定した同名施設だけを更新し、空欄・ゼロ・明示消去を区別')
  check((await post('save', submit)).status === 200 && state() === '[3,5,1,1,1]', '確定済みの再送で二重更新しない')
  check((await post('save', { ...submit, csv: latest.csv.replace(',0,', ',5,') })).status === 409, '同じキーで別内容を拒否')
  sql("UPDATE custom_field_definitions SET label='客席',version=version+1 WHERE id=21")
  const restored = await post('columns')
  check(restored.body.includes('value="field_21" selected') && restored.body.includes('客席')
    && sql('SELECT count(*) FROM facility_import_mappings') === '0', '改名後も新規登録とは別に項目IDで復元')
  check((await grant('0')).status === 303 && (await post('save', submit)).status === 403, '再送でも現在の許可を確認')
  console.log(`facility-csv: ${checks} 件検証`)
} finally {
  await app.dispose()
}
