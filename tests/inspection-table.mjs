// ブラウザ固有の動作を除き、実際の点検表スクリプトに架空の入力欄と応答を渡す。
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import assert from 'node:assert/strict'

const controls = new Map()
const field = (id, value = '') => {
  const control = {
    id, value, checked: false, hidden: false, children: [],
    setAttribute() {}, removeAttribute() {}, focus() {},
    append(...nodes) { this.children.push(...nodes) },
    replaceChildren() { this.children = [] },
  }
  controls.set(id, control)
  return control
}
const form = field('inspection')
const byId = id => controls.get(id)
const rows = Array.from({ length: 10 }, (_, index) => {
  const id = String(index + 1)
  const row = {
    dataset: { target: id, group: 'play', type: '遊具', revision: '1-1-0' },
    querySelector: () => ({ textContent: (index < 3 ? '東' : '西') + id }),
  }
  field('candidate-' + id).dataset = { history: JSON.stringify([{ effective_from: '2026-04-01', name: '遊具' }]) }
  for (const key of ['select', 'minutes', 'result', 'finding', 'action', 'evidence', 'unknown', 'estimated',
    'confirmed', 'reference', 'confirmation_reference', 'department_name_at_event', 'type_name_at_event']) {
    const input = field(key + '-' + id)
    const wrapper = {}
    input.closest = selector => selector === 'label' ? wrapper : row
  }
  return row
})
for (const id of ['review', 'preview', 'counts', 'include', 'errors', 'narrow', 'show', 'all', 'bulk', 'apply',
  'notice', 'person', 'inspector', 'type', 'revise', 'again', 'save']) field(id)
field('filter', 'play')
field('targets').dataset = { departments: JSON.stringify([{ effective_from: '2026-03-01', name: '旧公園課' }]) }
field('inspected_on', '2026-03-31')
form.elements = { key: field('key') }
form.querySelectorAll = query => query === 'tr[data-target]' ? rows : []
let checks = 0
function check(value) {
  assert.ok(value)
  checks++
}
const confirmations = []
let accept = true
let sends = 0
const context = {
  window: { addEventListener() {} },
  document: { getElementById: byId, createElement: tag => field(tag) },
  confirm(text) { confirmations.push(text); return accept },
  FormData: class extends URLSearchParams {},
  URLSearchParams, AbortSignal,
  fetch() { sends++; throw Error('通信断') },
}
runInNewContext(readFileSync('public/assets/inspections.js', 'utf8'), context)
byId('all').onclick()
byId('finding-1').value = '塗装の剥がれ'
accept = false
byId('narrow').value = '東'
byId('narrow').oninput()
check(byId('narrow').value === '')
check(rows.filter(row => !row.hidden).length === 10)
accept = true
byId('narrow').value = '東'
byId('narrow').oninput()
byId('bulk').value = 'normal'
byId('apply').onclick()
check(rows.filter(row => byId('result-' + row.dataset.target).value).length === 3)
check(byId('finding-1').value === '塗装の剥がれ')
check(confirmations.some(text => text.includes('指摘と対応')))
byId('include').checked = true
byId('apply').onclick()
check(confirmations.some(text => text.includes('非表示の選択 7件')))
check(byId('include').checked === false)
check(rows.filter(row => byId('result-' + row.dataset.target).value).length === 10)
const list = context.operationRows()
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
  !JSON.parse(context.payload(list).get('rows'))[0].confirmation_reference)
byId('inspected_on').value = '2026-03-31'
byId('inspected_on').oninput()
const body = context.payload(list)
const outgoing = JSON.parse(body.get('rows'))
check(outgoing.map(row => row.source).join() === 'confirmed,estimated,unknown' &&
  outgoing[0].confirmation_reference === '控え01' && !outgoing[0].department_name_at_event && !outgoing[1].confirmation_reference)
const summary = field('summary')
byId('review').showModal = () => {}
for (const row of list) byId('result-' + row.dataset.target).selectedOptions = [{ textContent: '異常なし' }]
context.preview(list, body, {
  park: '新公園名', department: '公園課', type: '新種別名', inspector: '新点検者名',
  targets: Object.fromEntries(list.map((row, i) => [row.dataset.target, { label: '新設備名', type: '新遊具種別名',
    snapshot: { ...outgoing[i], department_name_at_event: '旧公園課', snapshot_source: outgoing[i].source, confirmed_by: i === 0 ? 1 : null } }])),
})
const previewText = summary.children.map(node => node.textContent).join(' ')
check(['確認済み', '旧器具', '旧公園課', '控え01', '確認者ID 1', '推定', '当時情報不明'].every(text => previewText.includes(text)))
check(['新公園名', '新種別名', '新点検者名', '新設備名', '新遊具種別名'].every(name => previewText.includes(name)))
context.failedRequest(list, { message: '入力を確認', key: 'retry' }, 422)
context.showAll()
check(context.confirmationRows().length === 3)
check(byId('select-4').checked && byId('result-4').value === 'normal')
await context.request(list, body, true)
check(sends === 1)
byId('minutes-1').value = '5'
byId('notice').children.at(-1).onclick()
check(sends === 1)
check(byId('minutes-1').value === '5')
byId('person').value = '1'
context.saved(list, { key: 'next', saved: 3, person: '1', revisions: { 1: '1-1-1', 2: '1-1-2', 3: '1-1-3' } }, true)
check(rows.filter(row => byId('select-' + row.dataset.target).checked).length === 7)
check(byId('finding-1').value === '')
check(!byId('confirmed-1').checked && !byId('confirmation_reference-1').value && byId('unknown-4').checked)
check(byId('result-4').value === 'normal')
check(rows.some(row => row.hidden) === false)
console.log('inspection-table: ' + checks + ' 件検証')
