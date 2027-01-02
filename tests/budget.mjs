import assert from 'node:assert/strict'
import { loadAsset } from './asset-vm.mjs'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3)
const { sql, actors: [{ request: admin }, { request: staff }, { request: viewer }] } = app
const page = 'budget&domain=park'
const config = 'budget-config&domain=park'
const scope = { department_id: '1', year: '2026' }
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
const open = (actor = staff, route = page, params = scope) => actor(`${route}&${new URLSearchParams(params)}`)
async function form(actor, route, rows, params = scope) {
  const { status, body } = await open(actor, route, params)
  assert.equal(status, 200, route)
  return { ...params, csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'), key: hidden(body, 'key'),
    rows: JSON.stringify(rows) }
}
const input = (...rows) => form(staff, page, rows)
const setup = row => form(admin, config, [row])
const mode = (item, mode = 'lump_sum') => ({ action: 'mode', item, mode })
const initial = (item, amount, type = '0') => ({ action: 'initial', item, amount, type })
const adjust = (item, amount, reason, date = '2026-08-01') => ({ action: 'adjust', item, type: '0', amount, reason, date })
const cancel = (item, type = '0') => ({ action: 'cancel', item, type, reason: '配分見直し', date: '2027-03-31' })
async function save(actor, route, fields) {
  const response = await actor(route, fields)
  check(response.status === 200 && JSON.parse(response.body).ok === true, `${route} ${fields.rows}: ${response.body}`)
}
const configure = async row => save(admin, config, await setup(row))
const register = async (...rows) => save(staff, page, await input(...rows))
async function rejected(actor, route, fields, label, expected = [403, 404]) {
  const response = await actor(route, fields)
  check(expected.includes(response.status), `${label}: ${response.status}`)
  return response.body
}
async function grant(operation, allow) {
  const { body } = await admin('budget-settings')
  const action = `park-budget-${operation}`
  const section = body.split(`value="${action}"`)[1].split('</form>')[0]
  assert.equal(hidden(section, 'allow'), allow)
  const response = await admin('budget-settings', { csrf: hidden(body, 'csrf'), action, allow,
    revision: hidden(section, 'revision'), user_id: '2', department_id: '1', reason: '年度担当', end_condition: '異動時', confirm: '1' })
  check(response.status === 303, `${operation} 許可変更 ${allow}`)
}
function summary(body, item, type = 0) {
  const row = body.split(`data-budget-row="${item}:${type}"`)[1]?.split('</tr>')[0]
  assert.ok(row, `${item}:${type} の集計行`)
  return row.slice(row.indexOf('>') + 1).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ')
}
const current = async item => summary((await open()).body, item)
const compare = { ...scope, compare: '1' }
function comparison(body, key = 'repair:0') {
  const group = body.split(`data-comparison="${key}"`)[1]?.split('</tbody>')[0]
  assert.ok(group, `${key} の年度比較`)
  return Array.from(group.matchAll(/<tr\b[^>]*>(.*?)<\/tr>/gs), match => match[1])
}
const text = row => row.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
function budgetLink(html, anchor) {
  const href = html.match(new RegExp(`href="([^"]+#${anchor})"`))?.[1]
  assert.ok(href, `${anchor} へのリンク`)
  return new URL(href.replaceAll('&amp;', '&'), 'http://localhost')
}

