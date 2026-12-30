const setupForm = document.querySelector('.onboarding form')
setupForm?.addEventListener('submit', event => {
  if (setupForm.hasAttribute('aria-busy')) {
    event.preventDefault()
    return
  }
  setupForm.setAttribute('aria-busy', 'true')
  setupForm.querySelector('button').disabled = true
})

window.addEventListener('pageshow', () => {
  if (setupForm) {
    setupForm.removeAttribute('aria-busy')
    setupForm.querySelector('button').disabled = false
  }
})

// 戻る操作で完了画面や入力欄が復元されても、認証情報を再表示しない。
window.addEventListener('pagehide', () => {
  for (const field of document.querySelectorAll('.onboarding input[type=password]')) field.value = ''
  for (const entry of document.querySelectorAll('.handoff code')) {
    entry.textContent = '初回認証情報は再表示できません。未設定の場合は再発行を依頼してください。'
  }
})
