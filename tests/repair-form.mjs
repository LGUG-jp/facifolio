// 実際の修繕画面スクリプトに架空のフォームと応答を与え、画面遷移を検証する。
import { readFileSync } from 'node:fs'
import { loadAsset } from './asset-vm.mjs'
import assert from 'node:assert/strict'

let checks = 0
function check(condition, label) {
  assert.ok(condition, label)
  checks++
}
let focused
function element() {
  return {
    value: '', children: [], dataset: {},
    addEventListener(name, listener) { this[name] = listener },
    matches() { return this.disabled },
    closest() { return null },
    getAttribute(key) { return this[key] },
    set id(value) { this.identifier = value; nodes.set(value, this) },
    get id() { return this.identifier },
    remove() { nodes.delete(this.id) },
    get parentElement() { return element() },
    scrollIntoView(options) { this.scroll = options },
    focus() { focused = this },
    append(child) { this.children.push(child) },
    add(child) { this.append(child) },
    replaceChildren(...nodes) { this.children = nodes },
    setAttribute(key, value) { this[key] = value },
    removeAttribute(key) { delete this[key] },
    get selectedOptions() { return this.children.filter(option => option.value === String(this.value)) },
    querySelector: element,
    querySelectorAll: () => [],
    showModal() { this.open = true },
    close() { this.open = false },
  }
}
const nodes = new Map()
function byId(id) {
  return nodes.get(id)
}
const template = readFileSync('templates/repairs.php', 'utf8')
for (const [, id] of template.matchAll(/ id="([^"]+)"/g)) nodes.set(id, Object.assign(element(), { id }))
const facilities = [1, 2].map(id => ({
  id, name: '中央公園', department_name: '架空課', role: 'staff', status: 'active',
  department_id: id, attachments: id === 2, confirm_years: id === 2 ? [2026] : [],
  equipment_enabled: true, equipment: [{ id, name: '設備' + id, status: 'active' }],
}))
const vendors = { 1: [{ id: 1, name: '業者1' }], 2: [{ id: 2, name: '業者2' }] }
const form = byId('editor')
const fields = ['facility_id', 'equipment_id', 'vendor_id', 'repaired_on', 'amount_yen', 'reason', 'content', 'target_name', 'change_reason']
const filters = Object.fromEntries(['facility_id', 'equipment_id', 'type', 'from', 'to'].map(key => [key, element()]))
filters.to.setCustomValidity = message => { filters.to.validationMessage = message }
filters.to.id = 'filter-to'
filters.to.labels = [{ firstChild: { textContent: '終了日' } }]
byId('amount_yen').labels = [{ firstChild: { textContent: '費用（半角整数）' } }]
byId('target_name').labels = [{ firstChild: { textContent: '対象名称' } }]
byId('filters').querySelectorAll = selector => (selector === 'input:invalid' ? filters.to.validationMessage : filters.to['aria-invalid']) ? [filters.to] : []
form.querySelector = () => fields.map(byId).find(input => input['aria-invalid'])
form.querySelectorAll = selector => selector === '[aria-invalid]' ? fields.map(byId).filter(input => input['aria-invalid']) : []
byId('filters').elements = { namedItem: name => filters[name] }
byId('history').dataset = { repairs: JSON.stringify({ facilities, vendors, records: [] }) }
form.dataset.user = '1'
form.elements = { key: { value: 'first' }, csrf: { value: 'old' } }
form.reset = () => {
  for (const id of fields) byId(id).value = ''
}
const saved = {
  id: 71, version: 1, facility_id: 2, facility_name: '中央公園', repaired_on: '2026-04-01',
  equipment_id: 2, vendor_id: 2, target_name: 'ベンチ', content: '塗装', reason: '退色', amount_yen: '8000',
  record_status: 'active', can_correct: true, can_cancel: true,
}
let unload, destination
const sends = []
const responses = []
const context = {
  document: { getElementById: byId, createElement: element, createDocumentFragment: element },
  location: { search: '?page=repairs&new=1&facility_id=1', assign(url) { destination = url } },
  Option: class { constructor(text, value) { this.textContent = text; this.value = String(value) } },
  FormData: class extends URLSearchParams {
    constructor(target) {
      super()
      if (target !== form) {
        for (const [key, input] of Object.entries(filters)) this.set(key, input.value)
        return
      }
      this.set('key', target.elements.key.value)
      this.set('csrf', target.elements.csrf.value)
      for (const id of fields) if (!byId(id).disabled) this.set(id, byId(id).value)
    }
  },
  URLSearchParams, AbortSignal,
  window: { addEventListener(name, fn) { if (name === 'beforeunload') unload = fn } },
  confirmAction: () => false,
  DOMParser: class {
    parseFromString(user) {
      const fresh = { ...form, dataset: { user }, elements: { csrf: { value: 'fresh' } } }
      return { getElementById: id => id === 'editor' ? fresh : byId(id) }
    }
  },
  async fetch(url, { body }) {
    if (!body) return { ok: true, text: () => responses.shift()[1] }
    sends.push(body.toString())
    const [status, data] = responses.shift()
    if (!status) throw Error('通信断')
    return { ok: status === 200, status, json: () => data }
  },
}
const { initRepairs } = loadAsset('repairs.js', { functions: ['initRepairs'] })(context)
function blocksExit() {
  let blocked = false
  unload({ preventDefault() { blocked = true } })
  return blocked
}
function submit() {
  return form.onsubmit({ preventDefault() {} })
}
check(!form.hidden && byId('facility_id').value === '1', '台帳から対象を継承')
check(byId('facility_id').children.slice(1).every((option, i) => option.textContent.includes('台帳ID ' + (i + 1))), '同名候補を区別')
check(!blocksExit(), '入力前は離脱可能')
byId('equipment_id').value = '1'
byId('vendor_id').value = '1'
byId('facility_id').value = '2'
byId('facility_id').onchange()
form.oninput({ target: byId('facility_id') })
check(!byId('equipment_id').value && !byId('vendor_id').value, '公園変更で設備と業者を解除')
check(byId('equipment_id').children.map(o => o.value).join() === ',2', '旧候補を破棄')
check(byId('vendor_id').children.map(o => o.value).join() === ',2', '対象部署の業者のみ表示')
byId('repaired_on').value = '2026-03-31'
byId('repaired_on').oninput()
check(byId('confirm-option').hidden && byId('confirmed').disabled, '資格のない年度は原資料確認不可')
byId('repaired_on').value = '2026-04-01'
byId('repaired_on').oninput()
check(!byId('confirm-option').hidden && !byId('confirmed').disabled, '資格のある年度は原資料確認可能')
check(blocksExit(), '未保存警告')
await byId('close').onclick()
check(!destination && blocksExit(), '破棄を中止')
for (const id of fields) byId(id).value = String(saved[id] ?? '')
byId('amount_yen').value = '-1'
responses.push([422, { field: 'amount_yen', message: '費用を確認してください。', key: 'corrected' }])
await submit()
check(focused === byId('errors') && focused.children[0].href === '#amount_yen', 'エラー概要から項目へ戻れる')
check(byId('amount_yen').value === '-1' && byId('content').value === '塗装', '失敗時の入力保持')
focused.children[0].onclick({ preventDefault() {} })
check(focused === byId('amount_yen') && byId(focused['aria-describedby']).textContent.includes('費用を確認') && focused['aria-invalid'], '費用の説明と復帰先')
focused.value = 'は'
form.oninput({ target: focused, isComposing: true })
check(focused['aria-invalid'], '変換中はエラーを保持')
focused.value = '-1'
form.compositionend({ target: focused, data: '' })
form.oninput({ target: focused })
check(focused['aria-invalid'] && !byId('errors').hidden, '変換取消で元の値ならエラーを保持')
focused.value = '8000'
form.compositionend({ target: focused, data: '8000' })
check(byId('errors').hidden && !focused['aria-invalid'] && !focused['aria-describedby'], '訂正後は古いエラーを残さない')
responses.push([200, { record: saved }])
await submit()
check(byId('review').open && byId('summary').children.some(cell => cell.textContent === '8,000円'), '費用を確認')
check(byId('summary').children.some(cell => cell.textContent.includes('台帳ID 2')), '対象を確認')
responses.push([0])
await Promise.all([byId('again').onclick(), byId('again').onclick()])
check(sends.length === 3 && byId('inputs').disabled && !byId('retry').hidden, '二重送信を防ぎ、通信断時は同一内容を再試行')
const busy = { reason: 'DB_BUSY_RETRYABLE', message: '他の処理が続いています。', key: 'unused' }
for (const [status, data] of [[503, busy], [500, { request: 'error-id' }], [503, busy]]) {
  responses.push([status, data])
  await byId('retry').onclick()
  const message = byId('errors').children.at(-1).textContent
  check(focused === byId('errors') && message.includes('未確定') && message.includes('履歴') && message.includes('24時間')
    && !message.includes('未保存') && message.includes(status === 503 ? '他の処理' : 'error-id'), `再送時の${status}と初回の結果不明を区別`)
  check(blocksExit() && byId('inputs').disabled && byId('preview').disabled && !byId('retry').hidden
    && byId('amount_yen').value === '8000' && form.elements.key.value === 'corrected', '当初の入力と受付キーを保持して再試行可能')
}
responses.push([200, { record: saved, key: 'next' }])
await byId('retry').onclick()
check(sends.length === 7 && sends.slice(3).every(body => body === sends[2]), '復旧まで同一キーと本文で再送')
check(byId('repaired_on').value === saved.repaired_on && Number(byId('facility_id').value) === 2, '修繕日と公園を継承')
check(['amount_yen', 'target_name', 'equipment_id', 'vendor_id', 'content', 'reason'].every(id => !byId(id).value), '明細は一切継承しない')
check(!blocksExit() && !byId('inputs').disabled, '保存完了後に新規入力可能')
responses.push([422, { field: 'target_name', message: '対象名称を入力してください。', key: 'third' }])
await submit()
const next = new URLSearchParams(sends.at(-1))
check(next.get('key') === 'next' && !next.has('repair_id') && !next.has('version') && next.get('operation') === 'create', '新しいキーで別件を登録')
byId('history').dataset.repairs = JSON.stringify({ facilities, vendors, records: [saved] })
context.location.search = '?page=repairs&facility_id=2'
initRepairs()
const row = byId('records').children[0].children[0]
const [correct, cancel, , before, after] = row.children.at(-1).children
for (const [cell, stage] of [[before, 'before'], [after, 'after']]) {
  const link = new URL(cell.children[0].href, 'http://localhost').searchParams
  check(link.get('id') === '2' && link.get('department_id') === '2' && link.get('target_id') === '71'
    && link.get('target_type') === 'repair_' + stage, '修繕前後を同じ明細の別の添付先へ案内 ' + stage)
}
byId('records').querySelector = () => null
correct.onclick()
await byId('close').onclick()
check(focused === correct && !byId('history').hidden, '入力をやめたときは元の訂正操作に復帰')
correct.onclick()
byId('change_reason').value = '金額の訂正'
responses.push([200, { record: saved }], [503, busy])
await submit()
await byId('save').onclick()
check(byId('errors').children.at(-1).textContent === busy.message && !byId('retry').hidden
  && !byId('inputs').disabled && !byId('change_reason').disabled && !byId('preview').disabled, '初回の503は編集・再試行が可能')
