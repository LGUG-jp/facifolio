import { loadAsset } from './asset-vm.mjs'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 301)
const { sql, actors: [{ request, host }, { request: other }, { request: viewer }] } = app
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}

function migration() {
  const results = JSON.parse(app.php('-r', `
    require 'src/bootstrap.php';
    $db = new PDO('sqlite::memory:');
    $db->exec("PRAGMA foreign_keys=ON;
      CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)");
    foreach (glob('migrations/000[1-9]_*.sql') as $file) {
      $db->exec(file_get_contents($file));
      $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file),nowJst()]);
    }
    $db->exec("INSERT INTO departments(name,effective_from) VALUES ('旧所管','2020-01-01');
      INSERT INTO feature_limits VALUES ('park','inspection',1),('facility','ledger',NULL);
      CREATE TRIGGER stop_work BEFORE INSERT ON schema_migrations WHEN NEW.version LIKE '0010%'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
    $limits = fn() => $db->query('SELECT * FROM feature_limits ORDER BY domain,feature,department_id')->fetchAll(PDO::FETCH_NUM);
    $before = $limits();
    $rollback = false;
    try { migrate($db); }
    catch (PDOException $error) {
      $rollback = str_contains($error->getMessage(), 'stop') && $before === $limits()
        && !$db->query("SELECT 1 FROM sqlite_master WHERE name='work_logs'")->fetchColumn();
    }
    $db->exec('DROP TRIGGER stop_work');
    migrate($db);
    migrate($db);
    $expected = [...$before, ['park','budget',null], ['facility','budget',null], ['park','maintenance',null], ['facility','maintenance',null],
      ['park','projects',null], ['facility','projects',null]];
    sort($expected);
    $retained = $expected === $limits();
    $db->exec("INSERT INTO feature_limits VALUES ('park','work_log',NULL),('park','work_log',1)");
    $unique = false;
    try { $db->exec("INSERT INTO feature_limits VALUES ('park','work_log',NULL)"); }
    catch (PDOException $error) { $unique = $error->getCode() === '23000'; }
    echo json_encode([$rollback, $retained, $unique, $db->query('PRAGMA foreign_key_check')->fetchAll()]);
  `))
  check(results[0], '0009から0010へ移行中の失敗で既存制限とスキーマを復元')
  check(results[1] && results[2] && !results[3].length, '再試行・再実行後も既存制限と一意性・参照整合性を維持')
}

function seed() {
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql('UPDATE users SET is_admin=1 WHERE id=2')
  sql("UPDATE facilities SET department_id=2,name='別課の公園' WHERE id=301")
  sql(`UPDATE facilities SET name='同名さくら',search_name='同名サクラ',management_no='00'||id,
    search_management_no='00'||id WHERE id IN (299,300)`)
  sql(`INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',3,'fixture'),
    ('park',3,'2026-01-01','setup',3,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name,department_id,semantic_role) VALUES
    ('common','common.cut','work_type','草刈り',NULL,NULL),
    ('common','dept.clean','work_type','公園課専用清掃',1,NULL),
    ('common','dept.other','work_type','別課専用清掃',2,NULL),
    ('park','park.etype.playground','equipment_type','器具',NULL,'playground_target'),
    ('park','park.itype.daily','inspection_type','日常点検',NULL,NULL),
    ('park','park.ptype.slide','playground_type','すべり台',NULL,NULL)`)
  sql(`INSERT INTO persons(id,name,kind,can_work,can_inspect) VALUES
    (11,'同名 太郎','internal',1,1),(12,'同名 太郎','external',1,0),
    (13,'点検のみ','internal',0,1),(14,'非表示の人物','internal',1,0)`)
  sql('INSERT INTO person_hidden VALUES (14,1)')
  sql(`WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<12)
    INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    SELECT CASE WHEN i=12 THEN 301 WHEN i=11 THEN 299 ELSE 1 END,'架空器具'||i,4,1,'new',1,'2025-01-01' FROM n`)
  sql("UPDATE inspection_department_history SET effective_from='2025-01-01',name='旧公園課' WHERE facility_id=1")
  sql("UPDATE inspection_type_history SET effective_from='2025-01-01',name='当時の器具分類' WHERE equipment_id=9")
}

