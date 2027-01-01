(() => {
  'use strict';

  const { byId, setupMenu } = window.FaciFolio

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
      if (await confirmAction('入力内容の破棄', '未保存の入力を破棄して移動しますか？', '破棄して移動', { danger: true })) {
        location.assign(destination)
      }
    }, true)
  }

  const guideDrawer = window.matchMedia('(max-width: 68rem)')
  function closeGuide(panel) {
    if (panel.open) panel.close()
    else panel.hidePopover()
  }
  guideDrawer.addEventListener('change', () => {
    const panel = document.querySelector('.ff-note:is(:popover-open, :modal)')
    if (!panel) return
    closeGuide(panel)
    document.querySelector(`.ff-guide-toggle[popovertarget="${CSS.escape(panel.id)}"]`)?.focus()
  })
  document.addEventListener('click', event => {
    const trigger = event.target.closest('.ff-guide-toggle')
    if (trigger && guideDrawer.matches) {
      event.preventDefault()
      trigger.popoverTargetElement?.showModal()
    }
    const dismiss = event.target.closest('.ff-guide-head button')
    const panel = dismiss?.closest('dialog')
    if (panel) closeGuide(panel)
  })
  document.addEventListener('focusin', event => {
    const panel = document.querySelector('.ff-note:popover-open')
    if (panel && event.target.popoverTargetElement !== panel && !panel.contains(event.target)) panel.hidePopover()
  })

  // Tab で次の操作に移ったとき、開いたパネルで移動先を隠さない。
  document.addEventListener('focusout', event => {
    const panel = event.target.closest('header')?.querySelector('.bar-panel:popover-open')
    const next = event.relatedTarget
    if (panel && next && next.popoverTargetElement !== panel && !panel.contains(next)) {
      panel.hidePopover()
    }
  })

  // 閉じるたびに要素を破棄し、Esc や遅れて届く close が次の確認を確定しないようにする。
  window.confirmAction = function (title, detail, action, { danger = false } = {}) {
    if (byId('action-confirm')) return Promise.resolve(false)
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
    if (danger) {
      proceed.className = 'danger'
      actions.append(proceed, cancel)
    } else {
      actions.append(cancel, proceed)
    }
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
})()
