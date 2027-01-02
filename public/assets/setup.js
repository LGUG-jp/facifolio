(() => {
  'use strict';

  const { byId } = window.FaciFolio

  let setupForm, timer
  const setupUnknown = document.querySelector('#setup-unknown')
  document.addEventListener('submit', event => {
    if (event.defaultPrevented || !event.target.matches('.onboarding form, form[data-credential]')) return
    if (setupForm) {
      event.preventDefault()
      return
    }
    setupForm = event.target
    timer = setTimeout(() => unlockSetup(true), 30000)
    if (setupUnknown) setupUnknown.hidden = true
    setupForm.setAttribute('aria-busy', 'true')
    const button = setupForm.querySelector('button')
    button.disabled = true
    if (setupForm.hasAttribute('data-credential')) {
      button.dataset.label = button.textContent
      button.textContent = '処理中…'
    }
  })

  function unlockSetup(unknown) {
    if (!setupForm?.hasAttribute('aria-busy')) return
    clearTimeout(timer)
    setupForm.removeAttribute('aria-busy')
    const button = setupForm.querySelector('button')
    button.disabled = false
    if (button.dataset.label) button.textContent = button.dataset.label
    setupForm = null
    if (setupUnknown && unknown) {
      setupUnknown.hidden = false
      setupUnknown.focus()
    }
  }

  window.addEventListener('pageshow', () => unlockSetup(false))
  // Esc で応答待ちを中止したときは元の文書に留まり、pageshow は発火しない。
  window.navigation?.addEventListener('navigateerror', () => unlockSetup(true))

  // 戻る操作で完了画面や入力欄が復元されても、認証情報を再表示しない。
  window.addEventListener('pagehide', () => {
    clearTimeout(timer)
    for (const field of document.querySelectorAll('main input[type=password]')) field.value = ''
    const issued = byId('issued-token')
    if (issued) issued.textContent = '一時認証情報は再表示できません。'
    for (const entry of document.querySelectorAll('.handoff code')) {
      entry.textContent = '初回認証情報は再表示できません。未設定の場合は再発行を依頼してください。'
    }
  })
})()