async function grant(kind, allow, verify = false) {
  const page = 'work-settings'
  const action = 'work-' + kind + '-grant'
  const screen = await other(page)
  const form = screen.body.split('name="action" value="' + action + '"')[1]?.split('</form>')[0]
  check(screen.status === 200 && form && hidden(form, 'allow') === allow, '設定画面の付与状態 ' + kind)
  const data = { action, allow, revision: hidden(form, 'revision'), csrf: hidden(screen.body, 'csrf'),
    department_id: '1', user_id: '1', reason: '日誌の担当', end_condition: '担当終了', confirm: '1' }
  if (verify) {
    check((await other(page, { ...data, user_id: '2' })).status === 403
      && (await other(page, { ...data, user_id: '3' })).status === 404, '自己付与と閲覧者への付与を拒否 ' + kind)
  }
  if (kind === 'correction' && allow === '1') {
    check(form.includes('name="facility_id"') && form.includes('name="fiscal_year"'), '訂正範囲の入力欄')
    Object.assign(data, { facility_id: '1', fiscal_year: '2025' })
    for (const facility_id of ['301', '999']) {
      const denied = await other(page, { ...data, facility_id })
      check(denied.status === 422 && !denied.body.includes('別課の公園'), '別所管・不存在の公園を同じ入力エラーで拒否 ' + facility_id)
    }
    check((await other(page, { ...data, fiscal_year: '' })).status === 422, '年度なしの訂正権付与拒否')
  }
  check((await other(page, data)).status === 303, '資格を設定 ' + action + ' ' + allow)
  if (verify) check((await other(page, data)).error === 'VERSION_CONFLICT', '設定の重複適用を拒否 ' + kind)
}

const scope = '&department_id=1&id=1'
const entry = 'work-log' + scope
const history = 'work-history' + scope
const count = () => Number(sql('SELECT count(*) FROM work_logs'))
const rows = ['1', '299', '300'].map((facility_id, i) => ({
  facility_id, equipment_id: ['9', '11', ''][i], work_type_id: '1', duration_minutes: '30',
  content: ['=掃除,"遊具"\n<確認>', '00200', '除草'][i], status: 'done',
}))
async function payload(items, actor = request, log_id = '', version = '') {
  const form = await actor(entry + (log_id ? '&log_id=' + log_id : ''))
  if (form.status !== 200) throw Error('日誌画面を開けません ' + form.status)
  return { department_id: '1', id: '1', csrf: hidden(form.body, 'csrf'), key: hidden(form.body, 'key'),
    work_on: '2026-03-31', workers: JSON.stringify(['11', '12']), rows: JSON.stringify(items),
    mode: log_id ? 'edit' : 'create', reason: log_id ? '原票の訂正' : '', log_id, version }
}
const preview = (data, actor = request) => actor('work-log', { ...data, action: 'preview' })
const save = (data, actor = request) => actor('work-log', { ...data, action: 'save' })
const patch = (data, change) => {
  const items = JSON.parse(data.rows)
  Object.assign(items.at(-1), change)
  return { ...data, rows: JSON.stringify(items) }
}