form.oninput({ target: byId('facility_id') })
check(byId('retry').hidden, '入力変更後は旧内容で再試行させない')
responses.push([200, { record: saved }], [0], [409, { reason: 'VERSION_CONFLICT', message: '再確認してください。', key: 'recheck' }])
await submit()
await byId('save').onclick()
await byId('retry').onclick()
check(form.elements.key.value === 'recheck' && byId('retry').hidden && !byId('inputs').disabled && !byId('preview').disabled
  && !byId('change_reason').disabled && byId('change_reason').value === '金額の訂正', '再送で版競合が確定したら訂正内容を再確認可能')
context.confirmAction = () => true
await byId('close').onclick()
context.confirmAction = () => false
filters.from.value = '2026-04-02'
filters.to.value = '2026-04-01'
byId('filters').onsubmit({ preventDefault() {} })
check(focused === byId('filter-errors') && focused.children[0].href === '#filter-to' && filters.to['aria-invalid']
  && filters.to.validationMessage.includes('開始日以降'), '期間が逆なら検索を止めて終了日のエラーに案内')
cancel.onclick()
byId('change_reason').value = '重複登録'
const latest = { ...saved, version: 2, amount_yen: '9000' }
responses.push([409, { latest, key: 'conflict', message: '先に変更されています。' }])
await submit()
check(byId('differences').children.some(tr => tr.children.map(cell => cell.textContent).join() === '費用,9,000円,8,000円')
  && byId('preview').disabled, '取消前に先行訂正の金額を比較し、旧版の確定を止める')
