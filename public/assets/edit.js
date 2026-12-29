// 保存結果を受け取るまでは入力を画面に残す。自動再送や端末への永続保存はしない。
const pendingSaves = new WeakMap()
document.addEventListener('submit', async event => {
  const form = event.target
  const csv = form.matches('form[action="/?page=park-csv"], form[action="/?page=facility-csv"]')
  if (csv) {
    if ((event.submitter?.value || form.elements.namedItem('action')?.value) !== 'save') return
  } else if (!form.matches('form[action="/?page=facility-new"], form[action="/?page=facility-edit"], form[action="/?page=edit"], form[action="/?page=equipment"], form[action="/?page=fields"], form[action="/?page=new"]')) return
  event.preventDefault()
  const button = event.submitter ?? form.querySelector('button')
  if (!button || button.disabled) return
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
  button.textContent = '保存中…'
  let reply
  try {
    const response = await fetch(destination, {
      method: 'POST', body, mode: 'same-origin', redirect: 'error',
      headers: { 'X-FaciFolio-Save': page }, signal: AbortSignal.timeout(15000),
    })
    const detail = response.headers.get('X-FaciFolio-Detail')
    const continuing = page === 'equipment' && body.get('continue') === '1'
    const prefix = continuing ? '/?page=equipment&mode=new&' : page.startsWith('facility-') ? '/?page=facilities&' : '/?page=parks&'
    if (response.status === 204 && detail?.startsWith(prefix)) {
      form.dataset.saved = 'true'
      location.replace(continuing || detail.includes('#') ? detail : detail + '#detail')
      return
    }
    if ((csv && response.ok) || response.headers.has('X-FaciFolio-Error')) {
      reply = new DOMParser().parseFromString(await response.text(), 'text/html')
    }
  } catch (error) {
    if (!(error instanceof TypeError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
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
