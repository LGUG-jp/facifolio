// 明細の離脱警告は edit.js が担当する。検針日と新規契約は別々のフォームに入力できる。
const contractForms = document.querySelectorAll('form[data-utility]:not([data-billing])')
for (const form of contractForms) {
  form.addEventListener('input', () => {
    form.toggleAttribute('data-dirty', [...form.querySelectorAll('input:not([type=hidden])')]
      .some(input => input.value !== input.defaultValue))
  })
}
window.addEventListener('beforeunload', event => {
  if (![...contractForms].some(form => !form.dataset.saved && (form.hasAttribute('data-dirty') || form.hasAttribute('aria-busy')))) return
  event.preventDefault()
  event.returnValue = true
})
