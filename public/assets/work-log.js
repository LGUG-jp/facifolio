(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio

  const form = byId('work-log')
  const rows = byId('rows')
  const review = byId('review')
  const notice = byId('notice')
  const { parks, equipment, log, draft } = JSON.parse(form.dataset.catalog)
  let draftId = draft?.id
  let draftVersion = draft?.version
  const template = byId('new-row').content.querySelector('tr')
  const headings = [...form.querySelectorAll('th[data-key]')]
  const columns = headings.map(th => th.dataset.key)
  const labels = Object.fromEntries(headings.map(th => [th.dataset.key, th.firstChild.textContent]))
  const field = (row, key) => row.querySelector('[data-key="' + key + '"]')
  const limit = byId('add') ? 50 : 1
  const minutesText = value => /^\d{4}$/.test(value) ? Number(value).toLocaleString('ja-JP') : value
  const parkInfo = p => '台帳ID ' + p.id + ' ／ ' + p.department + ' ／ 管理番号 ' + (p.management_no || '未設定') + ' ／ ' + (p.address || p.area_name || '所在地未設定')
  const equipmentList = id => Object.values(equipment).filter(e => String(e.facility_id) === String(id))
  let dirty = false
  let busy = false
  let pending = null
  let correction = null

  const sources = { historical: '履歴あり', confirmed: '原資料で確認', estimated: '推定', unknown: '当時情報不明' }

  function evidence(row, reset = false) {
    const controls = row.querySelectorAll('[data-evidence]')
    const source = controls[0]
    if (reset && source) source.selectedIndex = 0
    const values = {}
    for (const input of controls) {
      const key = input.dataset.evidence
      if (input !== source) {
        if (reset) input.value = ''
        input.parentElement.hidden = source.value !== 'confirmed' || (key === 'type_name_at_event' && !field(row, 'equipment_id').value)
        if (input.parentElement.hidden) continue
      }
      values[key] = input.value
    }
    return values
  }

  function setPark(row, id, item = '', typing = false) {
    evidence(row, true)
    const input = field(row, 'facility_id')
    const park = parks[id]
    input.dataset.id = id
    if (!typing) input.value = park?.name || ''
    input.nextElementSibling.textContent = park ? parkInfo(park) : '候補を選択してください'
    const select = field(row, 'equipment_id')
    if (!select) return
    select.replaceChildren(new Option('指定なし', ''))
    select.disabled = !park
    for (const e of equipmentList(id)) {
      select.add(new Option(e.name + '（ID ' + e.id + (e.management_no ? ' ／ ' + e.management_no : '') + '）', e.id))
    }
    if (item && !equipment[item] && log) select.add(new Option(log.equipment_name + '（当時）', item))
    select.value = item || ''
  }

  function newRow(values) {
    const row = template.cloneNode(true)
    setPark(row, values.facility_id, values.equipment_id)
    field(row, 'facility_id').readOnly = !!log
    for (const key of columns.slice(1)) {
      if (key !== 'equipment_id') field(row, key).value = values[key] ?? ''
    }
    return row
  }

  function valuesOf(row) {
    const values = { facility_id: field(row, 'facility_id').dataset.id, equipment_id: '' }
    for (const key of columns.slice(1)) values[key] = field(row, key).value
    return values
  }

  function updateCount() {
    const count = byId('workers').querySelectorAll(':checked').length
    byId('work-count').textContent = '作業員 ' + count.toLocaleString('ja-JP') + '人 ／ 作業 ' + rows.rows.length + '件'
  }

  function renumber() {
    clearNotice()
    updateCount()
    if (byId('add')) byId('add').disabled = rows.rows.length >= limit
    for (const row of rows.rows) {
      const number = row.sectionRowIndex + 1
      row.cells[0].textContent = number
      for (const key of columns) {
        const input = field(row, key)
        input.id = 'row_' + number + '_' + key
        input.setAttribute('aria-label', number + '行目 ' + labels[key])
      }
      for (const input of row.querySelectorAll('[data-evidence]')) {
        input.id = 'row_' + number + '_' + input.dataset.evidence
        input.setAttribute('aria-label', number + '行目 ' + input.parentElement.firstChild.textContent.trim())
      }
      for (const button of row.querySelectorAll('button')) {
        button.setAttribute('aria-label', number + '行目を' + button.textContent)
        button.disabled = button.matches('.remove') ? rows.rows.length === 1 : rows.rows.length >= limit
      }
    }
  }

  function addRow(source) {
    const values = source ? { ...valuesOf(source), status: '' } : { facility_id: form.elements.namedItem('id').value }
    const row = newRow(values)
    if (source) source.after(row)
    else rows.append(row)
    dirty = true
    renumber()
    field(row, 'facility_id').focus()
  }

  if (draft) {
    for (const values of draft.rows) {
      const row = newRow(values)
      for (const input of row.querySelectorAll('[data-evidence]')) {
        const value = values[input.dataset.evidence]
        if (value != null) input.value = value
      }
      evidence(row)
      if (values.source === 'confirmed') row.querySelector('.evidence').open = true
      rows.append(row)
    }
  } else rows.append(newRow(log || { facility_id: form.elements.namedItem('id').value }))
  renumber()
  byId('add')?.addEventListener('click', () => addRow())
  rows.addEventListener('click', async event => {
    const row = event.target.closest('tr')
    if (event.target.matches('.copy')) addRow(row)
    if (event.target.matches('.remove') && await confirmAction('日誌明細の削除', row.cells[0].textContent + '行目の入力を削除しますか？', '行を削除', { danger: true })) {
      const next = row.nextElementSibling || row.previousElementSibling
      row.remove()
      dirty = true
      renumber()
      field(next, 'facility_id').focus()
    }
  })

  // 入力中の検索文字列と、明示的に選んだ台帳IDを区別する。
  const picker = byId('park-picker')
  const options = byId('suggestions')
  const normalize = value => (value || '').normalize('NFKC').toLowerCase()
    .replace(/[ぁ-ゖ]/g, ch => String.fromCharCode(ch.charCodeAt(0) + 96))
  let current
  let active = -1

  function closePicker() {
    if (!current) return
    current.setAttribute('aria-expanded', 'false')
    current.removeAttribute('aria-activedescendant')
    picker.hidden = true
    options.replaceChildren()
    current = null
    active = -1
  }

  function positionPicker() {
    if (!current) return
    const box = current.getBoundingClientRect()
    const above = box.bottom > innerHeight / 2
    picker.style.left = Math.max(0, Math.min(box.left, innerWidth - picker.offsetWidth - 8)) + 'px'
    picker.style.maxHeight = Math.min(innerHeight * 0.44, (above ? box.top : innerHeight - box.bottom) - 8) + 'px'
    picker.style.top = (above ? box.top - picker.offsetHeight : box.bottom) + 'px'
  }

  function suggest(input) {
    closePicker()
    current = input
    const query = input.dataset.id ? '' : normalize(input.value)
    const filters = [...byId('park-filters').querySelectorAll('[data-field]')]
    const show = byId('show').value
    let matches = Object.values(parks).filter(p =>
      (!byId('daily').checked || p.daily) && (show !== 'favorite' || p.favorite) &&
      filters.every(f => !f.value || f.value === p[f.dataset.field]) &&
      [p.name, p.reading, p.alias, p.management_no].some(s => normalize(s).includes(query)))
    if (show === 'recent') {
      matches = matches.filter(p => p.recent_at).sort((a, b) => b.recent_at.localeCompare(a.recent_at)).slice(0, 10)
    }
    const items = document.createDocumentFragment()
    for (const park of matches) {
      const li = document.createElement('li')
      li.id = 'candidate-' + park.id
      li.dataset.id = park.id
      li.setAttribute('role', 'option')
      li.setAttribute('aria-selected', 'false')
      li.textContent = park.name
      const info = document.createElement('small')
      info.textContent = parkInfo(park)
      li.append(info)
      items.append(li)
    }
    options.append(items)
    picker.querySelector('p').textContent = matches.length ? '候補 ' + matches.length.toLocaleString('ja-JP') + '件' : '候補がありません。絞り込みや検索語を確認してください。'
    picker.hidden = false
    picker.scrollTop = 0
    input.setAttribute('aria-expanded', 'true')
    positionPicker()
  }

  function choose(option) {
    const input = current
    const id = option.dataset.id
    closePicker()
    if (input.dataset.id === id) return
    setPark(input.closest('tr'), id)
    corrected(input)
    dirty = true
  }

  byId('clear-filter')?.addEventListener('click', () => {
    for (const select of byId('park-filters').querySelectorAll('select')) select.selectedIndex = 0
    byId('daily').checked = false
  })
  picker.addEventListener('mousedown', event => event.preventDefault())
  options.addEventListener('click', event => {
    const option = event.target.closest('[role=option]')
    if (option) choose(option)
  })
  window.addEventListener('resize', positionPicker)
  document.addEventListener('scroll', event => {
    if (event.target !== picker) closePicker()
  }, true)
  rows.addEventListener('focusout', closePicker)
  rows.addEventListener('click', event => {
    if (!log && event.target.dataset.key === 'facility_id') suggest(event.target)
  })
  form.addEventListener('input', handleInput)
  form.addEventListener('compositionend', handleInput)
  function handleInput(event) {
    if (event.isComposing || event.target.closest('#park-filters')) return
    dirty = true
    const input = event.target
    byId('progress').textContent = ''
    if (input.closest('#workers')) updateCount()
    if (input.id === 'work_on') {
      for (const row of rows.rows) evidence(row, true)
    }
    if (input.dataset.key === 'equipment_id') evidence(input.closest('tr'), true)
    if (input.dataset.evidence === 'source') evidence(input.closest('tr'))
    if (input.dataset.key === 'facility_id' && input.dataset.id) {
      if (event.type === 'compositionend' && !event.data && input.value === parks[input.dataset.id].name) return
      setPark(input.closest('tr'), '', '', true)
    }
    corrected(input)
    if (input.dataset.key === 'facility_id') suggest(input)
  }
  rows.addEventListener('keydown', event => {
    const input = event.target
    if (!input.dataset.key || event.isComposing || event.keyCode === 229) return
    if (event.key === 'Escape' && current) {
      event.preventDefault()
      closePicker()
    }
    if (!log && input.dataset.key === 'facility_id' && ['ArrowUp', 'ArrowDown'].includes(event.key)) {
      event.preventDefault()
      if (!current) suggest(input)
      const count = options.childElementCount
      if (!count) return
      options.children[active]?.setAttribute('aria-selected', 'false')
      const delta = event.key === 'ArrowUp' ? -1 : 1
      active = active < 0 && delta < 0 ? count - 1 : (active + delta + count) % count
      const item = options.children[active]
      item.setAttribute('aria-selected', 'true')
      input.setAttribute('aria-activedescendant', item.id)
      item.scrollIntoView({ block: 'nearest' })
    }
    if (event.key !== 'Enter') return
    event.preventDefault()
    if (event.ctrlKey && input.matches('textarea')) {
      input.setRangeText('\n', input.selectionStart, input.selectionEnd, 'end')
      corrected(input)
      dirty = true
      return
    }
    if (current && active !== -1) return choose(options.children[active])
    const fields = [...rows.querySelectorAll('tr:not([hidden]) [data-key]:enabled')]
    const next = fields[fields.indexOf(input) + (event.shiftKey ? -1 : 1)]
    const destination = next || byId(event.shiftKey ? 'work_on' : 'preview')
    destination.focus()
  })

  function showAll() {
    for (const row of rows.rows) row.hidden = false
  }

  function corrected(input) {
    if (!correction) return
    const { target, line, link, error } = correction
    if (target === input && input.value === correction.value && input.dataset.id === correction.parkId) return
    if (target !== input && input.closest('#workers') !== target && !target.disabled && !target.closest('[hidden]')) return
    target.removeAttribute('aria-invalid')
    target.removeAttribute('aria-describedby')
    error.remove()
    line.textContent = '入力を変更しました。全件未保存です。内容を再確認してください。'
    link.hidden = target.disabled || !!target.closest('[hidden]')
    correction = null
  }

  function clearNotice() {
    correction = null
    showAll()
    notice.hidden = true
    notice.replaceChildren()
    const input = form.querySelector('[aria-invalid]')
    if (input) {
      input.removeAttribute('aria-invalid')
      input.removeAttribute('aria-describedby')
      byId('input-error').remove()
    }
  }

  function problem(message, input, detail = message, editable = true) {
    clearNotice()
    const line = document.createElement('p')
    line.textContent = message
    notice.append(line)
    if (input && !input.disabled && !form.hidden) {
      const details = input.closest('details')
      if (details) details.open = true
      const link = document.createElement('a')
      link.href = '#' + input.id
      const common = { work_on: '作業日', workers: '作業員', reason: '訂正・取消の理由' }
      link.textContent = (input.getAttribute('aria-label') || common[input.id]) + 'へ移動'
      link.onclick = event => {
        event.preventDefault()
        if (details) details.open = true
        input.focus()
        input.scrollIntoView({ block: 'center', inline: 'nearest' })
      }
      notice.append(link)
      const error = document.createElement('strong')
      error.id = 'input-error'
      error.className = 'invalid'
      error.textContent = 'エラー：' + detail
      if (input.id === 'workers') input.append(error)
      else if (input.dataset.key === 'facility_id') input.nextElementSibling.after(error)
      else input.after(error)
      if (editable) correction = { target: input, line, link, error, value: input.value, parkId: input.dataset.id }
      input.setAttribute('aria-invalid', 'true')
      input.setAttribute('aria-describedby', error.id)
      const target = input.closest('tr')
      if (target && rows.rows.length > 1) {
        assist('エラー行のみ表示', async event => {
          if (![...rows.rows].some(row => row.hidden)) {
            if (!await confirmAction('エラー行のみ表示', 'ほかの行の入力を残したまま一時的に隠しますか？ 確認前に全行を再表示します。', 'ほかの行を隠す')) return
            for (const row of rows.rows) row.hidden = row !== target
            event.target.textContent = '全行を表示'
          } else {
            showAll()
            event.target.textContent = 'エラー行のみ表示'
          }
          if (link.hidden) event.target.focus()
          else link.click()
        })
      }
    }
    notice.hidden = false
    notice.focus()
  }

  function choiceId(candidates, raw) {
    if (!raw) return ''
    const matches = candidates.filter(c => /^#\d+$/.test(raw) ? '#' + c.id === raw : c.name === raw)
    return matches.length === 1 ? String(matches[0].id) : null
  }

  // 全セルを変換してからまとめて反映する。公園変更時は新しい公園の設備だけを照合する。
  rows.addEventListener('paste', async event => {
    const anchor = event.target
    const first = columns.indexOf(anchor.dataset.key)
    const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/\n$/, '')
    if (first < 0 || !/[\t\n]/.test(text)) return
    event.preventDefault()
    if ([...rows.rows].some(row => row.hidden)) return problem('全行を表示してから貼り付けてください。')
    if (limit === 1) return problem('この画面では複数セルを貼り付けられません。', anchor)
    const grid = text.split('\n').map(line => line.split('\t'))
    const start = anchor.closest('tr').sectionRowIndex
    const end = start + grid.length
    const last = first + grid[0].length - 1
    if (end > limit || last >= columns.length || grid.some(line => line.length !== grid[0].length || line.some(v => v.startsWith('"')))) {
      return problem('表内の50行まで、列数を揃え、セル内改行・タブ・先頭の引用符を除いてください。', anchor)
    }
    const planned = []
    let invalidTime
    let overwrite = 0
    for (const [i, line] of grid.entries()) {
      const row = rows.rows[start + i]
      const values = row ? valuesOf(row) : { facility_id: '' }
      if (first !== 0 && !values.facility_id) {
        return problem((start + i + 1) + '行目の公園を選択してください。', row ? field(row, 'facility_id') : anchor)
      }
      for (const [j, raw] of line.entries()) {
        const key = columns[first + j]
        const error = reason => problem((start + i + 1) + '行目 ' + labels[key] + '：' + reason, row ? field(row, key) : anchor)
        let value = raw
        if (key === 'facility_id') {
          value = choiceId(Object.values(parks), raw)
          if (values.facility_id !== value && values.equipment_id) {
            values.equipment_id = ''
            overwrite++
          }
        }
        if (key === 'equipment_id') value = choiceId(equipmentList(values.facility_id), raw)
        if (key === 'work_type_id' || key === 'status') {
          const options = [...field(template, key).options].slice(1)
          value = choiceId(options.map(o => ({ id: o.value, name: o.dataset.name || o.textContent })), raw)
        }
        if (value === null) return error('候補を確認し、同名の場合は #ID を使ってください。')
        // 時間は入力欄に原文を残せるため、追加行も含めて反映した後に修正を案内する。
        if (key === 'duration_minutes' && value && (!/^\d{1,4}$/.test(value) || Number(value) > 1440)) invalidTime ??= i
        if (values[key] && values[key] !== value) overwrite++
        values[key] = value
      }
      // 貼付先の公園と設備が変わらない行だけ、入力中の根拠と開閉を保つ。
      const replacement = newRow(values)
      if (row && values.facility_id === field(row, 'facility_id').dataset.id &&
          values.equipment_id === (field(row, 'equipment_id')?.value || '')) {
        const before = row.querySelectorAll('[data-evidence]')
        for (const [index, input] of [...replacement.querySelectorAll('[data-evidence]')].entries()) {
          input.value = before[index].value
          if (index === 0) input.closest('details').open = before[index].closest('details').open
        }
        evidence(replacement)
      }
      planned.push(replacement)
    }
    const range = (start + 1) + '～' + end + '行目、' + labels[columns[first]] + '～' + labels[columns[last]]
    if (!await confirmAction('貼り付け先の確認', range + 'を貼り付けますか？ 上書き・消去 ' + overwrite + 'セル。公園変更時は旧設備を、公園・設備変更時は当時情報の根拠をクリアします。',
      overwrite ? '上書きして貼り付ける' : '貼り付ける', { danger: overwrite > 0 })) return
    closePicker()
    for (const [i, row] of planned.entries()) {
      const old = rows.rows[start + i]
      if (old) old.replaceWith(row)
      else rows.append(row)
    }
    dirty = true
    renumber()
    if (invalidTime !== undefined) {
      const detail = '0～1,440の整数か空欄にしてください。'
      return problem('貼り付けました。' + (start + invalidTime + 1) + '行目の時間は' + detail,
        field(planned[invalidTime], 'duration_minutes'), detail)
    }
    field(planned[0], columns[first]).focus()
  })

  const operation = { create: '登録', edit: '訂正', cancel: '取消' }
  const statusName = value => [...field(template, 'status').options].find(o => o.value === value)?.textContent
  const personLabel = (name, id) => name + '（人物ID ' + id + '）'
  function showReview(data) {
    const { mode, body, list, workers } = pending
    const cancel = mode === 'cancel'
    byId('summary').textContent = operation[mode] + ' ' + data.checked + '件 ／ 延べ ' + data.minutes.toLocaleString('ja-JP') +
      '人・分 ／ 時間未入力 ' + data.missing + '件 ／ エラー 0件'
    byId('participants').textContent = (cancel ? log.work_on : body.get('work_on')) + ' ／ ' +
      workers.map((id, i) => personLabel(data.people[i], id)).join('、') +
      (log ? ' ／ 理由 ' + body.get('reason') : '')
    if (log) {
      byId('cancel-impact').hidden = !cancel
      if (cancel) byId('revise').before(byId('save'))
      else byId('revise').after(byId('save'))
    }
    const table = byId('confirmed')
    const header = form.querySelector('thead').cloneNode(true)
    if (limit > 1) header.rows[0].lastElementChild.remove()
    for (const span of header.querySelectorAll('.required')) span.remove()
    table.replaceChildren(header)
    const tbody = table.createTBody()
    for (const [i, values] of list.entries()) {
      const target = data.targets[i]
      const snapshot = '当時の所管 ' + (target.department_name || '不明') +
        (values.equipment_id ? ' ／ 設備種別 ' + (target.equipment_type_name || '不明') : '') +
        '（' + sources[target.snapshot_source] + '）'
      const display = {
        facility_id: target.facility_name + ' ／ ' + parkInfo(parks[values.facility_id]) + '\n' + snapshot,
        equipment_id: values.equipment_id ? target.equipment_name + '（ID ' + values.equipment_id + '）' : '指定なし',
        work_type_id: target.work_type_name + '（ID ' + values.work_type_id + '）',
        duration_minutes: values.duration_minutes == null || values.duration_minutes === '' ? '未入力'
          : minutesText(values.duration_minutes) + '分 × ' + workers.length.toLocaleString('ja-JP') + '人 ＝ ' +
            (values.duration_minutes * workers.length).toLocaleString('ja-JP') + '人・分',
        content: values.content.trim(), status: statusName(values.status),
      }
      const row = tbody.insertRow()
      row.insertCell().textContent = i + 1
      for (const key of columns) row.insertCell().textContent = display[key]
    }
    byId('save').textContent = operation[mode] + 'を確定'
    byId('save').classList.toggle('danger', cancel)
    form.hidden = true
    review.hidden = false
    byId('summary').focus()
  }

  function edit() {
    const trigger = pending.mode === 'cancel' ? 'cancel' : 'preview'
    clearNotice()
    pending = null
    review.inert = false
    form.inert = false
    review.hidden = true
    form.hidden = false
    byId(trigger).focus()
  }

  function assist(text, action) {
    const button = document.createElement('button')
    button.type = 'button'
    button.textContent = text
    button.onclick = action
    notice.append(button)
  }

  function compare(latest, body, values) {
    const table = document.createElement('table')
    table.className = 'work-comparison'
    const workers = [...byId('workers').querySelectorAll(':checked')].map(c => c.parentElement.textContent.trim()).join('、')
    for (const fields of [
      ['項目', '入力中', '最新版 ' + latest.version],
      ['作業日', body.get('work_on'), latest.work_on],
      ['作業員', workers, Object.entries(latest.workers).map(([id, name]) => personLabel(name, id)).join('、')],
      ['設備', field(rows.rows[0], 'equipment_id')?.selectedOptions[0]?.textContent, latest.equipment_name],
      ['種別', field(rows.rows[0], 'work_type_id').selectedOptions[0].textContent, latest.work_type_name],
      ['分／人', minutesText(values.duration_minutes), minutesText(latest.duration_minutes)],
      ['内容', values.content, latest.content],
      ['状態', statusName(values.status), statusName(latest.status)],
      ['根拠', sources[values.source] || '変更なし', sources[latest.snapshot_source]],
      ['当時の所管', values.department_name_at_event, latest.department_name],
      ['当時の設備種別', values.type_name_at_event, latest.equipment_type_name],
    ]) {
      const row = table.insertRow()
      for (const value of fields) row.insertCell().textContent = value == null || value === '' ? '—' : value
    }
    notice.append(table)
    assist('最新版を確認して再編集', async () => {
      if (!await confirmAction('最新版を基に再編集', '最新版を確認しましたか？ 入力中の内容で再編集し、確定すると最新版を更新します。', '再編集する')) return
      form.elements.version.value = latest.version
      // 取消の確認には表示時点の原本が必要。再編集を選んだ場合は先に再読込する。
      byId('cancel').hidden = true
      clearNotice()
      byId('reason').focus()
    })
  }

  function draftUrl(id) {
    const url = new URL(location.href)
    if (id) url.searchParams.set('draft_id', id)
    else url.searchParams.delete('draft_id')
    return url
  }

  function selectDraft(id, version) {
    draftId = id
    draftVersion = version
    history.replaceState(null, '', draftUrl(id))
    byId('draft-title').textContent = id ? '下書き ' + id + ' を編集中' : '新規入力'
    byId('draft-save').textContent = id ? '下書きを更新' : '下書き保存'
    byId('draft-discard').hidden = !id
    byId('draft-warning').hidden = true
  }

  function compareDraft(latest, body, list) {
    // 新規保存の応答を失ってから競合した場合も、新規操作に戻さない。
    form.inert = true
    history.replaceState(null, '', draftUrl(latest.id))
    const table = document.createElement('table')
    table.className = 'work-comparison'
    function line(label, before, after) {
      const row = table.insertRow()
      for (const value of [label, before, after]) row.insertCell().textContent = value || '—'
    }
    line('項目', '入力中', '下書きの最新版 ' + latest.version)
    line('作業日', body.get('work_on'), latest.work_on)
    line('人物ID', JSON.parse(body.get('workers')).join('、'), latest.workers.join('、'))
    const items = { ...labels, source: '根拠', confirmation_reference: '参照番号',
      department_name_at_event: '当時の所管', type_name_at_event: '当時の設備種別' }
    for (let i = 0; i < Math.max(list.length, latest.rows.length); i++) {
      for (const [key, label] of Object.entries(items)) {
        const before = list[i]?.[key] || ''
        const after = latest.rows[i]?.[key] || ''
        if (before === after) continue
        const display = value => key === 'source' ? sources[value] : key === 'status' ? statusName(value) : value
        line((i + 1) + '行目 ' + label + (key.endsWith('_id') ? 'ID' : ''), display(before), display(after))
      }
    }
    notice.append(table)
    if (latest.warning) {
      notice.append(latest.warning)
      return
    }
    assist('最新版を確認して再編集', async () => {
      if (!await confirmAction('下書きの再編集', '最新版を確認しましたか？ 次に更新すると、入力中の内容で下書きを置き換えます。', '再編集する')) return
      // 新規保存の応答が失われた後で別のタブが更新した場合は、ID もここで初めて確定する。
      selectDraft(latest.id, latest.version)
      form.inert = false
      dirty = true
      clearNotice()
      byId('work_on').focus()
    })
  }

  function uncertain(message) {
    pending.uncertain = true
    const target = pending.action ? '下書きの一覧' : '履歴'
    problem(message + ' 処理結果が不明です。別のタブで' + target + 'を確認し、未反映なら同じ内容を再送してください。')
    if (pending.action) form.inert = true
    review.inert = true
    assist('同じ内容を再送', () => request(true))
  }

  async function renew() {
    if (busy) return
    busy = true
    try {
      const response = await fetchSameOrigin(draftId ? draftUrl().href : location.href)
      if (!response.ok) throw Error()
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('work-log')
      if (!fresh || fresh.dataset.actor !== form.dataset.actor ||
          ['id', 'department_id', 'log_id'].some(k => form.elements.namedItem(k).value !== fresh.elements.namedItem(k).value)) throw Error()
      form.elements.csrf.value = fresh.elements.csrf.value
      if (pending) {
        pending.body.set('csrf', form.elements.csrf.value)
        uncertain('権限を確認しました。')
      } else {
        form.elements.key.value = fresh.elements.key.value
        clearNotice()
        byId('preview').focus()
      }
    } catch {
      notice.firstChild.textContent = '元の職員と対象の権限を確認できません。入力は保持しています。'
    } finally {
      busy = false
    }
  }

  function removeDraftItem(button) {
    const drafts = byId('draft-list')
    button.closest('li').remove()
    const count = drafts.querySelector('ul').childElementCount
    drafts.querySelector('summary span').textContent = count
    drafts.hidden = !count
    if (count) drafts.querySelector('summary').focus()
    else byId('work_on').focus()
  }

  function failure(status, data, saving) {
    const { mode, body, list, action, discardButton } = pending
    const text = data.message + (status >= 500 && data.request ? ' 障害識別子 ' + data.request : '')
    if (data.reason === 'IDEMPOTENCY_CONFLICT') {
      problem(text + (action ? ' 下書きの一覧を確認してください。' : ' 履歴で反映状況を確認してください。'))
      if (action) form.inert = true
      review.inert = true
      byId('preview').disabled = true
      return
    }
    if (status === 401 || status === 403) {
      if (pending.uncertain) uncertain(text)
      else {
        edit()
        problem(text + ' 入力は保持しています。権限を確認してください。')
      }
      const link = document.createElement('a')
      link.href = '/?page=login'
      link.target = '_blank'
      link.rel = 'noopener'
      link.textContent = '別のタブで再ログイン'
      notice.append(link)
      assist('同じ職員で権限を再確認', renew)
      return
    }
    if (discardButton?.dataset.draftId && data.reason === 'DRAFT_NOT_FOUND') {
      edit()
      removeDraftItem(discardButton)
      problem(text + ' 破棄の結果は確認できません。入力は保持しています。')
      return
    }
    if (data.reason === 'DB_BUSY_RETRYABLE' && !pending.uncertain) {
      problem('他の利用者の処理が集中しているため全件未保存です。少し待ってから再試行してください。')
      if (!saving || action) pending = null
      assist('再試行', () => {
        if (action === 'discard') discardButton.click()
        else if (saving && !action) request(true)
        else preview(mode, action)
      })
      return
    }
    if (saving && (status >= 500 || data.reason === 'IDEMPOTENCY_IN_PROGRESS' || (pending.uncertain && data.reason !== 'VERSION_CONFLICT'))) return uncertain(text)
    edit()
    if (data.latest?.draft) {
      form.elements.key.value = data.latest.key
      problem(text + ' 入力を保持しています。')
      compareDraft(data.latest.draft, body, list)
    } else {
      if (data.key) form.elements.key.value = data.key
      const input = /^(work_on|workers|reason|row_\d+_\w+)$/.test(data.field) ? byId(data.field) : null
      problem('全件未保存です。' + text + ' 入力を保持しています。', input, text.replace(/^\d+行目：/, ''), status === 422)
    }
    if (status === 409 || status === 404) {
      if (data.latest?.log?.record_status === 'cancelled') {
        notice.prepend('この日誌は取消済みです。')
        byId('cancel').disabled = byId('preview').disabled = true
      }
      if (log && data.latest?.log && mode === 'edit' && data.latest.log.record_status === 'active') {
        compare(data.latest.log, body, list[0])
      }
      assist('入力を破棄して再読込', async () => {
        if (!await confirmAction('日誌入力の破棄', '未保存の入力を破棄しますか？', '破棄して再読込', { danger: true })) return
        dirty = false
        if (data.latest?.draft) location.replace(draftUrl(data.latest.draft.id))
        else location.reload()
      })
    }
  }

  function resendExpired() {
    return pending.uncertain && !pending.action && pending.list.length === 1 && Date.now() - pending.firstSent >= 86400000
  }

  async function request(saving) {
    if (busy || !pending) return
    if (saving && !pending.action && pending.list.length === 1) {
      pending.firstSent ??= Date.now()
      if (resendExpired()) {
        return problem('再送期限を過ぎています。入力を保持しています。履歴で反映状況を確認してください。')
      }
    }
    busy = true
    const { body, list, mode, action } = pending
    clearNotice()
    const panel = saving && !action ? review : form
    panel.inert = true
    panel.setAttribute('aria-busy', 'true')
    byId('progress').className = 'ff-progress'
    byId('progress').textContent = action === 'discard' ? '下書きを破棄しています。'
      : action === 'draft' ? '下書きを保存しています。' : operation[mode] + '対象 ' + list.length + (saving ? '件を保存中です。' : '件を確認しています。')
    body.set('action', action || (saving ? 'save' : 'preview'))
    let response, data
    try {
      response = await fetchSameOrigin(form.action, { method: 'POST', body, timeout: 30000 })
      data = await response.json()
      const success = action === 'draft' ? data.draft_id && data.draft_version
        : action === 'discard' ? data.discarded : (saving ? data.saved : data.checked) === list.length
      if (response.ok && (!success || !data.key)) throw Error()
      if (!response.ok && !data.message) throw Error()
    } catch {
      if (saving) return uncertain('通信を確認してください。')
      pending = null
      return problem('確認できませんでした。入力を保持しています。もう一度確認してください。')
    } finally {
      panel.inert = !!pending?.uncertain
      panel.removeAttribute('aria-busy')
      byId('progress').textContent = ''
      byId('progress').className = ''
      busy = false
    }
    if (!response.ok) return failure(response.status, data, saving)
    if (!saving) return showReview(data)
    if (action === 'discard') {
      const { discardButton } = pending
      pending = null
      if (!discardButton.dataset.draftId) {
        dirty = false
        return location.replace(draftUrl())
      }
      form.inert = false
      form.elements.key.value = data.key
      byId('progress').textContent = '下書き ' + body.get('draft_id') + ' を破棄しました。'
      review.inert = false
      removeDraftItem(discardButton)
      return
    }
    dirty = false
    if (action) {
      pending = null
      form.inert = false
      form.elements.key.value = data.key
      selectDraft(data.draft_id, data.draft_version)
      byId('progress').textContent = '下書きを保存しました。作業日誌にはまだ登録されていません。'
      byId('draft-save').focus()
      return
    }
    byId('progress').textContent = data.saved + '件を' + operation[mode] + 'しました。'
    if (pending.again) {
      if (draftId) selectDraft()
      // 作業日・作業員と最終行の公園だけを残し、明細と受付キーを作り直す。
      form.elements.key.value = data.key
      rows.replaceChildren(newRow({ facility_id: list.at(-1).facility_id }))
      renumber()
      edit()
      review.inert = false
      field(rows.rows[0], 'facility_id').focus()
    } else {
      pending = null
      review.inert = true
      location.replace(byId('return').href)
    }
  }

  function preview(mode, action) {
    if (busy || pending || form.inert) return
    if ([...rows.rows].some(row => row.hidden)) {
      clearNotice()
      return problem('全行を再表示しました。全件の内容を確認してから進んでください。')
    }
    const body = new URLSearchParams(new FormData(form))
    const workers = mode === 'cancel' ? Object.keys(log.workers) : [...byId('workers').querySelectorAll(':checked')].map(c => c.value)
    const list = mode === 'cancel' ? [log] : [...rows.rows].map(row => ({ ...valuesOf(row), ...evidence(row) }))
    if (draftId) {
      body.set('draft_id', draftId)
      body.set('draft_version', draftVersion)
    }
    if (action === 'draft') {
      for (const row of rows.rows) {
        const park = field(row, 'facility_id')
        if (park.value && !park.dataset.id) return problem('公園を候補から選択するか、検索欄を空にしてください。', park)
      }
    }
    body.set('mode', mode)
    if (mode === 'cancel') body.delete('work_on')
    else {
      body.set('workers', JSON.stringify(workers))
      body.set('rows', JSON.stringify(list))
    }
    pending = { mode, body, workers, list, action }
    request(!!action)
  }

  form.onsubmit = event => {
    event.preventDefault()
    preview(log ? 'edit' : 'create')
  }
  byId('draft-save')?.addEventListener('click', () => preview('create', 'draft'))
  for (const button of form.querySelectorAll('#draft-discard, #draft-list [data-draft-id]')) {
    button.addEventListener('click', async () => {
      const id = button.dataset.draftId || draftId
      if (!id || busy || pending || form.inert) return
      const target = '下書き ' + id + (button.dataset.draftId ? '' : ' と入力中の変更')
      if (!await confirmAction('下書きの破棄', target + ' を破棄します。元に戻せません。', '下書きを破棄', { danger: true })) return
      const body = new URLSearchParams({ mode: 'create', draft_id: id, draft_version: button.dataset.draftVersion || draftVersion })
      for (const name of ['csrf', 'key', 'department_id', 'id']) body.set(name, form.elements.namedItem(name).value)
      pending = { mode: 'create', body, action: 'discard', discardButton: button }
      request(true)
    })
  }
  byId('preview').disabled = false
  byId('cancel')?.addEventListener('click', () => preview('cancel'))
  byId('revise').onclick = edit
  byId('again')?.addEventListener('click', () => {
    if (busy || !pending) return
    pending.again = true
    request(true)
  })
  byId('save').onclick = () => {
    if (busy || !pending) return
    pending.again = false
    request(true)
  }
  // 別タブでのログアウト・利用者交代後に、前の利用者の入力を表示しない。
  if (!log) {
    const lock = document.createElement('section')
    lock.id = 'work-lock'
    lock.hidden = true
    const message = document.createElement('p')
    const retry = document.createElement('button')
    retry.textContent = '本人と権限を再確認'
    const login = document.createElement('a')
    login.href = '/?page=login'
    login.target = '_blank'
    login.rel = 'noopener'
    login.textContent = '別タブでログイン'
    const resend = document.createElement('button')
    resend.textContent = '同じ内容を再送'
    resend.hidden = true
    lock.append(message, retry, login, resend)
    document.body.prepend(lock)
    let generation = 0
    async function checkOwner() {
      const current = ++generation
      lock.hidden = false
      resend.hidden = true
      retry.disabled = true
      message.textContent = '本人と権限を確認しています。'
      if (document.hidden) return
      try {
        let response = await fetchSameOrigin(location.href, { cache: 'no-store' })
        // 確定・破棄が成功して応答だけ失われた場合、元の下書きはもう存在しない。
        const removed = response.status === 404 && draftId && pending?.uncertain && pending.action !== 'draft'
          && pending.body.get('draft_id') === String(draftId)
        if (removed) response = await fetchSameOrigin(draftUrl().href, { cache: 'no-store' })
        if (!response.ok) throw Error()
        const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('work-log')
        if (!fresh || fresh.dataset.actor !== form.dataset.actor) throw Error()
        if (current !== generation || document.hidden) return
        form.elements.csrf.value = fresh.elements.csrf.value
        if (pending) pending.body.set('csrf', fresh.elements.csrf.value)
        if (removed) {
          if (resendExpired()) {
            message.textContent = '下書きが見つかりません。再送期限を過ぎています。作業履歴で反映状況を確認してください。'
            return
          }
          message.textContent = '下書きが見つかりません。入力を非表示のまま、同じ操作の受付結果を確認できます。'
          resend.hidden = false
          return
        }
        lock.hidden = true
      } catch {
        if (current !== generation) return
        message.textContent = '入力を非表示にしています。通信状態とログイン中の利用者、閲覧権限を確認してください。'
        retry.disabled = false
      }
    }
    resend.onclick = async () => {
      if (busy || !pending?.uncertain) return
      resend.hidden = true
      pending.again = false
      await request(true)
      if (pending?.uncertain) await checkOwner()
      else if (pending) message.textContent = '受付結果を確認できません。作業履歴を確認してください。'
    }
    retry.onclick = checkOwner
    document.addEventListener('visibilitychange', checkOwner)
    if (document.hidden) checkOwner()
  }
  // 共用端末の履歴から復帰したときは前の利用者の入力を表示せず、改めて本人を確認する。
  window.addEventListener('pagehide', event => {
    if (event.persisted && !log) document.body.hidden = true
  })
  window.addEventListener('pageshow', event => {
    if (!event.persisted || log) return
    dirty = busy = false
    pending = null
    location.reload()
  })
  window.addEventListener('beforeunload', event => {
    if (dirty || busy || pending) {
      event.preventDefault()
      event.returnValue = true
    }
  })
})()