// 点検表と同様、実際の入力スクリプトへ架空のDOMとサーバーが返した候補を渡す。
async function parkPicker(html) {
  const controls = {}
  const node = () => ({
    dataset: {}, style: {}, children: [], value: '', nextElementSibling: {},
    addEventListener(name, handler) { this[name] = handler },
    setAttribute(name, value) { this[name] = value }, getAttribute(name) { return this[name] },
    after(item) { this.following = item }, removeAttribute(name) { delete this[name] }, remove() { this.removed = true },
    scrollIntoView() {}, focus() { controls.focused = this },
    getBoundingClientRect: () => ({}), querySelector: () => ({}), querySelectorAll: () => [],
    replaceChildren(...nodes) { this.children = nodes },
    add(item) { this.children.push(item) },
    append(...items) { for (const item of items) this.children.push(...(item.fragment ? item.children : [item])) },
    get childElementCount() { return this.children.length },
  })
  const get = id => controls[id] ??= node()
  const form = get('work-log')
  form.querySelector = () => null
  form.dataset.catalog = html.match(/data-catalog="([^"]+)"/)[1].replaceAll('&quot;', '"').replaceAll('&amp;', '&')
  form.elements = { namedItem: () => ({ value: '1' }) }
  const headers = Array.from(html.matchAll(/<th scope="col" data-key="([^"]+)">([^<]+)/g),
    ([, key, textContent]) => ({ dataset: { key }, firstChild: { textContent } }))
  form.querySelectorAll = selector => selector === 'th[data-key]' ? headers : []
  const tbody = get('rows')
  tbody.rows = tbody.children
  function newRow() {
    const fields = {}
    const row = { ...node(), fields, cells: [{}], get sectionRowIndex() { return tbody.rows.indexOf(this) },
      querySelector: selector => fields[selector.match(/"(.+)"/)[1]],
      replaceWith(item) { tbody.rows[this.sectionRowIndex] = item } }
    for (const { dataset } of headers) {
      fields[dataset.key] = { ...node(), dataset: { ...dataset }, closest: selector => selector === 'tr' ? row : null }
    }
    return row
  }
  get('new-row').content = { querySelector: () => ({ cloneNode: newRow }) }
  const context = {
    confirmAction: () => true, window: node(), innerHeight: 768, innerWidth: 1366, AbortSignal,
    document: { ...node(), body: { prepend(item) { controls.lock = item } }, getElementById: get, createElement: node, createDocumentFragment: () => ({ ...node(), fragment: true }) },
    Option: class { constructor(label, value) { this.value = String(value) } },
  }
  const work = loadAsset('work-log.js', { functions: ['request', 'selectDraft', 'setPending(value) { pending = value }'] })(context)
  context.document.hidden = true
  await context.document.visibilitychange()
  check(controls.lock.id === 'work-lock' && !controls.lock.hidden, '日誌タブを離れた時点で入力を非表示')
  context.document.hidden = false
  await context.document.visibilitychange()
  check(!controls.lock.hidden, '再認可の通信に失敗しても入力を表示しない')
  const { facility_id: input, equipment_id: select } = tbody.rows[0].fields
  check(String(input.dataset.id) === '1' && select.children.some(o => o.value === '9'), '起点公園の設備候補')
  select.value = '9'
  input.value = 'ｻｸﾗ'
  form.input({ target: input })
  check(!select.value && select.disabled && get('suggestions').childElementCount === 2, '公園検索中に旧設備を消し、同名2件を区別')
  const options = get('suggestions').children
  const index = options.findIndex(item => String(item.dataset.id) === '299')
  for (let i = 0; i <= index; ++i) tbody.keydown({ target: input, key: 'ArrowDown', preventDefault() {} })
  tbody.keydown({ target: input, key: 'Enter', preventDefault() {} })
  check(String(input.dataset.id) === '299' && !select.value && select.children.map(o => o.value).join() === ',11',
    'キーボードで同名公園を確定し新公園だけの設備に切替')
  select.value = '11'
  await tbody.paste({ target: input, preventDefault() {}, clipboardData: { getData: () => '#300\t\r\n#1\t#9\r\n' } })
  const time = tbody.rows[0].fields.duration_minutes
  await tbody.paste({ target: time, preventDefault() {}, clipboardData: { getData: () => '30\t清掃\n1441\t除草' } })
  const invalid = tbody.rows[1].fields.duration_minutes
  const link = get('notice').children.find(child => child.href === '#row_2_duration_minutes')
  link?.onclick({ preventDefault() {} })
  check(tbody.rows.length === 2 && tbody.rows[0].fields.facility_id.dataset.id === '300'
    && !tbody.rows[0].fields.equipment_id.value && tbody.rows[1].fields.equipment_id.value === '9'
    && controls.focused === invalid && invalid.value === '1441' && invalid['aria-describedby'] === invalid.following.id
    && tbody.rows[0].fields.duration_minutes.value === '30' && tbody.rows[0].fields.content.value === '清掃'
    && tbody.rows[1].fields.content.value === '除草',
  'Excel貼り付けで旧設備を解除し、両行の入力を保って時間の誤りへ移動')
  invalid.value = 'あ'
  form.input({ target: invalid, isComposing: true })
  check(invalid['aria-invalid'] === 'true', 'IME変換中に時間のエラーを消さない')
  invalid.value = '1441'
  form.compositionend({ target: invalid, data: '' })
  form.input({ target: invalid })
  check(invalid['aria-invalid'] === 'true' && !invalid.following.removed, '変換を取り消したときはエラーを保つ')
  invalid.value = '45'
  form.compositionend({ target: invalid, data: '45' })
  check(controls.focused === invalid && !invalid['aria-invalid'] && !invalid['aria-describedby'] && invalid.following.removed
    && tbody.rows[0].fields.content.value === '清掃', '時間を訂正してもフォーカスと他行の入力を保つ')
  let attempts = 0
  context.fetch = async () => { attempts++; throw Error('応答消失') }
  const operation = { list: [tbody.rows[0]], mode: 'create', body: new URLSearchParams() }
  work.setPending(operation)
  await work.request(true)
  operation.firstSent -= 86400000
  await get('notice').children.find(button => button.textContent === '同じ内容を再送').onclick()
  check(attempts === 1 && get('notice').children[0].textContent.includes('履歴') && get('review').inert
    && tbody.rows[0].fields.content.value === '清掃', '単件の初回送信から24時間後は再送せず入力を保持して履歴確認へ案内')
  Object.assign(context, { URL, location: { href: 'https://example.test/?draft_id=7' }, history: { replaceState() {} },
    DOMParser: class { parseFromString() { return { getElementById: () => form } } },
    fetch: async url => url.includes('draft_id') ? { status: 404 } : { ok: true, text: async () => '' },
  })
  form.elements.csrf = { value: 'fresh' }
  work.selectDraft(7, 1)
  operation.body.set('draft_id', '7')
  await context.document.visibilitychange()
  check(!controls.lock.hidden && controls.lock.children[0].textContent.includes('作業履歴')
    && controls.lock.children[3].hidden, '確定済み下書きの再送期限後はロック画面からも履歴確認へ案内')
}

