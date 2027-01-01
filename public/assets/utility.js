(() => {
  'use strict';

  const billing = document.querySelector('form[data-billing]')
  if (billing) {
    const fields = billing.elements
    function syncAmounts() {
      if (billing.dataset.savePending) return
      const state = fields.usage_state.value
      // 値は消さず、選び直したときに復元できるよう送信対象からだけ外す。
      fields.usage_amount.disabled = state === 'unknown' || state === 'no_bill'
      fields.amount_yen.disabled = state === 'no_bill'
    }
    fields.usage_state.addEventListener('change', () => {
      syncAmounts()
      const alert = billing.querySelector('.alert')
      for (const field of [fields.usage_amount, fields.amount_yen]) {
        if (field.disabled && alert.querySelector(`a[href="#${field.id}"]`)) {
          window.FaciFolio.removeErrorDescription(field, alert.id)
          alert.hidden = true
          alert.replaceChildren()
        }
      }
    })
    window.addEventListener('pageshow', syncAmounts)
    // 保存失敗時に共通処理が全欄を有効に戻すため、再編集時にも状態を反映する。
    new MutationObserver(syncAmounts).observe(billing, { attributes: true, attributeFilter: ['data-save-pending'] })
    syncAmounts()
  }

  // 登録成功後は再読込するため、他の検針日や新規契約の扱いを送信前に確かめる。
  const contractForms = [...document.querySelectorAll('form[data-utility]:not([data-billing])')]
  function changed(form) {
    return [...form.querySelectorAll('input:not([type=hidden])')].some(input => input.validity.badInput || input.value !== input.defaultValue)
  }
  for (const form of contractForms) {
    let approved = false
    form.addEventListener('submit', async event => {
      if (approved || !contractForms.some(other => other !== form && changed(other))) return
      // 確認中は通常送信と document の保存処理を止め、確定時だけ同じボタンで再送出する。
      event.preventDefault()
      event.stopPropagation()
      if (!await confirmAction('この欄だけ保存',
        '別の欄にも未保存の入力があります。保存に成功すると、別の欄の入力は破棄されます。', 'この欄だけ保存する', { danger: true })) return
      approved = true
      try {
        form.requestSubmit(event.submitter)
      } finally {
        approved = false
      }
    })
  }
  // 保存中と結果不明時は別の入力を開始させず、失敗して修正可能になったら解除する。
  const savingContract = new MutationObserver(() => {
    const pending = contractForms.find(form => form.dataset.savePending)
    for (const form of contractForms) form.inert = Boolean(pending && pending !== form)
  })
  for (const form of contractForms) savingContract.observe(form, { attributes: true, attributeFilter: ['aria-busy'] })
  window.addEventListener('beforeunload', event => {
    if (contractForms.some(form => form.dataset.saved)) return
    if (!contractForms.some(form => changed(form) || form.dataset.savePending)) return
    event.preventDefault()
    event.returnValue = true
  })
})()
