(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio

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
      count.textContent = all && selected ? '選択中 ' + selected.toLocaleString('ja-JP') + '件。全件出力するには選択を解除してください。'
        : '出力対象 ' + (all ? rows.length : selected).toLocaleString('ja-JP') + '件'
    }
    scope.addEventListener('input', event => {
      if (event.target.type === 'checkbox' && event.target.checked) report.elements.scope.value = 'selected'
      showScope()
    })

    // 他の欄を編集しても、サーバーから返ったエラーを消さない。
    const rejected = new Map()
    for (const input of report.querySelectorAll('.report-columns [aria-invalid=true]')) {
      rejected.set(input, byId('error_' + input.id).textContent)
      input.addEventListener('input', () => rejected.delete(input), { once: true })
    }
    function explain(input, message) {
      input.setCustomValidity(message)
      byId('error_' + input.id).textContent = message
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
    // 列設定の保存には出力範囲と目的は不要。ブラウザーの最初の吹き出しではなく全件を案内する。
    report.noValidate = true
    const summary = document.createElement('div')
    summary.className = 'alert'
    summary.setAttribute('role', 'alert')
    summary.tabIndex = -1
    summary.hidden = true
    report.prepend(summary)
    const purpose = report.elements.purpose
    const serverError = document.querySelector('#main > .alert[role=alert]')
    const rejectedField = report.querySelector('[aria-invalid=true]')
    if (serverError && rejectedField) {
      const link = serverError.querySelector('a')
      if (link) link.textContent = fieldLabel(rejectedField) + '：' + link.textContent
      rejectedField.addEventListener('input', () => serverError.remove(), { once: true })
    }
    let exporting = false

    function fieldLabel(input) {
      if (input === purpose) return '出力目的'
      const row = input.closest('tr')
      return `${row.rowIndex}行目・${row.cells[0].textContent}の${input.labels[0].textContent}`
    }

    function showErrors() {
      const links = []
      function add(field, label) {
        const link = document.createElement('a')
        link.href = '#' + field.id
        link.textContent = label
        links.push(' ', link)
      }
      const scopeError = report.querySelector('#scope-error')
      const selected = rows.some(row => row.checked)
      const all = report.elements.scope.value === 'all'
      scopeError.textContent = !exporting ? '' : !rows.length ? '一覧の絞り込み条件を見直してください。'
        : all && selected ? '選択を解除するか、選んだ台帳のみを指定してください。'
        : !all && !selected ? '出力する台帳を選んでください。' : ''
      scopeError.hidden = !scopeError.textContent
      if (!scopeError.hidden) {
        scope.setAttribute('aria-invalid', 'true')
        add(scope, '出力範囲')
      } else scope.removeAttribute('aria-invalid')
      if (!columns.some(input => input.value)) explain(columns[0], '出力する項目に列順を指定してください。')
      for (const input of report.querySelectorAll('.report-columns :invalid')) {
        add(input, fieldLabel(input))
      }
      if (!exporting) {
        byId('purpose-error').textContent = ''
        purpose.removeAttribute('aria-invalid')
      } else if (!purpose.validity.valid) {
        byId('purpose-error').textContent = purpose.validity.valueMissing ? '出力目的を入力してください。' : purpose.validationMessage
        purpose.setAttribute('aria-invalid', 'true')
        add(purpose, '出力目的')
      }
      summary.hidden = !links.length
      summary.replaceChildren('入力エラー：次の項目を修正してください。', ...links)
      return links.length > 0
    }

    report.querySelector('.report-columns').addEventListener('input', showOrder)
    report.elements.purpose.addEventListener('input', event => {
      byId('purpose-error').textContent = ''
      event.target.removeAttribute('aria-invalid')
    })
    showOrder()
    showScope()
    report.addEventListener('input', () => {
      report.dataset.retained = ''
      if (!summary.hidden) showErrors()
    })
    const status = document.createElement('p')
    status.setAttribute('role', 'status')
    status.tabIndex = -1
    report.after(status)

    report.addEventListener('submit', async event => {
      event.preventDefault()
      if (report.inert) return
      const button = event.submitter
      const saving = button.value === 'save'
      exporting = !saving
      if (showErrors()) {
        summary.focus()
        return
      }
      const body = new URLSearchParams(new FormData(report, button))
      const label = button.textContent
      report.inert = true
      report.setAttribute('aria-busy', 'true')
      button.textContent = status.textContent = saving ? '列設定を保存中…' : 'CSVを出力中…'
      try {
        const action = report.getAttribute('action')
        const pageName = new URL(action, document.baseURI).searchParams.get('page')
        let response = await fetchSameOrigin(action, {
          method: 'POST', body, timeout: saving ? 30000 : 120000,
          headers: saving ? { 'X-FaciFolio-Save': pageName } : undefined,
        })
        // 列保存後の選択行は一度だけ復元できる。通知された同じ帳票の本文だけを取得する。
        if (saving && response.status === 204) {
          const detail = response.headers.get('X-FaciFolio-Detail')
          if (!detail?.startsWith(`/?page=${pageName}&`)) throw new Error('帳票の復帰先を確認できません。')
          response = await fetchSameOrigin(detail, { cache: 'no-store' })
        }
        const filename = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/i)?.[1]
        if (!saving && response.ok && filename && response.headers.get('Content-Type')?.startsWith('text/csv')) {
          const link = document.createElement('a')
          link.download = filename
          link.href = URL.createObjectURL(await response.blob())
          link.click()
          setTimeout(() => URL.revokeObjectURL(link.href), 0)
          document.querySelector('#main > .alert[role=alert]')?.remove()
          status.textContent = 'CSVのダウンロードを開始しました。'
          return
        }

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
        if (saving && response.ok) history.replaceState(null, '', response.url)
        // 列設定だけの更新では、開閉状態とドロワーを操作するボタンを引き継ぐ。
        const previous = byId('main')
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
        status.focus()
      } finally {
        report.inert = false
        report.removeAttribute('aria-busy')
        button.textContent = label
        if (report.isConnected && document.activeElement !== status) button.focus({ preventScroll: true })
      }
    })
  }

  setupReport(byId('report'))
  window.addEventListener('beforeunload', event => {
    if (!document.querySelector('#report[data-retained]')) return
    event.preventDefault()
    event.returnValue = true
  })
})()
