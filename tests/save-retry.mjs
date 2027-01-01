import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

// 各画面のフォームを受ける公開 JS に応答消失、ロック超過、復旧の順で応答を渡す。
export async function verifySaveRetry(check) {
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
  const form = {
    elements: [input, button], dataset: {},
    getAttribute: () => '/?page=' + page,
    matches: selector => selector.includes('page=' + page + '"'),
    hasAttribute: name => inline && name === 'data-utility',
    querySelector: () => warning, querySelectorAll: () => [],
    setAttribute() {}, removeAttribute() {},
  }
  form.elements.namedItem = () => input
  form.elements.key = { value: 'first' }
  const document = {
    baseURI: 'http://localhost/',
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
  runInNewContext(readFileSync('public/assets/edit.js', 'utf8'), {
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
  const send = () => submit({ target: form, submitter: button, preventDefault() {} })
  await send()
  focused = null
  await send()
  check(!saved && !warning.hidden && focused === warning && input.readOnly && !button.disabled
    && warning.children.includes(link) && warning.children.includes(original[0])
    && warning.children[0].textContent.includes('再送できませんでした')
    && button.textContent === '同じ内容で再送', page + ' 再送503で元の未確定表示と入力を維持')
  await send()
  if (status === 422 || (reason === 'VERSION_CONFLICT' && !field)) {
    check(!input.readOnly && button.textContent === '保存' && form.elements.key.value === 'another' && focused === warning
      && (status === 422 ? !button.disabled : warning.children.some(e => e.textContent === '最新値を確認して再編集')),
    '光熱費の ' + reason + ' では通常どおり訂正できる')
    return
  }
  if (status) {
    const explanation = { 401: 'セッション', 403: '権限', 404: '対象が見つかりません',
      IDEMPOTENCY_CONFLICT: '受付番号', DELETED_CONFLICT: '廃止', VERSION_CONFLICT: '確認資格' }
    await send()
    check(sent.length === 3 && sent.every(body => body === sent[0]) && input.readOnly && button.disabled
      && warning.children.includes(link) && warning.children.join('').includes('保存結果がわかりません')
      && warning.children.join('').includes(explanation[status] ?? explanation[reason])
      && (status !== 401 || warning.children.some(e => e.href === '/?page=login')),
    page + ' ' + status + ' ' + reason + ' は入力と確認先を保持して再送を止める')
    return
  }
  check(saved && sent.length === 3 && sent.every(body => body === sent[0] && body.get('key') === 'first'),
    page + ' 復旧後も初回の受付番号と本文で保存')
}
