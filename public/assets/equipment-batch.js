(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio

  const form = byId('equipment-batch')
  if (form) setupBatch()

  function setupBatch() {
    const rows = byId('rows')
    const headings = form.querySelector('thead')
    const headers = headings.rows[0].cells
    const template = byId('new-row').content.querySelector('tr')
    const review = byId('review')
    const typeOf = row => row.querySelector('[data-key="type_master_id"]')
    const label = cell => headers[cell.cellIndex].dataset.label
    const limit = 50
    let lastEdit = null
    let dirty = false
    let busy = false
    let pending = null
    const csv = byId('csv')
    const csvMode = () => csv && !csv.disabled
    let reviewCount = 0

    if (csv) {
      csv.oninput = event => {
        dirty = true
        if (!event.isComposing) corrected(csv)
      }
      byId('switch-csv').onclick = async () => {
        if (dirty && !await confirmAction('入力方法の切替', '現在の入力を破棄して切り替えますか？', '破棄して切替', { danger: true })) return
        clearNotice()
        dirty = false
        csv.value = ''
        csv.disabled = !csv.disabled
        const importing = csvMode()
        byId('switch-csv').textContent = importing ? '表入力に戻る' : 'CSVで複数公園に新設'
        byId('destination-label').textContent = importing ? '作業を開いた公園' : '新設先'
        byId('csv-mode').hidden = !importing
        byId('batch-heading').hidden = form.querySelector('.batch-table').hidden = importing
        form.querySelector(':scope > .batch-help').hidden = importing
        rows.replaceChildren()
        add()
        if (importing) byId('count').textContent = 'CSVの全行を確認します（未保存）'
        lastEdit = importing ? csv : rows.querySelector('input')
        lastEdit.focus()
      }
    }

    // 追加項目の見出しが折り返しても、移動先のセルを固定見出しで隠さない。
    const resize = new ResizeObserver(entries => {
      for (const entry of entries) {
        const target = entry.target.closest('.batch-table')
        const height = target.querySelector('thead')?.offsetHeight || 0
        target.classList.toggle('pin-head', height > 0 && height < target.clientHeight / 2)
        target.style.setProperty('--head-height', height + 'px')
      }
    })
    for (const table of document.querySelectorAll('.batch-table')) {
      resize.observe(table)
      resize.observe(table.querySelector('table'))
    }

    rows.addEventListener('focusin', event => {
      event.target.scrollIntoView({ block: 'nearest', inline: 'nearest' })
    })

    const errors = byId('errors')
    let filtered = false
    let errorField = null
    let errorValue
    form.addEventListener('compositionend', event => corrected(event.target))
    errors.onclick = async () => {
      if (!filtered && !await confirmAction('エラー行のみ表示', 'ほかの行の入力を残して一時的に隠しますか？ 確認前に全行を再表示します。', 'ほかの行を隠す')) return
      filtered = !filtered
      const target = errorField.closest('tr')
      for (const row of rows.rows) row.hidden = filtered && row !== target
      errors.textContent = filtered ? '全行を表示' : 'エラー行のみ表示'
      errorField.focus()
    }

    function corrected(input) {
      if (input !== errorField || !byId('conflict').hidden || !input.hasAttribute('aria-invalid')) return
      if (!input.disabled && input.value === errorValue) return
      input.removeAttribute('aria-invalid')
      input.removeAttribute('aria-describedby')
      byId('cell-error').remove()
      byId('problem').textContent = '入力を変更しました。全件未保存です。登録内容を再確認してください。'
    }

    function clearNotice() {
      if (filtered) {
        for (const row of rows.rows) row.hidden = false
        filtered = false
      }
      errorField = null
      errorValue = undefined
      errors.hidden = true
      errors.textContent = 'エラー行のみ表示'
      for (const id of ['notice', 'jump', 'lookup', 'retry', 'reload', 'conflict', 'reauth']) byId(id).hidden = true
      const invalid = form.querySelector('[aria-invalid]')
      if (invalid) {
        invalid.removeAttribute('aria-invalid')
        invalid.removeAttribute('aria-describedby')
        invalid.parentElement.querySelector('.invalid').remove()
      }
    }

    function problem(message, input = null, inline = message) {
      clearNotice()
      byId('problem').textContent = message
      if (input && !input.disabled) {
        const jump = byId('jump')
        errorField = input
        errorValue = input.value
        jump.hidden = false
        jump.href = '#' + input.id
        jump.onclick = event => {
          event.preventDefault()
          errorField.focus()
        }
        errors.hidden = input === csv || rows.rows.length < 2
        jump.textContent = input === csv ? 'CSV入力へ移動' : input.getAttribute('aria-label') + 'へ移動'
        const error = document.createElement('strong')
        error.className = 'invalid'
        error.id = 'cell-error'
        error.textContent = 'エラー：' + inline.replace(/^\d+行目：/, '')
        input.parentElement.append(error)
        input.setAttribute('aria-invalid', 'true')
        input.setAttribute('aria-describedby', error.id)
      }
      byId('notice').hidden = false
      byId('notice').focus()
    }

    function applicability(row) {
      const type = typeOf(row).value
      for (const cell of row.querySelectorAll('td[data-target]:not([data-target=""])')) {
        const input = cell.firstElementChild
        input.disabled = cell.dataset.target !== type
        input.title = input.disabled ? 'この種別では登録しません' : ''
      }
    }

    function refresh() {
      clearNotice()
      const count = rows.rows.length
      byId('add').disabled = count >= limit
      byId('count').textContent = '登録対象　全' + count + '件（未保存）'
      for (const row of rows.rows) {
        const n = row.sectionRowIndex + 1
        row.cells[0].textContent = n
        for (const input of row.querySelectorAll('[data-key]:not([type=hidden])')) {
          input.id = 'row_' + n + '_' + input.dataset.key
          input.setAttribute('aria-label', n + '行目 ' + label(input.parentElement))
        }
        for (const button of row.querySelectorAll('button')) {
          button.setAttribute('aria-label', n + '行目を' + button.textContent)
        }
        row.querySelector('.copy').disabled = count >= limit
        row.querySelector('.remove').disabled = count === 1
      }
    }

    function add(source = null) {
      const row = template.cloneNode(true)
      if (source) {
        for (const cell of source.querySelectorAll('td[data-target]')) {
          const input = cell.firstElementChild
          if (!input.disabled && input.dataset.key !== 'management_no') {
            row.cells[cell.cellIndex].firstElementChild.value = input.value
          }
        }
      }
      applicability(row)
      rows.append(row)
      refresh()
      return row
    }

    function focusRow(row) {
      lastEdit = row.cells[1].firstElementChild
      lastEdit.focus()
    }

    add()
    byId('add').onclick = () => {
      dirty = true
      focusRow(add())
    }
    rows.onclick = async event => {
      const row = event.target.closest('tr')
      if (event.target.matches('.copy')) {
        dirty = true
        focusRow(add(row))
      } else if (event.target.matches('.remove') && await confirmAction('設備明細の削除', row.sectionRowIndex + 1 + '行目の入力を削除しますか？', '行を削除', { danger: true })) {
        const next = row.nextElementSibling || row.previousElementSibling
        row.remove()
        refresh()
        focusRow(next)
      }
    }
    rows.oninput = event => {
      dirty = true
      lastEdit = event.target
      if (event.isComposing) return
      if (event.target.dataset.key === 'type_master_id') {
        const row = event.target.closest('tr')
        applicability(row)
        if (errorField?.disabled) {
          corrected(errorField)
          errorField = event.target
          byId('jump').href = '#' + errorField.id
          byId('jump').textContent = errorField.getAttribute('aria-label') + 'へ移動'
        }
      }
      corrected(event.target)
    }
    rows.onkeydown = event => {
      if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229 || !event.target.matches('[data-key]')) return
      event.preventDefault()
      const cells = [...rows.querySelectorAll('tr:not([hidden]) [data-key]:enabled:not([type=hidden])')]
      cells[cells.indexOf(event.target) + (event.shiftKey ? -1 : 1)]?.focus()
    }

    rows.onpaste = async event => {
      const anchor = event.target
      if (!anchor.matches('[data-key]')) return
      const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/\n$/, '')
      if (!/[\t\n]/.test(text) && !anchor.options) return
      if (!text) return
      event.preventDefault()
      if (filtered) return problem('全行を再表示しました。貼り付け範囲を確認してからやり直してください。', anchor)
      const start = anchor.closest('tr').sectionRowIndex
      const first = anchor.parentElement.cellIndex
      const grid = text.split('\n').map(line => line.split('\t'))
      const last = first + grid[0].length - 1
      if (start + grid.length > limit || last >= headers.length - 1) {
        return problem('貼り付け範囲が50行または最終列を超えています。', anchor)
      }
      if (grid.some(line => line.length !== grid[0].length || line.some(value => value.startsWith('"')))) {
        return problem('列数を揃え、セル内の改行・タブ・先頭の引用符を除いてください。', anchor)
      }
      // 全セルを変換できるまで既存の入力にも行数にも触れない。
      const changes = []
      const extra = []
      let overwrite = 0
      for (const [i, line] of grid.entries()) {
        const row = rows.rows[start + i] || template.cloneNode(true)
        if (!row.isConnected) extra.push(row)
        let type = typeOf(row).value
        for (const [j, raw] of line.entries()) {
          const cell = row.cells[first + j]
          const input = cell.firstElementChild
          const invalid = reason => problem((start + i + 1) + '行目 ' + label(cell) + '：' + reason,
            row.isConnected && !input.disabled ? input : anchor)
          if (cell.dataset.target && cell.dataset.target !== type) {
            if (raw) return invalid('設備種別の対象外です。')
            continue
          }
          let value = raw
          if (input.options) {
            const matches = [...input.options].filter(option => option.value && option.textContent === raw)
            if (raw && matches.length !== 1) return invalid('選択肢の表示名を確認してください。')
            value = raw ? matches[0].value : input.options[0].value
          }
          if (input.dataset.key === 'type_master_id') type = value
          if (input.dataset.key === 'quantity' && !/^[1-9]\d*$/.test(value)) return invalid('1以上の整数を指定してください。')
          if (row.isConnected && input.value && input.value !== value) overwrite++
          changes.push([input, value])
        }
      }
      const range = (start + 1) + '～' + (start + grid.length) + '行目、' + headers[first].dataset.label + '～' + headers[last].dataset.label
      if (!await confirmAction('貼り付け先の確認', range + '\n' + changes.length + 'セルを貼り付けます。上書き ' + overwrite + 'セル、追加 ' + extra.length + '行。種別の対象外は登録しません。',
        overwrite ? '上書きして貼り付ける' : '貼り付ける', { danger: overwrite > 0 })) return
      for (const [input, value] of changes) input.value = value
      rows.append(...extra)
      for (const row of rows.rows) applicability(row)
      dirty = true
      refresh()
      lastEdit = anchor
      anchor.focus()
      byId('count').textContent += '　' + (start + 1) + '～' + (start + grid.length) + '行目に貼り付けました'
    }

    function payload(row) {
      const values = { type_version: typeOf(row).selectedOptions[0].dataset.version || '' }
      for (const cell of row.querySelectorAll('td[data-target]')) {
        if (cell.firstElementChild.disabled) continue
        for (const input of cell.children) {
          if (input.dataset.key) values[input.dataset.key] = input.value
        }
      }
      return values
    }

    function groupDigits(value) {
      return value.replace(/^\s*[+-]?\d+/, integer => integer.replace(/\B(?=(\d{3})+$)/g, ','))
    }

    function showCsv(table, summary) {
      table.replaceChildren()
      const header = table.createTHead().insertRow()
      for (const label of ['行', '新設先', '管理番号', '設備名', '設備種別', '数量', '当初設置日', '備考', '追加項目']) {
        const cell = document.createElement('th')
        cell.scope = 'col'
        cell.textContent = label
        header.append(cell)
      }
      const body = table.createTBody()
      for (const [index, values] of summary.entries()) {
        const row = body.insertRow()
        row.insertCell().textContent = index + 2
        const detail = new URL(byId('lookup').href)
        detail.search = new URLSearchParams({
          page: detail.searchParams.get('page'), department_id: detail.searchParams.get('department_id'),
          id: values.parkId, layout: '11-0-ledger-equipment',
        })
        const link = document.createElement('a')
        link.href = detail.href
        link.target = '_blank'
        link.rel = 'noopener'
        link.textContent = values.park + '（別タブ）'
        row.insertCell().append(link)
        for (const [column, value] of values.cells.entries()) {
          row.insertCell().textContent = column === 3 ? groupDigits(value) : value || '未入力'
        }
      }
    }

    function showRows(table, list) {
      const head = headings.cloneNode(true)
      head.rows[0].lastElementChild.remove()
      table.replaceChildren(head)
      const body = table.createTBody()
      for (const [index, values] of list.entries()) {
        const row = body.insertRow()
        const number = document.createElement('th')
        number.scope = 'row'
        number.textContent = index + 1
        row.append(number)
        for (const cell of template.querySelectorAll('td[data-target]')) {
          const input = cell.firstElementChild
          const value = values[input.dataset.key]
          const option = input.options && [...input.options].find(item => item.value === value)
          const numeric = input.dataset.key === 'quantity' || ['integer', 'number'].includes(cell.querySelector('[data-key^="datatype_"]')?.value)
          row.insertCell().textContent = value === undefined ? '対象外' : numeric && value ? groupDigits(value) : option?.textContent || value || '未入力'
        }
      }
    }

    function showReview(list, data) {
      const table = byId('confirmed')
      byId('revise').textContent = csvMode() ? 'CSV取込を取り消して入力に戻る' : '入力に戻って修正'
      if (csvMode()) showCsv(table, data.summary)
      else showRows(table, list)
      byId('park-name').textContent = data.park
      byId('department-name').textContent = data.department
      byId('summary').textContent = '登録内容の確認　全' + data.checked + '件（未保存）'
      byId('save').textContent = '全' + data.checked + '件を登録'
      form.hidden = true
      review.hidden = false
      table.parentElement.scrollTo(0, 0)
      byId('summary').focus()
    }

    function edit() {
      pending = null
      review.hidden = true
      form.hidden = false
      if (lastEdit?.isConnected && !lastEdit.disabled) lastEdit.focus({ preventScroll: true })
      else byId('preview').focus()
    }

    function uncertain(message) {
      byId('summary').textContent = '登録対象　全' + reviewCount + '件（保存結果不明）'
      const destination = csvMode() ? '確認表の各新設先を開き、管理番号で' : '公園詳細で'
      problem(message + ' 入力は保持しています。' + destination + '反映状況を確認し、未反映の場合だけ同じ内容を再送してください。')
      byId('lookup').hidden = Boolean(csvMode())
      byId('retry').hidden = false
      byId('registration').hidden = true
    }

    // 別職員や別の公園に入力を渡さない。結果不明の再送では元のキーを維持する。
    byId('resume').onclick = async () => {
      if (busy) return
      busy = true
      byId('resume').disabled = true
      form.inert = true
      byId('progress').textContent = '登録先の権限を確認しています。'
      try {
        const response = await fetchSameOrigin(location.href)
        if (!response.ok) throw Error()
        const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('equipment-batch')
        if (!fresh || (csvMode() && !fresh.querySelector('#csv')) || fresh.dataset.actor !== form.dataset.actor ||
            ['id', 'department_id'].some(name => fresh.elements.namedItem(name).value !== form.elements.namedItem(name).value)) throw Error()
        form.elements.csrf.value = fresh.elements.csrf.value
        if (pending) pending.set('csrf', fresh.elements.csrf.value)
        else form.elements.key.value = fresh.elements.key.value
      } catch {
        byId('problem').textContent = '元の職員と登録先の権限を確認できません。入力は保持しています。'
        return
      } finally {
        byId('resume').disabled = false
        form.inert = false
        byId('progress').textContent = ''
        busy = false
      }
      clearNotice()
      if (pending) uncertain('前回の保存結果は不明です。')
      else form.requestSubmit()
    }

    async function request(list = null) {
      if (busy || !pending) return
      const saving = !list
      busy = true
      const panel = saving ? review : form
      panel.setAttribute('aria-busy', 'true')
      form.inert = review.inert = true
      clearNotice()
      byId('progress').textContent = saving ? '全' + reviewCount + '件を登録しています。' : '全件を確認しています。'
      pending.set('action', saving ? 'save' : 'preview')
      let response, data
      try {
        response = await fetchSameOrigin(form.action, {
          method: 'POST', body: pending, timeout: 30000,
        })
        data = await response.json()
        if (response.ok && !saving && csvMode()) {
          if (!Array.isArray(data.summary) || !data.summary.length) throw Error()
          reviewCount = data.summary.length
        }
        if (response.ok && (saving ? data.saved : data.checked) !== reviewCount) throw Error()
        if (!response.ok && !data.message) throw Error()
      } catch {
        byId('progress').textContent = ''
        if (saving) return uncertain('保存結果が不明です。')
        pending = null
        return problem('確認できませんでした。入力は残っています。もう一度確認してください。')
      } finally {
        form.inert = review.inert = false
        panel.removeAttribute('aria-busy')
        busy = false
      }
      byId('progress').textContent = ''
      if (!response.ok) {
        const message = data.message + (data.latest?.message ? ' ' + data.latest.message : '') +
          (response.status >= 500 && data.request ? ' 障害識別子 ' + data.request : '')
        if (response.status === 401 || response.status === 403) {
          if (saving && byId('registration').hidden) uncertain(message)
          else {
            edit()
            problem(message + ' 入力は保持しています。再ログイン後に同じ職員で全件を確認し直してください。')
          }
          byId('reauth').hidden = false
          return
        }
        if (response.status === 503 && data.reason === 'DB_BUSY_RETRYABLE' && !byId('registration').hidden) {
          problem('全件未保存です。ほかの処理が続いています。少し待ってから再試行してください。')
          if (!saving) pending = null
          return
        }
        if (saving && (response.status >= 500 || data.reason === 'IDEMPOTENCY_IN_PROGRESS' ||
            (byId('registration').hidden && ![409, 422].includes(response.status)))) {
          return uncertain(message)
        }
        if (data.reason === 'IDEMPOTENCY_CONFLICT') {
          byId('summary').textContent = '登録対象　全' + reviewCount + '件（前回の結果を要確認）'
          problem(message + ' 前回の結果を確認してから公園詳細で登録をやり直してください。')
          byId('lookup').hidden = false
          byId('registration').hidden = true
          byId('preview').disabled = true
          return
        }
        edit()
        byId('registration').hidden = false
        if ([409, 422].includes(response.status)) form.elements.key.value = data.key
        const field = data.field?.replace(/_type_version$/, '_type_master_id').replace(/_(revision|datatype)_/, '_field_')
        const input = /^row_\d+_/.test(field) ? byId(field) : null
        const conflict = data.reason === 'VERSION_CONFLICT'
        const current = conflict && input ? ' 入力値：' + (input.selectedOptions?.[0].textContent || input.value || '未入力') : ''
        problem('全件未保存です。' + message + current + ' 入力を保持しています。修正後に全件を再確認してください。', csvMode() ? csv : input, data.message)
        byId('conflict').hidden = byId('reload').hidden = !conflict
        return
      }
      if (!saving) return showReview(list, data)
      dirty = false
      pending = null
      review.inert = true
      byId('progress').textContent = data.saved + '件を登録しました。'
      if (csvMode()) {
        review.inert = false
        byId('registration').hidden = true
        byId('summary').textContent = data.saved + '件を登録しました。新設先ごとに管理番号で確認できます。'
        byId('summary').focus()
        byId('lookup').textContent = '作業を開いた公園に戻る'
        byId('lookup').removeAttribute('target')
        byId('lookup').hidden = false
        review.append(byId('lookup'))
        return
      }
      location.replace(byId('lookup').href)
    }

    byId('preview').disabled = false
    form.onsubmit = event => {
      event.preventDefault()
      if (busy || pending || byId('preview').disabled) return
      if (filtered) return problem('全行を再表示しました。全件の内容を確認してから進んでください。')
      const list = csvMode() ? [] : [...rows.rows].map(payload)
      reviewCount = list.length
      // 確認と確定・再送で同一の内容とキーを使い、確認後は表を読み直さない。
      pending = new URLSearchParams(new FormData(form))
      if (csvMode()) pending.set('csv', csv.value)
      else pending.set('rows', JSON.stringify(list))
      request(list)
    }
    async function discardCsvPreview() {
      if (busy || !pending || !csvMode()) return
      busy = true
      review.inert = true
      const body = new URLSearchParams(pending)
      body.set('action', 'cancel')
      body.set('csv', '')
      try {
        const response = await fetchSameOrigin(form.action, {
          method: 'POST', body,
        })
        const data = await response.json()
        if (!response.ok || !data.cancelled) throw Error()
        form.elements.key.value = data.key
        clearNotice()
        edit()
        byId('progress').textContent = 'CSVの取込を取り消しました。入力は保持しています。'
      } catch {
        problem('取消を確認できませんでした。入力を保持しています。')
      } finally {
        busy = false
        review.inert = false
      }
    }
    byId('revise').onclick = () => {
      if (csvMode()) return discardCsvPreview()
      clearNotice()
      edit()
    }
    byId('save').onclick = byId('retry').onclick = () => request()
    byId('reload').onclick = async () => {
      if (!await confirmAction('設備入力の破棄', '未保存の全行を破棄して設定を読み込み直しますか？', '破棄して再読込', { danger: true })) return
      dirty = false
      location.reload()
    }
    window.addEventListener('beforeunload', event => {
      if (dirty || busy || pending) {
        event.preventDefault()
        event.returnValue = true
      }
    })
  }
})()
