(() => {
  'use strict';

  const { byId, addErrorDescription, removeErrorDescription } = window.FaciFolio

  // 確定時の競合では edit.js が本文だけを置き換える。
  function initCsv() {
    const input = byId('csv')
    if (!input) return
    const alert = document.querySelector('main > .alert:not([hidden])')
    if (alert) csvCorrections(input, alert)
    const sizeError = document.createElement('small')
    sizeError.className = 'invalid'
    sizeError.id = 'error-csv-size'
    sizeError.hidden = true
    input.after(sizeError)
    const checkSize = () => {
      const message = new Blob([input.value]).size > 262144 ? 'CSVを256 KiB以内に分けてください。' : ''
      input.setCustomValidity(message)
      if (!message && sizeError.hidden) return
      sizeError.hidden = !message
      sizeError.textContent = message
      if (message) {
        addErrorDescription(input, sizeError.id)
      } else {
        removeErrorDescription(input, sizeError.id)
        byId('csv-size-summary')?.remove()
      }
    }
    input.addEventListener('invalid', event => {
      event.preventDefault()
      let summary = byId('csv-size-summary')
      if (!summary) {
        summary = document.createElement('div')
        summary.id = 'csv-size-summary'
        summary.className = 'alert'
        summary.tabIndex = -1
        summary.setAttribute('role', 'alert')
        const link = document.createElement('a')
        link.href = '#csv'
        link.textContent = 'CSVの内容'
        summary.append('入力エラー：', link, ' ', sizeError.textContent)
        input.form.prepend(summary)
      }
      summary.focus()
    })
    input.addEventListener('input', checkSize)
    checkSize()
    // ファイルは送信せず、直接入力と同じ経路で確認する。
    const picker = byId('csv-file')
    if (!picker) return
    const message = byId('csv-message')
    picker.parentElement.hidden = false
    picker.addEventListener('change', async () => {
      const file = picker.files[0]
      if (!file) return
      if (input.value !== '') {
        message.textContent = '注意：入力を保持しました。ファイルを読み込むには内容を消してから選び直してください。'
        picker.value = ''
        return
      }
      const button = input.form.querySelector('button[value="columns"]')
      button.disabled = picker.disabled = input.readOnly = true
      try {
        if (file.size > 262144) throw Error()
        const csv = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer())
        if (!csv || csv.includes('\0')) throw Error()
        input.value = csv
        input.dispatchEvent(new Event('input', { bubbles: true }))
        message.textContent = '読み込みました。内容を確認してください。'
      } catch {
        message.textContent = '読込エラー：UTF-8で256 KiB以内のCSVを選んでください。'
      } finally {
        picker.value = ''
        button.disabled = picker.disabled = input.readOnly = false
      }
    })
  }

  // 位置の案内専用。引用符内のカンマと、新規登録で行ごとに報告される引用内改行を区別する。
  function csvSelection(text, row, column, create) {
    let line = 1
    let field = 1
    let start = 0
    let quoted = false
    for (let i = 0; i <= text.length; i++) {
      // 列数の不一致など列を特定できない場合、先頭セルを上書きさせない。
      if (!column && line === row) return [start, start]
      const char = text[i]
      // 閉じ忘れで次の行まで選択し、修正時に正常な行を消さない。
      if (line === row && field === column && quoted && (char === '\n' || i === text.length)) return [start, start]
      if (char === '"') quoted = !quoted
      const newline = char === '\n' && (!create || !quoted)
      if (newline || (char === ',' && !quoted) || i === text.length) {
        if (line === row && field === column) return [start, i]
        if (newline) {
          line++
          field = 1
          quoted = false
        } else field++
        start = i + 1
      }
    }
  }

  function csvCorrections(input, alert) {
    const mappings = input.form.querySelectorAll('select[id^=column-]')
    if (input.form.querySelector('select[id^=column-][aria-invalid]')) {
      const links = document.createElement('span')
      alert.replaceChildren('列の取込先を確認してください。', links)
      function updateMappings() {
        links.replaceChildren()
        const counts = new Map()
        for (const field of mappings) counts.set(field.value, (counts.get(field.value) || 0) + 1)
        for (const field of mappings) {
          const detail = byId(field.getAttribute('aria-describedby'))
          const error = !field.value ? '取込先を選んでください。'
            : counts.get(field.value) > 1 ? '重複しています。別の取込先を選んでください。' : ''
          detail.textContent = error
          if (!error) {
            field.removeAttribute('aria-invalid')
            continue
          }
          field.setAttribute('aria-invalid', 'true')
          const link = document.createElement('a')
          link.href = '#' + field.id
          link.textContent = `${field.closest('tr').rowIndex}列目・${field.labels[0].textContent}の取込先`
          links.append(' ', link)
        }
        alert.hidden = !links.childElementCount
      }
      for (const field of mappings) field.addEventListener('change', updateMappings)
      updateMappings()
      return
    }
    const mappingError = alert.querySelector('a[href="#columns"]')
    if (mappingError && mappings.length) {
      mappingError.href = '#' + mappings[0].id
      mappingError.textContent = '列の対応：' + mappingError.textContent
      // 必要な列の不足は先頭行の誤りではなく、対応表全体のエラー。
      const table = input.form.querySelector('.csv-table')
      const detail = document.createElement('small')
      detail.className = 'invalid'
      detail.id = 'mapping-error'
      detail.textContent = mappingError.textContent
      table.before(detail)
      table.setAttribute('aria-describedby', detail.id)
      table.addEventListener('change', () => {
        table.removeAttribute('aria-describedby')
        detail.remove()
        alert.hidden = true
      }, { once: true })
      return
    }
    const summary = alert.querySelector('a[href="#csv"]')
    const message = summary?.textContent ?? ''
    const multiple = /^\d+行目.*\n\d+行目/m.test(message)
    const field = input.form.querySelector('[aria-invalid=true]')
    if (field) {
      const link = alert.querySelector('a[href="#import_type"]')
      if (link) link.textContent = field.labels[0].textContent + '：' + link.textContent
      const detail = document.createElement('small')
      detail.className = 'invalid'
      detail.id = 'error-csv-field'
      detail.textContent = alert.textContent.trim()
      field.after(detail)
      addErrorDescription(field, detail.id)
      field.addEventListener('input', () => {
        detail.remove()
        removeErrorDescription(field, detail.id)
        if (multiple) alert.prepend('前回の確認結果です。修正後にもう一度確認してください。 ')
        else alert.hidden = true
      }, { once: true })
    }
    if (!summary) return
    const create = !!input.form.elements.namedItem('create')
    const headers = byId('headers')?.value.split(',') ?? []
    for (const match of message.matchAll(/^(\d+)行目(?:の(\d+)列目)?(.*)$/gm)) {
      const row = Number(match[1])
      const column = Number(match[2] || 0)
      const label = match[3].match(/^「(.+?)」/)?.[1]
        ?? headers.find(name => match[3].startsWith('の' + name) || match[3].startsWith(' ' + name + '：'))
      const link = document.createElement('a')
      link.href = '#csv'
      link.textContent = row + '行目' + (column ? '・' + column + '列目' : '') + '・' + (label || 'CSVの内容') + 'を修正'
      link.addEventListener('click', event => {
        event.preventDefault()
        input.focus()
        const range = csvSelection(input.value, row, column, create)
        // 訂正で列が移動している場合は別のセルを上書きしないよう先頭にカーソルだけ置く。
        if (range) input.setSelectionRange(range[0], input.hasAttribute('aria-invalid') ? range[1] : range[0])
      })
      alert.append(' ', link)
    }
  }

  initCsv()
  document.addEventListener('facifolio:form', initCsv)

  // 入力・列対応・確認の間は通常のフォーム送信。確定だけは応答を受け取るまで画面を離れない。
  let csvTransition
  window.addEventListener('submit', event => {
    const form = event.target
    // edit.js が確定を引き受けた後、通常の POST だけを保護する。
    if (event.defaultPrevented || !form.matches('.csv-form')) return
    if (csvTransition || form.getAttribute('aria-busy') === 'true') return event.preventDefault()
    csvTransition = form
    form.setAttribute('aria-busy', 'true')
    // disabled にすると送信ボタンの action まで POST から消える。
    form.inert = true
  })
  window.addEventListener('pageshow', () => {
    if (!csvTransition) return
    csvTransition.inert = false
    csvTransition.removeAttribute('aria-busy')
    csvTransition = null
  })
  window.addEventListener('beforeunload', event => {
    if (csvTransition || !document.querySelector('.csv-form [name=csv]')?.value) return
    event.preventDefault()
    event.returnValue = true
  })
})()
