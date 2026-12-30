const report = document.getElementById('report')
if (report) {
  const scope = report.querySelector('#report-scope')
  const rows = [...scope.querySelectorAll('input[type=checkbox]')]
  const columns = [...report.querySelectorAll('input[type=number]')]
  const order = report.querySelector('#report-order')
  const count = report.querySelector('#report-count')

  function showScope() {
    const selected = rows.filter(row => row.checked).length
    const all = report.elements.scope.value === 'all'
    count.textContent = all && selected ? '選択中 ' + selected + '件。全件出力するには選択を解除してください。'
      : '出力対象 ' + (all ? rows.length : selected) + '件 ／ 選択中 ' + selected + '件'
  }
  scope.addEventListener('change', event => {
    if (event.target.type === 'checkbox' && event.target.checked) report.elements.scope.value = 'selected'
    showScope()
  })

  function showOrder() {
    const used = columns.filter(input => input.value !== '').sort((a, b) => a.valueAsNumber - b.valueAsNumber)
    const values = new Set(used.map(input => input.value))
    const duplicate = values.size < used.length
    for (const input of columns) {
      const repeated = input.value && used.some(other => other !== input && other.value === input.value)
      input.setCustomValidity(repeated ? 'ほかの項目と異なる列順を指定してください。' : '')
      if (repeated) input.setAttribute('aria-invalid', 'true')
      else input.removeAttribute('aria-invalid')
    }
    order.classList.toggle('invalid', duplicate)
    order.textContent = duplicate ? '列順が重複しています。赤枠の列順を確認してください。'
      : used.length + '列　' + used.map(input => input.closest('tr').querySelector('[name^=heading_]').value || '（列名未入力）').join(' → ')
  }
  report.querySelector('.report-columns').addEventListener('input', showOrder)
  showOrder()
  showScope()
  let dirty = false
  report.addEventListener('input', () => { dirty = true })
  report.addEventListener('submit', event => {
    if (event.submitter?.value === 'save') {
      if (columns.some(input => !input.reportValidity())) event.preventDefault()
      else dirty = false
    }
  })
  window.addEventListener('beforeunload', event => {
    if (!dirty) return
    event.preventDefault()
    event.returnValue = true
  })
}
