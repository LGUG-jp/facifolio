(() => {
  'use strict';

  const { byId } = window.FaciFolio

  const print = byId('dash-print')
  if (print) {
    print.hidden = false
    print.onclick = () => window.print()
  }

  // 再集計した文書で同じ操作に戻す。解消した警告の次の行を代わりに選ばない。
  const main = document.querySelector('main')
  const restore = history.state?.summaryLink
  if (restore && !history.state?.budgetSaved) {
    const link = Array.from(main.querySelectorAll('a')).find(a => a.href === restore)
    if (link) {
      for (let node = link.parentElement; node; node = node.parentElement) {
        if (node instanceof HTMLDetailsElement) node.open = true
      }
      link.focus({ preventScroll: true })
    }
    history.replaceState({ ...history.state, summaryLink: null }, '')
  }
  let separateTab = false
  main.addEventListener('click', event => {
    const link = event.target.closest('a[href]')
    if (!link || link.hash === link.getAttribute('href')) return
    history.replaceState({ ...history.state, summaryLink: link.href }, '')
    separateTab = link.target === '_blank'
  })
  function refresh() {
    // 予算を編集中なら入力・競合解決を中断せず、保存前の既存の再照合に委ねる。
    const form = byId('budget-form')
    if (!form?.hasAttribute('data-edited') && !form?.inert) location.reload()
  }
  window.addEventListener('pageshow', event => {
    if (event.persisted) refresh()
  })
  document.addEventListener('visibilitychange', () => {
    if (separateTab && !document.hidden) {
      separateTab = false
      refresh()
    }
  })
})()
