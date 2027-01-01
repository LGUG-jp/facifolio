import { loadAsset } from './asset-vm.mjs'

const runEdit = loadAsset('edit.js')

// 各画面のフォームを受ける公開 JS に応答消失、ロック超過、復旧の順で応答を渡す。
export async function verifySaveRetry(check) {
  verifyCorrections(check)
  for (const page of ['equipment', 'edit', 'utility', 'park-csv']) {
    await exercise(page, check)
    for (const status of [401, 403, 404]) await exercise(page, check, status, 'DENIED')
    await exercise(page, check, 409, 'IDEMPOTENCY_CONFLICT')
  }
  await exercise('utility', check, 409, 'DELETED_CONFLICT')
  await exercise('utility', check, 409, 'VERSION_CONFLICT', 'grant_revision')
  await exercise('utility', check, 409, 'VERSION_CONFLICT')
  await exercise('utility', check, 422, 'VALIDATION_ERROR', 'usage_amount')
}

function verifyCorrections(check) {
  const links = new Map()
  const details = new Map()
  const summary = {
    querySelector: selector => selector === 'a' ? links.values().next().value : links.get(selector),
    remove() { this.removed = true },
  }
  let input
  loadAsset('feedback.js')({
    CSS: { escape: id => id },
    document: {
      addEventListener(name, fn) { if (name === 'input') input = fn },
      querySelector: selector => selector === '[data-ledger-validation]' ? summary : null,
      getElementById: id => details.get(id),
    },
  })
  const fields = ['name', 'sort_order'].map(id => {
    const selector = `a[href="#${id}"]`
    links.set(selector, { parentElement: { tagName: 'LI', remove: () => links.delete(selector) } })
    details.set(`error-${id}`, { id: `error-${id}`, remove: () => details.delete(`error-${id}`) })
    return {
      id, defaultValue: '', value: '1', 'aria-invalid': 'true', 'aria-describedby': `hint-${id} error-${id}`,
      getAttribute(name) { return this[name] }, setAttribute(name, value) { this[name] = value },
      removeAttribute(name) { delete this[name] },
    }
  })
  input({ target: fields[1] })
  check(!summary.removed && links.size === 1 && details.has('error-name') && !details.has('error-sort_order')
    && !fields[1]['aria-invalid'] && fields[1]['aria-describedby'] === 'hint-sort_order', '2番目から訂正しても先頭のエラーに戻れる')
  input({ target: fields[0] })
  check(summary.removed && !links.size && !details.size, '最後のエラーを訂正したら要約も解除')
}

