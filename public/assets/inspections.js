(() => {
  'use strict';

  const { byId, normalizeSearch, fetchSameOrigin } = window.FaciFolio

  const digits = value => value.toLocaleString('ja-JP')
  const minutesText = value => /^\d+$/.test(value) ? digits(BigInt(value)) : value
  const form = byId('inspection')
  const review = byId('review')
  const notice = byId('notice')
  const inputErrors = byId('input-errors')
  const rows = [...form.querySelectorAll('tr[data-target]')]
  const cell = (row, key) => byId(key + '-' + row.dataset.target)
  const label = row => row.dataset.label
  const columns = ['minutes', 'result', 'finding', 'action']
  const selected = row => cell(row, 'select').checked
  const evidenceFields = ['department_name_at_event', 'type_name_at_event', 'confirmation_reference']
  const sources = ['unknown', 'estimated', 'confirmed']
  const chosenSource = row => sources.find(key => cell(row, key)?.checked)
  const entered = row => chosenSource(row) || ['playground', ...columns, ...evidenceFields].some(key => cell(row, key)?.value)
  const departments = JSON.parse(byId('targets').dataset.departments)
  const visible = () => rows.filter(row => !row.hidden)
  const names = list => list.map(label).join('、')
  let dirty = false
  let busy = false
  let uncertain = false
  let failed = []
  let errorRows = []
  let previousFilter = [byId('filter').value, '']
  const narrow = byId('narrow')
  let composing = false
  let filtering = false
  let pending

  const guide = byId('guide')
  byId('help').onclick = event => {
    if (window.matchMedia('(max-width: 68rem)').matches) {
      event.preventDefault()
      guide.showModal()
    }
  }
  byId('dismiss').onclick = () => {
    if (guide.open) guide.close()
    else guide.hidePopover()
    byId('help').focus()
  }

  function confirmSelection(title, details, action) {
    const dialog = byId('confirm-selection')
    byId('confirm-title').textContent = title
    byId('confirm-details').replaceChildren(details)
    byId('proceed').textContent = action
    // Esc は前回の確定値を引き継がない。
    dialog.returnValue = ''
    dialog.showModal()
    byId('confirm-details').scrollTop = 0
    return new Promise(resolve => {
      dialog.onclose = () => resolve(dialog.returnValue === 'proceed')
    })
  }

  function sourceLabel(row) {
    const source = { unknown: '当時情報不明', estimated: '推定', confirmed: '原資料確認' }
    cell(row, 'source-label').textContent = !byId('inspected_on').value ? '日付未入力'
      : cell(row, 'evidence').hidden ? '履歴を適用' : source[chosenSource(row)] || '根拠を選択'
  }

  function showEvidence() {
    const date = byId('inspected_on').value
    const candidate = history => history.find(item => item.effective_from <= date) || history.at(-1)
    const department = candidate(departments)
    for (const row of rows) {
      const output = cell(row, 'candidate')
      const items = [department]
      if (row.dataset.target !== '0') items.push(candidate(JSON.parse(output.dataset.history)))
      const available = items.every(Boolean)
      const historical = available && items.every(item => item.effective_from <= date)
      cell(row, 'evidence').hidden = !date || historical
      sourceLabel(row)
      cell(row, 'estimated').disabled = !available
      const labels = items.map((item, index) => {
        const known = item && item.effective_from <= date
        const input = cell(row, evidenceFields[index])
        if (input) {
          input.disabled = Boolean(known)
          input.closest('label').hidden = input.disabled
        }
        if (!item) return '推定候補なし'
        return (known ? '履歴を適用：' : '推定候補：') + item.name + '（' + item.effective_from + 'から）'
      })
      output.textContent = date ? labels.join(' ／ ') : '点検日を入力してください'
    }
  }

  function evidence(row) {
    if (cell(row, 'evidence').hidden) return {}
    const source = chosenSource(row) || ''
    if (source !== 'confirmed') return { source }
    const result = { source }
    for (const key of evidenceFields) {
      const input = cell(row, key)
      if (input && !input.disabled) result[key] = input.value
    }
    return result
  }

  function snapshotText(snapshot) {
    const source = { historical: '履歴あり', estimated: '推定', confirmed: '確認済み', unknown: '当時情報不明' }
    const parts = [source[snapshot.snapshot_source], snapshot.department_name_at_event, snapshot.type_name_at_event]
    if (snapshot.confirmed_by) parts.push('参照番号 ' + snapshot.confirmation_reference, '確認者ID ' + snapshot.confirmed_by)
    return parts.filter(Boolean).join(' ／ ')
  }

  function updatePrevious(row, last) {
    const button = cell(row, 'previous')
    button.dataset.previous = JSON.stringify(last ?? null)
    button.dataset.result = last?.result_code ?? ''
    button.textContent = last?.result ?? '未点検'
    button.setAttribute('aria-label', label(row) + 'の前回結果：' + button.textContent)
  }

  function showPrevious(row) {
    const last = JSON.parse(cell(row, 'previous').dataset.previous)
    byId('previous-target').textContent = label(row) + ' ／ ' + row.dataset.type
    const record = byId('previous-record')
    record.replaceChildren()
    const items = last ? [
      ['点検日', last.inspected_on], ['結果', last.result], ['指摘', last.finding || 'なし'],
      ['対応', last.action_taken || 'なし'], ['時間（分）', minutesText(last.duration_minutes) ?? '未入力'],
    ] : [['結果', '未点検']]
    for (const [key, value] of items) {
      const term = document.createElement('dt')
      const description = document.createElement('dd')
      term.textContent = key
      description.textContent = value
      record.append(term, description)
    }
    const dialog = byId('previous-inspection')
    dialog.showModal()
    record.parentElement.scrollTop = 0
    dialog.onclose = () => cell(row, 'previous').scrollIntoView({ block: 'nearest', inline: 'nearest' })
  }

  function counts() {
    let displayed = 0, shown = 0, hidden = 0
    let filled = 0, unselected = 0
    for (const row of rows) {
      if (!row.hidden) displayed++
      if (entered(row)) {
        filled++
        if (!selected(row)) unselected++
      }
      if (!selected(row)) continue
      if (row.hidden) hidden++
      else shown++
    }
    byId('no-targets').hidden = displayed > 0
    byId('all').disabled = !displayed
    const text = '表示 ' + digits(displayed) + '件 ／ 選択中 ' + digits(shown) + '件・非表示の選択 ' + digits(hidden) + '件'
      + ' ／ 入力あり ' + digits(filled) + '件（うち未選択 ' + digits(unselected) + '件）'
      + (unselected ? '　注意：未選択の行は登録されません。' : '')
    if (byId('counts').textContent !== text) byId('counts').textContent = text
    byId('include-label').hidden = !hidden && !failed.length
    byId('include-text').textContent = failed.length
      ? '非表示の選択行・前回の対象外も確認する' : '非表示の選択行も次の操作に含める'
    byId('preview').disabled = byId('apply').disabled = !shown && !hidden
  }

  async function filter(errorsOnly = false) {
    const group = byId('filter').value
    const term = normalizeSearch(narrow.value.trim())
    const hide = rows.filter(row => {
      const type = cell(row, 'playground')?.selectedOptions[0]?.textContent || row.dataset.type
      return errorsOnly ? !errorRows.includes(row)
        : Boolean((group && row.dataset.group !== group) || (term && !normalizeSearch(label(row) + ' ' + type).includes(term)))
    })
    const changed = hide.filter(row => !row.hidden && (selected(row) || entered(row)))
    if (changed.length && !await confirmAction('絞り込みの確認', '選択・入力済みの ' + digits(changed.length) + '件が隠れます。入力を残して絞り込みますか？', '絞り込む')) {
      byId('filter').value = previousFilter[0]
      narrow.value = previousFilter[1]
      return
    }
    previousFilter = [group, narrow.value]
    for (const row of rows) row.hidden = hide.includes(row)
    byId('include').checked = false
    counts()
  }

  function showAll() {
    byId('filter').value = ''
    narrow.value = ''
    filter()
  }

  const fieldNames = {
    inspected_on: '点検日', type: '点検種別', person: '点検者', targets: '実施した対象', bulk: '一括設定',
    select: '実施した対象', playground: '遊具種別', minutes: '時間（分）', result: '今回の結果', finding: '指摘', action: '対応',
    unknown: '当時情報の根拠', department_name_at_event: '当時の所管名', type_name_at_event: '当時の設備種別名',
    confirmation_reference: '原資料の参照番号',
  }
  const feedback = new Map()

  function clearField(input) {
    const issue = feedback.get(input)
    if (!issue) return
    issue.detail.remove()
    issue.link.remove()
    input.removeAttribute('aria-invalid')
    input.removeAttribute('aria-describedby')
    feedback.delete(input)
    if (!issue.summary.hasChildNodes()) issue.summary.hidden = true
  }

  function resetNotice() {
    for (const input of feedback.keys()) clearField(input)
    errorRows = []
    byId('errors').hidden = true
    notice.replaceChildren()
    notice.hidden = true
  }

  function fieldIssue(input, text, summary = notice) {
    clearField(input)
    const row = input.closest('tr')
    if (row && !errorRows.includes(row)) {
      errorRows.push(row)
      byId('errors').hidden = false
    }
    const link = document.createElement('a')
    const key = input.id.split('-')[0]
    const target = row ? `${row.sectionRowIndex + 1}行目 ${label(row)} ／ ` : ''
    link.href = '#' + input.id
    link.textContent = target + fieldNames[key] + '：' + text
    link.onclick = event => {
      event.preventDefault()
      if (row?.hidden) showAll()
      const details = input.closest('details')
      if (details) details.open = true
      input.focus({ preventScroll: true })
      input.scrollIntoView({ block: 'center', inline: 'nearest' })
    }
    summary.hidden = false
    summary.append(link)
    const detail = document.createElement('small')
    detail.className = 'invalid'
    detail.id = input.id + '-error'
    detail.textContent = 'エラー：' + text
    const anchor = input.type === 'checkbox' || input.type === 'radio' ? input.closest('label') : input
    anchor.after(detail)
    input.setAttribute('aria-invalid', 'true')
    input.setAttribute('aria-describedby', detail.id)
    feedback.set(input, { link, detail, summary, value: input.value })
  }

  function prepareMessage(text, success = false) {
    resetNotice()
    notice.hidden = false
    notice.className = success ? 'success' : 'alert'
    notice.setAttribute('role', success ? 'status' : 'alert')
    notice.textContent = text
    notice.scrollTop = 0
  }

  function message(text, field, success = false) {
    if (field) {
      fieldIssue(field, text, inputErrors)
      inputErrors.focus()
      return
    }
    prepareMessage(text, success)
    notice.focus()
  }

  async function operationRows() {
    const include = byId('include').checked
    byId('include').checked = false
    const hidden = rows.filter(row => row.hidden && selected(row))
    if (include && hidden.length && !await confirmSelection('非表示の選択 ' + digits(hidden.length) + '件も含めますか？',
      names(hidden), 'この操作に含める')) return []
    const list = rows.filter(row => selected(row) && (include || !row.hidden))
    if (!list.length) message('実施した対象を選択してください。', byId('targets'))
    return list
  }

  async function changeResults() {
    const result = byId('bulk').value
    if (!result) {
      byId('include').checked = false
      return message('設定する結果を選択してください。', byId('bulk'))
    }
    const list = await operationRows()
    const existing = list.filter(row => cell(row, 'result').value || cell(row, 'finding').value || cell(row, 'action').value)
    if (existing.length && !await confirmSelection('入力済みの結果を変更しますか？',
      '指摘と対応は残ります。\n' + names(existing), '結果を変更')) return
    for (const row of list) {
      cell(row, 'result').value = result
      clearField(cell(row, 'result'))
    }
    clearField(byId('bulk'))
    if (list.length) {
      dirty = true
      counts()
    }
  }

  async function paste(event) {
    const first = columns.findIndex(key => event.target.id.startsWith(key + '-'))
    const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/\n$/, '')
    if (first < 0 || !/[\t\n]/.test(text)) return
    event.preventDefault()
    const shown = visible()
    const start = shown.indexOf(event.target.closest('tr'))
    const grid = text.split('\n').map(line => line.split('\t'))
    if (start + grid.length > shown.length || grid.some(line => first + line.length > columns.length)) {
      return message('貼り付け範囲が表示中の行または対応欄を超えています。', event.target)
    }
    const changes = []
    for (const [i, line] of grid.entries()) {
      const row = shown[start + i]
      for (const [j, value] of line.entries()) {
        const key = columns[first + j]
        const input = cell(row, key)
        if (key === 'result' && value) {
          const option = [...input.options].find(o => o.value && o.textContent === value)
          if (!option) return message('結果の表示名を確認してください。', input)
          changes.push([input, option.value])
        } else {
          if (key === 'minutes' && value && !/^(0|[1-9]\d*)$/.test(value)) return message('時間は0以上の整数です。', input)
          if (value.length > 1000) return message('1,000文字以内にしてください。', input)
          changes.push([input, value])
        }
      }
    }
    const range = names(shown.slice(start, start + grid.length))
    const overwrite = changes.filter(([input, value]) => input.value && input.value !== value).length
    const fields = ['時間', '結果', '指摘', '対応']
    const last = first + Math.max(...grid.map(line => line.length)) - 1
    if (!await confirmAction('貼り付け先の確認',
      range + '\n' + fields[first] + '～' + fields[last] + '、' + digits(changes.length) + 'セル（上書き ' + digits(overwrite) + 'セル）。実施した行は別途選択してください。',
      overwrite ? '上書きして貼り付ける' : '貼り付ける', { danger: overwrite > 0 })) return
    for (const [input, value] of changes) {
      input.value = value
      clearField(input)
    }
    counts()
    dirty = true
  }

  function preview(list, body, data) {
    const summary = byId('summary')
    summary.replaceChildren()
    const add = text => {
      const p = document.createElement('p')
      p.textContent = text
      summary.append(p)
    }
    const hidden = list.filter(row => row.hidden).length
    add(data.park + '（台帳ID ' + body.get('id') + ' ／ ' + data.department + '）')
    const id = body.get('person')
    add(body.get('inspected_on') + ' ／ ' + data.type + ' ／ ' + data.inspector + (id ? '（ID ' + id + '）' : ''))
    add(byId('counts').textContent)
    const included = new Set(list)
    const excluded = rows.filter(row => !included.has(row) && entered(row))
    if (excluded.length) add(`入力済みで登録しない行 ${digits(excluded.length)}件（非表示 ${digits(excluded.filter(row => row.hidden).length)}件）を保持：` + names(excluded))
    add('登録 ' + digits(list.length) + '件（表示中 ' + digits(list.length - hidden) + '件、非表示 ' + digits(hidden) + '件）／ 未登録 ' +
      digits(rows.length - list.length) + '件（うち未入力 ' + digits(rows.filter(row => !entered(row)).length) + '件）／ 既存履歴の上書き 0件')
    const results = new Map()
    for (const row of list) {
      const result = cell(row, 'result').selectedOptions[0].textContent
      results.set(result, (results.get(result) || 0) + 1)
    }
    add([...results].map(([name, count]) => name + ' ' + digits(count) + '件').join(' ／ '))
    for (const row of list) {
      const target = data.targets[row.dataset.target]
      const minutes = cell(row, 'minutes').value
      add((row.hidden ? '【非表示】' : '') + target.label + ' ／ ' + target.type +
        (cell(row, 'playground')?.value ? '（設備台帳にも反映）' : '') + ' ／ 当時：' + snapshotText(target.snapshot) + ' ／ ' +
        (minutes ? minutesText(minutes) + '分' : '時間未入力') + ' ／ ' + cell(row, 'result').selectedOptions[0].textContent +
        ' ／ 指摘 ' + (cell(row, 'finding').value || 'なし') + ' ／ 対応 ' + (cell(row, 'action').value || 'なし'))
    }
    pending = { list, body }
    review.showModal()
    summary.scrollTop = 0
  }

  function noticeButton(text, action) {
    const button = document.createElement('button')
    button.type = 'button'
    button.textContent = text
    button.onclick = () => action(button)
    notice.append(' ', button)
  }

  function compare(row, latest) {
    const last = latest.last
    const values = [
      ['対象', label(row), latest.label],
      ['版', row.dataset.revision, latest.revision],
      ['種別', cell(row, 'playground')?.selectedOptions[0]?.textContent || row.dataset.type, latest.type_name],
      ['点検日', byId('inspected_on').value, last?.inspected_on],
      ['点検種別', byId('type').selectedOptions[0].textContent, last?.inspection_type_name],
      ['点検者', byId('person').selectedOptions[0].textContent, last && `${last.inspector_name}（ID ${last.person}）`],
      ['時間（分）', minutesText(cell(row, 'minutes').value), minutesText(last?.duration_minutes)],
      ['結果', cell(row, 'result').selectedOptions[0].textContent, last?.result],
      ['指摘', cell(row, 'finding').value, last?.finding],
      ['対応', cell(row, 'action').value, last?.action_taken],
    ]
    const table = document.createElement('table')
    table.createCaption().textContent = last ? '直近の登録と比較します。別の点検として入力を続けます。' : '現在、有効な点検記録はありません。'
    const header = table.createTHead().insertRow()
    for (const title of ['項目', '入力中', '現在の記録']) {
      const th = document.createElement('th')
      th.scope = 'col'
      th.textContent = title
      header.append(th)
    }
    const body = table.createTBody()
    for (const [name, input, current] of values) {
      const line = body.insertRow()
      const th = document.createElement('th')
      th.scope = 'row'
      th.textContent = name
      line.append(th)
      const changed = String(input ?? '') !== String(current ?? '')
      if (changed) th.append('（差）')
      for (const value of [input, current]) line.insertCell().textContent = value === '' ? '未入力' : value ?? '—'
    }
    return table
  }

  function failedRequest(list, data, status) {
    failed = list
    counts()
    if (data.reason === 'IDEMPOTENCY_CONFLICT') {
      message(data.message)
      noticeButton('履歴を確認して別の登録を開始', async () => {
        if (!await confirmAction('別の登録を開始', '前回の結果を履歴で照合しましたか？ 入力を残して新しい操作に切り替えます。', '新しい操作に切り替える')) return
        holdInput(false)
        form.elements.key.value = data.key
        message('入力を確認し直してください。')
      })
      return
    }
    if ([409, 422].includes(status)) form.elements.key.value = data.key
    const errors = data.latest?.errors || []
    const conflicts = errors.length ? errors.filter(e => e.conflict).length : status === 409 ? list.length : 0
    const affected = errors.length || list.length
    const prefix = [500, 503].includes(status) ? '障害識別子 ' + data.request + '　' : ''
    prepareMessage(prefix + (conflicts ? '全件取消。' : '') + '保存済み 0件 ／ 競合 ' + digits(conflicts) + '件 ／ エラー ' +
      digits(affected - conflicts) + '件 ／ その他の未保存 ' + digits(list.length - affected) + '件。' + data.message +
      ' 入力を保持しています。修正後に全件を再確認してください。')
    if (!errors.length && byId(data.field)) fieldIssue(byId(data.field), data.message)
    for (const error of errors) {
      const row = byId('select-' + error.id).closest('tr')
      for (const [key, text] of Object.entries(error.issues)) {
        fieldIssue(byId(key) || cell(row, 'select'), text)
      }
      const latest = error.current
      if (!latest) continue
      noticeButton('最新の内容と比較して再編集', async button => {
        if (!await confirmSelection('点検内容の比較', compare(row, latest), '入力を残して再編集')) return
        row.dataset.revision = latest.revision
        row.dataset.label = latest.label
        const checkbox = cell(row, 'select')
        clearField(checkbox)
        checkbox.setAttribute('aria-label', latest.label)
        checkbox.closest('label').title = latest.label
        row.querySelector('span').textContent = latest.name ?? latest.label
        updatePrevious(row, latest.previous)
        row.dataset.type = latest.type_name
        if (latest.playground_type_id && cell(row, 'playground')) {
          clearField(cell(row, 'playground'))
          cell(row, 'playground').parentElement.textContent = latest.type_name
        } else if (row.querySelector('.target-kind')) {
          row.querySelector('.target-kind').textContent = latest.type_name
        }
        showAll()
        cell(row, 'select').focus()
        button.remove()
      })
    }
    if (conflicts) noticeButton('入力を破棄して再読込', async () => {
      if (!await confirmAction('点検入力の破棄', '未保存の入力をすべて破棄しますか？', '破棄して再読込', { danger: true })) return
      dirty = false
      location.reload()
    })
    notice.focus()
  }

  function saved(list, data, again) {
    failed = []
    form.elements.key.value = data.key
    for (const row of list) {
      cell(row, 'select').checked = false
      for (const key of columns) cell(row, key).value = ''
      for (const key of sources) {
        const input = cell(row, key)
        if (input) input.checked = false
      }
      if (cell(row, 'reference')) {
        cell(row, 'reference').hidden = true
        for (const key of evidenceFields) {
          const input = cell(row, key)
          if (input) input.value = ''
        }
      }
      const playground = cell(row, 'playground')
      if (playground?.value) {
        row.dataset.type = playground.selectedOptions[0].textContent
        playground.parentElement.textContent = row.dataset.type
      }
      row.dataset.revision = data.revisions[row.dataset.target]
      updatePrevious(row, data.previous[row.dataset.target])
      sourceLabel(row)
    }
    const remaining = rows.filter(row => selected(row) || entered(row))
    dirty = Boolean(remaining.length)
    if (!again && !dirty) {
      location.assign(byId('back').href)
      return
    }
    byId('person').value = data.person
    if (!dirty) byId('type').value = ''
    byId('bulk').value = ''
    showAll()
    message(digits(data.saved) + '件を登録しました。未保存 ' + digits(remaining.length) + '件。全行を表示しています。', null, true)
  }

  function holdInput(hold) {
    uncertain = hold
    // 履歴リンクと通知内の手動操作は利用できるようにする。inert は送信値を変えない。
    for (const part of form.querySelectorAll('.defaults, #targets label, #targets input, #targets select, #targets button, .ff-selection-bar, #all')) {
      part.inert = hold
    }
  }

  async function renew(list, body, again) {
    if (busy || !uncertain) return
    busy = true
    try {
      const response = await fetchSameOrigin(location.href)
      if (!response.ok) throw Error()
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('inspection')
      if (!fresh?.dataset.actor || fresh.dataset.actor !== form.dataset.actor ||
          ['department_id', 'id'].some(key => fresh.elements[key].value !== body.get(key))) throw Error()
      // 再ログイン後も操作キーと確認済みの版を引き継ぐ。自動では送らない。
      const token = fresh.elements.csrf.value
      if (!token) throw Error()
      form.elements.csrf.value = token
      if (byId('account-options')) byId('account-options').elements.csrf.value = token
      body.set('csrf', token)
      unknownSave(list, body, again, '同じ職員と登録先の権限を確認しました。')
    } catch {
      unknownSave(list, body, again, '元の職員と登録先の権限を確認できません。', true)
    } finally {
      busy = false
    }
  }

  function unknownSave(list, body, again, reason, denied = false) {
    holdInput(true)
    message(reason + '保存結果が不明です。入力を保持しています。別のタブで点検履歴を確認してください。同じ内容を再送すると、登録済みなら元の受付結果を確認し、未反映なら登録を試みます。')
    if (denied) {
      const login = document.createElement('a')
      login.href = '/?page=login'
      login.target = '_blank'
      login.rel = 'noopener'
      login.textContent = '別のタブで再ログイン'
      notice.append(' ', login)
      noticeButton('同じ職員で権限を再確認', () => renew(list, body, again))
    }
    noticeButton('同じ内容を再送', () => {
      if (busy || !uncertain) return
      const current = payload(list)
      current.set('action', 'save')
      if (list.some(row => !selected(row)) || current.toString() !== body.toString()) {
        return unknownSave(list, body, again, '入力が変わったため再送できません。', denied)
      }
      return request(list, body, true, again)
    })
  }

  async function request(list, body, save = false, again = false) {
    if (busy) return
    // inert でフォーカスが外れる前に、Enter で送信した入力欄も控える。
    const opener = document.activeElement
    busy = true
    form.inert = true
    form.setAttribute('aria-busy', 'true')
    byId('progress').textContent = digits(list.length) + '件の点検を' + (save ? '登録しています…' : '確認しています…')
    body.set('action', save ? 'save' : 'preview')
    let response, data
    try {
      response = await fetchSameOrigin(form.action, { method: 'POST', body, timeout: 30000 })
      data = await response.json()
      if (response.ok ? data[save ? 'saved' : 'checked'] !== list.length : !data.message) throw Error()
      if (response.ok && save && (!data.key || !data.previous || list.some(row => !data.revisions?.[row.dataset.target]))) throw Error()
    } catch {
      form.inert = false
      if (save) unknownSave(list, body, again, uncertain ? '再送の応答を確認できません。' : '')
      else message('確認できませんでした。入力は残っています。')
      return
    } finally {
      form.inert = false
      form.removeAttribute('aria-busy')
      byId('progress').textContent = ''
      busy = false
    }
    if (save && !response.ok && response.status >= 500 && !uncertain && data.reason !== 'DB_BUSY_RETRYABLE') {
      return unknownSave(list, body, again, data.request ? '障害識別子 ' + data.request + '。' : '')
    }
    if (uncertain) {
      if (response.status === 409 && data.reason === 'IDEMPOTENCY_CONFLICT') {
        return failedRequest(list, data, response.status)
      }
      // processInspection は受付済みの照合後に対象の版・状態と入力を検査する。
      const unsaved = (response.status === 409 && ['VERSION_CONFLICT', 'DELETED_CONFLICT'].includes(data.reason))
        || (response.status === 422 && data.reason === 'VALIDATION_ERROR' && (data.latest?.errors || data.field === 'type'))
      if (!response.ok && !unsaved) {
        const denied = [401, 403].includes(response.status)
        const reason = denied ? '再送できません。元の職員でログインし、権限を再確認してください。'
          : data.reason === 'DB_BUSY_RETRYABLE' ? '他の処理が続いているため再送できませんでした。' : '再送できませんでした。'
        const id = response.status >= 500 && data.request ? '障害識別子 ' + data.request + '。' : ''
        return unknownSave(list, body, again, reason + id, denied)
      }
      holdInput(false)
    }
    if (!response.ok) failedRequest(list, data, response.status)
    else if (save) saved(list, data, again)
    else {
      resetNotice()
      opener.focus()
      preview(list, body, data)
    }
  }

  byId('inspected_on').oninput = showEvidence
  showEvidence()
  byId('filter').onchange = () => filter()
  narrow.addEventListener('compositionstart', () => { composing = true })
  narrow.addEventListener('compositionend', event => {
    composing = false
    if (event.data === '') narrow.value = previousFilter[1]
    return narrow.oninput(event)
  })
  narrow.onkeydown = event => {
    if (event.key === 'Enter' && !composing && !event.isComposing && event.keyCode !== 229) event.preventDefault()
  }
  narrow.oninput = async event => {
    // 確定直後に同じ input が続いても、確認中の条件を巻き戻さない。
    if (composing || event.isComposing || filtering || narrow.value === previousFilter[1]) return
    filtering = true
    try {
      await filter()
    } finally {
      filtering = false
    }
  }
  byId('show').onclick = showAll
  byId('errors').onclick = () => filter(true)
  byId('all').onclick = () => {
    for (const row of visible()) cell(row, 'select').checked = true
    byId('include').checked = false
    dirty = true
    counts()
  }
  byId('apply').onclick = changeResults
  function clearEditedField(input) {
    const issue = feedback.get(input)
    if (issue && input.value !== issue.value) clearField(input)
  }

  form.addEventListener('compositionend', event => clearEditedField(event.target))
  form.oninput = event => {
    const row = event.target.closest('tr')
    if (row && event.target.type === 'radio' && cell(row, 'reference')) {
      cell(row, 'reference').hidden = !cell(row, 'confirmed').checked
    }
    if (!event.isComposing && feedback.size) {
      const input = event.target
      if (input.type !== 'checkbox') clearEditedField(input)
      if (row && input.type === 'radio') clearField(cell(row, 'unknown'))
      if (row && input.type === 'checkbox') clearField(byId('targets'))
      if (input.id === 'inspected_on' || input.type === 'radio') {
        for (const field of feedback.keys()) {
          if (field.disabled || field.closest('fieldset[hidden], div[hidden]')) clearField(field)
        }
      }
    }
    if (event.target.name || row) dirty = true
    if (row) counts()
    if (row && event.target.type === 'radio') sourceLabel(row)
    if (event.target.type === 'checkbox' && row) {
      byId('include').checked = false
      keepVisible(event.target)
    }
  }
  // 選択の直後に現れる操作バーは、ブラウザのフォーカス移動だけでは避けられない。
  function keepVisible(input) {
    if (byId('preview').disabled) return
    const bottom = input.getBoundingClientRect().bottom
    const top = byId('preview').parentElement.getBoundingClientRect().top
    if (bottom >= top) input.scrollIntoView({ block: 'center', inline: 'nearest' })
  }
  form.addEventListener('focusin', event => {
    const input = event.target
    if (input !== byId('help') && !guide.contains(input) && guide.matches(':popover-open')) guide.hidePopover()
    if (input.closest('tr')) keepVisible(input)
  })
  form.onpaste = paste
  form.onclick = async event => {
    if (event.target.matches('.previous-result')) return showPrevious(event.target.closest('tr'))
    if (!event.target.matches('.copy')) return
    const shown = visible()
    const source = event.target.closest('tr')
    const next = shown[shown.indexOf(source) + 1]
    if (!next) return message('次の表示行がありません。', cell(source, 'minutes'))
    const input = cell(next, 'minutes')
    const minutes = cell(source, 'minutes').value
    if (input.value && !await confirmAction('時間の上書き',
      label(source) + '（' + (minutes ? minutesText(minutes) + '分' : '空欄') + '）から\n' + label(next) + '（現在 ' + minutesText(input.value) + '分）へコピーします。',
      minutes ? '上書きする' : '時間を消去する', { danger: true })) return
    input.value = minutes
    clearField(input)
    counts()
    input.focus()
    dirty = true
  }
  form.onkeydown = event => {
    if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229 || !event.target.matches('tbody input:not([type=checkbox],[type=radio])')) return
    if (!columns.some(key => event.target.id.startsWith(key + '-'))) return
    event.preventDefault()
    const inputs = visible().flatMap(row => columns.map(key => cell(row, key)))
    inputs[inputs.indexOf(event.target) + (event.shiftKey ? -1 : 1)]?.focus()
  }
  function payload(list) {
    const body = new URLSearchParams(new FormData(form))
    // ラジオのグループ名は画面内だけで使い、対象外の根拠を送らない。
    for (const row of rows) body.delete('source-' + row.dataset.target)
    body.set('rows', JSON.stringify(list.map(row => ({
      target: row.dataset.target, revision: row.dataset.revision,
      ...evidence(row),
      ...Object.fromEntries(['playground', ...columns].map(key => [key, cell(row, key)?.value || ''])),
    }))))
    return body
  }
  async function confirmationRows() {
    if (!failed.length) return operationRows()
    // エラーリンクで全行を表示した後も、前回含めなかった行を勝手に追加しない。
    const include = byId('include').checked
    const previous = failed.filter(selected)
    const extra = rows.filter(row => selected(row) && !failed.includes(row))
    showAll()
    if (previous.length !== failed.length && !await confirmAction('点検対象の変更', '前回の保存対象から外した行があります。対象を変更して確認しますか？', '変更して確認')) return []
    if (extra.length && (include || !previous.length)) {
      if (!await confirmSelection('前回の対象外の選択行も登録しますか？', names(extra), '確認に含める')) return []
      return [...previous, ...extra]
    }
    if (!previous.length) message('実施した対象を選択してください。', byId('targets'))
    return previous
  }

  form.noValidate = true
  form.onsubmit = async event => {
    event.preventDefault()
    if (busy) return
    if (uncertain) return notice.focus()
    const invalid = form.querySelectorAll('input:invalid, select:invalid')
    if (invalid.length) {
      // 共通項目の訂正中も、前回の未保存内訳と競合の比較・再編集操作を残す。
      for (const input of invalid) fieldIssue(input, input.validationMessage, inputErrors)
      inputErrors.focus()
      return
    }
    const list = await confirmationRows()
    if (list.length) request(list, payload(list))
  }
  byId('revise').onclick = () => review.close()
  // 入力欄の見えている部分だけでなく、現在の値を印刷する。
  window.addEventListener('beforeprint', () => {
    byId('print-inspected-on').textContent = byId('inspected_on').value || '未入力'
    for (const input of form.querySelectorAll('#targets td > input, #targets td > select')) {
      input.parentElement.dataset.print = input.id.startsWith('minutes-') ? minutesText(input.value)
        : input.selectedOptions?.[0]?.textContent ?? input.value
    }
    for (const row of visible()) {
      const values = evidence(row)
      const notes = [cell(row, 'source-label').textContent, cell(row, 'candidate').textContent]
      for (const key of evidenceFields) {
        if (!values[key]) continue
        const label = cell(row, key).closest('label').textContent
        notes.push(label + '：' + values[key])
      }
      cell(row, 'candidate').closest('td').dataset.print = notes.join(' ／ ')
    }
  })
  window.addEventListener('afterprint', () => {
    for (const cell of form.querySelectorAll('[data-print]')) delete cell.dataset.print
  })
  for (const id of ['again', 'save']) {
    byId(id).onclick = () => {
      review.close()
      request(pending.list, pending.body, true, id === 'again')
    }
  }
  window.addEventListener('beforeunload', event => {
    if (dirty || busy) {
      event.preventDefault()
      event.returnValue = true
    }
  })
  filter()
})()
