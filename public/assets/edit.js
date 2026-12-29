// 保存結果を受け取るまでは入力を画面に残す。自動再送や端末への永続保存はしない。
const pendingSaves = new WeakMap()
document.addEventListener('submit', async event => {
  const form = event.target
  const csv = form.matches('form[action="/?page=park-csv"], form[action="/?page=facility-csv"]')
  const utility = form.hasAttribute('data-utility')
  if (csv) {
    if ((event.submitter?.value || form.elements.namedItem('action')?.value) !== 'save') return
  } else if (!utility && !form.matches('form[action="/?page=facility-new"], form[action="/?page=facility-edit"], form[action="/?page=edit"], form[action="/?page=equipment"], form[action="/?page=fields"], form[action="/?page=new"]')) return
  event.preventDefault()
  const button = event.submitter ?? form.querySelector('button')
  if (!button || button.disabled) return
  if (utility) {
    // 別の保存が未確定の間に画面遷移して、再送用の入力を失わない。
    const pending = [...document.querySelectorAll('form[data-utility]')].find(other => other !== form && pendingSaves.has(other))
    if (pending) {
      pending.querySelector('.alert:not([hidden])')?.focus()
      return
    }
  }
  // CSV の操作ボタンも name="action" のため、フォームの属性から送信先を読む。
  const destination = new URL(form.getAttribute('action'), document.baseURI)
  const page = destination.searchParams.get('page')
  const body = pendingSaves.get(form) ?? new URLSearchParams(new FormData(form, event.submitter))
  pendingSaves.set(form, body)
  form.setAttribute('aria-busy', 'true')
  for (const control of form.elements) {
    if (control.type === 'text') control.readOnly = true
    else control.disabled = true
  }
  const caption = button.textContent
  button.textContent = '保存中…'
  let reply
  try {
    const response = await fetch(destination, {
      method: 'POST', body, mode: 'same-origin', redirect: 'error',
      headers: { 'X-FaciFolio-Save': page }, signal: AbortSignal.timeout(15000),
    })
    const detail = response.headers.get('X-FaciFolio-Detail')
    const continuing = page === 'equipment' && body.get('continue') === '1'
    const prefix = utility ? '/?page=utility&' : continuing ? '/?page=equipment&mode=new&' : page.startsWith('facility-') ? '/?page=facilities&' : '/?page=parks&'
    if (response.status === 204 && detail?.startsWith(prefix)) {
      form.dataset.saved = 'true'
      if (utility) {
        // 同じ月の連続保存ではフラグメントだけ変わる場合も候補と版を再取得する。
        history.replaceState(null, '', detail)
        location.reload()
      } else {
        location.replace(continuing || detail.includes('#') ? detail : detail + '#detail')
      }
      return
    }
    if (utility && response.headers.has('X-FaciFolio-Error')) {
      const failure = await response.json()
      form.removeAttribute('aria-busy')
      pendingSaves.delete(form)
      for (const control of form.elements) {
        control.disabled = false
        control.readOnly = false
        control.removeAttribute('aria-invalid')
        control.removeAttribute('aria-describedby')
      }
      button.textContent = caption
      const alert = form.querySelector('.alert')
      alert.hidden = false
      alert.id = 'error-' + (body.get('contract_key') || 'create')
      alert.textContent = failure.message
      if (response.status === 422 || response.status === 409) form.elements.key.value = failure.key
      if (failure.reason === 'VERSION_CONFLICT') {
        alert.append(` 最新：${failure.latest.reading_date} ／ 入力：${body.get('reading_date')} `)
        const revise = document.createElement('button')
        revise.type = 'button'
        revise.textContent = '最新値を確認して再編集'
        button.disabled = true
        revise.onclick = () => {
          form.elements.version.value = failure.latest.version
          button.disabled = false
          revise.remove()
          form.elements.reading_date.focus()
        }
        alert.append(revise)
      }
      if (response.status === 409 || response.status >= 500) {
        const reload = document.createElement('a')
        reload.href = location.href
        reload.textContent = '入力を破棄して最新値を再読込'
        reload.onclick = event => { event.preventDefault(); location.reload() }
        alert.append(' ', reload)
      }
      if (response.status === 500) alert.append(` 識別子：${failure.request}`)
      const field = form.elements.namedItem(failure.field)
      if (field?.id) {
        field.setAttribute('aria-invalid', 'true')
        field.setAttribute('aria-describedby', alert.id)
        const link = document.createElement('a')
        link.href = '#' + field.id
        link.textContent = '入力欄へ'
        alert.append(' ', link)
      }
      alert.focus()
      return
    }
    if ((csv && response.ok) || response.headers.has('X-FaciFolio-Error')) {
      reply = new DOMParser().parseFromString(await response.text(), 'text/html')
    }
  } catch (error) {
    if (!(error instanceof TypeError) && !(utility && error instanceof SyntaxError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
  }
  form.removeAttribute('aria-busy')
  const outcome = reply?.querySelector(csv ? '#csv-saved, main .alert:not([hidden])' : 'main .alert:not([hidden])')
  if (outcome) {
    document.title = reply.title
    document.body.replaceWith(reply.body)
    document.dispatchEvent(new Event('facifolio:form'))
    outcome.focus()
    return
  }
  if (utility) {
    const alert = form.querySelector('.alert')
    alert.replaceChildren(document.querySelector('#utility-unknown').content.cloneNode(true))
    alert.hidden = false
    alert.focus()
    button.textContent = '同じ内容で再送'
    button.disabled = false
    return
  }
  const warning = document.querySelector('#unknown')
  if (warning) {
    if (page === 'facility-new') {
      const list = warning.querySelector('a')
      const url = new URL(list.href)
      url.searchParams.set('department_id', body.get('department_id'))
      list.href = url
    }
    // 直前の競合通知は「未保存」と断定しているため、結果不明の案内と併記しない。
    for (const previous of document.querySelectorAll('main > .alert:not(#unknown), .comparison, .comparison + p, form[action="/?page=facility-edit"] .choice, form[action="/?page=edit"] .choice')) {
      previous.hidden = true
    }
    if (!warning.querySelector('dl')) {
      const values = document.createElement('dl')
      for (const select of form.querySelectorAll('select')) {
        if (select.closest('[hidden]')) continue
        const label = document.createElement('dt')
        label.textContent = select.labels[0].firstChild.textContent
        const selected = document.createElement('dd')
        selected.textContent = select.selectedOptions[0]?.textContent ?? ''
        values.append(label, selected)
      }
      if (values.childElementCount) warning.append(values)
    }
    warning.hidden = false
    warning.focus()
  } else {
    document.querySelector('main .alert').textContent = '保存結果がわかりません。一覧で確認してください。'
  }
  button.textContent = '同じ内容で再送'
  button.disabled = false
})
