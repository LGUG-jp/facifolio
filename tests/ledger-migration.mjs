import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 2)
const { sql, actors: [{ request }, { request: staff }] } = app
const page = 'master-settings&migration=1'
let checks = 0
function check(ok, explanation) {
  assert.ok(ok, explanation)
  checks++
}

try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
    UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO master_items(id,domain,template_key,category,name) VALUES
      (201,'park','type1','facility_type','緑地'),(202,'park','type2','facility_type','未使用');
    UPDATE facilities SET type_master_id=201;
    INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type,value_state_mode)
      VALUES (11,'c1','facility','符号','text','standard'),(12,'c2','facility','符号','text','standard'),
        (13,'c3','facility','区分','select','extended'),(14,'c4','facility','数','integer','standard');
    INSERT INTO custom_field_options(id,field_id,label) VALUES (21,13,'東');
    INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw,option_id) VALUES
      (1,11,'entered','=1',NULL),(1,12,'entered','未使用の旧値0001',NULL),(1,13,'entered',NULL,21),(2,14,'entered','1',NULL);
    UPDATE custom_field_definitions SET label='改名',version=2 WHERE id=11;
    UPDATE custom_field_definitions SET is_active=0,version=2 WHERE id=12`)
  check((await request(page)).status === 403, '管理権限のみでは移行できない')
  sql('UPDATE park_csv_grants SET allowed=1')
  check((await staff(page)).status === 403, '設定管理者以外は利用不可')
  const csrf = hidden((await request(page)).body, 'csrf')
  const post = (action, csv = '', key = '') => request(page, { csrf, action, scope: 'park:1', csv, key })
  const catalog = await post('catalog')
  check(catalog.body.includes('未使用') && catalog.body.includes('改名') && catalog.body.includes('符号')
    && catalog.body.includes('21,東'), '未使用の種別・改名・無効化した定義と選択肢のIDを出力')
  const output = await post('export')
  const [head, first, disabled, option, number] = output.body.trim().split('\r\n')
  check(first.includes("'=1") && disabled.includes('未使用の旧値0001'), '式の安全化・無効項目の旧値保持')
  check(sql("SELECT json_extract(details,'$.rows') FROM audit_events WHERE action='migration.export' AND json_extract(details,'$.kind')='export'") === '4', '出力件数を監査')
  const update = first.replace(',11,11,', ',元11,11,').replace("'=1", "''先頭")
  const csv = (...rows) => [head, ...rows].join('\n')
  const values = () => sql("SELECT group_concat(value_raw,'|') FROM (SELECT value_raw FROM custom_field_values ORDER BY field_id)")
  const original = values()
  for (const wrong of [disabled, number.replace(',2,2,', ',2,77,'), option.replace(',21,21,', ',21,77,'),
    number.replace(/,1$/, ',abc'), option.replace('entered,', 'none,値'), update]) {
    const failed = await post('preview', csv(update, wrong))
    check(failed.status === 422 && failed.body.includes('3行目') && failed.body.includes('元11')
      && values() === original, '無効項目、未知ID、型、状態、重複を行ごとに指摘し全件保持')
  }
  const batch = csv(update, option, number.replace(/,1$/, ',42'))
  const preview = async () => {
    const response = await post('preview', batch)
    check(response.status === 200 && response.body.includes('元11 → 11') && values() === original, '差分とID対応を未確定で表示')
    return hidden(response.body, 'key')
  }
  const literal = await post('preview', csv(first.replace("'=1", "'__CLEAR__")))
  check(literal.body.includes('→ 「__CLEAR__」'), '予約語と同じ実データを復元')
  check((await post('preview', csv(first.replace("'=1", "__CLEAR__")))).body.includes('→ 消去'), '明示消去は文字列と区別')
  const unknown = await post('preview', csv(option.replace(',21,21,東,entered,', ',,,,unknown,')))
  check(unknown.body.includes('→ 不明（状態）'), '入力した文字列と状態を区別')
  check((await post('preview', csv(first, option, number))).status === 422 && values() === original,
    '全行が変更なしなら確定に進まない')
  sql("UPDATE facilities SET status='retired' WHERE id=2")
  check((await post('preview', batch)).error === 'DELETED_CONFLICT', '廃止済みの移行先を版競合と区別')
  sql("UPDATE facilities SET status='active' WHERE id=2")
  const cancel = await app.withLock('IMMEDIATE', preview)
  check((await post('cancel', batch, cancel)).status === 200 && (await post('apply', batch, cancel)).status === 409, '取消後は確定不可')
  const conflict = await preview()
  sql('UPDATE master_items SET version=version+1 WHERE id=201')
  check((await post('apply', batch, conflict)).status === 409 && values() === original, 'マスタ版競合で全件取消')
  const revoked = await preview()
  sql('UPDATE park_csv_grants SET allowed=0')
  const denied = await post('apply', batch, revoked)
  check(denied.status === 403 && values() === original && denied.body.includes('送信したCSV')
    && denied.body.includes('元11') && denied.body.includes('park:1') && !denied.body.includes('未使用の旧値0001'),
    '権限失効で全件取消し、送信内容だけを保持')
  sql("UPDATE park_csv_grants SET allowed=1, revision=lower(hex(randomblob(16)))")
  const wrongKey = await preview()
  check((await post('apply', batch.replace('42','43'), wrongKey)).status === 409 && values() === original, '確認後の差替えを拒否')
  const save = await preview()
  const busy = await app.withLock('EXCLUSIVE', () => post('apply', batch, save))
  check(busy.status === 503 && busy.body.includes('action="/?page=master-settings&amp;migration=1"')
    && hidden(busy.body, 'key') === save && busy.body.includes('name="scope" value="park:1"')
    && busy.body.includes('元11') && values() === original, 'DB待機上限でも移行先・入力・再送キーを保持')
  check((await post('apply', batch, save)).status === 303 && values() === "'先頭|未使用の旧値0001|42", '移行元IDと移行先IDを対応付けて一括保存')
  check((await post('apply', batch, save)).status === 303 && sql('SELECT sum(version) FROM facilities') === '4', '再送で版を二重に進めない')
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  check((await post('apply', batch, save)).status === 404 && sql('SELECT sum(version) FROM facilities') === '4',
    '移行先の所管が一部変わった場合は保存結果を返さない')
  check(sql("SELECT count(*) FROM field_value_history WHERE label='符号'") === '2', '同名時の履歴を保持')
} finally {
  await app.dispose()
}
console.log(`ledger-migration: ${checks} 件検証`)
