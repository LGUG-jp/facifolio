(() => {
  'use strict';

  const byId = id => document.getElementById(id)

  function normalizeSearch(value) {
    return value.normalize('NFKC').toLowerCase().replace(/[ぁ-ゖ]/g, ch => String.fromCharCode(ch.charCodeAt(0) + 96))
  }

  function fetchSameOrigin(url, { signal, timeout = 15000, redirect, ...options } = {}) {
    const deadline = AbortSignal.timeout(timeout)
    return fetch(url, {
      ...options, mode: 'same-origin',
      // 台帳詳細は認証切れの転送を検知し、通常のページ遷移へ戻す。自動追従はしない。
      redirect: redirect === 'manual' ? 'manual' : 'error',
      signal: signal ? AbortSignal.any([signal, deadline]) : deadline,
    })
  }

  // 収納式ではリンクから戻っても本文を覆わない。広い画面の開閉は別に保持する。
  function setupMenu(expanded) {
    const sidebar = document.querySelector('#ledger-sidebar')
    const drawer = document.querySelector('#menu-drawer')
    const menuButton = document.querySelector('#menu-toggle')
    const closeMenu = document.querySelector('#menu-close')
    const compact = matchMedia('(max-width: 68rem)')
    const state = {
      expanded,
      setExpanded(value) {
        state.expanded = value
        syncMenu()
      },
      dispose() {
        compact.removeEventListener('change', placeMenu)
      },
    }
    function syncMenu() {
      const docked = !compact.matches && state.expanded
      sidebar.hidden = !compact.matches && !state.expanded
      menuButton.hidden = docked
      menuButton.setAttribute('aria-expanded', String(docked || drawer.open))
    }
    function placeMenu() {
      const moveFocus = sidebar.contains(document.activeElement) || document.activeElement === menuButton
      sidebar.querySelector(':popover-open')?.hidePopover()
      if (drawer.open) drawer.close()
      if (compact.matches) drawer.append(sidebar)
      else drawer.after(sidebar)
      syncMenu()
      if (moveFocus) (menuButton.hidden ? closeMenu : menuButton).focus()
    }
    closeMenu.hidden = false
    menuButton.addEventListener('click', () => {
      if (compact.matches) drawer.showModal()
      else state.expanded = true
      syncMenu()
      closeMenu.focus()
    })
    closeMenu.addEventListener('click', () => {
      if (drawer.open) drawer.close()
      else state.expanded = false
      syncMenu()
      menuButton.focus()
    })
    drawer.addEventListener('close', syncMenu)
    drawer.addEventListener('click', event => {
      if (!event.defaultPrevented && event.target.closest('a')) drawer.close()
    })
    compact.addEventListener('change', placeMenu)
    placeMenu()
    return state
  }

  function addErrorDescription(field, id) {
    const hint = field.getAttribute('aria-describedby')
    if (!hint?.split(/\s+/).includes(id)) field.setAttribute('aria-describedby', hint ? `${hint} ${id}` : id)
    field.setAttribute('aria-invalid', 'true')
  }

  function removeErrorDescription(field, id) {
    const ids = field.getAttribute('aria-describedby')?.split(/\s+/).filter(token => token && token !== id)
    if (ids?.length) field.setAttribute('aria-describedby', ids.join(' '))
    else field.removeAttribute('aria-describedby')
    // ヒントや単位だけが残った場合はエラー扱いにしない。
    if (!ids?.some(token => token.startsWith('error-') || token.startsWith('validation-message-'))) {
      field.removeAttribute('aria-invalid')
    }
  }

  function validationExplanation(field) {
    const state = field.validity
    if (state.badInput) return '入力形式を確認してください。'
    if (state.valueMissing) {
      if (field.type === 'file') return 'ファイルを選択してください。'
      if (field.type === 'checkbox') return '内容を確認してチェックしてください。'
      return field.tagName === 'SELECT' ? '選択してください。' : '入力してください。'
    }
    if (state.rangeUnderflow) return `${field.min}以上で入力してください。`
    if (state.rangeOverflow) return `${field.max}以下で入力してください。`
    if (state.stepMismatch && field.type === 'number' && (!field.step || field.step === '1')) return '整数で入力してください。'
    return field.validationMessage
  }

  window.FaciFolio = Object.freeze({
    byId, normalizeSearch, fetchSameOrigin, setupMenu, addErrorDescription, removeErrorDescription, validationExplanation,
  })
})()
