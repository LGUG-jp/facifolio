// スクリプトを使えない場合は同じ確認欄を details の中で使う。
// 再確認中のフォームは送信内容の比較表示の直下に残す。
for (const panel of document.querySelectorAll('details.feature:not([open])')) {
  const summary = panel.querySelector('summary')
  const form = panel.querySelector('form')
  const dialog = document.createElement('dialog')
  dialog.className = 'sheet'
  dialog.setAttribute('aria-label', summary.textContent)
  const cancel = document.createElement('button')
  cancel.type = 'button'
  cancel.className = 'secondary'
  cancel.textContent = 'キャンセル'
  cancel.addEventListener('click', () => dialog.close())
  form.querySelector('.actions').prepend(cancel)
  dialog.append(form)
  panel.after(dialog)
  summary.addEventListener('click', event => {
    event.preventDefault()
    form.reset()
    dialog.showModal()
  })
}
