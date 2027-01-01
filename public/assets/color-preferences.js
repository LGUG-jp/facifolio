(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio
  const root = document.documentElement

  function setupColors() {
    const dialog = byId('color-options')
    if (!dialog) {
      root.dataset.theme = 'navy'
      return
    }
    const form = dialog.querySelector('form')
    const selects = [...form.querySelectorAll('select')]
    const status = form.querySelector('[role=status]')
    const cancel = form.querySelector('[data-cancel]')
    const save = form.querySelector('[type=submit]')
    const theme = field => field.value || form.elements.base.value
    const screenTheme = () => theme(form.elements.namedItem(form.dataset.scope) || form.elements.base)
    let saved = screenTheme()
    const unchanged = () => selects.every(field => field.selectedOptions[0].defaultSelected)
    let saving = false
    root.dataset.theme = saved

    function preview(color) {
      for (const field of selects) field.previousElementSibling.dataset.theme = theme(field)
      root.dataset.theme = color
      status.hidden = true
      cancel.textContent = 'キャンセル'
      save.disabled = unchanged()
    }
    form.onchange = event => preview(theme(event.target))
    form.querySelector('[data-defaults]').onclick = () => {
      for (const field of selects) field.value = field.name === 'base' ? 'navy' : ''
      preview(screenTheme())
    }
    cancel.onclick = () => dialog.close()
    dialog.oncancel = event => {
      if (saving) event.preventDefault()
    }
    dialog.onclose = () => {
      form.reset()
      preview(saved)
    }
    preview(saved)

    form.onsubmit = async event => {
      event.preventDefault()
      if (saving || save.disabled) return
      const data = new FormData(form)
      data.set('version', form.dataset.version)
      saving = true
      for (const field of form.elements) field.disabled = true
      status.hidden = false
      status.className = 'info'
      status.textContent = '配色を保存しています…'
      try {
        const response = await fetchSameOrigin(form.action, { method: 'POST', body: data })
        const result = await response.json()
        if (!response.ok) {
          status.className = 'alert'
          status.textContent = result.message
          return
        }
        if (result.version !== Number(form.dataset.version) + 1) throw new Error('保存した版を確認できません。')
        form.dataset.version = String(result.version)
        for (const field of selects) {
          for (const option of field.options) option.defaultSelected = option.selected
        }
        saved = screenTheme()
        cancel.textContent = '閉じる'
        status.className = 'success'
        status.textContent = '配色を保存しました。'
      } catch {
        status.className = 'alert'
        status.textContent = '保存結果を確認できません。画面を再読み込みして配色を確認してください。'
      } finally {
        saving = false
        for (const field of form.elements) field.disabled = false
        save.disabled = unchanged()
        if (dialog.isConnected) {
          root.dataset.theme = saved
          cancel.focus()
        }
      }
    }
  }
  setupColors()
  document.addEventListener('facifolio:form', setupColors)
  // 台帳の部分更新で本人メニューの項目が差し替わっても開けるようにする。
  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-colors]')
    if (!trigger) return
    const drawer = trigger.closest('dialog[open]')
    byId('account-options').hidePopover()
    drawer?.close()
    byId(drawer ? 'menu-toggle' : 'account-toggle').focus()
    byId('color-options').showModal()
  })
})()