const csvRoute = 'budget-csv&domain=park'
const csvHeader = '領域,部署ID,部署,年度,前年度,費目コード,費目,対象ID,対象,管理方式,予算額（円）,実績額（円）,実績残（円）,執行率（%）,警告,金額未入力（件）,状態,前年度費目,前年度管理方式,前年度予算額（円）,前年度実績額（円）,前年度実績残（円）,前年度執行率（%）,前年度警告,前年度金額未入力（件）,前年度状態,予算額差（円）,実績額差（円）,実績残差（円）,執行率差（ポイント）,比較不可理由'
function exportFields(body, kind = '', alert = '') {
  const form = body.match(/<form\b[^>]*id="budget-export"[^>]*>[\s\S]*?<\/form>/)?.[0]
  assert.ok(form, '比較表の CSV 出力フォーム')
  assert.match(form, /method="post"/i)
  assert.match(form, /action="\/\?page=budget-csv&amp;domain=park"/)
  const fields = Object.fromEntries(Array.from(form.matchAll(/<input\b[^>]*type="hidden"[^>]*>/g),
    ([tag]) => [tag.match(/name="([^"]+)"/)[1], tag.match(/value="([^"]*)"/)[1]]))
  assert.deepEqual(fields, { csrf: hidden(form, 'csrf'), ...scope, kind, alert })
  return fields
}
async function exportRows(body, kind = '', alert = '') {
  const result = await staff(csvRoute, exportFields(body, kind, alert))
  check(result.status === 200 && result.rawCsv?.subarray(0, 3).toString('hex') === 'efbbbf'
    && result.headers.get('content-disposition')?.startsWith('attachment'), '比較 CSV は BOM 付き UTF-8 のダウンロード')
  assert.ok(result.body.startsWith(csvHeader + '\r\n') && result.body.endsWith('\r\n'))
  const rows = JSON.parse(app.php('-r', `
    $file=fopen("php://memory","w+");
    fwrite($file,$argv[1]);
    rewind($file);
    $header=fgetcsv($file,escape:"");
    $rows=[];
    while ($row=fgetcsv($file,escape:"")) {
      if (count($row)!==count($header)) exit(1);
      $rows[]=$row;
    }
    echo json_encode($rows,JSON_THROW_ON_ERROR);
  `, '--', result.body))
  assert.deepEqual(rows.map(row => `${row[5]}:${row[7]}`),
    Array.from(body.matchAll(/data-comparison="([^"]+)"/g), match => match[1]), '比較対象と同じ順で各1行')
  return rows
}
async function noExport(actor, fields, label, statuses) {
  const result = await actor(csvRoute, fields)
  check(statuses.includes(result.status) && !result.rawCsv && !result.headers.has('content-disposition')
    && !result.body.includes(csvHeader), `${label} は CSV を返さない: ${result.status}`)
}
async function checkTypedExport() {
  sql("UPDATE master_items SET name='=SUM(1,2)' WHERE id=1")
  try {
    const body = (await open(staff, page, { ...compare, kind: '1' })).body
    const rows = await exportRows(body, '1')
    assert.equal(rows.length, 1)
    const [city] = rows
    assert.deepEqual(city.slice(1, 6), ['1', '公園課', '2026', '2025', 'repair'])
    check(city[7] === '1' && city[8] === "'=SUM(1,2)（ID 1）" && city[10] === '5000000' && city[11] === '0',
      '指定種別の予算と実績のみを出し、式に見える名称を文字列にする')
    check(city.slice(19, 23).every(value => value === '') && city.slice(26, 30).every(value => value === '')
      && city[30] === '管理方式変更', '管理方式が異なる内訳は前年度額や差を 0 にしない')
  } finally {
    sql("UPDATE master_items SET name='都市公園' WHERE id=1")
  }
  const unknown = (await open(staff, page, { ...compare, kind: '-1', alert: 'unset' })).body
  const rows = await exportRows(unknown, '-1', 'unset')
  assert.deepEqual(rows.map(row => [row[5], row[7], row[10], row[11], row[30]]),
    [['repair', '-1', '', '61', '種別ID不明']])
  const audit = JSON.parse(sql("SELECT details FROM audit_events WHERE action='budget.export' ORDER BY id DESC LIMIT 1"))
  check(audit.domain === 'park' && audit.department_id === 1 && audit.year === 2026 && audit.alert === 'unset'
    && audit.kind === '-1' && audit.count === 1 && audit.purpose, '出力条件・件数・目的を監査')
  const all = await exportRows((await open(staff, page, compare)).body)
  const repair = all.filter(row => row[5] === 'repair')
  const total = repair.find(row => row[7] === '0')
  const parts = repair.filter(row => row !== total)
  check(total[10] === '8000000' && total[11] === '61'
    && [10, 11].every(index => parts.reduce((sum, row) => sum + Number(row[index]), 0) === Number(total[index])),
    '修繕の全体と各種別の予算・実績合計が一致')
  const unset = all.find(row => row[5] === 'electricity' && row[7] === '0')
  check(unset[10] === '' && unset[11] === '10001' && unset[12] === '' && unset[16].includes('未設定'),
    '予算取消後は実績を残し、0 円ではなく未設定')
}

async function checkExportAccess() {
  const count = () => sql("SELECT count(*) FROM audit_events WHERE action='budget.export'")
  const before = count()
  const fields = exportFields((await open(staff, page, compare)).body)
  await noExport(staff, { ...fields, csrf: '' }, 'CSRF 不一致', [403])
  for (const key of ['kind', 'alert', 'year', 'department_id']) {
    const incomplete = { ...fields }
    delete incomplete[key]
    await noExport(staff, incomplete, `${key} 欠落`, [400, 403, 404, 422])
  }
  for (const bad of [{ kind: '0x' }, { kind: '-2' }, { kind: '9999' }, { alert: 'invalid' }, { year: '1000' }]) {
    await noExport(staff, { ...fields, ...bad }, JSON.stringify(bad), [400, 403, 404, 422])
  }
  for (const failure of ["ABORT,'stop'", 'IGNORE']) {
    sql(`CREATE TRIGGER fail_export BEFORE INSERT ON audit_events WHEN NEW.action='budget.export'
      BEGIN SELECT RAISE(${failure}); END`)
    try {
      await noExport(staff, fields, `監査失敗 ${failure}`, [500, 503])
    } finally {
      sql('DROP TRIGGER fail_export')
    }
  }
  // 既存職員の修繕・予算の追加許可を失効させないよう、閲覧者を一時的に職員にする。
  const role = value => sql(`UPDATE user_department_roles SET role='${value}' WHERE user_id=3 AND domain='park' AND department_id=1`)
  role('staff')
  let stale
  try {
    stale = exportFields((await open(viewer, page, compare)).body)
  } finally {
    role('viewer')
  }
  sql('UPDATE park_report_grants SET allowed=1 WHERE user_id=3')
  try {
    const readOnly = (await open(viewer, page, compare)).body
    check(readOnly.includes('data-comparison=') && !readOnly.includes('id="budget-export"'), '台帳帳票許可だけでは比較 CSV 不可')
    await noExport(viewer, stale, '画面表示後に職員から閲覧者へ変更', [403])
  } finally {
    sql('UPDATE park_report_grants SET allowed=0 WHERE user_id=3')
  }
  assert.equal(count(), before, '拒否された操作は成功として記録しない')
}

async function compareRepairs() {
  const prior = { ...scope, year: '2025' }
  const previous = async row => save(staff, page, await form(staff, page, [row], prior))
  await save(admin, config, await form(admin, config, [mode('repair')], prior))
  await previous(initial('repair', '1000000'))
  await register(initial('repair', '1000000'))
  await register(adjust('repair', '200000', '年度比較用補正'))
  sql('UPDATE repairs SET amount_yen=900000,version=4 WHERE id=2')
  sql(`INSERT INTO repairs(facility_id,repaired_on,amount_yen,target_name,reason,content,facility_name,
    department_id_at_event,department_name_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (1,'2026-03-31',600000,'前年度の門','劣化','塗装','公園1',1,'公園課',1,'historical','active',2,'fixture',1)`)
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  const params = { ...compare, dash: '1', q: '公園' }
  const body = (await open(staff, page, params)).body
  const [selected, previousRow, delta] = comparison(body)
  const repair = (await exportRows(body)).find(row => row[5] === 'repair' && row[7] === '0')
  assert.deepEqual(repair.slice(10, 13), ['1200000', '900000', '300000'])
  assert.deepEqual(repair.slice(19, 22), ['1000000', '600000', '400000'])
  assert.deepEqual(repair.slice(26, 29), ['200000', '300000', '-100000'])
  check(/^75(?:\.0)?$/.test(repair[13]) && /^60(?:\.0)?$/.test(repair[22]) && /^15(?:\.0)?$/.test(repair[29]),
    '両年度の率とポイント差は単位・正符号なし')
  check(/1,200,000\D+900,000\D+300,000\D+75/.test(text(selected))
    && /1,000,000\D+600,000\D+400,000\D+60/.test(text(previousRow)), '当時所管で両年度の補正後予算・実績・残額・率を比較')
  check(/\+200,000\D+\+300,000\D+-100,000\D+\+15(?:\.0+)?\s*ポイント/.test(text(delta)), '実績残は10万円減、執行率は15ポイント増')
  const detail = budgetLink(previousRow, 'budget-actuals')
  const conditions = { page: 'budget', domain: 'park', ...params }
  assert.deepEqual(Object.fromEntries(detail.searchParams), { ...conditions, item: 'repair', target: '0', prior: '1' })
  const details = (await open(staff, page, detail.searchParams)).body
  check(details.includes('前年度の門') && !details.includes('計上外の門') && !details.includes('修繕ID 2'),
    '前年度明細には選択年度の計上分も計上外も混ぜない')
  assert.deepEqual(Object.fromEntries(budgetLink(details, 'budget-overview').searchParams), conditions)
  const restricted = (await open(viewer, page, detail.searchParams)).body
  check(!/前年度の門|600,000/.test(restricted) && /1,000,000\D+0\D+1,000,000/.test(text(comparison(restricted)[1])),
    '移管先を閲覧できなければ前年度の集計・明細から除く')
  const settings = await open(admin, config, compare)
  check(settings.status === 200 && !/data-comparison=|年度比較用補正|900,000|600,000/.test(settings.body),
    '比較を直接指定しても管理設定に業務データを出さない')

  sql('UPDATE repairs SET amount_yen=900000,version=2 WHERE repaired_on=\'2026-03-31\'')
  const facility = await staff('budget-csv&domain=facility', exportFields(body))
  check(facility.status === 200 && facility.rawCsv && facility.body.includes('施設,1,公園課,')
    && !facility.body.includes('900000'), '同じ所管の施設領域には公園の予算・実績を含めない')
  const refreshed = (await exportRows(body)).find(row => row[5] === 'repair' && row[7] === '0')
  check(refreshed[20] === '900000' && refreshed[27] === '0', '表示後の前年度実績訂正を出力時に再集計')
  const equal = comparison((await open(staff, page, compare)).body)[2]
  check(/\+200,000\D+0\D+\+200,000\D+-15(?:\.0+)?\s*ポイント/.test(text(equal)), '前年度実績の訂正で実績差ゼロ・率差は負')
  await previous({ ...cancel('repair'), date: '2026-03-31' })
  const unset = comparison((await open(staff, page, compare)).body)
  check(text(unset[1]).includes('未設定') && /—\D+0\D+—\D+—/.test(text(unset[2])),
    '前年度予算の取消後は実績差のみ表示し、残額差も率差も出さない')
}

async function replaceByPaste() {
  const form = { parentElement: { addEventListener() {} }, setAttribute() {} }
  const body = { rows: [], append(row) { this.rows.push(row) }, addEventListener() {} }
  const names = ['action', 'item', 'type', 'amount', 'date', 'reason']
  const elements = {
    'budget-form': form, 'budget-paste': {}, 'budget-check': {}, 'budget-saved': {},
    'budget-notice': { hidden: true }, 'budget-search': { addEventListener() {} },
    'budget-grid': { tBodies: [body], tHead: { rows: [{ cells: names }] } },
    'budget-template': { content: { querySelector() {} } },
  }
  function makeRow() {
    const fields = names.map((field, cellIndex) => ({
      dataset: { field }, value: '', parentElement: { cellIndex }, setAttribute() {}, focus() {},
      selectedOptions: [{ dataset: {} }], options: [], querySelectorAll: () => [],
    }))
    fields[0].value = 'initial'
    return { cells: [{}], sectionRowIndex: 0, amount: fields[3], replaceWith(row) { body.rows[0] = row },
      querySelectorAll: selector => selector === 'button' ? [] : fields }
  }
  let accept = false
  loadAsset('budget.js')({
    history: {}, addEventListener() {}, confirmAction: async () => accept,
    document: { getElementById: id => elements[id], importNode: makeRow },
  })
  body.rows[0].amount.value = '100'
  body.oninput({ target: body.rows[0].amount })
  const paste = () => form.onpaste({ target: elements['budget-paste'], preventDefault() {},
    clipboardData: { getData: () => '当初\t修繕\t全体\t2,000' } })
  await paste()
  check(body.rows[0].amount.value === '100', '置き換えを取り消すと入力額を保持')
  accept = true
  await paste()
  check(body.rows[0].amount.value === '2000', '置き換えを承認すると貼り付けた額を反映')
}

async function saveWithRetry(...responses) {
  const attrs = new Map()
  const editor = {
    dataset: { latest: '/?page=budget-config' }, elements: { key: { value: 'first' } },
    getAttribute: name => attrs.get(name), setAttribute: (name, value) => attrs.set(name, value),
    removeAttribute: name => attrs.delete(name),
  }
  const option = { value: '', dataset: {} }
  const fields = Object.entries({ action: 'item', item: '', mode: '', name: '', active: '1' })
    .map(([field, value], cellIndex) => ({
      dataset: { field }, value, parentElement: { cellIndex }, validity: { valid: true }, setAttribute() {},
    }))
  Object.assign(fields[1], { options: [option], selectedOptions: [option] })
  const row = { cells: [{}], sectionRowIndex: 0, querySelectorAll: selector => selector === 'button' ? [] : fields }
  const body = { rows: [], append(item) { this.rows.push(item) }, addEventListener() {}, querySelectorAll: () => [] }
  const actions = []
  const notice = {
    focus() {}, setAttribute() {}, replaceChildren() {}, append(item) { actions.push(item) },
    set textContent(text) { this.text = text; actions.length = 0 },
  }
  const elements = {
    'budget-form': editor, 'budget-notice': notice, 'budget-check': {}, 'budget-submit': {}, 'budget-title': {},
    'budget-grid': { tBodies: [body], tHead: { rows: [{ cells: fields }] } },
    'budget-template': { content: { querySelector: () => row } },
    'budget-review': { showModal() {}, close() {}, querySelector: () => ({ replaceChildren() {}, append() {} }) },
  }
  const sent = []
  let reloaded = false
  loadAsset('budget.js')({
    history: { replaceState() {} }, location: { reload() { reloaded = true } },
    AbortSignal, FormData: class extends Map { constructor() { super() } }, addEventListener() {},
    document: { getElementById: id => elements[id], importNode: node => node, createElement: () => ({}) },
    fetch: async (_, { body }) => {
      sent.push(body)
      if (sent.length <= responses.length) {
        const status = responses[sent.length - 1]
        if (!status) throw new TypeError()
        const reason = status === 409 ? 'IDEMPOTENCY_CONFLICT' : 'ERROR'
        return Response.json({ reason, message: '要確認', key: 'unused' }, { status })
      }
      return Response.json({ ok: true })
    },
  })
  fields.find(cell => cell.dataset.field === 'name').value = '修繕'
  body.onkeydown({ key: 'Enter', isComposing: false, keyCode: 229, target: fields[3],
    preventDefault() { assert.fail('IME確定で次のセルに移動しない') } })
  editor.onsubmit({ preventDefault() {} })
  const save = elements['budget-submit'].onclick
  const first = save()
  save()
  check(attrs.get('aria-busy') === 'true' && sent.length === 1 && editor.inert, '予算保存の連打では1回だけ送信')
  await first
  for (const status of responses) {
    check(!reloaded && !attrs.has('aria-busy') && editor.inert && editor.elements.key.value === 'first', '未確定の入力と受付番号を保持')
    if (status === 409) {
      check(notice.text.includes('再利用できません') && !notice.text.includes('保存済み') &&
        actions.length === 1 && actions[0].href === editor.dataset.latest,
        '受付済みの場合は比較や再送ではなく登録状況の確認だけを案内')
      return
    }
    if (status === 401 || status === 403) {
      check(actions.some(action => action.textContent === '権限と最新の状態を確認'), '再送時の認証切れは権限確認を案内')
    }
    const retry = actions.find(action => action.textContent === '同じ内容で再送')
    check(retry && notice.text.includes('不明'), '保存結果が不明なら同じ要求だけ再送できる')
    const next = retry.onclick()
    check(attrs.get('aria-busy') === 'true' && sent[0] === sent.at(-1), '予算再送中は同じ内容を保護')
    await next
  }
  check(!attrs.has('aria-busy') && reloaded, '予算保存後は処理中を解除して再読込')
}

try {
  await replaceByPaste()
  await saveWithRetry(0)
  await saveWithRetry(500, 401, 403)
  await saveWithRetry(409)
  await saveWithRetry(502, 409)
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql('DELETE FROM user_department_roles WHERE user_id=1')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql(`INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',1,'fixture'),
    ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO user_department_roles VALUES (2,1,'facility','staff')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.city','facility_type','都市公園'),('park','park.child','facility_type','児童遊園')`)
  for (const domain of ['park', 'facility']) {
    await rejected(staff, `budget&domain=${domain}&department_id=1&year=2026`, undefined, `${domain} 初期無効`)
    const { body } = await admin('domain-settings')
    const enabled = await admin('domain-settings', { csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'),
      action: 'feature', feature: 'budget', domain, enabled: '1', department_id: '0', confirm: '1' })
    check(enabled.status === 303, `${domain} 予算有効化`)
  }
  sql("INSERT INTO color_preferences(user_id,base,park,facility,version) VALUES (1,'warm','forest','blue',1)")
  for (const domain of ['park', 'facility']) {
    const settings = await open(admin, `budget-config&domain=${domain}`)
    check(settings.status === 200 && /<html [^>]*data-theme="warm"/.test(settings.body),
      `${domain} の予算方式は管理設定なので、以前の領域配色ではなく管理者本人の基本テーマを使う`)
  }
  check((await staff('budget-settings')).status === 403, '職員は追加許可を管理できない')
  check((await open(staff, config)).status === 403, '職員は設定画面を開けない')
  check([403, 404].includes((await open(admin)).status), '管理専任者は業務画面を開けない')
  const electricity = initial('electricity', '1000000')
  const water = initial('water', '0')
  await rejected(staff, page, await input(electricity), '方式未選択', [422])
  await rejected(staff, page, await input(mode('electricity')), '業務画面で方式設定不可', [403, 422])
  await configure(mode('electricity'))
  await configure(mode('water'))
  await configure(mode('repair'))
  await rejected(admin, config, await setup(electricity), '管理画面で当初登録不可', [403, 422])
  await rejected(staff, page, await input(electricity, water), '一括許可が必要')
  const first = await input(electricity)
  const stale = await input(water)
  await rejected(staff, page, { ...first, csrf: '' }, 'CSRF 拒否', [403])
  await save(staff, page, first)
  await save(staff, page, first)
  await rejected(staff, page, { ...first, rows: stale.rows }, '同じキーで内容変更', [409])
  await rejected(staff, page, stale, '古い版で上書き不可', [409])
  sql(`UPDATE budget_receipts SET created_at='2000-01-01T00:00:00+09:00' WHERE idempotency_key='${first.key}'`)
  check((await staff(page, first)).error === 'IDEMPOTENCY_CONFLICT', '単件予算の期限後は再送拒否')
  await register(adjust('electricity', '200000', '追加配分'))
  await register(adjust('electricity', '-50000', '節電分', '2027-03-31'))
  const ledger = (await open(viewer)).body
  check(summary(ledger, 'electricity').includes('1,150,000') && ['1,000,000', '200,000', '50,000', '追加配分', '節電分']
    .every(value => ledger.includes(value)), '閲覧者が当初・増減・変更後を照合')
  const privateData = /1,?150,?000|追加配分|節電分/
  check(!privateData.test((await open(admin, config)).body), '設定画面には金額・履歴を出さない')
  await rejected(viewer, page, { ...await input(water), csrf: hidden(ledger, 'csrf') }, '閲覧者の直接登録')
  await rejected(staff, page, await input(adjust('water', '1', '未設定')), '未設定の増額', [422])
  await rejected(staff, page, await input(adjust('electricity', '-1150001', '過大')), '変更後が負になる減額', [422])
  await rejected(staff, page, await input(adjust('electricity', '1', '翌年度', '2027-04-01')), '年度境界', [422])
  await grant('grant', '1')
  const repair = initial('repair', '100')
  const error = await rejected(staff, page, await input(water, initial('repair', '-1')), '不正な後続行', [422])
  check(JSON.parse(error).field === 'rows.1.amount' && sql('SELECT count(*) FROM budgets') === '1', 'セル位置と全件取消')
  const multiple = await input(water, repair)
  await save(staff, page, multiple)
  sql(`UPDATE budget_receipts SET created_at='2000-01-01T00:00:00+09:00' WHERE idempotency_key='${multiple.key}'`)
  await save(staff, page, multiple)
  await rejected(staff, page, await input(cancel('water')), '一括許可だけでは取消不可')
  await rejected(admin, config, await setup(mode('water', 'by_type')), '0 円でも方式変更不可', [409, 422])
  await register(adjust('water', '1', 'ゼロから増額'))
  check(!/未設定/.test(await current('water')), '0 円からの増額が有効')

  sql(`INSERT INTO repairs(facility_id,repaired_on,amount_yen,target_name,reason,content,facility_name,
    department_id_at_event,department_name_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (1,'2026-04-01',30,'門','劣化','塗装','公園1',1,'公園課',1,'historical','active',2,'fixture',1),
    (2,'2027-03-31',20,'柵','破損','交換','公園2',1,'公園課',1,'historical','active',2,'fixture',1)`)
  check(/100\D+50\D+50\D+50/.test(await current('repair')), '修繕予算100・実績50・残50・率50')
  const lumpPart = text(comparison((await open(staff, page, compare)).body, 'repair:-1')[0])
  check(!lumpPart.includes('未設定') && /—\s+50\s+—/.test(lumpPart), '一括管理の種別不明の内数に予算未設定を表示しない')
  const earliest = await open(staff, page, { ...compare, year: '1000' })
  check(earliest.status === 200 && !earliest.body.includes('前年度と比較') && !earliest.body.includes('data-comparison='),
    '最小年度では範囲外の前年度を参照しない')
  sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
    VALUES (2,1,1,2026,'correct'),(2,1,2,2025,'cancel')`)
  const repairs = (await open(staff, page, { ...scope, item: 'repair', target: '-1' })).body
  check(repairs.includes('対象明細 2件') && repairs.includes('selected_repair=1#results')
    && !repairs.includes('selected_repair=2'), '当時種別不明の明細から該当施設・年度の許可がある修繕だけ訂正へ')
  sql(`INSERT INTO repairs(facility_id,repaired_on,amount_yen,target_name,reason,content,facility_name,
    department_id_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (1,'2026-05-02',777,'計上外の門','劣化','塗装','公園1',NULL,0,'unknown','active',2,'fixture',1)`)
  const separated = (await open(staff, page, { ...scope, item: 'repair', target: '0' })).body
  const [included, excluded] = separated.split('計上外（当時所管不明） 1件')
  check(included.includes('対象明細 2件') && !included.includes('計上外の門') && excluded?.includes('計上外の門'),
    '所管不明の修繕は同じ年度の全体明細から計上外として別掲')
  sql('UPDATE repairs SET amount_yen=15,version=2 WHERE id=2')
  check(/100\D+45\D+55/.test(await current('repair')), '訂正で残55')
  sql("UPDATE repairs SET record_status='void',voided_at='fixture',void_reason='重複',version=2 WHERE id=1")
  check(/100\D+15\D+85/.test(await current('repair')), '取消で残85')
  sql('UPDATE repairs SET amount_yen=61,version=3 WHERE id=2')
  check(!/注意|超過/.test(await current('repair')), '修繕は61%で注意なし')
  sql(`INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,created_by,created_at)
    VALUES (1,'electricity','管理者','2026-04-01',2,'fixture')`)
  sql(`INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at)
    VALUES (1,'2026-04','2026-04-10',1,2,'fixture')`)
  sql(`INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,usage_state,usage_amount,
    amount_yen,manager,facility_name,department_id_at_event,department_name_at_event,type_unset_at_event,snapshot_source,
    created_by,created_at,record_status) VALUES (1,'electricity',1,'2026-04','2026-04-10','measured','1',6000,
    '管理者','公園1',1,'公園課',1,'historical',2,'fixture','active')`)
  await register(adjust('electricity', '-1140000', '年度末調整', '2027-03-31'))
  for (const [amount, warning] of [[6000, ''], [6001, '注意'], [10000, '注意'], [10001, '超過']]) {
    sql(`UPDATE utility_records SET amount_yen=${amount}`)
    const row = await current('electricity')
    check(row.includes(amount.toLocaleString('ja-JP')) && (row.match(/注意|超過/)?.[0] ?? '') === warning, `電気 ${amount} ${warning}`)
  }
  const powerParams = { ...scope, item: 'electricity', target: '0', alert: 'over', dash: '1', q: '公園' }
  const power = (await open(staff, page, powerParams)).body
  const over = (await open(staff, page, { ...powerParams, compare: '1' })).body
  check(comparison(over, 'electricity:0').length === 3 && !over.includes('data-comparison="repair:'),
    '選択年度だけが超過でも前年度と比較し、超過していない費目は除く')
  check(power.includes('対象明細 1件') && power.includes('contract_key=1#billing') && !power.includes('data-budget-row="repair:'),
    '超過費目から対象の契約へ')
  const close = new URL(power.match(/href="([^"]+)#budget-overview">明細を閉じる/)?.[1].replaceAll('&amp;', '&'), 'http://localhost')
  check(['year', 'department_id', 'alert', 'dash', 'q'].every(key => close.searchParams.get(key) === powerParams[key])
    && !close.searchParams.has('item') && !close.searchParams.has('target'), '明細を閉じても絞り込み・年度・所管・復帰条件を保つ')
  sql('UPDATE utility_records SET amount_yen=6001')
  const corrected = (await open(staff, page, powerParams)).body
  check(corrected.includes('現在は絞り込み条件に該当しません') && corrected.includes('実績額 6,001円')
    && !corrected.includes('data-budget-row="electricity:0"'), '訂正後に超過が解消しても選択した明細を再集計')
  check(summary((await open(staff, page, { ...scope, alert: 'watch' })).body, 'electricity').includes('注意'), '注意へ移動')
  sql('UPDATE utility_records SET amount_yen=10001')
  const readOnly = (await open(viewer, page, powerParams)).body
  check(readOnly.includes('対象明細 1件') && !readOnly.includes('contract_key=1#billing'), '閲覧者に光熱費の訂正リンクなし')
  const invalid = (await open(staff, page, { ...powerParams, target: '0x' })).body
  check(invalid.includes('指定の実績明細は表示できません') && !invalid.includes('contract_key=1#billing'), '不正な種別は全体に広げない')
  await register(adjust('electricity', '-10000', '残額ゼロ', '2027-03-31'))
  const zero = await current('electricity')
  check(zero.includes('超過') && !/\d\s*[%％]/.test(zero), '0円予算では率なし・超過')
  const zeroPage = (await open(staff, page, { ...scope, alert: 'zero' })).body
  check(summary(zeroPage, 'electricity').includes('超過') && !zeroPage.includes('data-budget-row="electricity:-1"'),
    '0円かつ超過の全体を抽出し、一括管理の内数を除く')
  const noMatch = await open(staff, page, { ...compare, kind: '-1', alert: 'zero' })
  const reset = noMatch.body.match(/href="([^"]+)">すべて表示<\/a>/)[1].replaceAll('&amp;', '&')
  assert.deepEqual(Object.fromEntries(new URL(reset, 'http://localhost').searchParams),
    { page: 'budget', domain: 'park', ...compare }, 'すべて表示は種別・警告を解除し年度比較を保つ')
  check(noMatch.status === 200 && !noMatch.body.includes('data-comparison=')
    && ![noMatch.body, zeroPage].some(body => body.includes('id="budget-export"')), '該当なし・比較なしでは出力不可')
  const zeroComparison = (await open(staff, page, { ...compare, kind: '0', alert: 'zero' })).body
  const zeroRows = await exportRows(zeroComparison, '0', 'zero')
  assert.deepEqual(zeroRows.map(row => [row[5], ...row.slice(10, 15)]), [['electricity', '0', '10001', '-10001', '', '超過']])
  await grant('cancel', '1')
  await register(cancel('electricity'))
  const unset = await current('electricity')
  check(unset.includes('10,001') && !/超過|注意|\d\s*[%％]|[-−]10,001/.test(unset), '取消後も実績だけ残る')
  await rejected(staff, page, await input(adjust('electricity', '1', '取消後')), '取消後の増額', [422])
  await register(cancel('repair'))
  await configure(mode('repair', 'by_type'))
  const city = initial('repair', '5000000', '1')
  const child = initial('repair', '3000000', '2')
  await rejected(staff, page, await input(city, repair), '種別と一括の混在', [422])
  const priorGrant = await input(city, child)
  await grant('grant', '0')
  await rejected(staff, page, priorGrant, '一括許可を保存時に再検査', [403, 409])
  await rejected(staff, page, await input(city, child), '取消許可だけでは一括不可')
  await grant('grant', '1')
  await rejected(staff, page, priorGrant, '再付与しても旧版は失効', [409])
  await register(city, child)
  const missing = (await open(staff, page, { ...scope, alert: 'unset', item: 'repair', target: '-1' })).body
  check(missing.includes('data-budget-row="repair:-1"') && !missing.includes('data-budget-row="repair:0"')
    && missing.includes('対象明細 1件') && missing.includes('全体 1件 ／ 内訳 1件'), '未設定の費目と内訳を別に数える')
  const cityDetails = (await open(staff, page, { ...scope, item: 'repair', target: '1' })).body
  check(cityDetails.includes('対象明細 0件') && !cityDetails.includes('修繕ID 2'), '予算だけある種別に当時種別不明の明細を混ぜない')
  const byType = (await open()).body
  const typed = (await open(staff, page, compare)).body
  check(text(comparison(typed, 'repair:-1')[0]).includes('未配分') && text(comparison(typed, 'repair:1')[1]).includes('比較不可'),
    '種別別では未配分を区別し、前年度と管理方式の違う内訳を比較しない')
  check(summary(byType, 'repair').includes('8,000,000') && summary(byType, 'repair', 1).includes('5,000,000')
    && summary(byType, 'repair', 2).includes('3,000,000'), '種別内訳の合計だけを使用')
  await checkTypedExport()
  sql('UPDATE master_items SET active=0,version=version+1 WHERE id=1')
  await register({ ...adjust('repair', '500', '旧種別への補正'), type: '1' })
  check(summary((await open()).body, 'repair', 1).includes('5,000,500'), '種別無効化後も既存の配分を補正')
  check((await open()).body.includes('都市公園（ID 1）</td>'), '変更履歴に当時名と種別IDを併記')
  await register(cancel('repair', '1'))
  await rejected(admin, config, await setup(mode('repair')), '一部取消だけでは方式変更不可', [409, 422])
  await register(cancel('repair', '2'))
  await configure(mode('repair'))
  await register(initial('repair', '8000000'))
  check((await current('repair')).includes('8,000,000'), '全取消後に一括へ切替、旧額を加えない')

  const disable = (item, name) => ({ action: 'item', item, name, active: '0' })
  const off = [disable('repair', '修繕費'), disable('electricity', '電気料金'), disable('water', '水道料金')]
  await rejected(admin, config, await form(admin, config, off), '最後の有効費目は無効にできない', [422])
  const item = { action: 'item', item: '', name: '委託予算', active: '1' }
  await configure(item)
  const custom = (await open(admin, config)).body.match(/data-budget-item="(custom[^"]+)"/)?.[1]
  assert.ok(custom)
  await rejected(admin, config, await setup(item), '年度内同名禁止', [422])
  await configure(mode(custom))
  const pending = await input(initial(custom, '12345'))
  await configure({ ...item, item: custom, name: '清掃予算' })
  await rejected(staff, page, pending, '費目変更後に旧版拒否', [409])
  await configure({ ...item, item: custom, name: '清掃予算', active: '0' })
  const audit = JSON.parse(sql("SELECT details FROM audit_events WHERE action='budget.item' ORDER BY id DESC LIMIT 1"))
  check(audit.before.name === '清掃予算' && audit.before.active && audit.after.name === '清掃予算' && !audit.after.active,
    '年度費目の変更前後を監査で照合')
  await rejected(staff, page, await input(initial(custom, '12345')), '無効費目への新規登録', [404, 422])
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql('INSERT INTO memberships VALUES (2,2,1)')
  sql("INSERT INTO user_department_roles VALUES (2,2,'park','staff')")
  for (const [route, params] of [[page, { ...scope, year: '2025' }], [page, { ...scope, department_id: '2' }],
    ['budget&domain=facility', scope]]) {
    const other = await open(staff, route, params)
    check(other.status === 200 && !privateData.test(other.body) && !/8,000,000|10,001/.test(other.body)
      && (params.year !== '2025' || !other.body.includes('清掃予算')), `${route} ${JSON.stringify(params)} の範囲分離`)
  }
  const retry = await input(cancel('repair'))
  await save(staff, page, retry)
  await grant('cancel', '0')
  await rejected(staff, page, retry, '成功済み再送でも取消許可を再検査')
  await grant('cancel', '1')
  sql(`INSERT INTO repairs(facility_id,repaired_on,amount_yen,target_name,reason,content,facility_name,
    department_id_at_event,department_name_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (1,'2024-05-01',400,'門','劣化','塗装','公園1',1,'公園課',1,'historical','active',2,'fixture',1)`)
  const noMode = await staff(csvRoute, { ...exportFields((await open(staff, page, compare)).body), year: '2024', kind: '-1' })
  check(noMode.status === 200 && noMode.body.includes('方式未設定,,400,') && !noMode.body.includes('一括管理'),
    '方式未設定の当時種別不明を一括管理と表示しない')
  await compareRepairs()
  await checkExportAccess()
  sql("INSERT INTO feature_limits VALUES ('park','budget',1)")
  await rejected(staff, page, first, '部署停止後の再送を拒否')
  check([403, 404].includes((await open()).status), '部署停止後の照会を拒否')
  console.log(`budget: ${checks} 件検証`)
} finally {
  await app.dispose()
}
