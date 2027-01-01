(() => {
  'use strict';

  const { byId } = window.FaciFolio

  // 種別を切り替えても未送信の値は画面内に残す。対象外の列は送信しない。
  function showLedgerFields() {
    const type = document.querySelector('#type_master_id')
    if (!type) return
    for (const group of document.querySelectorAll('[data-target-type]')) {
      const target = group.dataset.targetType
      group.hidden = target !== '' && target !== type.value
      for (const input of group.querySelectorAll('input, select')) input.disabled = group.hidden
    }
    for (const link of document.querySelectorAll('.comparison a[data-field]')) {
      const field = byId(link.dataset.field)
      if (field.disabled) link.removeAttribute('href')
      else link.href = '#' + field.id
    }
  }
  showLedgerFields()
  document.addEventListener('facifolio:form', showLedgerFields)
  document.addEventListener('change', event => {
    if (event.target.id === 'type_master_id') showLedgerFields()
    const select = event.target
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
