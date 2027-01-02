(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio
  const get = id => byId(`maintenance-${id}`)
  if (history.state?.maintenanceSaved) {
    history.replaceState({ ...history.state, maintenanceSaved: false }, '')
    if (get('saved')) get('saved').hidden = false
    get('detail')?.focus()
  }
  const form = get('form')
  if (!form) return
  const fields = form.elements
  const view = get('view')
  const mode = get('mode')
  const targets = get('targets')
  const years = get('years')
  const items = JSON.parse(form.dataset.items)
  const previous = JSON.parse(form.dataset.years)
  const message = get('message')
  const submit = get('submit')
  const project = form.projectEditor?.(get, show)
  const equipment = new Map()
  for (const option of get('equipment').content.querySelectorAll('[data-facility]')) {
    const id = option.dataset.facility
    if (!equipment.has(id)) equipment.set(id, [])
    equipment.get(id).push(option)
  }
  let opener
  let action
  let dirty = false
  let pending = false
  let uncertain = false
  let blocked = false
  let rebased = false

  function show(element, visible) {
    element.hidden = !visible
    if (element.matches('fieldset')) element.disabled = !visible
    if (element.matches('label')) element.querySelector('input, select, textarea').disabled = !visible
  }

  function rowFor(list, template) {
    const row = get(template).content.firstElementChild.cloneNode(true)
    const remove = row.querySelector('button')
    remove.onclick = async () => {
      if (!await confirmAction('行の削除', 'この行の入力を破棄しますか？', '行を削除', { danger: true })) return
      dirty = true
      const next = row.nextElementSibling || row.previousElementSibling
      row.remove()
      if (list === targets) project?.refreshLinks()
      if (list.childElementCount === 1) next.querySelector('button').disabled = true
      next.querySelector('input, select').focus()
    }
    remove.disabled = !list.childElementCount
    if (list.firstElementChild) list.firstElementChild.querySelector('button').disabled = false
    list.append(row)
    return Object.fromEntries([...row.querySelectorAll('[data-field]')].map(input => [input.dataset.field, input]))
  }

  function addTarget(id) {
    const { facility_id: facility, equipment_id: asset } = rowFor(targets, 'target')
    if (id) facility.value = id
    if (project) return project.addCase(facility, equipment)
    facility.onchange = () => {
      asset.replaceChildren(new Option('全体', ''))
      for (const option of equipment.get(facility.value) || []) asset.append(option.cloneNode(true))
    }
    facility.onchange()
    return facility
  }

  function configureAmount(input) {
    input.required = action === 'order' || mode.value === 'ordered'
    input.previousElementSibling.textContent = input.required ? '契約額（円・必須）' : '予定額（円・空欄は不明）'
  }

  function addYear(fy, plan) {
    const { year, amount, item } = rowFor(years, 'year')
    year.value = fy
    configureAmount(amount)
    amount.value = plan?.planned ?? ''
    if (project) return year
    year.oninput = () => {
      item.replaceChildren(new Option('指定なし', ''))
      for (const [code, name] of Object.entries(items[year.value] || {})) item.add(new Option(`費目：${name}`, code))
      item.parentElement.hidden = item.options.length === 1
    }
    year.oninput()
    if (plan?.item && Object.hasOwn(items[fy] || {}, plan.item)) item.value = plan.item
    return year
  }

  get('add-target').onclick = () => {
    dirty = true
    addTarget().focus()
  }
  get('add-year').onclick = () => {
    dirty = true
    const last = years.lastElementChild.querySelector('input')
    addYear(last.value ? Number(last.value) + 1 : '').focus()
  }

  function configureContract() {
    const order = action === 'order'
    const outsourced = fields.method?.value === 'outsourced'
    const confirmed = order || (action === 'create' && mode.value === 'ordered')
    const hasYears = order || (action === 'create' && mode.value !== 'direct')
    if (project) {
      show(get('provider'), confirmed)
      project.configure(action, opener, confirmed, equipment)
    } else {
      show(fields.vendor_id.parentElement, order || outsourced)
      show(fields.provider.parentElement, !confirmed && !(outsourced && fields.vendor_id.value))
      show(fields.ordered_on.parentElement, confirmed)
      mode.querySelector('[value="ordered"]').disabled = !outsourced
    }
    fields.vendor_id.required = confirmed
    get('vendor-label').textContent = confirmed ? '契約先（必須）' : '委託先（未選択なら担当先を入力）'
    years.hidden = get('add-year').hidden = !hasYears
    if (hasYears && !years.childElementCount) {
      if (order) for (const [fy, plan] of Object.entries(previous)) addYear(fy, plan)
      if (!years.childElementCount) addYear(form.dataset.year)
    }
    for (const input of years.querySelectorAll('[data-field]')) {
      input.disabled = !hasYears
      if (input.dataset.field === 'amount') configureAmount(input)
    }
  }
  if (!project) fields.method.onchange = () => {
    if (fields.method.value !== 'outsourced' && mode.value === 'ordered') mode.value = 'planned'
    configureContract()
  }
  if (!project) fields.vendor_id.onchange = configureContract
  mode.onchange = configureContract

  function clearError() {
    message.hidden = true
    message.replaceChildren()
    for (const field of form.querySelectorAll('[aria-invalid]')) {
      field.removeAttribute('aria-invalid')
      field.removeAttribute('aria-describedby')
    }
  }

  function error(text, field) {
    clearError()
    message.hidden = false
    message.textContent = text
    if (field && !field.matches(':disabled, [type=hidden]')) {
      field.setAttribute('aria-invalid', 'true')
      field.setAttribute('aria-describedby', message.id)
      const jump = document.createElement('button')
      jump.type = 'button'
      jump.className = 'secondary'
      jump.textContent = '入力欄へ移動'
      jump.onclick = () => field.focus()
      message.append(' ', jump)
    }
    message.focus()
  }

  view.addEventListener('click', event => {
    const button = event.target.closest('[data-action]')
    if (!button) return
    opener = button
    action = button.dataset.action
    form.reset()
    clearError()
    dirty = blocked = uncertain = false
    targets.replaceChildren()
    years.replaceChildren()
    fields.action.value = action
    fields.contract_id.disabled = action === 'create'
    const payment = button.closest('[data-payment]')
    fields.payment_id.disabled = !payment
    get('title').textContent = button.textContent
    get('context').textContent = action === 'create' ? '' : get('detail').querySelector('h3').textContent
    for (const part of form.querySelectorAll('[data-for]')) show(part, part.dataset.for.split(' ').includes(action))
    project?.reset()
    if (action === 'create') addTarget(form.dataset.facility)
    if (action === 'classify') {
      const fy = button.dataset.year
      const row = previous[fy]
      get('item-title').textContent = `${fy}年度 ／ 現在：${button.parentElement.firstChild.textContent.trim()} ／ 執行済 ${Number(row.paid).toLocaleString('ja-JP')}円`
      const select = fields.namedItem('item')
      select.replaceChildren(new Option('未対応（予算集計外）', ''))
      for (const [code, name] of Object.entries(items[fy] || {})) select.add(new Option(`費目：${name}`, code))
      if (row.item && !Object.hasOwn(items[fy] || {}, row.item)) {
        const inactive = new Option('現在の費目は無効です。変更先を選択してください', row.item)
        inactive.disabled = true
        select.add(inactive)
      }
      select.value = row.item
      select.onchange = () => select.setCustomValidity(select.value === row.item ? '現在とは異なる計上先を選択してください。' : '')
      select.onchange()
    }
    configureContract()
    if (payment) {
      const p = JSON.parse(payment.dataset.payment)
      fields.payment_id.value = p.id
      fields.year.value = p.year
      fields.date.value = p.date
      fields.amount.value = p.amount
      get('context').append(` ／ 支払 #${p.id}　${p.date}　${Number(p.amount).toLocaleString('ja-JP')}円`)
    }
    const cancelDate = form.dataset.status === 'cancelled' ? '訂正日' : '取消日'
    get('date-label').textContent = ({ change: '変更日', cancel: cancelDate }[action] || '支払日') + '（必須）'
    get('amount-label').textContent = (action === 'change' ? '変更後契約額' : '支払額') + '（円・必須）'
    submit.classList.toggle('danger', ['cancel', 'void'].includes(action))
    submit.textContent = button.textContent
    submit.disabled = false
    view.hidden = true
    form.hidden = false
    get('title').focus()
  })

  form.oninput = () => { dirty = true }
  window.addEventListener('beforeunload', event => {
    if (!dirty && !pending && !uncertain) return
    event.preventDefault()
    event.returnValue = true
  })
  get('close').onclick = async () => {
    if (uncertain || blocked || rebased) {
      if (await confirmAction('入力の破棄', '入力を破棄し、最新の登録状況を読み込みますか？', '破棄して再読込', { danger: true })) {
        dirty = uncertain = false
        location.reload()
      }
      return
    }
    if (dirty && !await confirmAction('入力の破棄', '入力を破棄しますか？', '破棄して戻る', { danger: true })) return
    dirty = false
    form.hidden = true
    view.hidden = false
    opener.focus()
  }

  function serialize(list) {
    return JSON.stringify([...list.children].map(row => Object.fromEntries(
      [...row.querySelectorAll('[data-field]')].map(input => [input.dataset.field, input.value])
    )))
  }

  function errorField(name) {
    if (project) {
      const field = project.errorField(name)
      if (field) return field
    }
    const match = /^(years|targets)(?:\.(\d+)\.(\w+))?$/.exec(name)
    if (!match) return fields.namedItem(name)
    const row = get(match[1]).children[match[2] || 0]
    return row?.querySelector(match[3] ? `[data-field="${match[3]}"]` : '[data-field]')
  }

  function lock(value) {
    pending = value
    form.setAttribute('aria-busy', String(value))
    for (const section of form.querySelectorAll('fieldset:not([hidden])')) section.disabled = value || uncertain || blocked
    get('close').disabled = value
    submit.disabled = value || blocked
    submit.textContent = value ? '保存中…' : uncertain ? '同じ内容で再送' : opener.textContent
  }

  function latestLink() {
    const link = document.createElement('a')
    link.href = location.href
    link.target = '_blank'
    link.rel = 'noopener'
    link.textContent = '最新の登録状況を別タブで確認'
    message.append(' ', link)
  }

  function conflict() {
    blocked = true
    latestLink()
    const reload = document.createElement('button')
    reload.type = 'button'
    reload.className = 'secondary'
    reload.textContent = '最新値と比較'
    message.append(' ', reload)
    reload.onclick = async () => {
      reload.disabled = true
      try {
        const response = await fetchSameOrigin(location.href)
        if (!response.ok) throw new Error()
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
        const fresh = doc.getElementById(form.id)
        const detail = doc.getElementById('maintenance-detail')
        if (!fresh || fresh.dataset.user !== form.dataset.user || fresh.elements.department_id.value !== fields.department_id.value ||
            (action !== 'create' && (!detail || fresh.elements.contract_id.value !== fields.contract_id.value))) {
          message.append(' 現在の権限と対象を確認できません。入力を転記してから再読込してください。')
          return
        }
        if (action !== 'create') {
          const comparison = detail.cloneNode(true)
          for (const button of comparison.querySelectorAll('button, a, [id]')) button.remove()
          comparison.removeAttribute('id')
          message.append(' 最新の登録内容', comparison)
        }
        const order = opener.closest('[data-order-id]')
        const selector = order ? `[data-order-id="${order.dataset.orderId}"] ` :
          action === 'correct' || action === 'void' ? `[data-payment-id="${fields.payment_id.value}"] ` : ''
        if (!doc.querySelector(`${selector}[data-action="${action}"]`) || fresh.dataset.items !== form.dataset.items ||
            fresh.dataset.status !== form.dataset.status || (['cancel', 'classify', 'order'].includes(action) && fresh.dataset.years !== form.dataset.years) ||
            fresh.elements.vendor_id.innerHTML !== fields.vendor_id.innerHTML ||
            ['target', 'equipment'].some(key => !doc.getElementById(get(key).id).content.isEqualNode(get(key).content)) ||
            fresh.elements.confirm_kind?.parentElement.textContent !== fields.confirm_kind?.parentElement.textContent ||
            Object.keys(JSON.parse(fresh.dataset.years)).join() !== Object.keys(previous).join()) {
          message.append(' 対象・候補または操作権限が変わりました。入力を転記してから再読込してください。')
          return
        }
        const resume = document.createElement('button')
        resume.type = 'button'
        resume.textContent = '最新値を確認して再編集'
        resume.onclick = () => {
          for (const name of ['key', 'revision', 'csrf']) fields[name].value = fresh.elements[name].value
          for (const option of fields.year.options) option.textContent = fresh.elements.year.options[option.index].textContent
          project?.reconfirm()
          blocked = false
          rebased = true
          dirty = true
          clearError()
          lock(false)
          get('title').focus()
        }
        message.append(resume)
      } catch {
        reload.disabled = false
        message.append(' 最新値を取得できませんでした。')
      }
    }
  }

  let payload
  const unknownSave = '保存結果が不明です。入力を保持しています。未反映の場合のみ24時間以内に再送してください。'

  function reauthenticate() {
    const login = document.createElement('a')
    login.href = '/?page=login'
    login.target = '_blank'
    login.rel = 'noopener'
    login.textContent = '別のタブで再ログイン'
    const resume = document.createElement('button')
    resume.type = 'button'
    resume.textContent = '同じ職員で登録先を再確認'
    message.append(' ', login, ' ', resume)
    resume.onclick = async () => {
      resume.disabled = true
      get('close').disabled = true
      try {
        const response = await fetchSameOrigin(location.href)
        if (!response.ok) throw Error()
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
        const fresh = doc.getElementById(form.id)
        if (!fresh || !form.dataset.user || fresh.dataset.user !== form.dataset.user ||
            fresh.getAttribute('action') !== form.getAttribute('action') ||
            fresh.elements.department_id.value !== fields.department_id.value ||
            (action !== 'create' && fresh.elements.contract_id.value !== fields.contract_id.value)) throw Error()
        const token = fresh.elements.csrf.value
        fields.csrf.value = token
        if (byId('account-options')) byId('account-options').elements.csrf.value = token
        if (uncertain) payload.set('csrf', token)
        blocked = false
        error(uncertain ? unknownSave : '同じ職員と登録先を確認しました。入力内容を確認してください。')
        if (uncertain) latestLink()
      } catch {
        error('同じ職員と登録先を確認できません。' + (uncertain ? unknownSave : '入力を保持しています。'))
        latestLink()
        reauthenticate()
      } finally {
        lock(false)
      }
    }
  }

  form.onsubmit = async event => {
    event.preventDefault()
    if (pending || blocked) return
    if (uncertain) {
      if (!await confirmAction('保存の再送', '24時間以内で、未反映であることを確認しましたか？', '同じ内容で再送')) return
    } else {
      const settlements = action === 'cancel' ? Array.from(form.querySelectorAll('[data-settlement]'),
        input => ({ year: input.dataset.settlement, amount: input.value })) : []
      if (['change', 'cancel', 'correct', 'void', 'revise'].includes(action)) {
        const impact = settlements.length ? settlements.map(row =>
          `${row.year}年度 精算額 ${Number(row.amount).toLocaleString('ja-JP')}円`).join('\n') : action === 'cancel' ? '全年度の予定を取り消します。' : ''
        const amount = fields.amount.disabled ? '' : `${fields.year.value}年度 ${Number(fields.amount.value).toLocaleString('ja-JP')}円`
        if (!await confirmAction(`${opener.textContent}の確認`, `${get('context').textContent}\n${impact}${amount}\n理由：${fields.reason.value}`,
          opener.textContent, { danger: ['cancel', 'void'].includes(action) })) return
      }
      if (action === 'classify') {
        const selected = fields.namedItem('item').selectedOptions[0]
        if (!selected || !await confirmAction('計上先の変更', `${get('item-title').textContent}\n予定・未払・支払の計上先を「${selected.textContent}」に変更しますか？`, '変更する')) return
      }
      payload = new FormData(form)
      if (action === 'classify') payload.set('year', opener.dataset.year)
      if (settlements.length) payload.set('settlements', JSON.stringify(settlements))
      if (project) project.serialize(payload, action)
      else if (action === 'create') payload.set('targets', serialize(targets))
      if (action === 'create' || action === 'order') payload.set('years', years.hidden ? '[]' : serialize(years))
    }
    clearError()
    lock(true)
    let response, data
    try {
      response = await fetchSameOrigin(form.getAttribute('action'), { method: 'POST', body: payload, timeout: 30000 })
      data = await response.json()
    } catch {
      data = null
    }
    if (response?.ok && data?.ok && Number.isInteger(data.id)) {
      dirty = pending = uncertain = false
      const url = new URL(location.href)
      url.searchParams.set('selected', data.id)
      url.hash = 'maintenance-detail'
      history.replaceState({ ...history.state, maintenanceSaved: true }, '', url)
      location.reload()
      return
    }
    const versionConflict = response?.status === 409 && data?.reason === 'VERSION_CONFLICT'
    const denied = [401, 403].includes(response?.status)
    // 受付照合より前の拒否は、先行する保存が未反映である証拠にならない。
    uncertain = !versionConflict && (uncertain || !data?.message ||
      (response.status >= 500 && data.reason !== 'DB_BUSY_RETRYABLE'))
    blocked = denied || response?.status === 404 || response?.status === 409
    if (uncertain) {
      const reason = response?.status < 500 ? data?.message || '' : data?.request ? `（障害識別子 ${data.request}）` : ''
      error(reason + (blocked && !denied ? '保存結果が不明です。入力を保持しています。登録状況を確認してください。' : unknownSave))
      latestLink()
    } else {
      if (!blocked && data.key) fields.key.value = data.key
      lock(false)
      error(data.message, data.field ? errorField(data.field) : null)
      if (versionConflict) conflict()
      else if (blocked) latestLink()
    }
    if (denied) reauthenticate()
    lock(false)
  }
})()
