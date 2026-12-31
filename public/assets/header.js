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

if (document.querySelector('.page-location #menu-toggle')) {
  let menu = setupMenu(true)
  document.addEventListener('facifolio:form', () => {
    menu?.dispose()
    menu = document.querySelector('.page-location #menu-toggle') ? setupMenu(menu?.expanded ?? true) : null
  })
}

// 保存失敗で本文が入れ替わった場合も、その画面の破棄確認・復帰条件を使う。
function setupEntryReturn() {
  const button = document.querySelector('[data-entry-return]')
  if (!button) return
  const exit = document.querySelector(button.dataset.entryReturn)
  if (!exit) return
  button.textContent = exit.textContent.trim()
  button.hidden = false
  button.addEventListener('click', event => {
    if (event.defaultPrevented) return
    if (exit.matches('summary')) {
      exit.parentElement.open = true
      exit.focus()
      exit.parentElement.scrollIntoView({ block: 'center' })
    } else {
      exit.click()
    }
  })
}
setupEntryReturn()
document.addEventListener('facifolio:form', setupEntryReturn)

// ヘッダーと本文で同じ離脱確認を使う。確認・保存のためのフォーム送信は対象外。
if (document.querySelector('[data-guard-navigation]')) {
  const touched = new Set()
  document.addEventListener('facifolio:form', () => touched.clear())
  document.addEventListener('input', event => {
    if (event.target.closest('main form[method="post"]')) touched.add(event.target)
  })
  function hasChanges() {
    if (document.querySelector('main[data-unsaved-input], main [data-save-unknown], main [data-grant-unknown], main form[aria-busy="true"]')) return true
    for (const field of touched) {
      if (!field.isConnected || field.closest('dialog:not([open])')) continue
      if (field.type === 'checkbox' || field.type === 'radio') {
        if (field.checked !== field.defaultChecked) return true
      } else if (field.type === 'select-one') {
        const initial = field.querySelector('option[selected]') ?? field.querySelector('option:enabled')
        if (field.selectedOptions[0] !== initial) return true
      } else if (field.value !== field.defaultValue) return true
    }
    return false
  }
  document.addEventListener('click', async event => {
    if (event.defaultPrevented) return
    const link = event.target.closest('header a, main a, [data-entry-return]')
    if (!link || link.dataset.entryReturn === 'main .discard > summary') return
    if (link.matches('a')) {
      if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
      if (link.matches(':not([href]), [download]') || (link.target && link.target !== '_self')) return
      if (link.href.includes('#') && link.origin === location.origin
        && link.pathname === location.pathname && link.search === location.search) return
    }
    if (!hasChanges()) return
    event.preventDefault()
    const destination = link.href || document.querySelector(link.dataset.entryReturn).href
    if (await confirmAction('入力内容の破棄', '未保存の入力を破棄して移動しますか？', '破棄して移動')) {
      location.assign(destination)
    }
  }, true)
}

// Tab で次の操作に移ったとき、開いたパネルで移動先を隠さない。
document.addEventListener('focusout', event => {
  const panel = event.target.closest('header')?.querySelector('.bar-panel:popover-open')
  const next = event.relatedTarget
  if (panel && next && next.popoverTargetElement !== panel && !panel.contains(next)) {
    panel.hidePopover()
  }
})

// 閉じるたびに要素を破棄し、Esc や遅れて届く close が次の確認を確定しないようにする。
window.confirmAction = function (title, detail, action) {
  if (document.getElementById('action-confirm')) return Promise.resolve(false)
  const dialog = document.createElement('dialog')
  dialog.id = 'action-confirm'
  dialog.className = 'sheet ff-confirm'
  const heading = document.createElement('h2')
  heading.id = 'action-confirm-title'
  heading.textContent = title
  dialog.setAttribute('aria-labelledby', heading.id)
  const details = document.createElement('div')
  details.id = 'action-confirm-details'
  details.className = 'ff-details'
  details.tabIndex = 0
  details.textContent = detail
  dialog.setAttribute('aria-describedby', details.id)
  const actions = document.createElement('div')
  actions.className = 'actions'
  const cancel = document.createElement('button')
  cancel.type = 'button'
  cancel.className = 'secondary'
  cancel.autofocus = true
  cancel.textContent = 'キャンセル'
  cancel.onclick = () => dialog.close()
  const proceed = document.createElement('button')
  proceed.type = 'button'
  proceed.textContent = action
  proceed.onclick = () => dialog.close('proceed')
  actions.append(cancel, proceed)
  dialog.append(heading, details, actions)
  document.body.append(dialog)
  return new Promise(resolve => {
    dialog.onclose = () => {
      dialog.remove()
      resolve(dialog.returnValue === 'proceed')
    }
    dialog.showModal()
  })
}
