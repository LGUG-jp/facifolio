import { loadAsset } from './asset-vm.mjs'

const run = loadAsset('plan-markers.js')

function editor(action, responses) {
  const control = () => ({ hidden: true, focus() {}, style: {}, validity: { valid: true },
    dispatchEvent() {}, get valueAsNumber() { return Number(this.value) } })
  const nodes = Object.fromEntries(['preview', 'load', 'zoom', 'selection', 'save', 'clear', 'cancel', 'review', 'reload', 'login'].map(id => [id, control()]))
  const rect = { width: 100, height: 100, left: 10, top: 10 }
  const image = { complete: true, naturalWidth: 100, getBoundingClientRect: () => rect }
  nodes.image = { querySelector: () => image }
  const initial = action === 'place' ? '' : '0.25'
  const edit = control()
  const row = { dataset: { x: initial, y: initial, marker: '2', equipment: '3', version: '1' },
    hasAttribute: () => false, querySelector: name => ({ button: edit, strong: { textContent: '設備' } })[name] }
  edit.closest = () => row
  nodes.list = { children: [row] }
  const x = control(), y = control(), key = { value: 'first' }, alert = control()
  const identity = { department_id: '1', id: '2', plan: '4', revision: '5' }
  const hidden = csrf => Object.fromEntries(Object.entries({ ...identity, csrf }).map(([name, value]) => [name, { value }]))
  const form = nodes.form = { elements: { x, y, key, ...hidden('old') }, querySelector: () => alert,
    dataset: { actor: '1' }, getAttribute: () => '/?page=attachments',
    querySelectorAll: () => [x, y, key, nodes.save, nodes.clear, nodes.cancel, nodes.review],
    setAttribute() {}, removeAttribute() {} }
  const requests = []
  run({ document: { getElementById: id => nodes[id.slice(5)] }, AbortSignal, Event,
    FormData: class extends Map {
      constructor(form) { super(Object.entries(form.elements).map(([name, field]) => [name, field.value])) }
    },
    DOMParser: class {
      parseFromString(result) {
        const fresh = { ...form, dataset: { actor: result.actor }, elements: hidden('renewed') }
        if (result.revision) fresh.elements.revision.value = result.revision
        return { getElementById: () => fresh, querySelector: selector =>
          selector === '#plan-list [data-equipment="3"] button' && result.editable }
      }
    },
    confirmAction: async () => true,
    location: { replace(url) { nodes.destination = url } },
    async fetch(url, { body }) {
      if (!body) return { ok: true, text: async () => responses.shift() }
      requests.push(Object.fromEntries(body))
      const response = responses.shift()
      if (!response) throw new Error('通信断')
      return { status: response.status, headers: { get: () => '/?page=attachments&plan=1' }, json: async () => response }
    } })
  edit.onclick()
  const save = () => form.onsubmit({ preventDefault() {} })
  return { nodes, x, y, rect, image, requests, alert, save, send: action === 'clear' ? nodes.clear.onclick : save }
}

export async function verifyMarkerForm(check) {
  for (const action of ['place', 'move', 'clear']) {
    const { nodes, x, y, rect, image, requests, alert, send, save } = editor(action, [
      action === 'move' ? null : { status: 500, key: 'unused' }, { status: 401, key: 'unused' },
      { actor: '2', editable: true }, { actor: '1', revision: '6', editable: true }, { actor: '1', editable: false },
      { actor: '1', editable: true }, { status: 204 },
    ])
    image.onclick({ clientX: 9, clientY: 111 })
    rect.width = 0
    image.onclick({ clientX: 50, clientY: 50 })
    check(x.value === '0' && y.value === '100', '画像端に収め、幅なしのクリックは無視')
    rect.width = 100
    await send()
    image.onclick({ clientX: 50, clientY: 50 })
    check(x.disabled && y.disabled && nodes.cancel.disabled && x.value === '0' && alert.textContent.includes('未確定'), `${action}: 結果不明時に入力を固定`)
    if (action === 'clear') await save()
    else check(nodes.clear.disabled, '別操作を禁止')
    await send()
    check(requests.length === 2 && x.disabled && !nodes.reload.hidden, '再送拒否でも入力と確認導線を維持')
    for (const mismatch of ['職員', '図面版', '設備の編集権限']) {
      await send()
      check(requests.length === 2 && !nodes.login.hidden && x.disabled, `${mismatch}不一致時は再送しない`)
    }
    await send()
    check(requests[0].action === action && requests[0].key === 'first' && requests[0].equipment_id === '3'
      && requests[0].csrf === 'old' && requests[2].csrf === 'renewed' && requests.length === 3
      && requests.every(r => JSON.stringify({ ...r, csrf: 'old' }) === JSON.stringify(requests[0])) && nodes.destination,
      `${action}: 同じ職員の再認証後はCSRFだけ更新して復旧`)
  }
  const conflict = editor('clear', [null,
    { status: 409, reason: 'VERSION_CONFLICT', key: 'fresh', latest: { x: 0.5, y: 0.3, version: 4 } },
    { status: 204 }])
  await conflict.send()
  await conflict.send()
  check(!conflict.nodes.review.hidden && conflict.nodes.clear.disabled && conflict.alert.textContent.includes('50%'),
    '再送時に受付照合済みの位置競合なら最新位置と比較できる')
  conflict.nodes.review.onclick()
  await conflict.send()
  check(conflict.requests[2].key === 'fresh' && conflict.requests[2].marker_version === '4' && conflict.nodes.destination,
    '比較確認後は最新の版と新しい受付番号で解除')
  const { send, x, requests, nodes } = editor('move', [{ status: 422, key: 'next' }, { status: 409, reason: 'IDEMPOTENCY_CONFLICT' }])
  await send()
  check(!x.disabled, '入力エラーは修正可能')
  x.value = '30'
  await send()
  check(requests[1].key === 'next' && requests[1].x === '0.300000', '訂正は新しい受付番号で送信')
  check(nodes.save.disabled && nodes.clear.disabled && !nodes.reload.hidden, '受付番号失効後は再送せず再読込を案内')
}