byId('rebase').onclick()
check(byId('amount_yen').value === '9000' && byId('change_reason').value === '重複登録', '最新の取消対象と理由を再確認')
const cancelled = { ...latest, record_status: 'void', version: 3 }
responses.push([200, { record: cancelled }], [200, { record: cancelled, key: 'done' }])
await submit()
await byId('void-save').onclick()
check(filters.facility_id.value === '2' && byId('amount').textContent.includes('0件　合計 0円')
  && !byId('cancelled').hidden && focused === byId('total'), '検索中の取消は同じ台帳で再集計し合計へ復帰')
check(!filters.from.value && !filters.to.value && !filters.to.validationMessage && byId('filter-errors').hidden, '確定後は適用済みの期間で再検索できる')
for (const status of [401, 403, 404]) {
  initRepairs()
  const trigger = byId('records').children[0].children[0].children.at(-1).children[0]
  trigger.onclick()
  byId('target_name').value = '未保存の修繕名'
  if (status === 403) byId('repaired_on').value = '2025-03-31'
  responses.push([status, { message: '権限を確認してください。' }])
  await submit()
  let reloaded = false
  context.location.reload = () => { reloaded = true }
  context.confirmAction = () => false
  await byId('close').onclick()
  check(!reloaded && byId('target_name').value === '未保存の修繕名', `${status} で破棄をやめると入力を保持`)
  if (status === 403) {
    byId('repaired_on').value = saved.repaired_on
    byId('repaired_on').oninput()
    responses.push([200, { record: saved }])
    await submit()
    check(!byId('preview').disabled && byId('review').open
      && new URLSearchParams(sends.at(-1)).get('target_name') === '未保存の修繕名', '訂正可能な年度を選び直して他の入力を保ったまま再確認')
    responses.push([200, { record: saved, key: 'saved-after-denial' }])
    await byId('save').onclick()
  } else {
    context.confirmAction = () => true
    await byId('close').onclick()
  }
  check(reloaded && byId('history').hidden, `${status} 後は保存・破棄から旧権限の履歴を表示せず再取得`)
}
for (const [status, reason] of [[401, 'UNAUTHENTICATED'], [403, 'FORBIDDEN'], [409, 'IDEMPOTENCY_CONFLICT']]) {
  initRepairs()
  byId('records').children[0].children[0].children.at(-1).children[0].onclick()
  byId('change_reason').value = '対象の訂正'
  const key = form.elements.key.value
  form.elements.csrf.value = 'old'
  responses.push([200, { record: saved }], [500, { request: 'failure' }], [status, { reason, message: '履歴を確認してください。', key: 'unused' }])
  await submit()
  await byId('save').onclick()
  const original = sends.at(-1)
  check(byId('inputs').disabled && byId('change_reason').disabled && byId('preview').disabled
    && byId('errors').children.at(-1).textContent.includes('failure'), '初回500でも入力と理由を固定し障害識別子を表示')
  await byId('retry').onclick()
  const messages = byId('errors').children
  check(messages.at(status === 409 ? -1 : -2).textContent.includes('未確定') && byId('retry').hidden === (status === 409)
    && byId('change_reason').disabled && form.elements.key.value === key, `${reason} で結果不明のまま受付キーを取り替えない`)
  if (status !== 409) {
    const login = messages.at(-1)
    check(login.href === '/?page=login' && login.target === '_blank' && login.rel === 'noopener', '入力画面を残して別タブでログイン')
    const count = sends.length
    responses.push([200, '2'], [200, '1'], [200, { record: saved, key: 'confirmed' }])
    await byId('retry').onclick()
    check(sends.length === count && !byId('retry').hidden && byId('inputs').disabled, '別の職員には切り替えず再試行可能')
    await byId('retry').onclick()
    check(sends.length === count + 1 && sends.at(-1) === original.replace('csrf=old', 'csrf=fresh')
      && form.elements.key.value === 'confirmed', '同一職員でCSRFのみ更新して再送')
  }
}
initRepairs()
byId('records').children[0].children[0].children.at(-1).children[0].onclick()
const usedKey = form.elements.key.value
responses.push([200, { record: saved }], [409, { reason: 'IDEMPOTENCY_CONFLICT', message: '履歴を確認してください。', key: 'unused' }])
await submit()
await byId('save').onclick()
check(form.elements.key.value === usedKey && byId('preview').disabled && byId('retry').hidden, '初回の受付済み応答で新規保存に切り替えない')
// 同日・同名・同額の6件から選択したIDを、ブラウザ履歴と明細の両方に残す。
const recent = { mode: 'summary', from: '2026-04-01', to: '2026-04-30' }
const records = Array.from({ length: 6 }, (_, i) => ({ ...saved, id: 101 + i }))
byId('history').dataset.repairs = JSON.stringify({ recent, records })
context.location.search = '?page=repairs&domain=park&department_id=2&recent=summary&selected_repair=103&scroll=125'
let position, source
context.window.scrollTo = (_, y) => { position = y }
context.window.scrollY = 203
context.history = { replaceState(_, title, url) { source = new URLSearchParams(url.slice(2)) } }
initRepairs()
const links = byId('recent-list').children.map(item => item.children[0])
check(links.length === 5 && byId('total').textContent.includes('6件　合計 48,000円'), '一覧は最新5件で合計は全件')
check(links.every((link, i) => link.children.some(cell => cell.textContent === '修繕ID ' + (106 - i))), '同日は修繕ID降順')
check(position === 125 && focused === links[3] && focused['aria-current'] === 'true', '復帰時の選択と位置')
links[1].onclick({})
const target = new URLSearchParams(links[1].href.slice(2))
check(target.get('recent') === 'detail' && source.get('recent') === 'summary', '明細とブラウザの戻り先')
for (const url of [source, target]) {
  check(url.get('until') === recent.to && url.get('department_id') === '2' && url.get('domain') === 'park'
    && url.get('selected_repair') === '105' && url.get('scroll') === '203', '選び直した行と元の条件を保持')
}
byId('all-repairs').onclick({})
check(!source.has('selected_repair') && !byId('all-repairs').href.includes('selected_repair'), '全件リンクに選択を残さない')
console.log('repair-form: ' + checks + ' 件検証')
