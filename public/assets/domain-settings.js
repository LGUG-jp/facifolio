(() => {
  'use strict';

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
    const button = form.querySelector('button:not(.secondary)')
    const label = button.textContent
    form.querySelector('[data-save-unknown]')?.remove()
    form.ariaBusy = 'true'
    button.disabled = true
    button.textContent = '設定を保存中…'

    // 読み込みの中止では元の文書に留まり、pageshow は発生しない。
    function restore() {
      clearTimeout(timer)
      window.navigation?.removeEventListener('navigateerror', interrupted)
      window.removeEventListener('pagehide', restore)
      form.removeAttribute('aria-busy')
      button.disabled = false
      button.textContent = label
    }

    function interrupted() {
      restore()
      form.elements.confirm.checked = false
      const notice = document.createElement('p')
      notice.className = 'alert'
      notice.dataset.saveUnknown = ''
      notice.setAttribute('role', 'alert')
      notice.tabIndex = -1
      notice.textContent = '保存結果が未確定です。入力は保持しています。再送する前に、別のタブで現在の設定を確認してください。'
      const link = document.createElement('a')
      link.href = form.getAttribute('action')
      link.target = '_blank'
      link.rel = 'noopener'
      link.textContent = '現在の設定を確認（別タブ）'
      notice.append(link)
      form.elements.confirm.closest('label').before(notice)
      notice.focus()
    }

    const timer = setTimeout(interrupted, 30000)
    window.navigation?.addEventListener('navigateerror', interrupted)
    window.addEventListener('pagehide', restore)
  })
})()
