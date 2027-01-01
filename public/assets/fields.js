(() => {
  'use strict';

  const { byId } = window.FaciFolio

  // 状態だけを送った欄の下書きは、保存失敗後も同じ定義の欄に限って戻す。
  const drafts = new Map()
  const stateSelector = '[data-target-type] select[aria-controls]'
  document.addEventListener('formdata', event => {
    const states = event.target.querySelectorAll(stateSelector)
    if (!states.length) return
    drafts.clear()
    for (const state of states) {
      if (state.disabled || state.value === 'entered') continue
      const field = byId(state.getAttribute('aria-controls'))
      const id = field.id.slice('field_'.length)
      drafts.set(field.id, {
        value: field.value, revision: event.formData.get('revision_' + id), type: event.formData.get('datatype_' + id),
      })
    }
  })

  function syncState(state) {
    const field = byId(state.getAttribute('aria-controls'))
    field.disabled = state.disabled || state.value !== 'entered'
  }

  function updateLinks() {
    for (const link of document.querySelectorAll('.comparison a[data-field], .alert a[href^="#field_"], .alert a[data-field]')) {
      link.dataset.field ??= link.hash.slice(1)
      const field = byId(link.dataset.field)
      const target = field?.disabled ? field.closest('[data-target-type]')?.querySelector('select[aria-controls]') : field
      if (!target || target.disabled) link.removeAttribute('href')
      else link.href = '#' + target.id
    }
  }

  // 種別を切り替えても未送信の値は画面内に残す。対象外の列は送信しない。
  function showLedgerFields() {
    const type = byId('type_master_id')
    for (const group of document.querySelectorAll('[data-target-type]')) {
      const target = group.dataset.targetType
      group.hidden = !!type && target !== '' && target !== type.value
      for (const input of group.querySelectorAll('input, select')) input.disabled = group.hidden
      const state = group.querySelector('select[aria-controls]')
      if (state) syncState(state)
    }
    updateLinks()
  }
  showLedgerFields()
  document.addEventListener('facifolio:form', () => {
    showLedgerFields()
    for (const [key, draft] of drafts) {
      const field = byId(key)
      if (!field?.disabled || field.readOnly) continue
      const id = key.slice('field_'.length)
      const controls = field.form.elements
      if (controls['state_' + id]?.disabled === false && controls['revision_' + id].value === draft.revision
          && controls['datatype_' + id].value === draft.type) field.value = draft.value
    }
    drafts.clear()
  })
  document.addEventListener('change', event => {
    const select = event.target
    if (select.id === 'type_master_id') showLedgerFields()
    if (select.matches(stateSelector)) {
      syncState(select)
      updateLinks()
    }
    const dialog = document.querySelector('#department-change')
    if (!dialog || select.id !== 'department_id') return
    const next = select.value
    select.value = [...select.options].find(item => item.defaultSelected)?.value ?? ''
    if (!next || next === select.value) return
    dialog.returnValue = 'cancel'
    dialog.addEventListener('close', () => {
      if (dialog.returnValue === 'switch') {
        const nextPage = new URL(select.form.action)
        for (const field of select.form.querySelectorAll('input[name^="back_"], input[name=q], input[name=layout]')) {
          if (field.value) nextPage.searchParams.set(field.name, field.value)
        }
        nextPage.searchParams.set('department_id', next)
        select.form.dataset.discard = 'true'
        location.replace(nextPage)
      } else select.focus()
    }, { once: true })
    dialog.showModal()
  })
})()
