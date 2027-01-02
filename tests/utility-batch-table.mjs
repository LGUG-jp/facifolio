// 架空の表と応答で入力・選択・送信範囲を照合する。実際のキー操作や描画は画面で確認する。
import assert from 'node:assert/strict'
import { loadAsset } from './asset-vm.mjs'

let focused
function element(textContent = '') {
  return {
    textContent, value: '', checked: false, dataset: {}, children: [],
    append(...items) { this.children.push(...items) },
    replaceChildren(...items) { this.children = items },
    focus() { focused = this },
    closest() { return null },
    setAttribute(name, value) { this[name] = value },
    removeAttribute(name) { delete this[name] },
    after(node) { this.inline = node },
    remove() { this.removed = true },
  }
}
const controls = new Map()
function get(id) {
  if (!controls.has(id)) controls.set(id, element())
  return controls.get(id)
}
const form = get('utility-batch')
form.elements = { key: { value: 'first' } }
form.dataset.unit = 'm³'
get('bulk').options = ['', 'measured', 'unknown', 'no_bill'].map((value, index) =>
  ({ value, textContent: ['選択', '実測', '使用量不明', '請求なし'][index] }))
const review = get('review')
review.showModal = () => { review.open = true }
review.close = () => { review.open = false }
const rows = Array.from({ length: 11 }, (_, i) => {
  const id = String(i + 1)
  const fields = ['usage_state', 'usage_amount', 'amount_yen']
  if (i === 0) fields.push('source', 'department_name_at_event', 'confirmation_reference')
  const select = i === 10 ? null : element()
  const inputs = select ? fields.map(field => {
    const input = element()
    input.dataset.field = field
    return input
  }) : []
  const copy = element()
  const refs = { a: element(`${i < 3 ? '東' : '西'}広場 契約 ID ${id}${i ? '' : ' Ａがす'}`), '[data-reading]': element('2026-03-01'),
    '[data-snapshot]': element('緑地課 ／ 広場'), '[data-evidence]': i ? null : element(), 'input[type=checkbox]': select, button: copy }
  return { dataset: { contractKey: id, facilityId: '12', facilityVersion: '4', version: '2', estimateRevision: 'h' + id, grant: 'g1' },
    cells: Array.from({ length: 8 }, () => element()), select, copy, inputs,
    addEventListener(name, handler) { this[name] = handler },
    querySelectorAll: () => inputs, querySelector: selector => refs[selector] }
})
get('editor').querySelector = () => ({
  addEventListener() {},
  querySelector: () => ({ rows: [{ cells: [{}] }] }),
})
get('editor').querySelectorAll = () => rows
let accept = false
const narrow = get('narrow')
narrow.addEventListener = (name, handler) => { narrow[name] = handler }
let confirmations = 0
let leave
const requests = []
const replies = []
loadAsset('utility-batch.js')({
  ResizeObserver: class { observe() {} },
  document: { getElementById: get, createElement: () => element() },
  window: { addEventListener(type, handler) { if (type === 'beforeunload') leave = handler } },
  FormData: class extends Map { constructor(form) { super([['key', form.elements.key.value]]) } },
  AbortSignal, confirmAction() { confirmations++; return accept },
  async fetch(url, { body }) {
    requests.push(Object.fromEntries(body))
    const response = replies.shift()
    if (!response) throw new Error('応答なし')
    return { ok: !response.message, status: response.status ?? 200, json: async () => response }
  },
})
const click = id => get(id).onclick()
const proceed = () => click('proceed')
const paste = (input, text) => input.onpaste({ clipboardData: { getData: () => text }, preventDefault() {} })
const submitted = () => JSON.parse(requests.at(-1).rows)
let checks = 0
function check(condition) { assert.ok(condition); checks++ }
narrow.value = 'aｶﾞｽ'
await narrow.oninput({})
check(!rows[0].hidden && rows.slice(1).every(row => row.hidden))
narrow.value = ''
await narrow.oninput({})
rows[0].select.checked = true
narrow.compositionstart()
narrow.value = 'ひ'
await narrow.oninput({ isComposing: true })
check(rows.every(row => !row.hidden) && !confirmations)
narrow.value = '東'
await narrow.compositionend({ data: '東' })
check(rows.filter(row => !row.hidden).length === 3 && !confirmations)
narrow.compositionstart()
narrow.value = 'に'
await narrow.oninput({})
await narrow.compositionend({ data: '' })
check(narrow.value === '東' && !confirmations)
narrow.compositionstart()
narrow.value = '西'
const decision = narrow.compositionend({ data: '西' })
await narrow.oninput({})
await decision
check(confirmations === 1 && narrow.value === '東' && !rows[0].hidden && rows[0].select.checked)
let blocked = false
narrow.onkeydown({ key: 'Enter', preventDefault() { blocked = true } })
check(blocked)
narrow.value = ''
await narrow.oninput({})
click('all')
let warned = false
leave({ preventDefault() { warned = true } })
check(warned)
narrow.value = '東'
await narrow.oninput({})
check(!narrow.value && rows.every(row => !row.hidden))
accept = true
narrow.compositionstart()
narrow.value = '東'
const retryFilter = narrow.compositionend({ data: '東' })
await narrow.oninput({})
await retryFilter
check(confirmations === 3)
check(get('counts').textContent.includes('表示中 3件・非表示 7件') && get('preview').textContent.includes('3件'))
check(get('selection-summary').textContent.includes('表示中 3件・非表示 7件'))
get('bulk').value = 'unknown'
click('apply')
check(rows.filter(row => row.inputs[0]?.value === 'unknown').length === 3)
get('include').checked = true
get('include').onchange()
check(get('preview').textContent.includes('10件'))
click('apply')
check(review.open && get('review-title').textContent.includes('7件') && get('summary').children.length === 10)
proceed()
check(get('preview').textContent.includes('3件'))
check(!get('include').checked && rows[9].inputs[0].value === 'unknown')
const [first, second, third] = rows
paste(first.inputs[0], '実測\t0.00\t0\r\n請求なし\t\t\r\n')
check(review.open && get('breakdown').textContent.includes('上書き 2件'))
click('revise')
check(first.inputs[0].value === 'unknown')
paste(first.inputs[0], '実測\t0.00\t0\r\n請求なし\t\t\r\n')
proceed()
check(second.inputs[0].value === 'no_bill' && first.inputs[1].value === '0.00')
first.inputs[1].onkeydown({ key: 'Enter', preventDefault() {} })
check(focused === second.inputs[1])
first.inputs[3].value = 'confirmed'
first.inputs[3].onchange()
first.inputs[4].value = '旧所管'
first.inputs[5].value = '資料1'
first.copy.onclick()
proceed()
check(third.inputs[2].value === '0' && rows[3].inputs[2].value === '')
replies.push({ status: 422, key: 'retry', message: '確認してください', latest: { errors: [
  { line: 2, field: 'usage_amount', reason: 'VALIDATION_ERROR', message: '使用量を修正' },
  { line: 3, field: 'reading_date', reason: 'VERSION_CONFLICT', message: '検針日変更',
    latest: { reading_date: '2026-03-02', version: 3, estimate_revision: 'h3' } },
] } })
const notice = get('notice')
const preview = click('preview')
check(notice.role === 'status' && notice.className === 'ff-progress' && notice.children[0].includes('確認中'))
await preview
check(submitted().length === 3 && submitted()[0].grant_revision === 'g1' && submitted()[0].department_name_at_event === '旧所管')
assert.deepEqual(submitted()[1], { contract_key: '2', facility_id: '12', facility_version: '4', version: '2', reading_date: '2026-03-01',
  estimate_revision: 'h2', source: 'historical', usage_state: 'measured', usage_amount: '0.00', amount_yen: '0' })
