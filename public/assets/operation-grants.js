(() => {
  'use strict';

  document.addEventListener('keydown', event => {
    const panel = event.target.closest('details[open]')
    if (!panel || event.key !== 'Escape' || event.defaultPrevented) return
    panel.open = false
    panel.querySelector('summary').focus()
  })

  document.addEventListener('submit', event => {
    const form = event.target
    const settings = form.closest('main')
    if (event.defaultPrevented || !settings || !form.matches('form.fields')) return
    if (settings.querySelector('form[aria-busy]')) {
      event.preventDefault()
      return
    }
    settings.querySelector('[data-grant-unknown]')?.remove()
    form.setAttribute('aria-busy', 'true')
    const status = document.createElement('p')
    status.setAttribute('role', 'status')
    status.textContent = `${form.querySelector('button').textContent}：処理中です。`
    form.after(status)
    // 読み込みを中止するとページは遷移せず、pageshow も発生しない。
    const listeners = new AbortController()
    const options = { signal: listeners.signal, once: true }
    function release() {
      listeners.abort()
      clearTimeout(timeout)
      form.removeAttribute('aria-busy')
      status.remove()
    }
    function unknown() {
      release()
      status.dataset.grantUnknown = ''
      status.className = 'alert'
      status.setAttribute('role', 'alert')
      status.tabIndex = -1
      status.textContent = '応答を確認できませんでした。処理結果は不明です。再送する前に別のタブで現在の設定を確認してください。'
      const link = document.createElement('a')
      const target = new URL(form.getAttribute('action') ?? location.href, location.href)
      const type = form.elements.namedItem('type_master_id')
      if (target.searchParams.get('page') === 'equipment-type' && type) {
        target.searchParams.set('type_master_id', type.value)
      }
      link.href = target.href
      link.target = '_blank'
      link.rel = 'noopener'
      link.textContent = '現在の設定を確認'
      status.append(link)
      form.after(status)
      status.focus()
    }
    const timeout = setTimeout(unknown, 15000)
    window.addEventListener('pagehide', release, options)
    window.navigation?.addEventListener('navigate', navigation => {
      navigation.signal.addEventListener('abort', unknown, options)
    }, options)
  })
})()