async function exercise(page, check, status, reason, field) {
  const csv = page === 'park-csv'
  const inline = page === 'utility'
  const button = { value: 'save', textContent: '保存' }
  const input = { type: 'text', removeAttribute() {} }
  button.removeAttribute = () => {}
  const sent = []
  let submit, focused, saved
  const link = { href: '/?page=parks&id=1' }
  const original = ['保存結果がわかりません。', link]
  const warning = {
    hidden: true, children: [...original], focus() { focused = this },
    querySelector(selector) { return selector === 'a' ? this.children.find(e => e.href) : null },
    replaceChildren(...values) { this.children = values.flat() },
    append(...values) { this.children.push(...values) },
    prepend(value) { this.children.unshift(value) },
  }
  const attributes = new Map([['action', '/?page=' + page]])
  const form = {
    elements: [input, button], dataset: {},
    getAttribute: name => attributes.get(name),
    matches: selector => (csv && selector === '.csv-form') || selector.includes('page=' + page + '"'),
    hasAttribute: name => inline && name === 'data-utility',
    querySelector: () => warning, querySelectorAll: () => [],
    setAttribute: (name, value) => attributes.set(name, value), removeAttribute: name => attributes.delete(name),
  }
  form.elements.namedItem = () => input
  form.elements.key = { value: 'first' }
  const document = {
    baseURI: 'http://localhost/', getElementById: () => null,
    addEventListener(name, fn) { if (name === 'submit') submit = fn },
    querySelector(selector) {
      if (selector === '#unknown') return warning
      if (selector === '#utility-unknown') return { content: { cloneNode: () => original } }
      return null
    },
    querySelectorAll: () => [], createElement: () => ({ dataset: {} }),
    body: { replaceWith(body) { saved = body } }, dispatchEvent() {},
  }
  const location = { replace() { saved = true }, reload() { saved = true } }
  runEdit({
    document, location, history: { replaceState() {} }, TypeError, AbortSignal, URL, URLSearchParams, Event,
    FormData: class extends URLSearchParams { constructor() { super('key=first&id=1') } },
    DOMParser: class {
      parseFromString(text) { return { body: text, querySelector: () => ({ focus() {} }) } }
    },
    fetch: async (_, { body }) => {
      sent.push(body)
      if (sent.length === 1) throw new TypeError()
      if (sent.length === 2) return Response.json({ message: '処理中' },
        { status: 503, headers: { 'X-FaciFolio-Error': 'DB_BUSY_RETRYABLE' } })
      if (status) return Response.json({ message: '再送不可', reason, field, key: 'another' },
        { status, headers: { 'X-FaciFolio-Error': reason } })
      if (csv) return new Response('保存済み')
      return new Response(null, { status: 204, headers: {
        'X-FaciFolio-Detail': inline ? '/?page=utility&id=1' : '/?page=parks&id=1',
      } })
    },
  })
  const listeners = {}
  const send = (submitter = button) => {
    const event = { target: form, submitter, preventDefault() { this.defaultPrevented = true } }
    const result = submit(event)
    listeners.submit?.(event)
    return { result, blocked: event.defaultPrevented }
  }
  const busy = () => attributes.get('aria-busy') === 'true'
  const preview = { value: 'preview' }
  if (csv && !status) {
    loadAsset('park-csv.js')({ document, addEventListener(name, fn) { listeners[name] = fn } })
    check(!send(preview).blocked && busy() && form.inert && !preview.disabled,
      'CSV通常送信は選んだ操作を含めて送信し入力を止める')
    check(send(preview).blocked && send().blocked && !sent.length, 'CSV通常送信中は別操作の確定も拒否')
    listeners.pageshow()
    check(!busy() && !form.inert, 'CSVに戻ると通常送信の保護を解除')
  }
  const first = send()
  if (csv && !status) {
    listeners.pageshow()
    check(first.blocked && busy() && send(preview).blocked && send().blocked && sent.length === 1,
      '確定は通常送信せず、処理中は履歴復帰でも保護を解除しない')
  }
  await first.result
  if (csv && !status) check(!busy() && !form.inert && send(preview).blocked, '結果不明時は同じ内容の再送のみ許可')
  focused = null
  await send().result
  check(!saved && !busy() && !warning.hidden && focused === warning && input.readOnly && !button.disabled
    && warning.children.includes(link) && warning.children.includes(original[0])
    && warning.children[0].textContent.includes('再送できませんでした')
    && button.textContent === '同じ内容で再送', page + ' 再送503で元の未確定表示と入力を維持')
  await send().result
  if (status === 422 || (reason === 'VERSION_CONFLICT' && !field)) {
    check(!input.readOnly && button.textContent === '保存' && form.elements.key.value === 'another' && focused === warning
      && (status === 422 ? !button.disabled : warning.children.some(e => e.textContent === '最新値を確認して再編集')),
    '光熱費の ' + reason + ' では通常どおり訂正できる')
    return
  }
  if (status) {
    const explanation = { 401: 'セッション', 403: '権限', 404: '対象が見つかりません',
      IDEMPOTENCY_CONFLICT: '受付番号', DELETED_CONFLICT: '廃止', VERSION_CONFLICT: '確認資格' }
    await send().result
    check(!busy() && sent.length === 3 && sent.every(body => body === sent[0]) && input.readOnly && button.disabled
      && warning.children.includes(link) && warning.children.join('').includes('保存結果がわかりません')
      && warning.children.join('').includes(explanation[status] ?? explanation[reason])
      && (status !== 401 || warning.children.some(e => e.href === '/?page=login')),
    page + ' ' + status + ' ' + reason + ' は入力と確認先を保持して再送を止める')
    return
  }
  check(saved && (!csv || !busy()) && sent.length === 3 && sent.every(body => body === sent[0] && body.get('key') === 'first'),
    page + ' 復旧後も初回の受付番号と本文で保存')
}
