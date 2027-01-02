import assert from 'node:assert/strict'
import { loadAsset } from './asset-vm.mjs'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 0)
const { sql, actors: [{ request: admin }, { request }] } = app
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}
const page = 'park-csv'
const url = page + '&department_id=1'
const file = name => readFileSync(new URL('./csv-ledger/' + name, import.meta.url), 'utf8')
const csv = file('update.csv')
const column = label => 'column_' + createHash('sha256').update(label).digest('hex')
const mapping = Object.fromEntries(Object.entries(JSON.parse(file('columns.json'))).map(([label, id]) =>
  [column(label), typeof id === 'number' ? 'field_' + id : id]))
const state = () => sql("SELECT group_concat(version) FROM (SELECT version FROM facilities WHERE department_id=1 ORDER BY id)")
const value = (id, field) => sql('SELECT value_raw FROM custom_field_values WHERE facility_id=' + id + ' AND field_id=' + field)
async function grant(allow) {
  const { body } = await admin('csv-settings')
  return { csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'), action: 'park-csv-grant',
    user_id: '2', department_id: '1', allow, reason: '架空移行', end_condition: '移行終了', confirm: '1' }
}
async function localFile() {
  const picker = { parentElement: {}, addEventListener: (_, fn) => { picker.read = fn } }
  const editor = {
    form: { querySelector: () => ({}) }, value: '', addEventListener(name, fn) { this[name] = fn },
    setCustomValidity(text) { this.error = text }, after(detail) { this.detail = detail },
    dispatchEvent(event) { this[event.type]() },
    getAttribute(name) { return this[name] },
    setAttribute(name, value) { this[name] = value }, removeAttribute(name) { delete this[name] },
  }
  const elements = { 'csv-file': picker, csv: editor, 'csv-message': {} }
  const context = {
    TextDecoder, Blob, Event, window: { addEventListener() {} }, document: {
      addEventListener() {}, querySelector: () => null, getElementById: id => elements[id], createElement: () => ({}),
    },
  }
  const { csvSelection } = loadAsset('park-csv.js', { functions: ['csvSelection'] })(context)
  const quoted = '公園名,数\n"東口, ""北""\n別館",abc\n同名,4'
  check(quoted.slice(...csvSelection(quoted, 2, 2)) === 'abc'
    && quoted.slice(...csvSelection(quoted, 3, 1)) === '同名', '引用内のカンマ・改行・引用符を飛ばして対象セルへ移動')
  check(csv.slice(...csvSelection(csv, 2, 6)) === '0', '更新で引用内のカンマ・引用符の次のセルへ移動')
  const open = '公園名,数\n中央,"abc\n同名,4'
  const [caret, limit] = csvSelection(open, 2, 2)
  check(caret === limit && open.slice(caret) === '"abc\n同名,4', '閉じ忘れはセル先頭に移動し、後続行を選択しない')
  const [start, end] = csvSelection(quoted, 3, 0)
  check(start === end && quoted.slice(start) === '同名,4', '対象列不明なら先頭セルを選択せず行頭に移動')
  editor.value = '公'.repeat(87381) + '12'
  editor.input()
  check(editor.error.includes('256 KiB') && editor.value.endsWith('12')
    && editor['aria-describedby'] === editor.detail.id && editor.detail.textContent === editor.error && !editor.detail.hidden,
    '容量超過を送信前に欄の近くで知らせ入力を保持')
  editor['aria-describedby'] += ' hint-csv error-csv'
  editor.input()
  editor.value = editor.value.slice(0, -1)
  editor.input()
  check(editor['aria-invalid'] === 'true' && editor['aria-describedby'] === 'hint-csv error-csv',
    '容量を直しても他のエラーと補足は維持')
  context.window.FaciFolio.removeErrorDescription(editor, 'error-csv')
  check(!editor['aria-invalid'] && editor['aria-describedby'] === 'hint-csv', '補足だけならエラーを解除')
  editor.value += '2'
  editor.input()
  editor.value = editor.value.slice(0, -1)
  editor.input()
  check(editor.error === '' && editor.detail.hidden && !editor['aria-invalid'], '256 KiBまで修正すると送信可能')
  editor.value = ''
  picker.files = [new Blob([new Uint8Array([255])])]
  await picker.read()
  check(elements.csv.value === '' && elements['csv-message'].textContent.includes('UTF-8'), '不正な文字コードを置換せず拒否')
  picker.files = [new Blob(['\uFEFF' + csv])]
  await picker.read()
  check(elements.csv.value === csv && !picker.disabled && !elements.csv.readOnly, 'ファイルからBOMを除いて再編集可能')
  picker.files = [new Blob(['別の内容'])]
  await picker.read()
  check(elements.csv.value === csv, '修正中の内容をファイルで上書きしない')
}

