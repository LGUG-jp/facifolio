// ブラウザ固有の動作を除き、実際の点検表スクリプトに架空の入力欄と応答を渡す。
import { loadAsset } from './asset-vm.mjs'
import assert from 'node:assert/strict'

const controls = new Map()
const field = (id, value = '') => {
  const control = {
    id, value, checked: false, hidden: false, children: [],
    setAttribute(key, value) { this[key] = value },
    removeAttribute(key) { delete this[key] },
    focus() { this.focused = true },
    scrollIntoView(options) { this.scroll = options },
    closest() { return null },
    after(node) { this.detail = node },
    remove() { this.removed = true },
    hasChildNodes() { return this.children.some(node => !node.removed) || Boolean(this.textContent) },
    append(...nodes) { this.children.push(...nodes) },
    replaceChildren(...nodes) { this.children = nodes; this.textContent = nodes.join('') },
  }
  controls.set(id, control)
  return control
}
const form = field('inspection')
form.addEventListener = (name, handler) => { form[name] = handler }
const byId = id => controls.get(id)
const rows = Array.from({ length: 10 }, (_, index) => {
  const id = String(index + 1)
  field('previous-' + id).dataset = {}
  field('source-label-' + id)
  const row = {
    sectionRowIndex: index,
    dataset: { target: id, label: (index < 3 ? '東' : '西') + id, group: 'play', type: '遊具', revision: '1-1-0' },
  }
  field('candidate-' + id).dataset = { history: JSON.stringify([{ effective_from: '2026-04-01', name: '遊具' }]) }
  for (const key of ['select', 'minutes', 'result', 'finding', 'action', 'evidence', 'unknown', 'estimated',
    'confirmed', 'reference', 'confirmation_reference', 'department_name_at_event', 'type_name_at_event']) {
    const input = field(key + '-' + id)
    const wrapper = {}
    input.closest = selector => selector === 'label' ? wrapper : selector === 'tr' ? row : null
  }
  return row
})
for (const id of ['no-targets', 'review', 'preview', 'counts', 'include', 'errors', 'narrow', 'show', 'all', 'bulk', 'apply',
  'notice', 'input-errors', 'person', 'type', 'revise', 'again', 'save', 'progress', 'include-label', 'guide', 'help', 'dismiss',
  'confirm-selection', 'confirm-title', 'confirm-details', 'proceed', 'include-text']) field(id)
const narrow = byId('narrow')
narrow.addEventListener = (name, handler) => { narrow[name] = handler }
field('filter', 'play')
field('targets').dataset = { departments: JSON.stringify([{ effective_from: '2026-03-01', name: '旧公園課' }]) }
field('inspected_on', '2026-03-31')
form.dataset = { actor: '1' }
form.elements = { key: field('key'), csrf: field('csrf', 'before'), id: field('id', '2'), department_id: field('department_id', '3') }
form.querySelectorAll = query => query === 'tr[data-target]' ? rows
  : query === 'input:invalid, select:invalid' && !byId('inspected_on').value ? [byId('inspected_on')]
  : query.includes('#targets label') && query.includes('#targets input') ? [byId('minutes-1'), byId('preview')] : []
