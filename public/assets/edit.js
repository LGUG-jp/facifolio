// 保存結果を受け取るまでは入力を画面に残す。自動再送や端末への永続保存はしない。
document.addEventListener('submit', async event => {
  const form = event.target
  if (!form.matches('form[action="/?page=edit"]')) return
  event.preventDefault()
  const button = form.querySelector('button')
  if (button.disabled) return
  const body = new URLSearchParams(new FormData(form))
  button.disabled = true
  const input = form.querySelector('#name')
  if (input) input.readOnly = true
  const reviewed = form.querySelector('#reviewed')
  if (reviewed) reviewed.disabled = true
  let reply
  try {
    const response = await fetch(form.action, {
      method: 'POST', body, mode: 'same-origin', redirect: 'error',
      headers: { 'X-FaciFolio-Save': 'edit' }, signal: AbortSignal.timeout(15000),
    })
    const detail = response.headers.get('X-FaciFolio-Detail')
    if (response.status === 204 && detail?.startsWith('/?page=parks&')) {
      location.replace(detail + '#detail')
      return
    }
    if (response.headers.has('X-FaciFolio-Error')) {
      reply = new DOMParser().parseFromString(await response.text(), 'text/html')
    }
  } catch (error) {
    if (!(error instanceof TypeError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
  }
  if (reply?.querySelector('main .alert:not([hidden])')) {
    document.title = reply.title
    document.body.replaceWith(reply.body)
    document.querySelector('main .alert').focus()
    return
  }
  const warning = document.querySelector('#unknown')
  if (warning) {
    // 直前の競合通知は「未保存」と断定しているため、結果不明の案内と併記しない。
    for (const previous of document.querySelectorAll('main > .alert:not(#unknown), .comparison, .comparison + p, .fields .choice')) {
      previous.hidden = true
    }
    warning.hidden = false
    warning.focus()
  } else {
    document.querySelector('main .alert').textContent = '保存結果がわかりません。一覧で確認してください。'
  }
  button.textContent = '同じ内容で再送'
  button.disabled = false
})
