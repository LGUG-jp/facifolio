const setupForm = document.querySelector('.onboarding form')
const setupUnknown = document.querySelector('#setup-unknown')
setupForm?.addEventListener('submit', event => {
  if (setupForm.hasAttribute('aria-busy')) {
    event.preventDefault()
    return
  }
  if (setupUnknown) setupUnknown.hidden = true
  setupForm.setAttribute('aria-busy', 'true')
  setupForm.querySelector('button').disabled = true
})

function unlockSetup(event) {
  if (!setupForm?.hasAttribute('aria-busy')) return
  setupForm.removeAttribute('aria-busy')
  setupForm.querySelector('button').disabled = false
  if (setupUnknown && event.type === 'navigateerror') {
    setupUnknown.hidden = false
    setupUnknown.focus()
  }
}

window.addEventListener('pageshow', unlockSetup)
// Esc で応答待ちを中止したときは元の文書に留まり、pageshow は発火しない。
window.navigation?.addEventListener('navigateerror', unlockSetup)

// 戻る操作で完了画面や入力欄が復元されても、認証情報を再表示しない。
window.addEventListener('pagehide', () => {
  for (const field of document.querySelectorAll('.onboarding input[type=password]')) field.value = ''
  for (const entry of document.querySelectorAll('.handoff code')) {
    entry.textContent = '初回認証情報は再表示できません。未設定の場合は再発行を依頼してください。'
  }
})