let checks = 0
function check(value) {
  assert.ok(value)
  checks++
}
const confirmations = []
let accept = true
const decisions = []
let sends = 0
const context = {
  window: { addEventListener() {} },
  document: { getElementById: byId, createElement: tag => field(tag) },
  async confirmAction(title, text) { confirmations.push(title + text); return accept },
  FormData: class extends URLSearchParams {
    constructor(source) { super(Object.fromEntries(Object.entries(source.elements).map(([name, input]) => [name, input.value]))) }
  },
  URLSearchParams, AbortSignal,
}
const dialog = byId('confirm-selection')
dialog.showModal = () => {
  confirmations.push(byId('confirm-title').textContent + byId('confirm-details').textContent)
  queueMicrotask(() => {
    if (decisions.shift() ?? accept) dialog.returnValue = 'proceed'
    dialog.onclose()
  })
}
const table = loadAsset('inspections.js', {
  functions: ['operationRows', 'payload', 'preview', 'failedRequest', 'showAll', 'confirmationRows', 'request'],
})(context)
byId('filter').value = 'other'
byId('filter').onchange()
check(!byId('no-targets').hidden && byId('all').disabled)
byId('filter').value = 'play'
byId('filter').onchange()
check(byId('no-targets').hidden && !byId('all').disabled)
rows[0].dataset.label += ' Ａぶらんこ'
narrow.value = 'aﾌﾞﾗﾝｺ'
await narrow.oninput({})
check(!rows[0].hidden && rows.slice(1).every(row => row.hidden))
narrow.value = ''
await narrow.oninput({})
byId('finding-1').value = '塗装の剥がれ'
narrow.compositionstart()
narrow.value = 'ひ'
await narrow.oninput({ isComposing: true })
check(rows.every(row => !row.hidden) && !confirmations.length)
narrow.value = '東'
await narrow.compositionend({ data: '東' })
check(rows.filter(row => !row.hidden).length === 3 && !confirmations.length)
narrow.compositionstart()
narrow.value = 'に'
await narrow.oninput({})
await narrow.compositionend({ data: '' })
check(narrow.value === '東' && !confirmations.length)
accept = false
narrow.compositionstart()
narrow.value = '西'
const decision = narrow.compositionend({ data: '西' })
await narrow.oninput({})
await decision
check(confirmations.length === 1 && narrow.value === '東' && !rows[0].hidden && byId('finding-1').value === '塗装の剥がれ')
let blocked = false
narrow.onkeydown({ key: 'Enter', preventDefault() { blocked = true } })
check(blocked)
narrow.value = ''
await narrow.oninput({})
byId('all').onclick()
accept = false
byId('narrow').value = '東'
byId('minutes-1').value = '10'
byId('minutes-2').value = '25'
await form.onclick({ target: { matches: selector => selector === '.copy', closest: () => rows[0] } })
check(byId('minutes-2').value === '25' && confirmations.at(-1).includes('東1') && confirmations.at(-1).includes('東2'))
let prevented = false
const paste = form.onpaste({ target: byId('minutes-1'), clipboardData: { getData: () => '30\n40' }, preventDefault() { prevented = true } })
check(prevented)
await paste
check(byId('minutes-1').value === '10' && byId('minutes-2').value === '25' && byId('select-2').checked)
byId('minutes-1').value = byId('minutes-2').value = ''
await narrow.oninput({})
check(byId('narrow').value === '')
check(rows.filter(row => !row.hidden).length === 10)
accept = true
byId('narrow').value = '東'
await narrow.oninput({})
byId('bulk').value = 'normal'
await byId('apply').onclick()
check(rows.filter(row => byId('result-' + row.dataset.target).value).length === 3)
check(byId('finding-1').value === '塗装の剥がれ')
check(confirmations.some(text => text.includes('指摘と対応')))
byId('include').checked = true
await byId('apply').onclick()
check(confirmations.some(text => text.includes('非表示の選択 7件')))
check(byId('include').checked === false)
check(rows.filter(row => byId('result-' + row.dataset.target).value).length === 10)
accept = false
byId('bulk').value = 'observe'
byId('include').checked = true
await byId('apply').onclick()
check(!byId('include').checked && rows.every(row => byId('result-' + row.dataset.target).value === 'normal'))
accept = true
byId('include').checked = true
decisions.push(true, false)
await byId('apply').onclick()
check(!byId('include').checked && rows.every(row => byId('result-' + row.dataset.target).value === 'normal'))
const list = await table.operationRows()
check(!byId('evidence-1').hidden && byId('candidate-1').textContent.includes('履歴を適用：旧公園課')
  && byId('candidate-1').textContent.includes('推定候補：遊具') && byId('department_name_at_event-1').disabled)
