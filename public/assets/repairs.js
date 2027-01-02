(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio

  function repairSearchText(value) {
    return (value || '').normalize('NFKC').toLowerCase()
      .replace(/[ぁ-ゖ]/g, char => String.fromCharCode(char.charCodeAt(0) + 96))
  }

  function repairType(record) {
    if (record.type_unset_at_event) return 'unset'
    if (record.type_id_at_event) return String(record.type_id_at_event)
    return record.type_name_at_event ? 'name:' + record.type_name_at_event : '0'
  }

  function repairYear(date) {
    return Number(date.slice(0, 4)) - (date.slice(5, 7) < '04' ? 1 : 0)
  }

  // 検索条件の適用と円の加算を同じ明細で行う。取消済みの記録は別掲する。
  function repairSummary(records, filters = {}) {
    const { facility_id, equipment_id, type, year, repaired_on, from, to, q } = filters
    const keyword = repairSearchText(q).trim()
    const rows = []
    const cancelled = []
    let total = 0n
    for (const record of records) {
      const date = record.repaired_on
      if (facility_id && String(record.facility_id) !== facility_id) continue
      if (equipment_id === '0') {
        if (record.equipment_id || record.project_equipment?.length) continue
      } else if (equipment_id && String(record.equipment_id) !== equipment_id &&
        !record.project_equipment?.some(item => String(item.id) === equipment_id)) continue
      if (type && repairType(record) !== type) continue
      if (repaired_on && date !== repaired_on) continue
      if ((from && date < from) || (to && date > to)) continue
      if (year && repairYear(date) !== Number(year)) continue
      if (keyword && ![record.facility_name, record.equipment_name, record.target_name, record.reason,
        record.content, record.vendor_name, record.department_name_at_event, record.type_name_at_event,
        record.equipment_type_name_at_event].some(value => repairSearchText(value).includes(keyword)) &&
        !record.project_equipment?.some(item => repairSearchText(item.name).includes(keyword))) continue
      if (record.record_status === 'active') {
        rows.push(record)
        if (!record.project) total += BigInt(record.amount_yen)
      } else if (record.record_status === 'void') {
        cancelled.push(record)
      }
    }
    const latestFirst = (a, b) => b.repaired_on.localeCompare(a.repaired_on) || b.id - a.id
    rows.sort(latestFirst)
    cancelled.sort(latestFirst)
    return { rows, total, cancelled }
  }

  function repairPeriod({ repaired_on, year, from, to }) {
    const parts = []
    if (year) parts.push(year + '年度')
    if (repaired_on) parts.push(repaired_on)
    if (from || to) parts.push((from || '指定なし') + ' ～ ' + (to || '指定なし'))
    return parts.join(' ／ ') || '全期間'
  }

  // 画面操作
  if (typeof document !== 'undefined') initRepairs()

  function initRepairs() {
    const params = new URLSearchParams(location.search)
    const { recent, facilities, records, vendors: departmentVendors } = JSON.parse(byId('history').dataset.repairs)
    const facilityLabel = item => [
      item.name, '台帳ID ' + item.id, item.department_name, item.management_no || '管理番号未設定',
      item.address || '所在地未設定', { active: '供用中', suspended: '休止', retired: '廃止' }[item.status],
    ].join(' ／ ')
    const equipmentLabel = item => [item.name, '設備ID ' + item.id, item.management_no, item.status === 'retired' ? '撤去済み' : ''].filter(Boolean).join(' ／ ')
    const yen = value => /^\d+$/.test(value) ? BigInt(value).toLocaleString('ja-JP') : value
    const form = byId('editor')
    const filters = byId('filters')
    const field = name => filters.elements.namedItem(name)
    const operationLabels = { create: '登録', correct: '訂正', cancel: '取消' }

    function append(parent, tag, text = '') {
      const child = document.createElement(tag)
      child.textContent = text
      parent.append(child)
      return child
    }

    const selected = (recent || params.has('facility_id')) && params.get('selected_repair')
    if (recent) {
      // ブラウザの履歴から復元された場合も、以前の権限や集計を使い続けない。
      window.addEventListener('pageshow', event => {
        if (event.persisted) location.reload()
      })
      if (recent.mode === 'summary') {
        params.set('until', recent.to)
        showRecent()
        return
      }
      field('from').value = recent.from
      field('to').value = recent.to
    }

    const facilityById = new Map(facilities.map(item => [String(item.id), item]))
    const facility = id => facilityById.get(String(id))

    function repairEquipmentLabel(record) {
      const names = record.equipment_name ? [record.equipment_id
        ? record.equipment_name + '（設備ID ' + record.equipment_id + '）' : record.equipment_name] : []
      for (const item of record.project_equipment || []) names.push(item.name + '（設備ID ' + item.id + '）')
      return names.join(' ／ ') || '設備指定なし'
    }

    function showRecent() {
      const { rows, total } = repairSummary(records)
      const latest = rows.slice(0, 5)
      byId('total').textContent = '期間全体　' + rows.length.toLocaleString('ja-JP') + '件　合計 ' + yen(total) + '円'
      byId('recent-count').textContent = latest.length ? '最新' + latest.length + '件' : '該当する修繕はありません。'
      params.set('recent', 'detail')
      params.delete('selected_repair')
      params.delete('scroll')
      function link(anchor, id) {
        const target = new URLSearchParams(params)
        if (id) target.set('selected_repair', id)
        anchor.href = '/?' + target
        anchor.onclick = event => {
          target.set('scroll', Math.round(window.scrollY))
          anchor.href = '/?' + target
          if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
          const source = new URLSearchParams(target)
          source.set('recent', 'summary')
          history.replaceState(null, '', '/?' + source)
        }
      }
      const all = byId('all-repairs')
      link(all)
      let current
      for (const row of latest) {
        const item = append(byId('recent-list'), 'li')
        const anchor = append(item, 'a')
        append(anchor, 'time', row.repaired_on)
        append(anchor, 'span', row.facility_name + '（台帳ID ' + row.facility_id + '）')
        const target = append(anchor, 'span', row.target_name)
        append(target, 'small', repairEquipmentLabel(row))
        append(anchor, 'strong', row.project ? '工事' : yen(row.amount_yen) + '円')
        append(anchor, 'small', '修繕ID ' + row.id)
        link(anchor, row.id)
        if (String(row.id) === selected) {
          anchor.setAttribute('aria-current', 'true')
          current = anchor
        }
      }
      const scroll = new URLSearchParams(location.search).get('scroll')
      if (scroll !== null) {
        if (selected && !current) append(byId('history'), 'p', '選択した修繕は最新5件に含まれなくなりました。')
        const focus = current || all
        focus.focus({ preventScroll: true })
        window.scrollTo(0, Number(scroll) || 0)
        focus.scrollIntoView({ block: 'nearest' })
      }
    }

    function selectOptions(select, prompt, options, value = '') {
      select.replaceChildren(new Option(prompt, ''))
      for (const [id, label] of options) select.add(new Option(label, id))
      select.value = value
      // 訂正で最後の該当明細がなくなっても、検索を暗黙に「すべて」に広げない。
      if (select.selectedIndex === -1 && value && select.form === filters && appliedOptions?.has(select)) {
        select.add(new Option(appliedOptions.get(select), value))
        select.value = value
      }
      if (select.selectedIndex === -1) select.selectedIndex = 0
    }

    function typeLabel(record) {
      return record.type_name_at_event || (record.type_unset_at_event ? '未設定' : '不明')
    }

    function snapshot(record) {
      const source = { historical: '履歴あり', unknown: '当時情報に不明あり', estimated: '推定', confirmed: '原資料確認済み' }
      const values = [record.department_name_at_event || '不明', typeLabel(record)]
      if (record.equipment_id) values.push(record.equipment_type_name_at_event || '不明')
      return [...values, source[record.snapshot_source], record.confirmation_reference].filter(Boolean).join(' ／ ')
    }

    function attachmentLinks(parent, record) {
      const item = facility(record.facility_id)
      if (!item.attachments) return
      const department = item.department_id
      const query = new URLSearchParams({
        page: 'attachments', id: record.facility_id, department_id: department,
        domain: params.get('domain') || 'park', target_id: record.id,
      })
      if (params.get('department_id') === String(department)) {
        for (const [key, value] of params) {
          if (key === 'q' || key === 'layout' || key.startsWith('back_')) query.append(key, value)
        }
      }
      for (const [type, label] of [['repair_before', '修繕前'], ['repair_after', '修繕後']]) {
        query.set('target_type', type)
        const link = append(append(parent, 'div'), 'a', label + 'の写真・図面')
        link.href = '/?' + query
        link.setAttribute('aria-label', link.textContent + '（修繕ID ' + record.id + '）')
      }
    }

    function resultRow(body, record) {
      const row = append(body, 'tr')
      row.dataset.id = record.id
      if (String(record.id) === selected) {
        row.setAttribute('aria-current', 'true')
        row.tabIndex = -1
      }
      append(append(row, 'td'), 'time', record.repaired_on)
      const title = append(row, 'th', record.facility_name + '（ID ' + record.facility_id + '）')
      title.scope = 'row'
      append(title, 'small', snapshot(record))
      const target = append(row, 'td', record.target_name)
      append(target, 'small', repairEquipmentLabel(record))
      const detail = append(append(row, 'td'), 'details')
      append(append(detail, 'summary'), 'span', record.content)
      append(detail, 'p', record.content)
      append(detail, 'p', '理由　' + record.reason)
      append(row, 'td', record.vendor_name || (record.project ? '—' : '指定なし'))
      const amount = record.unallocated ? '配賦なし' : record.amount_yen === null ? '—' : yen(record.amount_yen)
      append(row, 'td', amount).className = 'yen'
      const actions = append(row, 'td')
      if (record.project) {
        const status = { open: '完了前', completed: '完了', cancelled: '中止' }[record.project_status]
        if (record.project_url) append(actions, 'a', `工事案件（${status}）`).href = record.project_url
        else append(actions, 'small', '工事の修繕')
      }
      for (const mode of ['correct', 'cancel']) {
        if (!record['can_' + mode]) continue
        const button = append(actions, 'button', operationLabels[mode])
        button.className = mode === 'cancel' ? 'secondary repair-void' : 'secondary'
        button.setAttribute('aria-label', record.target_name + 'の' + operationLabels[mode] + '（修繕ID ' + record.id + '）')
        button.onclick = () => edit(mode, record, button)
      }
      append(actions, 'small', '修繕ID ' + record.id + ' ／ 第' + record.version + '版')
      attachmentLinks(actions, record)
    }

    let applied, appliedOptions
    function search() {
      applied = Object.fromEntries(new FormData(filters))
      appliedOptions = new Map([field('type'), field('equipment_id')].map(select => [select, select.selectedOptions[0]?.textContent]))
      const { rows, total, cancelled } = repairSummary(records, applied)
      const item = facility(applied.facility_id)
      byId('range').textContent = (item ? `${item.department_name} ／ ${item.name}（台帳ID ${item.id}）`
        : recent?.name || '閲覧できる全所管') + '　' + repairPeriod(applied)
      byId('amount').textContent = '有効な修繕 ' + rows.length.toLocaleString('ja-JP') + '件　合計 ' + yen(total) + '円' +
        (rows.length ? '' : '　該当する明細はありません。')
      const body = document.createDocumentFragment()
      for (const record of rows) resultRow(body, record)
      byId('records').replaceChildren(body)
      byId('results').hidden = !rows.length
      byId('cancelled').hidden = !cancelled.length
      byId('cancelled').querySelector('summary').textContent = `取消済み（集計対象外）${cancelled.length.toLocaleString('ja-JP')}件`
      const list = byId('cancelled').querySelector('ul')
      list.replaceChildren()
      for (const record of cancelled) {
        const entry = append(list, 'li', [record.repaired_on, record.facility_name + '（台帳ID ' + record.facility_id + '）',
          repairEquipmentLabel(record), record.target_name, record.content,
          record.project ? '工事' : yen(record.amount_yen) + '円', '修繕ID ' + record.id].join(' ／ '))
        attachmentLinks(entry, record)
      }
    }

    function equipmentFilter(value = '') {
      const options = new Map([['0', '設備指定なし']])
      for (const record of records) {
        if (field('facility_id').value && String(record.facility_id) !== field('facility_id').value) continue
        if (record.equipment_id) options.set(record.equipment_id, record.equipment_name + '（設備ID ' + record.equipment_id + '）')
        for (const item of record.project_equipment || []) options.set(item.id, item.name + '（設備ID ' + item.id + '）')
      }
      const selected = facility(field('facility_id').value)
      byId('equipment-filter').hidden = selected ? !selected.equipment_enabled : !facilities.some(item => item.equipment_enabled)
      selectOptions(field('equipment_id'), 'すべて', options, value)
    }

    function initSearch(id, type = '', equipment = '') {
      selectOptions(field('facility_id'), 'すべて', facilities.map(item => [item.id, facilityLabel(item)]), id)
      const types = new Map()
      for (const record of records) {
        const key = repairType(record)
        if (!types.has(key)) types.set(key, new Set())
        types.get(key).add(typeLabel(record))
      }
      selectOptions(field('type'), 'すべて', [...types].map(([key, names]) =>
        [key, [...names].join(' ／ ') + (key.startsWith('name:') ? '（名称のみ）' : Number(key) ? '（ID ' + key + '）' : '')]), type)
      equipmentFilter(equipment)
      search()
    }

    field('facility_id').onchange = () => equipmentFilter()
    function clearFieldErrors(container) {
      for (const input of container.querySelectorAll('[aria-invalid]')) {
        byId(input.getAttribute('aria-describedby')).remove()
        input.removeAttribute('aria-invalid')
        input.removeAttribute('aria-describedby')
      }
    }

    let rejectedValue
    function fieldError(summary, input, text) {
      const label = input.type === 'radio' ? '修繕当時の所管・種別の根拠' : input.labels[0].firstChild.textContent.trim()
      const link = append(summary, 'a', label + '：' + text)
      link.href = '#' + input.id
      link.onclick = event => {
        event.preventDefault()
        input.focus({ preventScroll: true })
        input.scrollIntoView({ block: 'center' })
      }
      const detail = append(input.parentElement, 'small', 'エラー：' + text)
      detail.className = 'invalid'
      detail.id = input.id + '-error'
      input.setAttribute('aria-invalid', 'true')
      input.setAttribute('aria-describedby', detail.id)
    }

    const filterErrors = byId('filter-errors')
    function clearFilterErrors() {
      field('to').setCustomValidity('')
      clearFieldErrors(filters)
      filterErrors.hidden = true
      filterErrors.replaceChildren()
    }

    function validateFilters() {
      clearFilterErrors()
      if (field('from').value && field('to').value && field('from').value > field('to').value) {
        field('to').setCustomValidity('終了日は開始日以降にしてください。')
      }
      for (const input of filters.querySelectorAll('input:invalid')) {
        filterErrors.hidden = false
        fieldError(filterErrors, input, input.name === 'year' ? '年度は半角数字4桁で入力してください。' : input.validationMessage)
      }
    }

    filters.noValidate = true
    filters.oninput = event => {
      if (!event.isComposing && !filterErrors.hidden) validateFilters()
    }
    filters.addEventListener('compositionend', filters.oninput)
    filters.onsubmit = event => {
      event.preventDefault()
      validateFilters()
      if (!filterErrors.hidden) return filterErrors.focus()
      search()
      byId('total').focus()
    }
    filters.onreset = () => {
      clearFilterErrors()
      // reset イベントの後、ブラウザが入力欄を初期化してから再集計する。
      setTimeout(() => initSearch(''), 0)
    }

    let operation
    let original
    let dirty = false
    let busy = false
    const creating = () => operation === 'create'
    const writable = item => item.role === 'staff' && item.status !== 'retired'

    function evidence(reset = false) {
      const item = facility(byId('facility_id').value)
      const year = repairYear(byId('repaired_on').value)
      const allowed = item?.confirm_years?.includes(year)
      byId('source').hidden = operation === 'cancel'
      byId('confirm-option').hidden = byId('confirmed').disabled = !allowed
      if (reset) {
        byId('auto').checked = true
        for (const input of byId('evidence').querySelectorAll('input')) input.value = ''
      }
      byId('evidence').hidden = byId('evidence').disabled = !allowed || !byId('confirmed').checked
      byId('equipment-evidence').hidden = byId('equipment_type_name_at_event').disabled = !byId('equipment_id').value
    }

    function chooseFacility(record = {}) {
      const item = facility(byId('facility_id').value)
      byId('selection').textContent = item ? facilityLabel(item) : '対象を選択してください。'
      byId('equipment-choice').hidden = !item?.equipment_enabled
      const targets = (item?.equipment || []).filter(e => e.status !== 'retired' || e.id === record.equipment_id)
      const equipment = new Map(targets.map(e => [e.id, equipmentLabel(e)]))
      const vendors = new Map((departmentVendors[item?.department_id] || []).map(v => [v.id, v.name + '（業者ID ' + v.id + '）']))
      if (record.equipment_id) equipment.set(record.equipment_id, record.equipment_name + '（設備ID ' + record.equipment_id + '・記録時）')
      if (record.vendor_id) vendors.set(record.vendor_id, record.vendor_name + '（業者ID ' + record.vendor_id + '・記録時）')
      selectOptions(byId('equipment_id'), '設備指定なし', equipment, record.equipment_id || '')
      selectOptions(byId('vendor_id'), '業者指定なし', vendors, record.vendor_id || '')
    }

    function narrow(id = '') {
      const q = repairSearchText(byId('keyword').value).trim()
      const candidates = facilities.filter(item => creating() ? writable(item) : item.id === original.facility_id)
        .filter(item => [facilityLabel(item), item.reading, item.alias].some(value => value && repairSearchText(value).includes(q)))
      selectOptions(byId('facility_id'), candidates.length ? '選択してください' : '候補がありません',
        candidates.map(item => [item.id, facilityLabel(item)]), id)
      chooseFacility(original)
    }

    function clearErrors() {
      clearFieldErrors(form)
      byId('errors').hidden = true
      byId('conflict').hidden = true
      byId('retry').hidden = true
    }

    let opener
    function edit(mode, record, trigger = opener) {
      opener = trigger
      operation = mode
      original = record
      dirty = false
      form.reset()
      clearErrors()
      byId('history').hidden = true
      if (byId('create')) byId('create').hidden = true
      if (!creating() || !record.repaired_on) byId('saved').hidden = true
      form.hidden = false
      byId('operation').textContent = '修繕の' + operationLabels[mode] + (creating() ? '' : '（修繕ID ' + record.id + ' ／ 第' + record.version + '版）')
      byId('narrow').hidden = !creating()
      byId('facility_id').disabled = !creating()
      byId('change').hidden = creating()
      byId('change_reason').disabled = creating()
      byId('preview').disabled = false
      byId('inputs').disabled = mode === 'cancel'
      byId('again').hidden = !creating()
      byId('save').hidden = mode === 'cancel'
      byId('void-save').hidden = mode !== 'cancel'
      narrow(record.facility_id)
      for (const key of ['repaired_on', 'target_name', 'reason', 'content', 'amount_yen']) byId(key).value = record[key] ?? ''
      evidence(true)
      byId('operation').focus()
    }

    function description(record) {
      return [
        ['修繕日', record.repaired_on],
        ['対象', record.facility_name + '（台帳ID ' + record.facility_id + '）'],
        ['設備', record.equipmentLabel ?? (record.equipment_id ? record.equipment_name + '（設備ID ' + record.equipment_id + '）' : '指定なし')],
        ['対象名称', record.target_name], ['費用', yen(record.amount_yen) + '円'],
        ['理由', record.reason], ['内容', record.content],
        ['業者', record.vendorLabel ?? (record.vendor_id ? `${record.vendor_name}（業者ID ${record.vendor_id}）` : '指定なし')],
        ['当時の所管・種別', record.evidenceLabel ?? snapshot(record)],
        ['訂正・取消の理由', record.change_reason],
      ]
    }

    function describe(list, record) {
      list.replaceChildren()
      for (const [name, value] of description(record)) {
        if (!value) continue
        append(list, 'dt', name)
        append(list, 'dd', value)
      }
    }

    function errorMessage(text, input) {
      const alert = byId('errors')
      alert.hidden = false
      alert.textContent = ''
      if (input && !input.matches(':disabled') && !input.closest('[hidden]')) {
        rejectedValue = input.value
        fieldError(alert, input, text)
      } else append(alert, 'span', text)
      alert.focus()
    }

    function compare(latest, body) {
      const draft = { ...original, ...Object.fromEntries(body) }
      if (operation !== 'cancel') {
        if (draft.equipment_id && draft.equipment_id !== String(original.equipment_id)) {
          draft.equipmentLabel = byId('equipment_id').selectedOptions[0].textContent
        }
        if (draft.vendor_id && draft.vendor_id !== String(original.vendor_id)) {
          draft.vendorLabel = byId('vendor_id').selectedOptions[0].textContent
        }
        if (draft.source === 'confirmed') {
          draft.evidenceLabel = ['原資料確認', draft.confirmation_reference, draft.department_name_at_event,
            draft.type_name_at_event, body.get('equipment_type_name_at_event')].filter(Boolean).join(' ／ ')
        } else if (draft.source === 'estimated') draft.evidenceLabel = '最古の履歴から推定'
        else if (draft.repaired_on !== original.repaired_on || draft.equipment_id !== String(original.equipment_id ?? '')) {
          draft.evidenceLabel = '履歴を適用（確認画面で結果を確認）'
        }
      }
      const saved = new Map(description(latest))
      byId('latest').textContent = `最新値（第${latest.version}版）`
      const table = byId('differences')
      table.replaceChildren()
      for (const [label, value] of description(draft)) {
        const row = append(table, 'tr')
        append(row, 'th', label).scope = 'row'
        append(row, 'td', saved.get(label) || '—')
        append(row, 'td', value || '未入力')
        if (value !== saved.get(label)) row.className = 'repair-difference'
      }
      byId('conflict').hidden = false
      byId('inputs').disabled = byId('change_reason').disabled = byId('preview').disabled = true
      byId('rebase').hidden = !latest['can_' + operation]
      if (latest.record_status === 'void') {
        errorMessage('この修繕は取り消されました。入力内容は保持しています。')
      }
      byId('rebase').onclick = () => {
        if (operation === 'cancel') {
          const change = byId('change_reason').value
          edit(operation, latest)
          byId('change_reason').value = change
        } else {
          byId('inputs').disabled = false
          byId('change_reason').disabled = false
          byId('preview').disabled = false
          original = latest
          byId('operation').textContent = '修繕の訂正（修繕ID ' + latest.id + ' ／ 第' + latest.version + '版）'
          clearErrors()
          byId('operation').focus()
        }
        dirty = true
      }
      remember(latest)
      byId('discard').onclick = () => {
        dirty = false
        showHistory(latest.id)
      }
    }

    function finish(record, again) {
      dirty = false
      if (!again && creating() && !opener) {
        location.replace(byId('back').href)
        return
      }
      remember(record)
      byId('saved').hidden = false
      byId('saved').textContent = record.target_name + '（修繕ID ' + record.id + '）を' + operationLabels[operation] + 'しました。'
      if (again) {
        edit('create', { facility_id: record.facility_id, repaired_on: record.repaired_on })
        byId(byId('equipment-choice').hidden ? 'target_name' : 'equipment_id').focus()
      } else {
        showHistory(record.id)
      }
    }

    let changed = false
    let refreshOnReturn = false
    function remember(record) {
      const index = records.findIndex(row => row.id === record.id)
      if (index < 0) records.unshift(record)
      else records[index] = record
      changed = true
    }

    function showHistory(id) {
      // 別の対象や年度で保存し直せても、元の一覧の権限は保証できない。
      if (refreshOnReturn) {
        location.reload()
        return
      }
      form.hidden = true
      byId('history').hidden = false
      if (byId('create')) byId('create').hidden = false
      if (!changed) {
        opener.focus()
        return
      }
      changed = false
      for (const [key, value] of Object.entries(applied)) field(key).value = value
      clearFilterErrors()
      initSearch(applied.facility_id, applied.type, applied.equipment_id)
      const row = byId('records').querySelector(`[data-id="${id}"]`)
      if (row) {
        row.tabIndex = -1
        row.focus()
      } else byId('total').focus()
    }

    // 成否不明のときは入力を凍結し、確認時と同じ本文・同じキーでのみ再送する。
    const unknownSave = '保存結果が未確定です。入力を保持しています。別のタブで修繕履歴を確認してください。24時間を過ぎた場合は再送しないでください。'
    function retry(body, again, uncertain, denied = false) {
      if (denied) {
        const login = append(byId('errors'), 'a', ' 別のタブで再ログイン')
        login.href = '/?page=login'
        login.target = '_blank'
        login.rel = 'noopener'
      }
      byId('retry').hidden = false
      byId('retry').textContent = denied ? '同じ職員と登録先を確認して再試行' : '同じ内容で再試行'
      byId('retry').onclick = () => request(body, again, uncertain, denied)
      if (uncertain) {
        byId('inputs').disabled = true
        byId('change_reason').disabled = true
        byId('preview').disabled = true
      }
    }

    async function renew(body) {
      const response = await fetchSameOrigin(location.href)
      if (!response.ok) throw Error()
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
      const fresh = doc.getElementById('editor')
      if (!fresh || !form.dataset.user || fresh.dataset.user !== form.dataset.user ||
          fresh.getAttribute('action') !== form.getAttribute('action')) throw Error()
      const target = facility(body.get('facility_id'))
      const current = JSON.parse(doc.getElementById('history').dataset.repairs).facilities
      if (!current.some(item => item.id === target.id && item.department_id === target.department_id && item.role === 'staff')) throw Error()
      const token = fresh.elements.csrf.value
      form.elements.csrf.value = token
      if (byId('account-options')) byId('account-options').elements.csrf.value = token
      body.set('csrf', token)
    }

    async function request(body, again = false, uncertain = false, denied = false) {
      if (busy) return
      busy = true
      dirty = true
      clearErrors()
      form.inert = true
      form.setAttribute('aria-busy', 'true')
      const saving = body.get('action') === 'save'
      byId('progress').textContent = saving ? '修繕を保存しています。' : '修繕内容を確認しています。'
      let response, data
      try {
        if (denied) {
          await renew(body)
          denied = false
        }
        response = await fetchSameOrigin(form.action, { method: 'POST', body, timeout: 30000 })
        data = await response.json()
        if (!data || (response.ok && (!data.record || (saving && !data.key)))) throw new Error()
      } catch {
        form.inert = false
        if (denied) {
          errorMessage('同じ職員と登録先を確認できません。' + (uncertain ? unknownSave : '入力を保持しています。'))
          retry(body, again, uncertain, true)
        } else {
          errorMessage(saving ? unknownSave : '通信できませんでした。入力を保持しています。')
          retry(body, again, saving)
        }
        return
      } finally {
        form.inert = false
        form.removeAttribute('aria-busy')
        byId('progress').textContent = ''
        busy = false
      }
      if (!response.ok) {
        if ([401, 403, 404].includes(response.status)) {
          refreshOnReturn = true
        }
        // 修繕の版・取消競合は受付済みの照合後に判定される。再送自体の失敗では初回の成否は分からない。
        const conflict = response.status === 409 && ['VERSION_CONFLICT', 'DELETED_CONFLICT'].includes(data.reason)
        const used = response.status === 409 && data.reason === 'IDEMPOTENCY_CONFLICT'
        const unknown = !conflict && (uncertain || (saving && response.status >= 500 && data.reason !== 'DB_BUSY_RETRYABLE'))
        if (unknown) {
          const reason = data.reason === 'DB_BUSY_RETRYABLE' ? '他の処理が続いているため再送できませんでした。'
            : response.status >= 500 ? (data.request ? `障害識別子 ${data.request}。` : '') : data.message
          errorMessage(reason + unknownSave)
        } else {
          if (uncertain) {
            byId('inputs').disabled = operation === 'cancel'
            byId('change_reason').disabled = creating()
            byId('preview').disabled = false
          }
          if (!used && [409, 422].includes(response.status) && data.key) form.elements.key.value = data.key
          errorMessage(response.status === 500 ? '保存結果を確認してください。障害識別子 ' + data.request : data.message, byId(data.field))
          if (response.status === 409 && data.latest?.id === original.id && data.latest?.id) compare(data.latest, body)
        }
        if (used) {
          refreshOnReturn = true
          byId('preview').disabled = true
        }
        if ([401, 403].includes(response.status)) retry(body, again, unknown, true)
        else if (response.status >= 500) retry(body, again, unknown)
        return
      }
      if (saving) {
        form.elements.key.value = data.key
        byId('preview').disabled = false
        finish(data.record, again)
        return
      }
      describe(byId('summary'), { ...data.record, change_reason: body.get('change_reason') })
      byId('review-title').textContent = byId('operation').textContent + '内容を確認'
      body.set('action', 'save')
      for (const id of ['again', 'save', 'void-save']) {
        byId(id).onclick = () => {
          byId('review').close()
          return request(body, id === 'again')
        }
      }
      byId('preview').focus()
      byId('review').showModal()
    }

    function setupEditor() {
      const id = params.get('facility_id')
      if (byId('create')) {
        byId('create').hidden = false
        byId('create').onclick = () => edit('create', { facility_id: applied.facility_id }, byId('create'))
        if (params.get('new') === '1' && facility(id) && writable(facility(id))) edit('create', { facility_id: id })
      }
      byId('keyword').oninput = () => {
        narrow()
        evidence(true)
      }
      byId('facility_id').onchange = () => {
        chooseFacility()
        evidence(true)
      }
      byId('source').onchange = () => evidence()
      byId('repaired_on').oninput = () => evidence(true)
      byId('equipment_id').onchange = () => {
        byId('equipment_type_name_at_event').value = ''
        evidence()
      }
      byId('revise').onclick = () => byId('review').close()
      byId('close').onclick = async () => {
        if (dirty && !await confirmAction('修繕入力の破棄', '入力内容を破棄して戻りますか？', '破棄して戻る', { danger: true })) return
        dirty = false
        if (!opener) location.assign(byId('back').href)
        else if (!byId('retry').hidden) location.reload()
        else showHistory(original.id)
      }
      form.oninput = event => {
        const invalid = form.querySelector('[aria-invalid]')
        if (invalid && !event.isComposing && ((event.target === invalid && invalid.value !== rejectedValue)
            || invalid.closest('[hidden]') || (invalid.type === 'radio' && event.target.name === invalid.name))) {
          clearFieldErrors(form)
          byId('errors').hidden = true
        }
        dirty = true
        byId('retry').hidden = true
      }
      form.addEventListener('compositionend', form.oninput)
      form.onsubmit = event => {
        event.preventDefault()
        const body = new URLSearchParams(new FormData(form))
        body.set('operation', operation)
        body.set('action', 'preview')
        if (!creating()) {
          body.set('facility_id', original.facility_id)
          body.set('repair_id', original.id)
          body.set('version', original.version)
        }
        return request(body)
      }
      window.addEventListener('beforeunload', event => {
        if (dirty || busy) {
          event.preventDefault()
          event.returnValue = true
        }
      })
    }

    initSearch(params.get('facility_id'))
    if (selected) {
      const row = byId('records').querySelector('[aria-current]')
      if (row) {
        row.focus()
        row.scrollIntoView({ block: 'center' })
      } else {
        append(byId('total'), 'small', '　選択した修繕は対象外です。')
      }
    }
    if (form) setupEditor()
  }
})()
