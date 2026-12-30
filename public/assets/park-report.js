const report = document.getElementById('report')
if (report) {
  const scope = report.querySelector('#report-scope')
  const rows = [...scope.querySelectorAll('input[type=checkbox]')]
  const columns = [...report.querySelectorAll('input[name^=order_]')]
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

  // 他の欄を編集しても、サーバーから返ったエラーを消さない。
  const rejected = new Map()
  for (const input of report.querySelectorAll('.report-columns [aria-invalid=true]')) {
    rejected.set(input, document.getElementById('error_' + input.id).textContent)
    input.addEventListener('input', () => rejected.delete(input), { once: true })
  }
  function explain(input, message) {
    input.setCustomValidity(message)
    document.getElementById('error_' + input.id).textContent = message
    if (message) input.setAttribute('aria-invalid', 'true')
    else input.removeAttribute('aria-invalid')
  }

  function showOrder() {
    const used = columns.filter(input => input.value !== '')
    const counts = new Map()
    for (const input of used) counts.set(input.value, (counts.get(input.value) ?? 0) + 1)
    const names = []
    for (const input of columns) {
      const heading = input.closest('tr').querySelector('[name^=heading_]')
      const invalid = input.value && !/^[1-9][0-9]{0,5}$/.test(input.value)
      explain(input, invalid ? '1～999999の整数で入力してください。'
        : counts.get(input.value) > 1 ? '列順が重複しています。' : '')
      explain(heading, input.value ? rejected.get(heading) || (!heading.value.trim() ? '出力列名を入力してください。' : '') : '')
      if (input.value) names.push({ position: Number(input.value), title: heading.value })
    }
    const invalid = report.querySelector('.report-columns :invalid')
    order.classList.toggle('invalid', Boolean(invalid))
    order.textContent = invalid ? '列順と出力列名のエラーを修正してください。'
      : names.length + '列　' + names.sort((a, b) => a.position - b.position).map(item => item.title).join(' → ')
  }
  report.querySelector('.report-columns').addEventListener('input', showOrder)
  report.elements.purpose.addEventListener('input', event => {
    document.getElementById('purpose-error').textContent = ''
    event.target.removeAttribute('aria-invalid')
  })
  showOrder()
  showScope()
  let dirty = report.hasAttribute('data-retained')
  let submitting = false
  report.addEventListener('input', () => { dirty = true })
  window.addEventListener('pageshow', () => { submitting = false })
  report.addEventListener('submit', event => {
    // 列設定の保存では出力目的は不要。出力後もこの画面に残る場合は編集状態を保つ。
    if (submitting || report.querySelector('.report-columns :invalid')?.reportValidity() === false) {
      event.preventDefault()
      return
    }
    submitting = true
  })
  window.addEventListener('beforeunload', event => {
    if (submitting) {
      submitting = false
      return
    }
    if (!dirty) return
    event.preventDefault()
    event.returnValue = true
  })
}