check(focused === notice && notice.children[0].includes('その他の未保存 1件'))
check(notice.role === 'alert' && notice.className === 'alert')
check(second.inputs[1]['aria-describedby'] === second.inputs[1].inline.id)
await click('errors')
check(rows.filter(row => !row.hidden).length === 2)
paste(second.inputs[0], '対象外')
check(focused === get('operation-error') && notice.children[0].includes('その他の未保存 1件'))
const jump = notice.children[1].children[0]
check(jump.textContent.includes('2行目 使用量') && jump.href === '#' + second.inputs[1].id)
jump.onclick({ preventDefault() {} })
check(focused === second.inputs[1])
second.inputs[1].value = 'あ'
second.oninput({ target: second.inputs[1], isComposing: true })
check(second.inputs[1]['aria-invalid'] === 'true')
second.inputs[1].value = '0.00'
second.compositionend({ target: second.inputs[1], data: '' })
second.oninput({ target: second.inputs[1] })
check(second.inputs[1]['aria-invalid'] === 'true' && !second.inputs[1].inline.removed)
second.inputs[1].value = '12.30'
second.compositionend({ target: second.inputs[1], data: '12.30' })
check(!second.inputs[1]['aria-invalid'] && second.inputs[1].inline.removed && third.querySelector('[data-reading]')['aria-invalid'] === 'true')
notice.children[2].children.at(-1).onclick()
check(!third.querySelector('[data-reading]')['aria-invalid'])
replies.push({ checked: 3 })
await click('preview')
check(requests.at(-1).key === 'retry' && submitted().length === 3 && submitted()[2].version === '3' && submitted()[2].reading_date === '2026-03-02')
check(review.open && get('summary').children[0].textContent.includes('資料1') && get('summary').children[1].textContent.includes('12.30 m³'))
check(focused === get('preview'))
click('revise')
check(!review.open && second.inputs[1].value === '12.30' && get('preview').textContent.includes('3件'))
replies.push({ checked: 3 })
await click('preview')
check(submitted().map(row => row.contract_key).join() === '1,2,3')
replies.push({ status: 422, key: 'next', message: '登録済み', latest: { errors: [
  { line: 2, field: 'contract_key', reason: 'BUSINESS_DUPLICATE', message: '先行登録' },
] } })
await Promise.all([proceed(), proceed()])
check(requests.length === 4 && requests.at(-1).action === 'save')
await notice.children[1].children.at(-1).onclick()
replies.push({ checked: 2 })
await click('preview')
check(submitted().map(row => row.contract_key).join() === '1,3' && requests.at(-1).key === 'next')
replies.push({ status: 500, message: '障害', key: 'unused' })
const saving = proceed()
check(notice.role === 'status' && notice.className === 'ff-progress' && notice.children[0].includes('登録中'))
await saving
check(get('editor').inert && notice.children[0].includes('保存結果がわかりません'))
check(notice.role === 'alert' && notice.className === 'alert')
const original = requests.at(-1)
for (const status of [401, 403]) {
  replies.push({ status, message: '再認証', key: 'unused' })
  await notice.children.at(-1).onclick()
  assert.deepEqual(requests.at(-1), original)
  check(get('editor').inert && !get('reauth').hidden && form.elements.key.value === 'next')
}
replies.push({ status: 409, message: '再確認', latest: { unsaved: true }, key: 'renewed' })
await notice.children.at(-1).onclick()
check(!get('editor').inert && first.inputs[1].value === '0.00' && form.elements.key.value === 'renewed')
first.inputs[2].value = '　 '
replies.push({ checked: 2 })
await click('preview')
check(requests.at(-1).key === 'renewed' && submitted()[0].amount_yen === '' && get('summary').children[0].textContent.includes('未入力'))
await proceed()
replies.push({ saved: 2, key: 'new' })
await notice.children.at(-1).onclick()
assert.deepEqual(requests.at(-1), requests.at(-2))
check(!get('editor').inert && form.elements.key.value === 'new' && first.cells[0].textContent === '登録済み')
check(notice.role === 'status' && notice.className === 'success' && notice.children[0].includes('保存済み 2件'))
check(first.cells[5].textContent === '未入力')
check(second.inputs[1].value === '12.30' && !second.select.checked && rows[9].select.checked)
notice.children.at(-1).onclick()
check(rows.filter(row => !row.hidden).length === 8 && first.hidden && !rows[9].hidden)
click('show')
paste(rows[9].inputs[1], '1\n2')
check(notice.children[0].includes('2行目') && rows[9].inputs[1].value === '')
click('none')
rows[9].select.checked = true
replies.push({ checked: 1 }, { status: 409, reason: 'IDEMPOTENCY_CONFLICT', message: '受付済み', key: 'unused' })
await click('preview')
await proceed()
check(get('editor').inert && form.elements.key.value === 'new' && notice.children[0].includes('登録状況'))
check(!notice.children[0].includes('保存済み') && !notice.children.some(item => item.onclick))
console.log(`utility-batch-table: ${checks} 件検証`)
