import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

// 公開スクリプトで、応答消失後の再送が失敗したときの入力と受付番号を確認する。
export async function verifyAttachmentRetry(check) {
  for (const status of [409, 413, 422]) await rejectRetry(status, check)
}

async function rejectRetry(status, check) {
  let submit, response
  const sent = []
  const field = { value: 'photo', selectedOptions: [{ dataset: { limit: '100' } }] }
  const file = new File(['photo'], '写真.png')
  const button = { textContent: '登録' }
  const link = { href: '/?page=attachments&id=1' }
  const notice = { replaceChildren(...content) { this.content = content } }
  const alert = {
    replaceChildren(content) { this.content = content },
    querySelector(selector) { return selector === 'a' ? link : notice },
    append() {}, focus() {},
  }
  const key = { value: 'first' }
  const upload = {}
  const controls = Object.assign([button, field, key, upload], {
    action: { value: 'create' }, attachment_kind: field, key, file: upload, namedItem() { return null },
  })
  for (const input of controls) input.removeAttribute = () => {}
  const form = {
    elements: controls, dataset: {}, matches: () => false,
    hasAttribute: name => name === 'data-attachment',
    getAttribute: () => '/?page=attachments', querySelector: selector => selector === '.alert' ? alert : null,
    setAttribute() {}, removeAttribute() {},
  }
  const document = {
    baseURI: 'http://localhost/',
    addEventListener(name, listener) { if (name === 'submit') submit = listener },
    querySelectorAll: () => [],
    querySelector: selector => selector === '#attachments-unknown'
      ? { content: { cloneNode: () => notice } } : null,
    createElement: () => ({}),
  }
  const location = new URL(document.baseURI)
  runInNewContext(readFileSync('public/assets/edit.js', 'utf8'), {
    document, URL, AbortSignal, TypeError, location, history: { replaceState() {} },
    FormData: class extends FormData {
      constructor() {
        super()
        this.set('action', 'create')
        this.set('attachment_kind', field.value)
        this.set('key', controls.key.value)
        this.set('file', file)
      }
    },
    fetch: async (_, { body }) => {
      sent.push(body)
      if (!response) throw new TypeError()
      return response
    },
  })
  const save = () => submit({ target: form, submitter: button, preventDefault() {} })
  function fail(status) {
    if (status === 413) return new Response(null, { status })
    const reason = { 503: 'DB_BUSY_RETRYABLE', 409: 'IDEMPOTENCY_CONFLICT', 422: 'VALIDATION_ERROR' }[status]
    return new Response(JSON.stringify({ message: '再送失敗', key: 'other', reason }),
      { status, headers: { 'X-FaciFolio-Error': reason } })
  }
  await save()
  check(field.disabled && controls.file.disabled && !button.disabled, '応答未着時は原本と区分を固定')
  response = fail(503)
  await save()
  check(field.disabled && controls.file.disabled && !button.disabled && alert.content === notice,
    '再送503でも未確定の案内を残し、同じ内容での再送だけを許可')
  response = fail(status)
  await save()
  check(sent.length === 3 && sent.every(body => body === sent[0] && body.get('key') === 'first'
    && body.get('file') === file && body.get('attachment_kind') === 'photo'), '同じ受付番号と原本を再送')
  if (status !== 409) check(notice.content.includes('再送した内容を受け付けられませんでした。'), '変更できない入力の修正を促さない')
  await save()
  check(button.disabled && controls.key.value === 'first' && notice.content.includes(link) && sent.length === 3,
    status + ' の後は別の番号に差し替えて再登録しない')
}
