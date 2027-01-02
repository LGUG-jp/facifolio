import assert from 'node:assert/strict'
import { loadAsset } from './asset-vm.mjs'

let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}

function element() {
  return {
    dataset: {}, children: [], classList: { toggle() {} }, value: '',
    addEventListener(name, listener) { this[name] = listener },
    append(...children) { this.children.push(...children) },
    replaceChildren() { this.children = [] },
    focus() {}, reset() {}, setAttribute() {}, closest: () => null,
    matches: () => false, querySelector: element, querySelectorAll: () => [],
  }
}

const maintenance = loadAsset('maintenance.js')
const projects = loadAsset('projects.js')
function editor(project) {
  const nodes = new Map()
  function byId(id) {
    if (!nodes.has(id)) nodes.set(id, { ...element(), id })
    return nodes.get(id)
  }
  const form = byId('maintenance-form')
  byId('account-options').elements = { csrf: element() }
  form.dataset = { items: '{}', years: '{}', user: '1' }
  form.getAttribute = () => project ? '/?page=projects' : '/?page=maintenance'
  const group = element()
  form.querySelectorAll = selector => selector.startsWith('fieldset') ? [group] : []
  const fields = form.elements = Object.fromEntries('csrf key action contract_id payment_id department_id vendor_id provider ordered_on confirm_link method amount'.split(' ').map(name => [name, { ...element(), parentElement: element() }]))
  fields.key.value = 'original'
  fields.csrf.value = 'old'
  fields.amount.value = '1200'
  byId('maintenance-equipment').content = element()
  const responses = []
  const posts = []
  let reloaded = false
  const context = {
    document: { getElementById: byId, createElement: element }, history: { replaceState() {} },
    location: { href: 'https://example.test/', reload() { reloaded = true } },
    URL, AbortSignal, window: { addEventListener() {} }, confirmAction: async () => true,
    FormData: class extends URLSearchParams {
      constructor(form) { super(Object.entries(form.elements).map(([name, input]) => [name, input.value])) }
    },
    DOMParser: class {
      parseFromString(user) {
        return { getElementById: () => ({ ...form, dataset: { user }, elements: { ...fields, csrf: { value: 'new' } } }) }
      }
    },
    async fetch(url, { body }) {
      if (body) posts.push(body.toString())
      const [status, data] = responses.shift()
      if (!status) throw Error('通信断')
      return { status, ok: status === 200, json: () => data, text: () => data }
    },
  }
  if (project) projects(context)
  maintenance(context)
  const button = { ...element(), dataset: { action: 'pay' }, textContent: '支払' }
  byId('maintenance-view').click({ target: { closest: () => button } })
  form.oninput()
  const submit = () => form.onsubmit({ preventDefault() {} })
  return { fields, group, posts, responses, submit, context, message: byId('maintenance-message'),
    button: byId('maintenance-submit'), reloaded: () => reloaded }
}

for (const project of [false, true]) {
  const { fields, group, posts, responses, submit, context, message, button, reloaded } = editor(project)
  responses.push([project ? 0 : 500, { message: '障害' }], [422, { message: '入力エラー', key: 'other' }],
    [project ? 403 : 401, { message: '再認証', key: 'other' }], [200, '2'], [200, '1'], [200, { ok: true, id: 7 }])
  await submit()
  check(group.disabled && message.textContent.includes('不明') && !button.disabled, '初回の結果不明時に入力を固定')
  context.confirmAction = async () => false
  await submit()
  check(posts.length === 1 && group.disabled, '再送の中止で追加送信しない')
  context.confirmAction = async () => true
  await submit()
  check(group.disabled && message.textContent.includes('不明') && fields.key.value === 'original', '再送時の入力エラーで元のキーを保持')
  await submit()
  check(button.disabled && message.children.some(link => link.href === '/?page=login' && link.target === '_blank' && link.rel === 'noopener'), '別タブで再認証')
  await message.children.at(-1).onclick()
  check(button.disabled && fields.csrf.value === 'old' && posts.length === 3, '別職員では再開しない')
  await message.children.at(-1).onclick()
  check(!button.disabled && group.disabled && posts.length === 3, '同一職員で再確認しても自動再送しない')
  await submit()
  check(reloaded() && posts.length === 4 && posts.slice(1, 3).every(body => body === posts[0]) && posts[3] === posts[0].replace('csrf=old', 'csrf=new'), 'CSRFだけ更新して元の支払を再送')
}
for (const initial of [true, false]) {
  const { fields, group, responses, submit, message, button } = editor(false)
  if (!initial) {
    responses.push([0])
    await submit()
  }
  responses.push([409, { reason: 'IDEMPOTENCY_CONFLICT', request: 'id', key: 'other', message: '履歴を確認してください。' }])
  await submit()
  check(button.disabled && group.disabled && fields.key.value === 'original' && message.textContent.includes('履歴')
    && (initial || message.textContent.includes('不明')), '受付済みのキーを差し替えて送信させない')
}
for (const status of [404, 409]) {
  const { fields, group, responses, submit, message, button } = editor(true)
  responses.push([0], [status, { reason: status === 409 ? 'VERSION_CONFLICT' : 'NOT_FOUND', key: 'other', message: '対象を確認してください。' }])
  await submit()
  await submit()
  check(button.disabled && group.disabled && fields.key.value === 'original'
    && (status === 409 ? message.children.some(node => node.textContent === '最新値と比較') : message.textContent.includes('不明')),
  '工事の再送で受付照合後の版競合だけを比較へ進める')
}
console.log(`maintenance-form: ${checks} 件検証`)
