(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio
  const board = byId('plan-image')
  const image = board.querySelector('img')
  const preview = byId('plan-preview')
  const form = byId('plan-form')
  const load = byId('plan-load')
  const rows = [...byId('plan-list').children]
  const zoom = byId('plan-zoom')
  const editButtons = rows.map(row => row.querySelector('button')).filter(Boolean)
  let editing, busy = false, ready = false

  function position(pin, x, y) {
    pin.style.left = x + '%'
    pin.style.top = y + '%'
  }
  function refresh() {
    ready = image.naturalWidth > 0
    load.hidden = ready
    if (!ready) load.textContent = '図面を表示できません。添付一覧で版と権限を確認してください。'
    editButtons.forEach(button => { button.disabled = !ready || !!editing })
    if (!ready) return
    rows.forEach((row, index) => {
      const link = row.querySelector('a')
      if (row.hasAttribute('aria-current')) row.scrollIntoView({ block: 'nearest' })
      if (!link) return
      const pin = document.createElement('a')
      pin.href = link.href
      pin.textContent = String(index + 1)
      const label = row.querySelector('strong').textContent
      pin.title = label
      pin.setAttribute('aria-label', (index + 1) + ' ' + label + ' の詳細')
      link.setAttribute('aria-label', label + ' の設備詳細')
      position(pin, row.dataset.x * 100, row.dataset.y * 100)
      board.append(pin)
      if (row.hasAttribute('aria-current')) {
        pin.setAttribute('aria-current', 'true')
        pin.focus({ preventScroll: true })
        pin.scrollIntoView({ block: 'nearest', inline: 'nearest' })
      }
    })
  }
  if (image.complete) refresh()
  else {
    image.onload = refresh
    image.onerror = refresh
  }
  zoom.onchange = () => { board.style.width = zoom.value + '%' }
  if (!form) return
  const x = form.elements.x
  const y = form.elements.y
  const clear = byId('plan-clear')
  const save = byId('plan-save')
  const alert = form.querySelector('.alert')
  const reload = byId('plan-reload')
  const login = byId('plan-login')
  const review = byId('plan-review')
  let markerVersion, pending
  function showPreview() {
    preview.hidden = !editing || !x.validity.valid || !y.validity.valid
    if (!preview.hidden) position(preview, x.value, y.value)
  }
  function percent(value) {
    return value === '' ? '' : String(Number((value * 100).toFixed(4)))
  }
  for (const button of editButtons) {
    button.onclick = () => {
      if (!ready || editing) return
      editing = button.closest('li')
      editButtons.forEach(item => { item.disabled = true })
      const item = editing.dataset
      byId('plan-selection').textContent = editing.querySelector('strong').textContent
      markerVersion = item.marker
      clear.hidden = item.x === ''
      save.textContent = clear.hidden ? '配置する' : '移動する'
      form.hidden = false
      x.value = x.defaultValue = percent(item.x)
      y.value = y.defaultValue = percent(item.y)
      showPreview()
      x.focus()
    }
  }
  form.oninput = showPreview
  image.onclick = event => {
    if (!editing || busy || pending) return
    const rect = image.getBoundingClientRect()
    if (!(rect.width > 0 && rect.height > 0)) return
    x.value = percent(Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width)))
    y.value = percent(Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height)))
    x.dispatchEvent(new Event('input', { bubbles: true }))
    y.dispatchEvent(new Event('input', { bubbles: true }))
  }
  byId('plan-cancel').onclick = () => {
    if (busy || pending) return
    const button = editing.querySelector('button')
    editing = null
    form.reset()
    review.hidden = true
    save.disabled = clear.disabled = false
    form.hidden = alert.hidden = reload.hidden = preview.hidden = true
    editButtons.forEach(item => { item.disabled = !ready })
    button.focus()
  }
  function markerFields(action) {
    const fields = new FormData(form)
    const item = editing.dataset
    fields.set('equipment_id', item.equipment)
    fields.set('equipment_version', item.version)
    fields.set('marker_version', markerVersion)
    fields.set('action', action)
    if (action === 'clear') {
      fields.delete('x')
      fields.delete('y')
    } else {
      fields.set('x', (x.valueAsNumber / 100).toFixed(6))
      fields.set('y', (y.valueAsNumber / 100).toFixed(6))
    }
    return fields
  }
  async function renew(fields) {
    const response = await fetchSameOrigin(reload.href, { cache: 'no-store' })
    if (!response.ok) throw Error()
    const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
    const fresh = doc.getElementById('plan-form')
    if (!fresh || !form.dataset.actor || fresh.dataset.actor !== form.dataset.actor ||
        fresh.getAttribute('action') !== form.getAttribute('action') ||
        ['department_id', 'id', 'plan', 'revision'].some(name => fresh.elements[name].value !== fields.get(name)) ||
        !doc.querySelector(`#plan-list [data-equipment="${fields.get('equipment_id')}"] button`)) throw Error()
    const token = fresh.elements.csrf.value
    form.elements.csrf.value = token
    if (byId('account-options')) byId('account-options').elements.csrf.value = token
    fields.set('csrf', token)
    login.hidden = true
  }
  async function submit(action) {
    if (!editing || busy || !ready || !review.hidden) return
    const retry = action === 'clear' ? clear : save
    if (retry.disabled) return
    const fields = pending ?? markerFields(action)
    busy = true
    form.setAttribute('aria-busy', 'true')
    const controls = form.querySelectorAll('button, input')
    controls.forEach(field => { field.disabled = true })
    let conflict, blocked = false
    try {
      if (!login.hidden) await renew(fields)
      const response = await fetchSameOrigin(form.action, {
        method: 'POST', body: fields, headers: { 'X-FaciFolio-Save': 'attachments' }
      })
      const url = response.headers.get('X-FaciFolio-Detail')
      if (response.status === 204 && url?.startsWith('/?page=attachments&')) {
        location.replace(url)
        return
      }
      login.hidden = response.status !== 401 && response.status !== 403
      const error = await response.json()
      blocked = response.status === 409 && error.reason === 'IDEMPOTENCY_CONFLICT'
      // 最新位置付きの競合は受付照合後にのみ返るため、再送でも比較に進める。
      if (response.status === 409 && error.reason === 'VERSION_CONFLICT' && error.latest) {
        pending = null
        conflict = error.latest
      }
      if (pending || blocked || response.status >= 500 || response.status < 400 || error.reason === 'IDEMPOTENCY_IN_PROGRESS') {
        pending = fields
        alert.textContent = error.message || ''
      } else {
        alert.textContent = error.message || '保存できませんでした。'
        if (error.key) form.elements.key.value = error.key
      }
      if (conflict) {
        clear.textContent = '配置を解除'
        const latest = conflict.x === null ? '未配置' : '左から' + percent(conflict.x) + '%、上から' + percent(conflict.y) + '%'
        const input = action === 'clear' ? '解除' : '左から' + x.value + '%、上から' + y.value + '%'
        alert.textContent += ' 最新の位置：' + latest + ' ／ 今回の入力：' + input
        review.onclick = () => {
          markerVersion = String(conflict.version)
          clear.hidden = conflict.x === null
          save.textContent = clear.hidden ? '配置する' : '移動する'
          review.hidden = alert.hidden = reload.hidden = true
          save.disabled = clear.disabled = false
          x.focus()
        }
      }
    } catch {
      if (login.hidden) pending = fields
      alert.textContent = login.hidden ? '' : '同じ職員・図面・設備の編集権限を確認できませんでした。'
    }
    busy = false
    if (pending) {
      alert.textContent += ' 保存結果が未確定です。入力は保持しています。図面を再読込して現在の位置を確認してください。'
      if (!blocked) {
        retry.disabled = false
        retry.textContent = action === 'clear' ? '同じ解除を再送' : '同じ位置を再送'
      }
    } else {
      controls.forEach(field => { field.disabled = false })
    }
    if (!login.hidden) alert.textContent += ' 同じ職員で再ログイン後、再試行すると編集権限を確認します。'
    form.removeAttribute('aria-busy')
    if (conflict) {
      save.disabled = clear.disabled = true
      review.hidden = false
    }
    alert.hidden = reload.hidden = false
    alert.focus()
  }
  form.onsubmit = event => {
    event.preventDefault()
    return submit(clear.hidden ? 'place' : 'move')
  }
  clear.onclick = async () => {
    if (await window.confirmAction('配置を解除しますか', byId('plan-selection').textContent +
      ' の位置だけを解除します。設備と履歴は残ります。', '配置を解除', { danger: true })) return submit('clear')
  }
})()