byId('confirmed-1').checked = true
byId('department_name_at_event-1').value = '緑地係'
byId('type_name_at_event-1').value = '旧器具'
byId('confirmation_reference-1').value = '控え01'
byId('estimated-2').checked = true
byId('unknown-3').checked = true
byId('unknown-4').checked = true
byId('inspected_on').value = '2026-04-01'
byId('inspected_on').oninput()
check(byId('evidence-1').hidden && byId('candidate-1').textContent.includes('履歴を適用') &&
  !JSON.parse(table.payload(list).get('rows'))[0].confirmation_reference)
byId('inspected_on').value = '2026-03-31'
byId('inspected_on').oninput()
const body = table.payload(list)
const outgoing = JSON.parse(body.get('rows'))
check(outgoing.map(row => row.source).join() === 'confirmed,estimated,unknown' &&
  outgoing[0].confirmation_reference === '控え01' && !outgoing[0].department_name_at_event && !outgoing[1].confirmation_reference)
const summary = field('summary')
field('playground-2', '5')
byId('review').showModal = () => {}
for (const row of list) byId('result-' + row.dataset.target).selectedOptions = [{ textContent: '異常なし' }]
table.preview(list, body, {
  park: '新公園名', department: '公園課', type: '新種別名', inspector: '新点検者名',
  targets: Object.fromEntries(list.map((row, i) => [row.dataset.target, { label: '新設備名', type: '新遊具種別名',
    snapshot: { ...outgoing[i], department_name_at_event: '旧公園課', snapshot_source: outgoing[i].source, confirmed_by: i === 0 ? 1 : null } }])),
})
const previewText = summary.children.map(node => node.textContent).join(' ')
check(previewText.includes('入力済みで登録しない行 7件（非表示 7件）') && previewText.includes('西4'))
check(previewText.includes('新遊具種別名（設備台帳にも反映）'))
controls.delete('playground-2')
check(['確認済み', '旧器具', '旧公園課', '控え01', '確認者ID 1', '推定', '当時情報不明'].every(text => previewText.includes(text)))
check(['新公園名', '新種別名', '新点検者名', '新設備名', '新遊具種別名'].every(name => previewText.includes(name)))
table.failedRequest(list, { message: '入力を確認', key: 'retry' }, 422)
table.showAll()
check((await table.confirmationRows()).length === 3)
byId('include').checked = true
decisions.push(false)
check(!(await table.confirmationRows()).length && !byId('include').checked)
byId('include').checked = true
check((await table.confirmationRows()).map(row => row.dataset.target).join() === '1,2,3,4,5,6,7,8,9,10')
check(byId('select-4').checked && byId('result-4').value === 'normal')
const notice = byId('notice')
const rejected = (status, reason) => ({ ok: false, status, json: async () => ({
  reason, request: 'test-id', message: '要求に失敗', key: 'different', latest: { name: '権限外の名称' },
}) })
check(notice.textContent.includes('保存済み 0件') && !notice.textContent.includes('全件取消'))
context.fetch = async () => rejected(409, 'VERSION_CONFLICT')
await table.request(list, table.payload(list), true)
check(notice.textContent.includes('全件取消') && notice.textContent.includes('競合 3件') && form.elements.key.value === 'different')
form.elements.key.value = 'retry'
context.fetch = async () => rejected(503, 'DB_BUSY_RETRYABLE')
await table.request(list, table.payload(list), true)
check(notice.textContent.includes('保存済み 0件') && !notice.textContent.includes('保存結果が不明'))
let release
context.fetch = () => {
  sends++
  return new Promise((resolve, reject) => { release = reject })
}
const firstAttempt = table.payload(list)
const saving = table.request(list, firstAttempt, true)
check(form.inert && byId('progress').textContent.includes('3件の点検を登録'))
await table.request(list, firstAttempt, true)
check(sends === 1)
release(Error('通信断'))
await saving
check(!form.inert && !byId('progress').textContent && byId('notice').textContent.includes('保存結果が不明'))
const retry = () => notice.children.find(button => button.textContent === '同じ内容を再送')
check(byId('minutes-1').inert && byId('preview').inert)
const original = firstAttempt.toString()
const sent = []
for (const status of [503, 0, 500, 401, 403]) {
  context.fetch = async (url, options) => {
    sent.push(options.body.toString())
    if (!status) throw Error('通信断')
    return rejected(status, status === 503 ? 'DB_BUSY_RETRYABLE' : 'ERROR')
  }
  const before = sent.length
  const button = retry()
  const sending = button.onclick()
  button.onclick()
  await sending
  check(sent.length === before + 1 && sent.at(-1) === original)
  check(notice.textContent.includes('保存結果が不明') && notice.textContent.includes('履歴')
    && !/保存済み|全件取消|未保存|登録しました|権限外の名称/.test(notice.textContent))
  check(notice.textContent.includes('登録済みなら元の受付結果') && notice.textContent.includes('未反映なら登録'))
  check(retry() && form.elements.key.value === 'retry' && byId('finding-1').value === '塗装の剥がれ')
  if (status >= 500) check(notice.textContent.includes('test-id'))
  await form.onsubmit({ preventDefault() {} })
  check(sent.length === before + 1)
}
byId('minutes-1').value = '5'
retry().onclick()
check(sent.length === 5 && byId('minutes-1').value === '5')
byId('minutes-1').value = ''
byId('select-1').checked = false
retry().onclick()
check(sent.length === 5 && firstAttempt.toString() === original)
byId('select-1').checked = true
const renew = () => notice.children.find(button => button.textContent === '同じ職員で権限を再確認')
const fresh = { dataset: { actor: '2' }, elements: { ...form.elements, csrf: { value: 'after' }, key: { value: 'different' } } }
context.location = { href: 'https://example.test/' }
context.DOMParser = class { parseFromString() { return { getElementById: () => fresh } } }
context.fetch = async (url, options) => {
  check(!options.body)
  return { ok: true, text: async () => '' }
}
check(notice.children.some(link => link.href === '/?page=login' && link.target === '_blank'))
await renew().onclick()
check(form.elements.csrf.value === 'before' && firstAttempt.toString() === original)
fresh.dataset.actor = '1'
fresh.elements.id = { value: '9' }
await renew().onclick()
check(form.elements.csrf.value === 'before' && firstAttempt.toString() === original)
fresh.elements.id = form.elements.id
fresh.elements.department_id = { value: '4' }
await renew().onclick()
check(form.elements.csrf.value === 'before' && firstAttempt.toString() === original)
fresh.elements.department_id = form.elements.department_id
await renew().onclick()
check(form.elements.csrf.value === 'after' && form.elements.key.value === 'retry' && sent.length === 5)
context.fetch = async (url, options) => {
  sent.push(options.body.toString())
  return { ok: true, json: async () => ({
    key: 'next', saved: 3, person: '1', previous: { 1: { result: '異常なし', result_code: 'normal' } }, revisions: { 1: '1-1-1', 2: '1-1-2', 3: '1-1-3' },
  }) }
}
let focused = false
notice.focus = () => { focused = true }
await retry().onclick()
check(!byId('minutes-1').inert && !byId('preview').inert)
check(focused && sent.length === 6 && sent.at(-1) === original.replace('csrf=before', 'csrf=after'))
check(!retry() && form.elements.key.value === 'next' && notice.textContent.includes('3件を登録しました'))
check(rows.filter(row => byId('select-' + row.dataset.target).checked).length === 7)
check(byId('finding-1').value === '')
check(byId('previous-1').textContent === '異常なし' && byId('previous-1').dataset.result === 'normal')
check(JSON.parse(byId('previous-2').dataset.previous) === null)
check(byId('counts').textContent.includes('入力あり 7件（うち未選択 0件）'))
check(!byId('confirmed-1').checked && !byId('confirmation_reference-1').value && byId('unknown-4').checked)
check(byId('result-4').value === 'normal')
check(rows.some(row => row.hidden) === false)
// 未確定のまま確認情報が失効した場合は、受付照合後の版競合から元の選択へ戻る。
const remaining = rows.slice(3)
context.fetch = async () => rejected(500, 'INTERNAL_ERROR')
await table.request(remaining, table.payload(remaining), true, true)
check(notice.textContent.includes('保存結果が不明') && retry())
context.fetch = async () => rejected(409, 'VERSION_CONFLICT')
await retry().onclick()
check(notice.textContent.includes('全件取消') && !retry() && !byId('preview').inert)
check((await table.confirmationRows()).length === remaining.length && byId('result-4').value === 'normal')
form.elements.key.value = 'expired'
context.fetch = async () => rejected(500, 'INTERNAL_ERROR')
await table.request([remaining[0]], table.payload([remaining[0]]), true)
context.fetch = async () => rejected(409, 'IDEMPOTENCY_CONFLICT')
await retry().onclick()
check(!retry() && byId('preview').inert && form.elements.key.value === 'expired')
const restart = notice.children.find(button => button.textContent === '履歴を確認して別の登録を開始')
accept = false
await restart.onclick()
check(byId('preview').inert && form.elements.key.value === 'expired')
accept = true
await restart.onclick()
check(!byId('preview').inert && form.elements.key.value === 'different' && byId('result-4').value === 'normal')
// 絞り込みで隠れた行も、要約から展開して訂正し、他のエラーと元の保存範囲を保つ。
focused = false
table.failedRequest(remaining, {
  message: '入力を確認', key: 'revise',
  latest: { errors: [{ id: 4, issues: { 'minutes-4': '整数を入力', 'result-4': '結果を選択' } }] },
}, 422)
const minutes = byId('minutes-4')
const result = byId('result-4')
check(focused && minutes.detail.id === minutes['aria-describedby'] && minutes.detail.textContent.includes('整数を入力'))
check(result.detail.id === result['aria-describedby'] && result.detail.textContent.includes('結果を選択'))
await byId('errors').onclick()
check(!rows[3].hidden && rows[4].hidden)
narrow.value = '東'
await narrow.oninput({})
check(rows[3].hidden)
const link = notice.children.find(node => node.href === '#minutes-4')
check(link.textContent.includes('4行目') && link.textContent.includes('時間（分）'))
link.onclick({ preventDefault() {} })
check(!rows[3].hidden && minutes.focused && minutes.scroll.block === 'center')
const beforeComposition = minutes.value
minutes.value = 'に'
form.oninput({ target: minutes, isComposing: true })
check(minutes['aria-invalid'])
minutes.value = beforeComposition
form.compositionend({ target: minutes, data: '' })
form.oninput({ target: minutes })
check(minutes['aria-invalid'])
minutes.value = '20'
form.compositionend({ target: minutes, data: '20' })
check(minutes.detail.removed && !minutes['aria-invalid'] && result['aria-invalid'] && !result.detail.removed)
check((await table.confirmationRows()).length === remaining.length && byId('result-5').value === 'normal')
table.failedRequest(remaining, {
  message: '先行更新', key: 'compare',
  latest: { errors: [{ id: 4, conflict: true, issues: { 'select-4': '更新されています' }, current: { revision: '2' } }] },
}, 409)
const date = byId('inspected_on')
date.value = ''
date.validationMessage = '日付を入力してください'
await form.onsubmit({ preventDefault() {} })
check(byId('input-errors').focused && date['aria-invalid'] && date.detail.textContent.includes('日付を入力'))
check(notice.textContent.includes('競合 1件') && notice.textContent.includes('その他の未保存 6件')
  && notice.children.some(node => node.textContent === '最新の内容と比較して再編集'))
date.value = '2026-04-01'
form.oninput({ target: date })
check(!date['aria-invalid'] && byId('select-4')['aria-invalid'] && !notice.hidden)
console.log('inspection-table: ' + checks + ' 件検証')
