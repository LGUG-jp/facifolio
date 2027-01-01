'use strict'

function addErrorDescription(field, id) {
  const hint = field.getAttribute('aria-describedby')
  field.setAttribute('aria-describedby', hint ? `${hint} ${id}` : id)
  field.setAttribute('aria-invalid', 'true')
}

function removeErrorDescription(field, id) {
  const ids = field.getAttribute('aria-describedby')?.split(/\s+/).filter(token => token !== id)
  if (ids?.length) field.setAttribute('aria-describedby', ids.join(' '))
  else field.removeAttribute('aria-describedby')
  field.removeAttribute('aria-invalid')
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

// 通常フォームの制約はブラウザーに任せ、検証結果だけを要約する。
// 独自の全件検証を持つ入力表・ダイアログはそれぞれの復帰処理を使う。
{
  const feedback = new WeakMap()
  let sequence = 0

  function removeFeedback(field) {
    const current = feedback.get(field)
    if (!current) return
    const { detail, link, summary } = current
    removeErrorDescription(field, detail.id)
    detail.remove()
    link.remove()
    if (!summary.querySelector('a')) summary.remove()
    feedback.delete(field)
  }

  function describe(field) {
    const label = field.labels[0]
    const title = [...label.childNodes].filter(node => node.nodeType === Node.TEXT_NODE)
      .map(node => node.textContent.trim()).join('')
    return title || field.getAttribute('aria-label') || label.firstElementChild?.textContent.trim() || field.name
  }

  document.addEventListener('invalid', event => {
    const field = event.target
    const form = field.form
    if (event.defaultPrevented || !form?.matches('form.fields, form.search[role=search]') ||
        form.matches('.csv-form, #report, #inspection') || form.noValidate ||
        !field.closest('.field, .onboarding .choice') || !field.labels?.length || field.closest('dialog, table') ||
        field.validity.customError || !field.getClientRects().length) return
    // サーバーが示した説明・再送方法は置き換えない。
    if (field.hasAttribute('aria-invalid') && !feedback.has(field)) return
    event.preventDefault()
    const existing = feedback.get(field)
    if (existing) {
      refresh(event)
      if (existing.summary.querySelector('a') === existing.link) existing.summary.focus()
      return
    }
    let summary = form.querySelector(':scope > .validation-summary')
    if (!summary) {
      summary = document.createElement('div')
      summary.className = 'validation-summary invalid'
      summary.tabIndex = -1
      summary.setAttribute('role', 'alert')
      summary.textContent = '入力内容を確認してください。'
      form.prepend(summary)
    }
    const link = document.createElement('a')
    const detail = document.createElement('span')
    const number = ++sequence
    if (!field.id) field.id = `validation-input-${number}`
    detail.id = `validation-message-${number}`
    detail.className = 'invalid'
    const message = validationExplanation(field)
    detail.textContent = `エラー：${message}`
    link.href = '#' + field.id
    link.textContent = `${describe(field)}：${message}`
    link.onclick = e => {
      e.preventDefault()
      field.focus()
    }
    summary.append(link)
    // 狭い検索条件では全幅の要約が説明を兼ねる。
    if (form.classList.contains('search')) {
      link.id = detail.id
    } else {
      field.closest('.field, .choice').append(detail)
    }
    addErrorDescription(field, detail.id)
    feedback.set(field, { detail, link, summary })
    if (summary.querySelector('a') === link) summary.focus()
  }, true)

  function refresh(event) {
    const field = event.target
    if (event.isComposing || composing.has(field)) return
    if (!feedback.has(field)) {
      // 台帳の 422 だけを解除し、競合・結果不明時の案内と離脱警告は残す。
      if (field.getAttribute('aria-invalid') !== 'true' || !field.closest('.ledger-form')) return
      if (field.tagName === 'SELECT' ? field.selectedOptions[0]?.defaultSelected : field.value === field.defaultValue) return
      const link = document.querySelector('[data-ledger-validation] a')
      const detail = document.getElementById(`error-${field.id}`)
      if (!detail || link?.getAttribute('href') !== `#${field.id}`) return
      feedback.set(field, { detail, link, summary: link.parentElement })
      return removeFeedback(field)
    }
    if (field.validity.valid) return removeFeedback(field)
    const { detail, link } = feedback.get(field)
    const message = validationExplanation(field)
    if (detail.textContent !== `エラー：${message}`) {
      detail.textContent = `エラー：${message}`
      link.textContent = `${describe(field)}：${message}`
    }
  }
  const composing = new WeakMap()
  document.addEventListener('compositionstart', ({ target }) => composing.set(target, target.value))
  document.addEventListener('compositionend', event => {
    const field = event.target
    const original = composing.get(field)
    composing.delete(field)
    if (field.value !== original) refresh(event)
  })
  document.addEventListener('input', refresh)
  document.addEventListener('change', event => {
    const form = event.target.form
    if (!form?.querySelector('.validation-summary')) return
    // 種別を選び直した際は対象外になった欄へ誘導しない。
    queueMicrotask(() => {
      for (const field of form.querySelectorAll('[aria-invalid=true]:disabled')) removeFeedback(field)
    })
  })
}