async function inspect() {
  const form = await request('inspections' + scope)
  const targets = Array.from({ length: 8 }, (_, i) => ({
    target: String(i + 1), revision: '1-1-0', result: 'normal', finding: '', action: '', minutes: '20',
    playground: '6', source: 'unknown',
  }))
  const data = { department_id: '1', id: '1', csrf: hidden(form.body, 'csrf'), key: hidden(form.body, 'key'),
    inspected_on: '2026-03-31', person: 'm11', type: '5', rows: JSON.stringify(targets) }
  for (const action of ['preview', 'save']) {
    check((await request('inspections', { ...data, action })).status === 200, '日誌と同日の点検 ' + action)
  }
}

const csv = (actor, csrf, kind, filters = {}) => actor('work-history', {
  csrf, id: '1', department_id: '1', csv: kind, ...filters,
})

// fetch のテキスト変換で BOM は除かれる。引用符内の改行は PHP の標準 CSV 読み取りで復元。
async function readCsv(actor, csrf, kind, filters) {
  const { body, status } = await csv(actor, csrf, kind, filters)
  if (status !== 200 || !body.endsWith('\r\n')) throw Error(kind + ' CSV 出力失敗 ' + status)
  return JSON.parse(app.php('-r', `
    $file=fopen("php://memory","w+");
    fwrite($file,$argv[1]);
    rewind($file);
    $header=fgetcsv($file,escape:"");
    $rows=[];
    while ($row=fgetcsv($file,escape:"")) $rows[]=array_combine($header,$row);
    echo json_encode($rows,JSON_THROW_ON_ERROR);
  `, '--', body))
}

async function totals(filters, jobs, minutes, missing, actor = request) {
  const report = await actor(history + '&' + new URLSearchParams(filters))
  const expected = '作業' + jobs + '件・延べ' + minutes + '分・時間未入力' + missing + '件'
  check(report.status === 200 && expected.split('・').every(label => report.body.includes(label)), '画面 ' + expected)
  const csrf = hidden(report.body, 'csrf')
  const details = await readCsv(actor, csrf, 'detail', filters)
  const sum = await readCsv(actor, csrf, 'summary', filters)
  const minutesKey = '延べ時間（人・分）'
  const computed = new Map()
  for (const detail of details) {
    const id = detail['作業種別ID']
    const item = computed.get(id) ?? { jobs: 0, minutes: 0, missing: 0 }
    const people = Number(detail['集計人数'])
    const duration = detail['一人当たり分数']
    const total = Number(duration) * people
    if (people !== (filters.person_id ? 1 : 2) || total !== Number(detail[minutesKey])) throw Error('明細の人数・分数')
    item.jobs++
    item.minutes += total
    if (duration === '') item.missing++
    computed.set(id, item)
  }
  const values = [...computed.values()]
  check(details.length === jobs && values.reduce((acc, item) => acc + item.minutes, 0) === minutes
    && values.reduce((acc, item) => acc + item.missing, 0) === missing, '明細から再計算 ' + expected)
  check(sum.length === computed.size && sum.every(group => {
    const id = group['作業種別ID']
    const item = computed.get(id)
    computed.delete(id)
    return item && Number(group['作業件数']) === item.jobs && Number(group[minutesKey]) === item.minutes
      && Number(group['時間未入力件数']) === item.missing
  }), '種別集計 ' + expected)
  return details
}

