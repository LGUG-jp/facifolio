const settings = document.querySelector('main')
settings.addEventListener('keydown', event => {
  const panel = event.target.closest('details[open]')
  if (!panel || event.key !== 'Escape' || event.defaultPrevented) return
  panel.open = false
  panel.querySelector('summary').focus()
})

settings.addEventListener('submit', event => {
  const form = event.target
  if (event.defaultPrevented || !form.matches('form.fields')) return
  if (settings.querySelector('form[aria-busy]')) {
    event.preventDefault()
    return
  }
  form.setAttribute('aria-busy', 'true')
  const status = document.createElement('p')
  status.setAttribute('role', 'status')
  status.textContent = `${form.querySelector('button').textContent}：処理中です。`
  form.after(status)
  window.addEventListener('pageshow', () => {
    form.removeAttribute('aria-busy')
    status.remove()
  }, { once: true })
})
