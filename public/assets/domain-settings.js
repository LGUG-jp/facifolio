// スクリプトを使えない場合は同じ確認欄を details の中で使う。
// 再確認中のフォームは送信内容の比較表示の直下に残す。
for (const panel of document.querySelectorAll('details.feature:not([open])')) {
  const summary = panel.querySelector('summary')
  const form = panel.querySelector('form')
  const dialog = document.createElement('dialog')
  dialog.className = 'sheet'
  dialog.setAttribute('aria-label', summary.getAttribute('aria-label'))
  summary.setAttribute('aria-haspopup', 'dialog')
  const cancel = document.createElement('button')
  cancel.type = 'button'
  cancel.className = 'secondary'
  cancel.textContent = 'キャンセル'
  cancel.addEventListener('click', () => dialog.close())
  const actions = form.querySelector('.actions')
  if (form.elements.enabled.value === '0') actions.append(cancel)
  else actions.prepend(cancel)
  cancel.autofocus = true
  dialog.append(form)
  panel.after(dialog)
  summary.addEventListener('click', event => {
    event.preventDefault()
    form.reset()
    dialog.showModal()
  })
}

const settings = document.querySelector('main')
settings.addEventListener('input', event => {
  const form = event.target.form
  if (form && event.target !== form.elements.confirm) form.elements.confirm.checked = false
})

settings.addEventListener('submit', event => {
  const form = event.target
  if (form.ariaBusy === 'true') {
    event.preventDefault()
    return
  }
  form.ariaBusy = 'true'
  const button = form.querySelector('button:not(.secondary)')
  button.disabled = true
  button.dataset.label = button.textContent
  button.textContent = '設定を保存中…'
})

window.addEventListener('pageshow', () => {
  for (const button of settings.querySelectorAll('button[data-label]')) {
    button.form.removeAttribute('aria-busy')
    button.disabled = false
    button.textContent = button.dataset.label
    delete button.dataset.label
  }
})