try {
  migration()
  seed()
  await inspect()
  const parks = JSON.parse((await request('parks&department_id=1&suggest=1&q=ｻｸﾗ')).body).parks
  check(parks.length === 2 && [299, 300].every(id =>
    parks.some(p => Number(p.id) === id && p.management_no === '00' + id)), '300件の同名候補を台帳番号で識別')
  const detail = await request('parks' + scope)
  check(detail.body.includes('日誌を登録') && detail.body.includes('work-history'), '公園詳細から入力と履歴へ')
  const twin = await viewer('parks&department_id=1&id=299')
  const link = twin.body.match(/href="\/\?page=(work-history[^"]+)"/)[1].replaceAll('&amp;', '&')
  const records = await viewer(link)
  check(records.status === 200 && records.body.includes('同名さくら（台帳ID 299 ／ 00299）の作業履歴')
    && records.body.includes('同名さくら（台帳ID 299）の詳細に戻る'), '同名公園の作業履歴と戻り先が選択中の台帳IDに一致する')
  const form = await request(entry)
  check(form.status === 200 && !/別課|架空器具12|点検のみ|非表示の人物/.test(form.body)
    && form.body.includes('公園課専用清掃') && form.body.includes('草刈り'), '部署限定と共通の候補だけを表示')
  check((await viewer(entry)).status === 403 && (await viewer(history)).status === 200, '閲覧者は閲覧のみ')
  check((await request('work-log&department_id=2&id=301')).status === 404, '別部署の公園指定拒否')
  check((await preview(await payload(rows))).status === 403, '一括資格のない職員を拒否')
  await grant('batch', '1', true)
  await parkPicker((await request(entry)).body)
  const batch = await payload(rows)
  check((await save(batch)).status === 409 && !count(), '未確認での確定拒否')
  check((await preview({ ...batch, csrf: 'invalid' })).status === 403, 'CSRF')
  for (const field of [{ duration_minutes: '-1' }, { duration_minutes: '1.5' }, { status: 'unknown' }, { content: '' }]) {
    const invalid = patch(batch, field)
    const error = await preview(invalid)
    check(error.status === 422 && JSON.parse(error.body).field === 'row_3_' + Object.keys(field)[0]
      && (await save(invalid)).status === 422 && !count(), '末尾の入力誤りで全件未保存 ' + JSON.stringify(field))
  }
  for (const fields of [{ workers: '[]' }, { workers: '["11","11"]' }, { work_on: '2026-02-29' }]) {
    check((await preview({ ...batch, ...fields })).status === 422, '共通欄の不正 ' + JSON.stringify(fields))
  }
  for (const data of [patch(batch, { facility_id: '301' }), patch(batch, { equipment_id: '12' }),
    patch(batch, { work_type_id: '3' }), { ...batch, workers: '["14"]' }, { ...batch, workers: '["13"]' }]) {
    const error = await preview(data)
    check(error.status === 404 && !/別課|架空器具12|非表示の人物|点検のみ/.test(error.body) && !count(), '不許可の直接指定で存在を開示しない')
  }
  sql("UPDATE equipments SET registration_kind='transfer',transferred_on='2026-04-01' WHERE id=11")
  const early = await preview(batch)
  check(early.status === 422 && JSON.parse(early.body).field === 'work_on' && !count(), '移設前の作業を含む日誌は一括登録できない')
  sql("UPDATE equipments SET transferred_on='2026-03-31' WHERE id=11")
  const switched = patch(batch, { equipment_id: '11' })
  check([404, 422].includes((await preview(switched)).status) && !count(), '公園変更後に旧設備のまま保存できない')

  const checked = JSON.parse((await preview(batch)).body)
  check(checked.checked === 3 && checked.minutes === 180 && checked.missing === 0, '確認画面の件数と延べ時間')
  check((await save(patch(batch, { content: '別作業' }))).status === 409 && !count(), '確認後の入力変更を拒否')
  await preview(batch)
  sql('UPDATE facilities SET version=version+1 WHERE id=300')
  const conflict = await save(batch)
  check(conflict.error === 'VERSION_CONFLICT' && JSON.parse(conflict.body).field === 'row_3_facility_id' && !count(), '末尾の公園だけ版競合でも全件未保存')
  await preview(batch)
  await grant('batch', '0')
  check((await save(batch)).status === 403 && !count(), '確認後の一括資格失効')
  await grant('batch', '1')
  await preview(batch)
  const locked = await app.withLock('IMMEDIATE', () => save(batch))
  check(locked.status === 503 && locked.error === 'DB_BUSY_RETRYABLE' && !count(), 'ロック超過時は未保存')
  await preview(batch)
  sql("CREATE TRIGGER fail_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT,'stop'); END")
  check((await save(batch)).status === 500 && !count()
    && sql('SELECT count(*) FROM work_log_workers') === '0', '監査失敗で日誌・作業員とも取消')
  sql('DROP TRIGGER fail_audit')
  await preview(batch)
  const double = await Promise.all([save(batch), save(batch)])
  check(double.every(r => r.status === 200 && JSON.parse(r.body).saved === 3) && count() === 3
    && sql('SELECT count(*) FROM work_log_workers') === '6', '二重送信は1回だけ保存し同じ件数を返却')
  check((await save(batch)).status === 200 && count() === 3
    && (await save(patch(batch, { status: 'ongoing' }))).error === 'IDEMPOTENCY_CONFLICT', '同内容の再送と異内容を区別')
  check(sql('SELECT count(*) FROM work_logs WHERE created_by=1 AND facility_id=299 AND equipment_id=11') === '1'
    && sql('SELECT count(*) FROM work_log_workers WHERE person_id IN (11,12)') === '6', '同名公園と設備、同姓同名の2人をIDで保存し操作者と区別')
  const impact = async fields => {
    const csrf = hidden((await other('master-settings')).body, 'csrf')
    const response = await other('master-settings', { csrf, action: 'preview', expected_version: '1', active: '0', sort_order: '1', ...fields })
    return response.body.match(/作業実績<\/dt><dd>(\d+) 件/)?.[1]
  }
  const type = { kind: 'work_type', id: '1', name: '草刈り' }
  const worker = { kind: 'person', id: '11', name: '同名 太郎', person_type: 'internal', can_work: '1', can_inspect: '1' }
  check(await impact(type) === '3' && await impact(worker) === '3', 'マスタの事前確認で作業種別・人物の利用件数を表示')
  sql('UPDATE master_items SET active=0 WHERE id=2')
  const last = { ...type, csrf: hidden((await other('master-settings')).body, 'csrf'), sort_order: '1', expected_version: '1', action: 'preview' }
  for (const fields of [{ active: '0' }, { active: '1', scope_department: '1', hidden: '1' }]) {
    const denied = await other('master-settings', { ...last, ...fields })
    check(denied.status === 422 && denied.body.includes('作業種別を1件以上'), '他部署専用の種別だけを残す無効化・非表示を拒否')
  }
  sql('UPDATE master_items SET active=1 WHERE id=2')
  const report = (await request('inspection-history' + scope + '&group=play')).body
  check(report.includes('8 / 10件（80%）') && (report.match(/<td[^>]*>未点検（条件に合う記録なし）<\/td>/g) || []).length === 2
    && sql('SELECT count(*) FROM inspections') === '8', '通常作業で未点検の遊具2件を点検済みにしない')

  check(sql("SELECT count(*) FROM work_logs WHERE facility_id=1 AND department_name='旧公園課' AND equipment_type_name='当時の器具分類' AND snapshot_source='historical'") === '1',
    '作業日時点の所管と設備分類を保存')
  const initial = await totals({ year: '2025' }, 3, 180, 0)
  check(initial.some(row => row['作業内容'] === "'" + rows[0].content)
    && initial.some(row => row['作業内容'] === '00200')
    && initial.every(row => row['作業員'].includes('ID 11') && row['作業員'].includes('ID 12')),
  '引用符、改行、式の無効化、先頭ゼロと同名作業員のID')
  await totals({ year: '2026' }, 0, 0, 0)
  await totals({ from: '2026-03-31', to: '2026-03-31', facility_id: '299', work_type_id: '1',
    content: '020', status: 'done' }, 1, 60, 0)
  await totals({ person_id: '12' }, 3, 90, 0)
  check((await request(history + '&from=2026-04-01&to=2026-03-31')).status === 422, '逆転した期間')
  const viewerCsrf = hidden((await viewer(history)).body, 'csrf')
  for (const kind of ['detail', 'summary']) {
    check((await csv(viewer, viewerCsrf, kind)).status === 403, '閲覧者のCSV拒否 ' + kind)
    check((await csv(request, batch.csrf, kind, { facility_id: '301' })).status === 404, '別所管のCSV拒否 ' + kind)
  }
  check((await csv(request, 'bad', 'detail')).status === 403, 'CSVのCSRF確認')
  check(sql("SELECT count(*) FROM audit_events WHERE action='work_log.export'") === '8', '許可したCSVだけを監査')
  sql("CREATE TRIGGER fail_export BEFORE INSERT ON audit_events WHEN NEW.action='work_log.export' BEGIN SELECT RAISE(ABORT,'stop'); END")
  const failedExport = await csv(request, batch.csrf, 'detail')
  check(failedExport.status === 500 && !failedExport.body.includes('遊具'), '監査できない場合はCSVを返さない')
  sql('DROP TRIGGER fail_export')
  for (const field of ['facility_id=301', 'person_id=14', 'work_type_id=3']) {
    check((await request(history + '&' + field)).status === 404, '履歴の権限外IDを拒否 ' + field)
  }
  sql('UPDATE work_correction_grants SET allowed=1,facility_id=300,fiscal_year=2025 WHERE user_id=1')
  const priorGrant = sql('SELECT revision FROM work_correction_grants WHERE user_id=1')
  check((await other('work-settings')).body.includes('対象の台帳ID 300 ／ 2025年度'), '移管前の訂正対象を設定画面に表示')
  sql('UPDATE facilities SET department_id=2 WHERE id=300')
  check((await save(batch)).status === 404 && count() === 3, '再送で起点以外の公園も再認可')
  await totals({}, 2, 120, 0)
  check(!(await other('work-settings')).body.includes('対象の台帳ID 300')
    && sql(`SELECT count(*) FROM work_correction_grants WHERE user_id=1 AND allowed=0
      AND facility_id IS NULL AND fiscal_year IS NULL AND revision<>'${priorGrant}'`) === '1',
  '移管で訂正資格と対象範囲を解除し、移管前の設定画面を失効させる')
  sql('UPDATE facilities SET department_id=1 WHERE id=300')
  check((await request('work-log&department_id=1&id=300&log_id=3')).status === 403, '再移管で過去の訂正資格は復活しない')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  check(!(await request(entry)).body.includes('架空器具9') && (await save(batch)).status === 404, '設備機能停止後の候補と再送')
  check(await impact(type) === '1', '設備の非表示をマスタの影響件数にも適用')
  const limited = await totals({}, 1, 60, 0)
  check(['設備ID', '設備名', '設備種別'].every(column => !(column in limited[0])), '設備停止時の明細から設備列を除外')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")

  check((await request(entry + '&log_id=1')).status === 403, '通常職員の訂正を拒否')
  await grant('correction', '1', true)
  sql('UPDATE work_correction_grants SET facility_id=1,fiscal_year=2025,allowed=1 WHERE user_id=2')
  check((await request(entry + '&log_id=2')).status === 404, '別公園の訂正を拒否')
  sql("UPDATE persons SET active=0,name='改名後',version=version+1 WHERE id=11")
  sql("UPDATE master_items SET name='改名後の種別',active=0,version=version+1 WHERE id=1")
  sql("UPDATE equipments SET name='改名した器具',version=version+1 WHERE id=9")
  const editedRows = [{ ...rows[0], duration_minutes: '' }]
  const correction = await payload(editedRows, request, '1', '1')
  const stale = await payload([{ ...rows[0], duration_minutes: '15' }], other, '1', '1')
  check((await preview({ ...correction, reason: '' })).status === 422, '理由のない訂正拒否')
  check((await preview(stale, other)).status === 200 && (await preview(correction)).status === 200,
    '別接続で同じ版を確認し無効化済みの作業員・種別を保持')
  check((await save(correction)).status === 200 && (await save(correction)).status === 200
    && sql('SELECT count(*) FROM work_logs WHERE id=1 AND version=2 AND duration_minutes IS NULL') === '1',
  '時間未入力への訂正と再送で1度だけ版を更新')
  check((await save(stale, other)).error === 'VERSION_CONFLICT'
    && sql('SELECT count(*) FROM work_log_versions WHERE work_log_id=1 AND version=1') === '1',
  '別職員との訂正競合で先行結果と履歴を維持')
  const corrected = await totals({}, 3, 120, 1)
  check(corrected.every(row => row['作業種別'] === '草刈り' && row['作業員'].includes('同名 太郎（ID 11）'))
    && corrected.some(row => row['設備名'] === '架空器具9' && row['一人当たり分数'] === '' && row['延べ時間（人・分）'] === ''),
  '改名・無効化をまたいだ時間訂正で当時の種別・人物・設備と空欄を保全')
  await totals({ person_id: '11' }, 3, 60, 1)
  const extra = await payload([{ ...rows[0], work_type_id: '2', equipment_id: '', duration_minutes: '0', status: 'ongoing' }])
  check((await preview(extra)).status === 404, '新規には無効な人物を選べない')
  sql("UPDATE persons SET active=1,version=version+1 WHERE id=11")
  sql("UPDATE work_receipts SET created_at='2000-01-01T00:00:00+09:00'")
  check((await preview(extra)).status === 200 && (await save(extra)).status === 200, '部署独自種別で単件登録')
  check(sql('SELECT count(*) FROM work_receipts WHERE json_array_length(log_ids)=1') === '1'
    && (await save(batch)).status === 200, '単件の期限切れだけを清掃し一括の再送を保つ')
  const mixed = await totals({}, 4, 120, 1)
  check(mixed.some(row => row['作業種別'] === '公園課専用清掃' && row['一人当たり分数'] === '0'), '0分は未入力にしない')
  const cancel = { ...await payload(editedRows, request, '1', '2'), mode: 'cancel', reason: '誤登録' }
  check((await preview(cancel)).status === 200 && (await save(cancel)).status === 200
    && sql("SELECT count(*) FROM work_logs WHERE id=1 AND record_status='cancelled' AND version=3") === '1',
  '取消は物理削除せず履歴を維持')
  await totals({}, 3, 120, 0)
  // 訂正で条件に該当する最後の行が消えても、閲覧可能な旧版の条件に戻れる。
  sql("INSERT INTO persons(id,name,kind,can_work,can_inspect) VALUES (15,'架空応援','internal',1,0)")
  const separate = { ...extra, workers: '["15"]', key: hidden((await request(entry)).body, 'key') }
  check((await preview(separate)).status === 200 && (await save(separate)).status === 200, '応援作業を登録')
  const changed = await payload(JSON.parse(extra.rows), request, '5', '1')
  check((await preview(changed)).status === 200 && (await save(changed)).status === 200, '唯一の作業員を訂正')
  await totals({ person_id: '15' }, 0, 0, 0)
  await grant('batch', '0')
  check((await save(batch)).status === 403 && count() === 5, '一括資格解除後は保存済み一括操作の再送を拒否')
  const old = { ...await payload([{ ...rows[0], work_type_id: '2' }]), work_on: '2020-01-01' }
  const estimate = patch(old, { source: 'estimated' })
  const confirmed = patch(old, { source: 'confirmed', department_name_at_event: '架空旧課',
    type_name_at_event: '旧遊具', confirmation_reference: '台紙01' })
  check((await preview(confirmed)).status === 403, '訂正権限で原資料を確認できない')
  check((await preview(estimate)).status === 200 && (await save(estimate)).status === 200
    && sql("SELECT department_name FROM work_logs WHERE snapshot_source='estimated'") === '旧公園課', '明示的に選んだ最古履歴から推定')
  await grant('confirmation', '1', true)
  confirmed.key = hidden((await request(entry)).body, 'key')
  check((await preview(patch(confirmed, { confirmation_reference: '' }))).status === 422, '確認根拠が必要')
  check((await preview(confirmed)).status === 200, '原資料から確認')
  await grant('confirmation', '0')
  check((await save(confirmed)).status === 403, '確認後の原資料確認資格失効')
  await grant('confirmation', '1')
  check((await preview(confirmed)).status === 200 && (await save(confirmed)).status === 200
    && sql("SELECT count(*) FROM work_logs WHERE snapshot_source='confirmed' AND confirmed_by=1 AND department_name='架空旧課' AND equipment_type_name='旧遊具'") === '1',
  '原資料の根拠と確認者を保持')
  check(sql('SELECT count(DISTINCT snapshot_source) FROM work_logs') === '4', '履歴あり・推定・確認済み・不明を区別')
  await grant('confirmation', '0')
  check((await save(confirmed)).status === 403, '原資料の資格解除後に再送できない')
  sql("UPDATE work_receipts SET created_at='2000-01-01T00:00:00+09:00'")
  check((await save(extra)).error === 'IDEMPOTENCY_CONFLICT', '単件の再送期限を超えても重複登録しない')
  await grant('correction', '0')
  check((await save(cancel)).status === 403, '訂正資格解除後の取消再送を拒否')
  sql("INSERT INTO feature_limits VALUES ('park','work_log',NULL)")
  for (const page of [entry, history]) {
    check((await request(page)).status === 404, '機能制限で直接アクセス拒否 ' + page)
  }
  check((await save(extra)).status === 404 && (await csv(request, batch.csrf, 'detail')).status === 404,
    '機能制限で再送とCSV拒否')
  sql("DELETE FROM feature_limits WHERE feature='work_log'")
  await app.stop(host)
  const restarted = await app.serve()
  await totals({ year: '2025', work_type_id: '1' }, 2, 120, 0, (page, fields) => request(page, fields, restarted))
  check(sql('PRAGMA foreign_key_check') === '', '再起動後も参照整合性を維持')
  console.log(`work-log: ${checks} 件検証`)
} finally {
  await app.dispose()
}
