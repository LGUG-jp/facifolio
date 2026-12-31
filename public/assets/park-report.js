function setupReport(report) {
  if (!report) return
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
  report.addEventListener('input', () => { report.dataset.retained = '' })
  const status = document.createElement('p')
  status.setAttribute('role', 'status')
  status.tabIndex = -1
  report.after(status)

  report.addEventListener('submit', async event => {
    event.preventDefault()
    if (report.inert || report.querySelector('.report-columns :invalid')?.reportValidity() === false) return

    const button = event.submitter
    const saving = button.value === 'save'
    const body = new URLSearchParams(new FormData(report, button))
    const label = button.textContent
    report.inert = true
    report.setAttribute('aria-busy', 'true')
    button.textContent = status.textContent = saving ? '列設定を保存中…' : 'CSVを出力中…'
    try {
      const response = await fetch(report.getAttribute('action'), { method: 'POST', body, mode: 'same-origin' })
      const filename = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/i)?.[1]
      if (!saving && response.ok && filename && response.headers.get('Content-Type')?.startsWith('text/csv')) {
        const link = document.createElement('a')
        link.download = filename
        link.href = URL.createObjectURL(await response.blob())
        link.click()
        setTimeout(() => URL.revokeObjectURL(link.href), 0)
        document.querySelector('#main .alert[role=alert]')?.remove()
        status.textContent = 'CSVのダウンロードを開始しました。'
        return
      }

      // 保存後の転送先は選択行を一度だけ復元する。再取得せず、応答の本文をそのまま使う。
      const page = new DOMParser().parseFromString(await response.text(), 'text/html')
      const main = page.querySelector('main#main')
      // 権限失効などで帳票が返らないときは、応答の本文ではなく送信前の入力を残す。
      const next = main?.querySelector('form#report')
      if (!next) {
        const reason = [401, 403, 404].includes(response.status)
          ? 'ログイン状態と出力権限を確認してください。'
          : '処理結果を確認できません。'
        status.textContent = reason + ' 入力内容を控えてから画面を開き直してください。'
        status.focus()
        return
      }
      const result = main.querySelector(saving && response.ok ? '.success' : '[role=alert]')
      if (!result) {
        throw new Error('帳票画面の応答を確認できません。')
      }
      if (response.redirected) history.replaceState(null, '', response.url)
      // 列設定だけの更新では、開閉状態とドロワーを操作するボタンを引き継ぐ。
      const previous = document.getElementById('main')
      const navigation = previous.querySelector('.page-location')
      if (navigation) {
        main.querySelector('.page-location')?.remove()
        main.prepend(navigation)
      }
      previous.replaceWith(main)
      document.title = page.title
      setupReport(next)
      result.tabIndex = -1
      result.focus()
    } catch {
      status.textContent = saving ? '保存結果を確認できません。列設定を確認してから再試行してください。'
        : 'CSVを取得できません。通信状況を確認して再試行してください。'
      status.scrollIntoView({ block: 'nearest' })
    } finally {
      report.inert = false
      report.removeAttribute('aria-busy')
      button.textContent = label
      if (report.isConnected && document.activeElement !== status) button.focus({ preventScroll: true })
    }
  })
}

setupReport(document.getElementById('report'))
window.addEventListener('beforeunload', event => {
  if (!document.querySelector('#report[data-retained]')) return
  event.preventDefault()
  event.returnValue = true
})
