(() => {
  'use strict';

  let unsaved = Boolean(document.querySelector('main [role="alert"]:not([hidden])'))

  window.addEventListener('beforeunload', event => {
    if (!unsaved || document.querySelector('form[data-saved]')) return
    event.preventDefault()
    event.returnValue = true
  })

  function showDestination() {
    const destination = document.querySelector('#destination_id')
    if (destination) document.querySelector('#chosen-park').textContent = destination.value ? destination.selectedOptions[0].textContent : ''
  }
  window.addEventListener('pageshow', showDestination)
  document.addEventListener('facifolio:form', showDestination)

  document.addEventListener('input', event => {
    if (!event.target.closest('form[action="/?page=equipment"]')) return
    unsaved = true
    document.querySelector('#entry-dirty')?.removeAttribute('hidden')
    if (event.target.id === 'destination_id') showDestination()
    if (event.target.id === 'destination_id' || event.target.id === 'record_source') {
      document.querySelector('#confirm').checked = false
    }
  })

  // 破棄の確認は JavaScript が無効でも details 内のリンクで行う。
  document.addEventListener('click', event => {
    if (!event.target.closest('.discard a') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
    if (document.querySelector('form[aria-busy]')) {
      event.preventDefault()
      return
    }
    unsaved = false
  })

  // 別の公園の設備を開いた場合も、応答消失後に照合するのは選択した移設先。
  document.addEventListener('submit', event => {
    const form = event.target
    if (!form.matches('form[action="/?page=equipment"]')) return
    unsaved = true
    document.querySelector('#entry-dirty')?.setAttribute('hidden', '')
    const destination = form.elements.namedItem('destination_id')?.value
    const link = document.querySelector('#unknown a')
    if (destination && link) {
      const detail = new URL(link.href)
      detail.searchParams.set('id', destination)
      link.href = detail.href
    }
  })

  // 連続登録のときだけ、次の個体の先頭欄から入力を再開する。
  if (document.querySelector('main > .success')) document.querySelector('#name')?.focus({ preventScroll: true })
})()