try {
  await localFile()
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', "--", `UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
    INSERT INTO departments(name,effective_from) VALUES ('他課','2020-01-01');
    INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,created_by,created_at) VALUES
      (101,'park',1,'中央公園','中央公園',3,'0012',2,'2025-04-01'),
      (205,'park',1,'中央公園','中央公園',3,'12',2,'2025-04-01'),
      (306,'park',2,'非公開公園','非公開公園',3,'0013',2,'2025-04-01');
    INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type,value_state_mode) VALUES
      (17,'code','facility','旧台帳コード','text','standard'),
      (23,'bench','facility','ベンチ数','integer','extended'),
      (31,'sign','facility','案内表示','text','standard'),
      (45,'other','facility','旧案内板','text','standard');
    INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw) VALUES
      (101,17,'entered','0001'),(205,17,'entered','0002')`)
  check((await request(url)).status === 403 && (await admin(url)).status === 403, '編集職員と管理者に初期許可なし')
  check((await request('csv-settings')).status === 403, '職員は付与不可')
  const allow = await grant('1')
  const incomplete = await admin('csv-settings', { ...allow, reason: '' })
  check(incomplete.status === 422 && incomplete.body.includes('value="移行終了"'), '権限変更の不足項目を修正可能')
  check((await admin('csv-settings', { ...allow, user_id: '1' })).status === 403, '自分への付与不可')
  check((await admin('equipment-settings', allow)).status === 403, '別設定からの付与不可')
  check((await admin('csv-settings', allow)).status === 303, '所管別の追加権限')
  check((await admin('csv-settings', allow)).status === 409, '古い設定は拒否')
  check((await request('parks&department_id=1')).body.includes('page=park-csv'), '権限取得後の入口')
  const csrf = hidden((await request(url)).body, 'csrf')
  const input = { csrf, department_id: '1', csv, ...mapping, remember: '1', revision: '' }
  const post = (action, patch = {}) => request(page, { ...input, action, ...patch })
  const preview = async (patch = {}) => {
    const r = await post('preview', patch)
    assert.equal(r.status, 200, r.body.match(/role="alert"[^>]*>([\s\S]*?)<\/div>/)?.[1] ?? r.status)
    return hidden(r.body, 'key')
  }
  check((await post('preview', { csrf: '' })).status === 403, 'CSRFを拒否')
  check((await post('preview', { department_id: '2' })).status === 404, '他所管の指定を拒否')
  const large = await post('columns', { csv: 'あ'.repeat(87382) + '末尾' })
  check(large.status === 422 && large.body.includes('末尾</textarea>'), '直接送信の容量超過も修正可能')
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.first','facility_type','街区公園'),('park','park.second','facility_type','児童公園')`)
  sql('UPDATE facilities SET type_master_id=CASE id WHEN 101 THEN 1 ELSE 2 END WHERE department_id=1')
  const mixed = await post('preview')
  check(mixed.status === 422 && mixed.body.includes('3行目') && mixed.body.includes('公園種別が異なります')
    && state() === '3,3', '共通項目だけでも公園種別の混在を拒否')
  sql('UPDATE facilities SET type_master_id=1 WHERE department_id=1')
  const form = await post('columns', { csv: '\uFEFF' + csv.replaceAll('\n', '\r\n') })
  check(form.status === 200 && form.body.includes(column('公園名')) && form.body.includes('value="name" selected')
    && !form.body.includes('value="field_45" selected'), 'BOMとCRLFを読み、同名の追加項目を自動選択しない')
  for (const bad of [csv.replace('公園名', '台帳ID'), csv.replace('東口', '"東口'), csv.replace('0012,', ''),
    csv.repeat(27), csv.replace('0012', '12'), csv.replace('101,3', '101,2'), csv.replace('205', '101'),
    csv.replace(',0,', ',1.5,'), csv.replace('101', '0101'), csv.replace('101', '306')]) {
    const r = await post('preview', { csv: bad })
    check([404, 409, 422].includes(r.status) && r.body.includes('textarea') && !r.body.includes('非公開公園')
      && state() === '3,3', '不正な見出し・引用符・桁・版・重複・型・所管を拒否し入力保持')
  }
  const multiline = await post('preview', { csv: csv.replace('東口', '東口\r\n北側').replace('不明', '1.5') })
  check(multiline.status === 422 && multiline.body.includes('2行目の5列目') && multiline.body.includes('3行目の6列目')
    && multiline.body.includes('東口\n北側') && multiline.body.includes('value="field_31" selected'),
  '引用内改行と次のレコードの数値エラーを論理行で案内し、入力と列対応を保持')
  const malformed = await post('preview', { csv: csv.replace('東口', '"東口') })
  check(malformed.status === 422 && malformed.body.includes('value="field_31" selected')
    && malformed.body.includes('name="remember" value="1" checked'), 'データ行の修正中も手動選択の列を保持')
  const escaped = await post('preview', { csv: csv.replace('東口', "'=東口").replace(',0,', ',-10,') })
  check(escaped.body.includes('「=東口') && escaped.body.includes('「-10」'), '式の保護文字だけを除き負数は維持')
  const duplicate = await post('preview', { [column('旧案内板')]: 'field_17' })
  check(duplicate.status === 422 && duplicate.body.match(/aria-invalid="true"/g)?.length === 2
    && duplicate.body.includes('aria-current="step">2. 列の対応'), '重複した取込先を両方表示')
  const r = await post('preview')
  check(r.status === 200 && r.body.includes('東口, &quot;緑&quot;') && r.body.includes('>更新前</th>') && r.body.includes('>更新後</th>')
    && r.body.includes('>消去</strong>') && r.body.includes('台帳ID 101') && r.body.includes('台帳ID 205')
    && r.body.includes('不明（状態）') && r.body.includes('「0」') && r.body.includes('「__CLEAR__」')
    && r.body.includes('項目ID 31') && state() === '3,3', '差分の表示だけでは書き込まない')
  const rejected = await post('preview', { csv: file('reject.csv') })
  check(rejected.status === 404 && [2, 3, 4, 5].every(n => rejected.body.includes(n + '行目'))
    && !rejected.body.includes('非公開公園'), '各行のエラーをまとめて表示し他所管名を隠す')
  const cancelled = hidden(r.body, 'key')
  check((await post('cancel', { key: cancelled })).status === 303 && (await post('save', { key: cancelled })).status === 409,
    '取り消した確認を再利用しない')
  check((await post('save', { key: await preview(), csv: csv.replace(',0,', ',8,') })).status === 409, '確認後の改変を拒否')
  const stale = await preview()
  sql("UPDATE facilities SET version=4 WHERE id=205")
  const conflict = await post('save', { key: stale })
  check(conflict.status === 409 && conflict.body.includes('value="field_31" selected') && state() === '3,4' && value(101, 23) === '', '後続行の版競合で先行行も変更なし')
  sql('UPDATE facilities SET version=3 WHERE id=205')
  const changed = await preview()
  sql("UPDATE custom_field_definitions SET label='案内板',version=version+1 WHERE id=31")
  check((await post('save', { key: changed })).status === 409, '項目改名後は差分を再確認')
  const denied = await preview()
  await admin('csv-settings', await grant('0'))
  check((await post('save', { key: denied })).status === 403 && state() === '3,3', '保存直前の失効')
  await admin('csv-settings', await grant('1'))
  check((await post('save', { key: denied })).status === 409, '再付与しても旧確認は無効')
  const otherTab = await preview()
  const key = await preview()
  sql("CREATE TRIGGER stop_second BEFORE UPDATE ON facilities WHEN OLD.id=205 BEGIN SELECT RAISE(ABORT,'stop'); END")
  const failure = await post('save', { key })
  check(failure.status === 500 && state() === '3,3' && value(101, 23) === ''
    && sql('SELECT count(*) FROM park_csv_mappings') === '0', '途中失敗で値と列設定を全件取消')
  check(/再登録する前に[\s\S]*障害識別子 <code>[0-9a-f]{32}<\/code>[\s\S]*送信したCSV/.test(failure.body)
    && !failure.body.includes('同じ内容で再試行') && !failure.body.includes(key),
    '結果不明なら控えより先に確認を案内し再送キーを返さない')
  sql('DROP TRIGGER stop_second')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-2 WHERE user_id=2')
  for (const [mode, group] of [['IMMEDIATE', 'area'], ['EXCLUSIVE', 'type']]) {
    const busy = await app.withLock(mode, () => post('save', {
      key, id: '101', q: '中央', layout: '11-23', back_status: 'active', back_group: group,
    }))
    check(busy.status === 503 && hidden(busy.body, 'key') === key && busy.body.includes('name="' + column('旧案内板') + '" value="field_31"')
      && busy.body.includes('name="remember" value="1"') && state() === '3,3', mode + ' でも同じ確認キーと列設定で再試行')
    check(hidden(busy.body, 'id') === '101' && busy.body.includes('name="layout" value="11-23"')
      && busy.body.includes('name="q" value="中央"') && busy.body.includes('name="back_status" value="active"'), mode + ' でも復帰条件を保持')
    check(busy.body.includes(`name="back_group" value="${group}"`), mode + ' でも台帳のグループ表示を保持')
  }
  const limit = await app.withLock('EXCLUSIVE', () => post('columns', { csv: 'a'.repeat(262143) + '\r\n' }))
  check(limit.status === 503 && limit.body.includes('name="action" value="columns"'), '改行正規化後256 KiBなら再試行可能')
  const saved = await post('save', { key })
  check(saved.status === 200 && saved.body.includes('2件の更新') && state() === '4,4', '2件の確定')
  check(value(101, 17) === '0001' && value(205, 17) === '' && value(101, 23) === '0'
    && sql("SELECT value_state FROM custom_field_values WHERE facility_id=205 AND field_id=23") === 'unknown', '空欄・消去・ゼロ・不明')
  check(value(101, 31) === '東口, "緑"' && value(205, 31) === '__CLEAR__' && value(101, 45) === '', '改名と予約語')
  check((await post('save', { key })).status === 200 && state() === '4,4'
    && sql("SELECT count(*) FROM audit_events WHERE action='fields.update'") === '2', '再送は保存済みの結果のみ')
  check((await post('save', { key, csv: csv.replace(',0,', ',7,') })).status === 409, '同じキーの異なる更新を拒否')
  const edit = await post('edit', { key: otherTab })
  check(edit.status === 409 && edit.body.includes('保存済みの列対応が変わりました'), '別タブで変更した列対応を維持')
  const reorder = '旧案内板,管理番号,公園名,出力時の版,台帳ID\n北,0012,中央公園,4,101'
  const reuse = await post('columns', { csv: reorder })
  check(reuse.body.includes('value="field_31" selected') && !reuse.body.includes('value="field_45" selected'), '順番や名称が変わっても旧列をIDで復元')
  const next = { csv: reorder, remember: '0', revision: hidden(reuse.body, 'revision') }
  sql('UPDATE custom_field_definitions SET is_required=1,version=version+1 WHERE id=45')
  const required = await post('preview', next)
  check(required.body.includes('必須項目が未入力のままです。旧案内板'), '必須化前からの未入力は警告')
  const nextKey = hidden(required.body, 'key')
  check((await post('save', { ...next, key: nextKey })).status === 200 && value(101, 31) === '北'
    && state() === '5,4', '列順変更後に保存した項目IDだけを更新')
  sql('UPDATE custom_field_definitions SET is_active=0,version=version+1 WHERE id=31')
  check((await post('preview', { csv: reorder, remember: '0' })).status === 422
    && (await post('columns', { csv: reorder })).body.includes('利用できない項目です'), '無効な列を別項目に振り替えない')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2")
  check((await post('save', { key })).status === 403, '再送にも現在の権限が必要')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=2")
  check((await request(url)).status === 403, '役割を戻しても資格は復活しない')
  console.log(`park-csv: ${checks} 件検証`)
} finally {
  await app.dispose()
}
