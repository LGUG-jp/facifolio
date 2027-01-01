(() => {
  'use strict';

  const { byId, fetchSameOrigin, setupMenu } = window.FaciFolio

  // 同一所管の再検索は開閉状態とタブだけを引き継ぎ、部署切替には渡さない。
  const nav = document.querySelector('#ledger-menu')
  const menuButton = document.querySelector('#menu-toggle')
  const compact = matchMedia('(max-width: 68rem)')
  const results = document.querySelector('.results')
  const list = results.querySelector('.result-list, div.empty')
  let groups = results.querySelectorAll('[data-group]')
  let params = new URLSearchParams(location.search)
  // 戻り条件は移動先が開けなかった時だけサーバーが使う。正常な詳細の URL に残さない。
  if (params.has('from_domain')) {
    const clean = new URL(location.href)
    for (const key of Array.from(params.keys())) {
      if (key.startsWith('from_')) {
        clean.searchParams.delete(key)
        params.delete(key)
      }
    }
    history.replaceState(null, '', clean)
  }
  function readLayout(params) {
    return params.get('layout')?.match(/^([01])([01])-(\d{1,9})((?:\.\d+)*)(?:-([a-z]+)(?:-([a-z]+)(?:-(active|missing|repair|prohibited))?(?:\.((?:[0-9a-f]{2}){1,96}))?)?)?$/)
  }
  let layout = readLayout(params)
  // 収納式ではリンクから戻っても本文を覆わない。広い画面の開閉は別に保持する。
  const menuState = setupMenu(!layout || layout[1] === '1')
  let currentTab, equipmentSearch, equipmentScope, revealTarget
  function setupDetail() {
    const tablist = document.querySelector('.detail-tabs')
    currentTab = layout?.[6] ?? ''
    if (tablist) {
      const tabs = [...tablist.children]
      function activate(tab) {
        for (const item of tabs) {
          const active = item === tab
          item.tabIndex = active ? 0 : -1
          item.setAttribute('aria-selected', String(active))
          byId(item.getAttribute('aria-controls')).hidden = !active
        }
        currentTab = tab.id.slice(4)
      }
      for (const tab of tabs) {
        const panel = byId(tab.getAttribute('aria-controls'))
        panel.setAttribute('role', 'tabpanel')
        panel.setAttribute('aria-labelledby', tab.id)
        panel.tabIndex = 0
        tab.onclick = () => activate(tab)
      }
      tablist.onkeydown = event => {
        const i = tabs.indexOf(event.target)
        const index = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[event.key]
        if (index === undefined) return
        event.preventDefault()
        const tab = tabs[(index + tabs.length) % tabs.length]
        activate(tab)
        tab.focus()
      }
      activate(tabs.find(tab => tab.id === 'tab-' + layout?.[6]) || tabs[0])
      tablist.hidden = false
    }
    const metrics = document.querySelector('.equipment-metrics')
    const equipmentFilter = document.querySelector('.equipment-filter')
    const equipmentRows = document.querySelectorAll('.equipment')
    equipmentSearch = document.querySelector('#equipment-search')
    const matrix = document.querySelector('.equipment-matrix')
    equipmentScope = ''
    function equipmentKey(value) {
      return value.normalize('NFKC').toLowerCase().replace(/[ぁ-ゖ]/g, ch => String.fromCharCode(ch.charCodeAt(0) + 96))
    }
    function updateEquipment() {
      const term = equipmentKey(equipmentSearch?.value.trim() ?? '')
      let visible = 0
      for (const row of equipmentRows) {
        row.hidden = (equipmentScope !== '' && row.dataset.status !== 'active') ||
          (equipmentScope === 'missing' && row.dataset.result !== 'missing') ||
          (equipmentScope === 'repair' && row.dataset.result !== 'repair_needed') ||
          (equipmentScope === 'prohibited' && row.dataset.result !== 'prohibited') ||
          (term !== '' && !equipmentKey(row.querySelector('.equipment-name').textContent).includes(term) &&
            !row.id.slice('equipment-'.length).includes(term) &&
            !equipmentKey(row.querySelector('.equipment-number')?.textContent ?? '').includes(term))
        if (!row.hidden) visible++
      }
      // 状態一覧は稼働中の全件。絞り込んだ行と混在させない。
      if (matrix) matrix.hidden = Boolean(term || equipmentScope)
      equipmentFilter.hidden = !term && !equipmentScope && !equipmentSearch
      equipmentFilter.querySelector('output').textContent = visible.toLocaleString('ja-JP') + '件'
    }
    function filterEquipment(button, term = '', emptyProhibited = '') {
      equipmentScope = emptyProhibited ? 'prohibited' : button?.dataset.metric ?? ''
      if (equipmentSearch) equipmentSearch.value = term
      equipmentFilter.querySelector('strong').textContent = button?.querySelector('span').textContent ?? emptyProhibited
      updateEquipment()
    }
    if (metrics) {
      metrics.hidden = false
      for (const button of metrics.querySelectorAll('button')) {
        button.onclick = () => {
          filterEquipment(button)
          document.querySelector('#tab-equipment').click()
          equipmentFilter.querySelector('button').focus()
        }
      }
      equipmentFilter.querySelector('button').onclick = () => {
        filterEquipment(null)
        document.querySelector('#tab-equipment').focus()
      }
      if (equipmentSearch) equipmentSearch.oninput = updateEquipment
      const restore = currentTab === 'equipment'
      const metric = restore && layout?.[7] ? metrics.querySelector(`[data-metric="${layout[7]}"]`) : null
      const encoded = restore && layout?.[8]
      const term = encoded ? new TextDecoder().decode(Uint8Array.from(encoded.match(/../g), byte => parseInt(byte, 16))) : ''
      // 訂正・取消で最後の使用禁止が消えても、復帰時に別の設備を表示しない。
      const emptyProhibited = restore && layout?.[7] === 'prohibited' && !metric ? metrics.dataset.prohibited : ''
      filterEquipment(metric, term.slice(0, 32), emptyProhibited)
    }

    // 設備名・判定・操作先は同じ行から取得する。撤去済みの設備は履歴の照会用に一覧に残す。
    function buildMatrix(openEquipment) {
      const active = [...equipmentRows].filter(row => row.dataset.status === 'active')
      const size = active.length > 30 ? 25 : active.length
      for (let start = 0; start < active.length; start += size) {
        const rows = active.slice(start, start + size)
        const grid = document.createElement('div')
        grid.className = 'equipment-cells'
        const counts = new Map()
        for (const row of rows) {
          const button = row.querySelector('.equipment-open')
          const cell = document.createElement('button')
          cell.type = 'button'
          cell.className = 'secondary'
          cell.dataset.result = row.dataset.result
          const result = row.querySelector('.equipment-result').textContent
          cell.textContent = 'ID ' + row.id.slice('equipment-'.length) + ' ' + result
          cell.title = button.textContent.trim().replace(/\s+/g, ' ')
          cell.setAttribute('aria-label', cell.textContent + ' ' + row.querySelector('.equipment-name').textContent)
          cell.setAttribute('aria-haspopup', 'dialog')
          cell.onclick = () => openEquipment(row, cell)
          grid.append(cell)
          if (row.dataset.result !== 'normal') counts.set(result, (counts.get(result) ?? 0) + 1)
        }
        if (size === active.length) {
          matrix.append(grid)
          return
        }
        const group = document.createElement('details')
        const summary = document.createElement('summary')
        const labels = [...counts].map(([label, count]) => `${label} ${count.toLocaleString('ja-JP')}件`)
        summary.textContent = `${(start + 1).toLocaleString('ja-JP')}〜${(start + rows.length).toLocaleString('ja-JP')}件目　${labels.join(' ／ ') || '全件異常なし'}`
        group.append(summary, grid)
        matrix.append(group)
      }
    }
    // 読み込めない場合も details のまま閲覧できる。表示する設備の内容だけを移動する。
    const equipmentDrawer = document.querySelector('#equipment-drawer')
    if (equipmentDrawer) {
      let current
      function restoreEquipment() {
        current.details.append(current.body)
        current = null
      }
      equipmentDrawer.onclose = () => {
        if (equipmentDrawer.open) return
        const { button } = current
        restoreEquipment()
        button.focus()
      }
      function openEquipment(row, button) {
        if (current?.button === button && equipmentDrawer.open) return
        if (current) restoreEquipment()
        const details = row.querySelector('details')
        const body = details.querySelector('.equipment-body')
        current = { details, body, button }
        equipmentDrawer.querySelector('h3').textContent = row.querySelector('.equipment-open').textContent.trim().replace(/\s+/g, ' ')
        equipmentDrawer.append(body)
        if (!equipmentDrawer.open) equipmentDrawer.showModal()
        else equipmentDrawer.querySelector('button').focus()
        equipmentDrawer.scrollTop = 0
      }
      for (const row of equipmentRows) {
        const details = row.querySelector('details')
        const summary = details.querySelector('summary')
        const button = document.createElement('button')
        button.type = 'button'
        button.className = 'secondary equipment-open'
        button.setAttribute('aria-haspopup', 'dialog')
        button.append(...summary.childNodes)
        details.before(button)
        details.hidden = true
        button.onclick = () => openEquipment(row, button)
      }
      if (matrix) buildMatrix(openEquipment)
    }
    const preview = document.querySelector('#photo-preview')
    for (const button of document.querySelectorAll('.open-preview')) {
      button.onclick = () => {
        const item = button.parentElement
        preview.querySelector('h2').textContent = item.querySelector('strong').textContent + ' ' + item.querySelector(':scope > span').textContent
        const status = preview.querySelector('[role=status]')
        status.textContent = '画像を読み込んでいます。'
        const image = new Image()
        image.alt = preview.querySelector('h2').textContent
        image.onload = () => { status.textContent = '' }
        image.onerror = () => {
          image.remove()
          status.textContent = '縮小画像を表示できません。台帳を再読み込みし、現在の版を確認してください。'
        }
        preview.querySelector('.preview-image').replaceChildren(image)
        preview.onclose = () => {
          image.onload = image.onerror = null
          image.remove()
          button.focus()
        }
        preview.showModal()
        image.src = button.querySelector('img').src
      }
    }
    revealTarget = hash => {
      if (['#inspection-history', '#inspection-coverage', '#work-history', '#repair-history', '#repair-entry'].includes(hash)) {
        const link = detail.querySelector(hash)
        if (link && !link.closest('[hidden]')) link.focus()
        else detail.focus()
      } else if (hash === '#inspection-entry' || hash === '#inspection-entry-basic') {
        const tab = detail.querySelector(hash === '#inspection-entry' ? '#tab-work' : '#tab-basic')
        tab?.click()
        const destination = detail.querySelector(hash) || tab || detail
        destination.focus()
      } else if (/^#equipment-\d+$/.test(hash)) {
        const equipment = document.querySelector(hash)
        if (!equipment) return
        if (equipment.hidden) filterEquipment(null)
        document.querySelector('#tab-equipment')?.click()
        const button = equipment.querySelector('.equipment-open')
        button.focus()
        button.click()
      } else if (hash === '#detail' && params.get('missing') === '1') {
        document.querySelector('#tab-basic')?.click()
      }
    }
    showList = detail.querySelector('#show-list')
    showList.onclick = () => {
      openList()
      summary.focus()
    }
    detail.querySelector('#peek-close').onclick = () => peek.close()
    setupPreference()
  }
  if (params.get('missing') === '1') {
    const missing = document.querySelector('.missing-fields')
    if (missing) missing.open = true
  }
  let position = 0
  restoreLayout()
  function restoreLayout() {
    if (!layout) return
    menuState.setExpanded(layout[1] === '1')
    if (layout[5]) {
      for (const section of nav.querySelectorAll('details')) section.open = section.dataset.section === layout[5]
    }
    results.open = layout[2] === '1' || location.hash === '#results' || Boolean(document.querySelector('#error-q'))
    position = Number(layout[3])
    const closed = new Set(layout[4].split('.'))
    for (const group of groups) group.open = !closed.has(group.dataset.group)
  }
  let showList
  const summary = document.querySelector('#results')
  function syncList() {
    showList.hidden = results.open
    results.hidden = !results.open
    resizer.hidden = two || !results.open
    if (results.open) results.before(menuButton)
    else document.querySelector('.detail-bar').prepend(menuButton)
  }
  const displayDialog = document.querySelector('#display-options')
  const displayForm = document.querySelector('#display-form')
  const fields = displayForm.elements
  const widthInput = document.querySelector('#list-width')
  const widthValue = document.querySelector('#width-value')
  const resizer = document.querySelector('#list-resizer')
  const peek = document.querySelector('#record-peek')
  const detail = document.querySelector('#detail')
  let selectedRow = list?.querySelector('a[aria-current]')
  const panes = document.querySelector('.panes')
  const messageDisplay = document.querySelector('#display-message')
  let two = false
  let saving = false

  function setWidth(width) {
    widthInput.value = width
    widthValue.value = widthInput.value + 'px'
    resizer.setAttribute('aria-valuenow', widthInput.value)
    panes.style.setProperty('--list-width', widthValue.value)
  }
  // 広い一覧では、同じ状態選択欄を検索欄の横に出す。送信する項目は増やさない。
  const statusField = document.querySelector('#filter-status').closest('label')
  const statusHome = statusField.parentElement
  const statusNext = statusField.nextElementSibling
  const wideList = matchMedia('(min-width: 55rem)')
  function placeStatus() {
    if (two && wideList.matches) document.querySelector('#filter-toggle').before(statusField)
    else statusHome.insertBefore(statusField, statusNext)
  }
  wideList.addEventListener('change', placeStatus)
  function applyDisplay() {
    two = fields.panes.value === '2'
    panes.classList.toggle('two-panes', two)
    placeStatus()
    panes.classList.toggle('dense-list', fields.density.value === 'compact')
    panes.classList.toggle('with-progress', Boolean(fields.progress?.checked))
    document.body.classList.toggle('reduce-motion', fields.motion.checked)
    setWidth(widthInput.value)
    document.querySelector('#peek-actions').hidden = !two
    if (two) {
      results.open = true
      summary.tabIndex = -1
      summary.setAttribute('aria-disabled', 'true')
      if (!peek.contains(detail)) peek.append(detail)
    } else {
      summary.removeAttribute('tabindex')
      summary.removeAttribute('aria-disabled')
      if (peek.open) peek.close()
      if (peek.contains(detail)) panes.append(detail)
    }
    syncList()
  }
  function focusSelection() {
    const group = selectedRow?.closest('[data-group]')
    if (group) group.open = true
    const target = selectedRow || document.querySelector('#q')
    target.focus({ preventScroll: true })
    target.scrollIntoView({ block: 'nearest' })
  }
  let notices = document.querySelectorAll('.ledger > .success, #display-message')
  function showDetail() {
    if (!two || !detail.querySelector('.record-summary')) return
    const rows = selectedRow ? visibleRows() : []
    const index = rows.indexOf(selectedRow)
    for (const [id, step] of [['peek-prev', -1], ['peek-next', 1]]) {
      const button = byId(id)
      const target = index < 0 ? null : rows[index + step]
      button.disabled = !target
      button.onclick = target ? () => target.click() : null
    }
    detail.before(...notices)
    detail.querySelector('.detail-bar').append(messageDisplay)
    if (!peek.open) peek.showModal()
  }
  peek.addEventListener('close', () => {
    if (peek.open || document.body.inert) return
    panes.before(...notices)
    if (!two) {
      detail.focus()
      return
    }
    if (location.hash && !detailAnchor()) return
    const url = withLayout(new URL(location.href))
    url.hash = 'results'
    history.replaceState(history.state, '', url)
    if (!input.form.contains(document.activeElement)) focusSelection()
  })

  summary.addEventListener('click', event => {
    if (two) event.preventDefault()
  })
  function visibleRows() {
    return Array.from(list.querySelectorAll('a.record-row')).filter(row => !row.closest('[data-group]:not([open])'))
  }
  // 閲覧に伴い「最近使用」の順位は変化する。前後移動中だけ、再認可済みの同じ行を元の順に並べる。
  const recent = list && params.get('show') === 'recent'
  restoreOrder()
  function restoreOrder() {
    if (!recent || !params.has('order')) return
    const order = params.get('order').split('.')
    const parents = [...list.querySelectorAll('ul')]
    if (groups.length) parents.push(list)
    for (const parent of parents) {
      const rank = item => {
        const index = order.indexOf(item.querySelector('a').id.slice(5))
        return index < 0 ? order.length : index
      }
      const items = parent === list ? groups : parent.children
      parent.append(...Array.from(items).sort((a, b) => rank(a) - rank(b)))
    }
  }
  list?.addEventListener('keydown', event => {
    const row = event.target.closest('a.record-row')
    if (!row || !['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return
    const rows = visibleRows()
    const index = rows.indexOf(row)
    event.preventDefault()
    rows[{ ArrowUp: index - 1, ArrowDown: index + 1, Home: 0, End: rows.length - 1 }[event.key]]?.focus()
  })

  // 適用前に閉じた場合は、次の幅変更で未確定の設定まで保存しない。
  function rememberDisplay() {
    for (const input of displayForm.querySelectorAll('input[type=radio], input[type=checkbox]')) {
      input.defaultChecked = input.checked
    }
    widthInput.defaultValue = widthInput.value
  }
  async function saveDisplay(reset = false) {
    const data = new FormData(displayForm)
    if (fields.progress) data.set('progress', fields.progress.checked ? '1' : '0')
    if (reset) data.set('reset', '1')
    saving = true
    messageDisplay.textContent = '表示設定を保存しています。'
    try {
      const response = await fetchSameOrigin(displayForm.action, { method: 'POST', body: data })
      if (response.status === 409) {
        messageDisplay.textContent = 'ほかの画面の表示設定が先に保存されました。この画面だけに適用しました。再読み込みして確認してください。'
        return
      }
      if (response.status !== 204) throw new Error()
      fields.display_version.defaultValue = String(Number(fields.display_version.value) + 1)
      messageDisplay.textContent = ''
    } catch {
      messageDisplay.textContent = '表示設定の保存を確認できません。この画面には適用済みです。再読み込みして確認してください。'
    } finally {
      saving = false
    }
  }
  function setupDisplay(root) {
    for (const button of root.querySelectorAll('[data-display]')) {
      button.hidden = false
      button.onclick = () => {
        if (saving) return
        const account = button.closest('#account-options')
        if (account) {
          account.hidePopover()
          const drawer = account.closest('dialog[open]')
          if (drawer) drawer.close()
          // 閉じたポップオーバーの中ではなく、操作できる入口に戻す。
          const trigger = drawer ? menuButton : document.querySelector('#account-toggle')
          trigger.focus()
        }
        displayDialog.showModal()
      }
    }
  }
  setupDisplay(document)
  widthInput.oninput = () => { widthValue.value = widthInput.value + 'px' }
  document.querySelector('#display-cancel').onclick = () => displayDialog.close()
  displayDialog.onclose = () => {
    displayForm.reset()
    widthValue.value = widthInput.value + 'px'
  }
  displayForm.onsubmit = event => {
    event.preventDefault()
    const reset = event.submitter?.id === 'display-reset'
    if (reset) {
      fields.panes.value = '3'
      fields.density.value = 'standard'
      widthInput.value = '400'
      fields.motion.checked = false
      if (fields.progress) fields.progress.checked = false
    }
    rememberDisplay()
    displayDialog.close()
    applyDisplay()
    if (location.hash !== '#results') showDetail()
    if (selectedRow && !peek.open && results.open) selectedRow.scrollIntoView({ block: 'nearest' })
    saveDisplay(reset)
  }

  // 境界で試した幅は現在の画面だけに反映し、表示設定で適用した時点で保存する。
  function previewWidth() {
    widthInput.defaultValue = widthInput.value
  }
  resizer.onpointerdown = event => {
    if (saving || event.button !== 0 || !event.isPrimary) return
    const start = event.clientX
    const width = results.offsetWidth
    resizer.setPointerCapture(event.pointerId)
    resizer.onpointermove = move => setWidth(Math.round(width + move.clientX - start))
  }
  resizer.onlostpointercapture = () => {
    resizer.onpointermove = null
    previewWidth()
  }
  resizer.onkeydown = event => {
    const width = widthInput.valueAsNumber
    const next = { ArrowLeft: width - 10, ArrowRight: width + 10, Home: 330, End: 600 }[event.key]
    if (!saving && next !== undefined) {
      event.preventDefault()
      setWidth(next)
    }
  }
  resizer.onkeyup = resizer.onblur = previewWidth
  setupDetail()
  applyDisplay()
  function detailAnchor() {
    return /^#(?:detail|(?:inspection|work|repair)-history|inspection-coverage|inspection-entry(?:-basic)?|repair-entry|favorite|equipment-\d+)$/.test(location.hash)
  }
  function openTarget() {
    if (detailAnchor()) showDetail()
    else if (peek.open) peek.close()
    revealTarget(location.hash)
  }
  if (location.hash === '#display-options') {
    history.replaceState(history.state, '', location.pathname + location.search)
    document.querySelector('.heading [data-display]').focus()
    displayDialog.showModal()
  } else if (!location.hash) showDetail()
  else openTarget()
  window.addEventListener('hashchange', () => {
    if (!pendingRecord) openTarget()
  })
  results.addEventListener('toggle', () => {
    const closing = !results.open && document.activeElement === summary
    syncList()
    if (closing) showList.focus()
  })
  function openList() {
    results.open = true
    syncList()
  }
  document.addEventListener('click', event => {
    if (event.target.closest('a[href="#q"]')) openList()
  })
  if (list) {
    // 開閉中の再レイアウトで発生する scroll は、利用者の最後の位置を上書きしない。
    let tracking = results.open
    if (layout && list.classList.contains('result-list')) {
      list.classList.add('restore-position')
      if (tracking) list.scrollTop = position
    }
    results.addEventListener('toggle', () => {
      tracking = results.open
      if (tracking) list.scrollTop = position
    })
    list.addEventListener('scroll', () => {
      if (tracking && results.open) position = Math.max(0, Math.round(list.scrollTop))
    })
    detail.addEventListener('click', event => {
      const anchor = event.target.closest('a[href^="#park-"]')
      if (!anchor) return
      // 通常のアンカー移動は見えている選択行まで先頭に寄せる。必要な距離だけスクロールする。
      event.preventDefault()
      if (peek.open) {
        peek.close()
        return
      }
      openList()
      focusSelection()
      position = Math.max(0, Math.round(list.scrollTop))
      const url = withLayout(new URL(location.href))
      url.hash = anchor.hash
      history.replaceState(history.state, '', url)
    })
  }
  function withLayout(url, keepTab = true, search = false) {
    let state = `${Number(menuState.expanded)}${Number(results.open)}-${search ? 0 : position}`
    if (!search) for (const group of groups) {
      if (!group.open) state += '.' + group.dataset.group
    }
    const section = nav.querySelector('details[open]')
    state += '-' + (section?.dataset.section ?? 'none')
    if (keepTab && currentTab && currentTab !== 'basic') state += '-' + currentTab
    const destination = url.searchParams.get('back_id') || url.searchParams.get('id')
    if (!search && keepTab && currentTab === 'equipment' && destination === params.get('id')) {
      if (equipmentScope) state += '-' + equipmentScope
      // 復帰専用の layout にまとめる。UTF-8 の16進表記なら区切りや URL の予約文字と衝突しない。
      const term = equipmentSearch?.value.trim()
      if (term) state += '.' + Array.from(new TextEncoder().encode(term), b => b.toString(16).padStart(2, '0')).join('')
    }
    url.searchParams.set('layout', state)
    return url
  }
  const layoutLinks = 'nav a[href^="/?page=history&"], .missing-fields a, a[data-register], #detail a.button, .equipment-body a[href*="#equipment-"], .result-list a, a[href$="#results"]'
  document.addEventListener('click', event => {
    const anchor = event.target.closest(layoutLinks)
    if (!anchor || event.defaultPrevented) return
    const row = anchor.closest('.result-list')
    const link = withLayout(new URL(anchor.href), !anchor.closest('.missing-fields'))
    if (anchor.closest('.missing-fields')) {
      link.searchParams.set('missing', '1')
      // 同じ未入力リンクを再度選んだ場合は hashchange が発生しない。
      if (link.href === location.href) revealTarget(link.hash)
    }
    if (recent && row) {
      link.searchParams.set('order', Array.from(list.querySelectorAll('a'), item => item.id.slice(5)).join('.'))
    }
    anchor.href = link.href
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
    // 解除直後に同じ行を押しても、選択解除のための一覧更新は中断しない。
    if (row && anchor === selectedRow && params.get('show') === 'favorite' && (savingPreference || clearedFavorite)) {
      event.preventDefault()
      return
    }
    // 一覧そのものへの復元に失敗した場合、ハッシュ移動だけでは再認可されない。
    if (retryDialog.contains(anchor) && link.search === location.search) {
      event.preventDefault()
      location.reload()
      return
    }
    if (!row) return
    event.preventDefault()
    switchRecord(link)
  })

  const recordStatus = document.querySelector('#record-status')
  const retryDialog = document.querySelector('#record-retry')
  retryDialog.querySelector('button').onclick = () => {
    cancelRecord()
    switchRecord(new URL(location.href), 'history')
  }
  let pendingRecord
  let savingPreference
  let clearedFavorite = false
  let loadingFavorites = false
  let lockedDialogs
  function lockRecord() {
    // showModal() は祖先の inert を継承しない。右詳細に重ねた設備・写真も個別に止める。
    lockedDialogs = document.querySelectorAll('dialog:modal:not([inert])')
    for (const dialog of lockedDialogs) dialog.inert = true
    document.body.inert = true
  }
  document.addEventListener('cancel', event => {
    if (!lockedDialogs || !(event.target instanceof HTMLDialogElement)) return
    event.preventDefault()
    if (event.target === retryDialog) retryDialog.querySelector('a').click()
  }, true)
  function cancelRecord() {
    pendingRecord?.abort()
    pendingRecord = null
    loadingFavorites = false
    if (retryDialog.open) retryDialog.close()
    if (lockedDialogs) {
      for (const dialog of lockedDialogs) dialog.inert = false
      lockedDialogs = null
      document.body.inert = false
    }
    recordStatus.hidden = true
    recordStatus.textContent = ''
  }
  window.addEventListener('pagehide', cancelRecord)
  function loadRecordPage(url) {
    // 同じクエリへの replace はフラグメント移動だけになり得る。認可結果は通常画面で再取得する。
    if (!lockedDialogs) lockRecord()
    if (url.pathname === location.pathname && url.search === location.search) location.reload()
    else location.replace(url)
  }
  peek.addEventListener('close', () => {
    // 詳細を閉じて検索を始めても、解除後の一覧更新は続ける。
    if (!peek.open && !document.body.inert && pendingRecord && !loadingFavorites) {
      cancelRecord()
      if (clearedFavorite) switchRecord(new URL(location.href), 'unfavorite')
    }
  })
  // 履歴に HTML は保存しない。戻る・進むでも同じ所管と台帳 ID をサーバーで再認可する。
  window.addEventListener('popstate', event => {
    cancelRecord()
    const target = new URL(location.href)
    if (event.state?.ledgerRecord || target.searchParams.get('id') !== params.get('id')) switchRecord(target, 'history')
  })
  async function switchRecord(url, mode = 'select') {
    const restoring = mode !== 'select'
    const removed = mode === 'unfavorite'
    pendingRecord?.abort()
    pendingRecord = new AbortController()
    loadingFavorites = removed
    const { signal } = pendingRecord
    const id = url.searchParams.get('id')
    const reselect = id && id === params.get('id')
    const control = document.activeElement.closest('#peek-prev, #peek-next')?.id
    // 履歴移動だけは URL が先に変わる。旧詳細からの登録操作を許さない。
    if (mode === 'history') lockRecord()
    if (peek.open) detail.querySelector('.detail-bar').append(recordStatus)
    else panes.before(recordStatus)
    recordStatus.hidden = false
    recordStatus.textContent = id ? `台帳ID ${id} の詳細を読み込んでいます。` : '一覧を読み込んでいます。'
    // 解除より先に次の一覧が確定すると、外した行が残る。保存の成否にかかわらず最新の選択だけを照会する。
    if (savingPreference && (params.get('show') === 'favorite' || id === params.get('id'))) {
      await savingPreference.catch(() => {})
      if (signal.aborted) return
    }
    let page
    try {
      const response = await fetchSameOrigin(url, {
        cache: 'no-store', redirect: 'manual', signal
      })
      if (signal.aborted) return
      if (response.type === 'opaqueredirect' || [401, 403, 404].includes(response.status)) {
        loadRecordPage(url)
        return
      }
      if (!response.ok) throw new Error()
      const html = await response.text()
      if (signal.aborted) return
      page = new DOMParser().parseFromString(html, 'text/html')
    } catch {
      if (signal.aborted) return
      if (clearedFavorite) {
        // 解除は確定済み。次の行の取得にも失敗した場合は、解除前の登録先を使わせない。
        panes.before(recordStatus)
        recordStatus.textContent = 'お気に入りから削除しましたが、一覧を確認できませんでした。'
        if (!lockedDialogs) lockRecord()
        retryDialog.querySelector('#retry-message').textContent =
          recordStatus.textContent + '一覧の読み込みを再試行してください。Esc で一覧に戻ります。'
        retryDialog.showModal()
        return
      }
      if (restoring) {
        // 移動先の履歴を残す。再試行か次の履歴移動まで旧詳細の操作は再開しない。
        recordStatus.hidden = true
        const target = id ? `台帳ID ${id} の詳細` : '一覧'
        retryDialog.querySelector('#retry-message').textContent =
          `${target}を読み込めませんでした。再試行するか、ブラウザの「戻る」「進む」で別の履歴に移動してください。Esc で一覧に戻ります。`
        retryDialog.showModal()
        return
      }
      cancelRecord()
      recordStatus.hidden = false
      recordStatus.textContent = reselect
        ? '最新の詳細を確認できませんでした。もう一度同じ行を選択してください。'
        : '詳細を読み込めません。選択を変更していません。もう一度選択してください。'
      return
    }
    const next = page.querySelector('#detail')
    const search = page.querySelector('.ledger-search')
    const nextList = page.querySelector('.result-list') || page.querySelector('#ledger-list > div.empty')
    const nextMenu = page.querySelector('#ledger-menu')
    const register = document.querySelector('.heading [data-register]')
    const nextRegister = page.querySelector('.heading [data-register]')
    const selected = next?.querySelector('#preference [name=id]')?.value ?? null
    // 別のセッション・所管や一覧外への変更は部分更新せず、通常ページで案内する。
    if (!next || !nextList || !nextMenu || selected !== id || Boolean(register) !== Boolean(nextRegister) ||
        (id && nextList.querySelector('a[aria-current]')?.id !== 'park-' + id) ||
        search?.elements.page.value !== input.form.elements.page.value ||
        search.elements.department_id.value !== input.form.elements.department_id.value ||
        page.querySelector('#display-form [name=csrf]')?.value !== fields.csrf.value) {
      loadRecordPage(url)
      return
    }
    cancelRecord()
    if (!restoring) {
      // 同じ行も再照会するが、戻る・進むのための履歴は増やさない。
      if (reselect) history.replaceState({ ledgerRecord: true }, '', url)
      else {
        history.replaceState({ ledgerRecord: true }, '', withLayout(new URL(location.href)))
        history.pushState({ ledgerRecord: true }, '', url)
      }
    }
    const focus = document.activeElement
    clearedFavorite = false
    params = url.searchParams
    layout = readLayout(params)
    document.title = page.title
    nav.replaceChildren(...nextMenu.childNodes)
    const account = document.querySelector('#account-options')
    const nextAccount = page.querySelector('#account-options')
    if (account && nextAccount && account.textContent !== nextAccount.textContent) {
      account.replaceChildren(...nextAccount.childNodes)
      setupDisplay(account)
    }
    const missing = document.querySelector('.missing-fields')
    const nextMissing = page.querySelector('.missing-fields')
    if (nextMissing) {
      nextMissing.open = params.get('missing') === '1' || Boolean(missing?.open)
      displayDialog.before(nextMissing)
    }
    missing?.remove()
    if (register) {
      register.href = nextRegister.getAttribute('href')
      register.inert = false
    }
    list.replaceChildren(...nextList.childNodes)
    if (nextList.className === 'empty' || list.className === 'empty') {
      list.className = nextList.className
      setupSearchAddress()
    }
    summary.firstElementChild.textContent = page.querySelector('#results > span').textContent
    groups = list.querySelectorAll('[data-group]')
    restoreOrder()
    restoreLayout()
    selectedRow = list.querySelector('a[aria-current]')
    list.scrollTop = position
    for (const notice of notices) if (notice !== messageDisplay) notice.remove()
    notices = [messageDisplay]
    panes.before(messageDisplay, recordStatus)
    detail.replaceChildren(...next.childNodes)
    setupDetail()
    setupDisplay(detail)
    syncList()
    detail.querySelector('#peek-actions').hidden = !two
    detail.scrollTop = 0
    peek.scrollTop = 0
    if (!location.hash && id) showDetail()
    else openTarget()
    if (removed) {
      // 入力中の IME や未適用の状態欄には触れない。消えた操作元だけを補う。
      if (!focus.isConnected || focus === document.body) {
        const row = focus.matches('a.record-row') && byId(focus.id)
        if (row) row.focus()
        else input.focus()
      }
      recordStatus.hidden = false
      recordStatus.textContent = 'お気に入りから削除しました。'
      return
    }
    if (!id || (two && !peek.open)) focusSelection()
    else {
      if (!detail.querySelector('dialog[open]') && !/-(entry(?:-basic)?|history|coverage)$/.test(location.hash)) {
        const button = control && peek.open ? byId(control) : null
        if (button && !button.disabled) button.focus()
        else {
          detail.focus()
          detail.scrollIntoView({ block: 'nearest' })
        }
      }
    }
  }

  const input = document.querySelector('#q')
  if (location.hash === '#q') input.focus()
  const filters = document.querySelector('#ledger-filters')
  const filterButton = document.querySelector('#filter-toggle')
  const pendingConditions = document.querySelector('#conditions-pending')
  const statusSelect = input.form.elements.status
  const appliedStatus = statusSelect.querySelector('[selected]')?.value ?? ''
  function updatePending() {
    pendingConditions.hidden = input.value === input.defaultValue && statusSelect.value === appliedStatus
  }
  input.addEventListener('input', updatePending)
  statusSelect.addEventListener('change', updatePending)
  window.addEventListener('pageshow', updatePending)
  window.addEventListener('popstate', () => requestAnimationFrame(updatePending))
  function setupConditions(panel, button, cancelButton) {
    button.onclick = event => {
      if (!compact.matches) return
      event.preventDefault()
      panel.showModal()
    }
    function cancel() {
      if (panel.open) panel.close()
      else if (panel.matches(':popover-open')) panel.hidePopover()
      else return
      button.focus()
    }
    cancelButton.onclick = cancel
    compact.addEventListener('change', cancel)
    panel.addEventListener('toggle', event => {
      if (event.newState === 'open') panel.querySelector('label:not([hidden]) :is(select, input)').focus()
    })
    document.addEventListener('focusin', event => {
      if (event.target !== button && !panel.contains(event.target) && panel.matches(':popover-open')) panel.hidePopover()
    })
    return cancel
  }
  const cancelFilters = setupConditions(filters, filterButton, document.querySelector('#filter-cancel'))
  // 未適用の条件が次の候補検索に混ざらないよう、閉じるときに検索語以外を戻す。
  filters.addEventListener('beforetoggle', event => {
    if (event.newState !== 'closed') return
    for (const select of filters.querySelectorAll('select')) {
      select.value = select.querySelector('[selected]')?.value ?? ''
    }
    const daily = document.querySelector('#daily')
    daily.checked = daily.defaultChecked
    updatePending()
  })
  const areaOptions = document.querySelector('#area-options')
  if (areaOptions) {
    const toggle = document.querySelector('#area-toggle')
    const area = document.querySelector('#filter-area')
    const boxes = areaOptions.querySelectorAll('input')
    area.closest('label').hidden = true
    toggle.hidden = false
    setupConditions(areaOptions, toggle, document.querySelector('#area-cancel'))
    areaOptions.addEventListener('beforetoggle', event => {
      searchLimit.hidden = true
      if (event.newState === 'closed') {
        for (const box of boxes) box.checked = box.defaultChecked
      }
    })
    document.querySelector('#area-clear').onclick = () => {
      for (const box of boxes) box.checked = false
    }
  }
  // IIS の既定値 2048 バイトのうち、往復時の台帳ID・業務別条件・接頭辞用に余裕を残す。
  const searchLimit = document.querySelector('#search-limit')
  function fitsSearch(query, choosingAreas = false) {
    if (choosingAreas) areaOptions.querySelector('.actions').before(searchLimit)
    else if (searchLimit.parentElement !== input.form) filterButton.after(searchLimit)
    const url = new URL(input.form.action)
    url.search = query
    searchLimit.hidden = withLayout(url, true, true).search.length - 1 <= 2048 - 384
    return searchLimit.hidden
  }
  input.form.addEventListener('formdata', event => {
    event.formData.set('layout', withLayout(new URL(input.form.action), true, true).searchParams.get('layout'))
  })
  input.form.addEventListener('submit', event => {
    const query = new URLSearchParams(new FormData(input.form))
    const done = event.submitter?.id === 'area-done'
    if (done) {
      const ids = Array.from(areaOptions.querySelectorAll('input:checked'), box => box.value)
      query.set('area', ids.join('.'))
      // 地域の「完了」では、検索欄と横に出した状態欄の編集中の値を確定しない。
      query.set('q', input.defaultValue)
      query.set('status', appliedStatus)
    }
    if (!fitsSearch(query, done)) {
      event.preventDefault()
      if (done) {
        searchLimit.scrollIntoView({ block: 'nearest' })
        return
      }
      cancelFilters()
      input.focus()
    } else if (done) {
      input.form.addEventListener('formdata', e => {
        for (const key of ['area', 'q', 'status']) e.formData.set(key, query.get(key))
      }, { once: true })
    }
  })
  for (const link of document.querySelectorAll('.filter-chips a')) {
    link.addEventListener('click', event => {
      const url = withLayout(new URL(link.href), true, true)
      if (fitsSearch(url.searchParams)) link.href = url.href
      else {
        event.preventDefault()
        input.focus()
      }
    })
  }
  const jump = document.querySelector('#ledger-jump')
  const openJump = document.querySelector('#jump-open')
  const jumpInput = document.querySelector('#jump-q')
  openJump.hidden = false
  openJump.onclick = () => jump.showModal()
  setupSearchAddress()
  function setupSearchAddress() {
    const searchAddress = document.querySelector('#search-address')
    if (!searchAddress) return
    searchAddress.hidden = false
    searchAddress.onclick = () => {
      jumpInput.value = input.defaultValue
      jump.showModal()
      jumpInput.dispatchEvent(new Event('input'))
    }
  }
  document.querySelector('#jump-close').onclick = () => jump.close()
  jump.addEventListener('close', () => { jumpInput.value = '' })
  // 台帳にだけ入口を置く。点検入力など別画面の入力操作を奪わない。
  document.addEventListener('keydown', event => {
    if (lockedDialogs || !(event.ctrlKey || event.metaKey) || event.altKey || event.isComposing || event.key.toLowerCase() !== 'k') return
    if (document.querySelector('dialog:modal:not(#menu-drawer, #record-peek, #ledger-jump)')) return
    event.preventDefault()
    if (!jump.open) jump.showModal()
    jumpInput.focus()
  })
  const statusLabels = new Map(Array.from(input.form.elements.status.options, option => [option.value, option.textContent]))
  attachPicker(input, false)
  attachPicker(jumpInput, true)

  function attachPicker(input, cross) {
    const popup = input.closest('.picker').querySelector('.popup')
    const message = popup.querySelector('[role=status]')
    const options = popup.querySelector('[role=listbox]')
    let total = 0
    function requestError(status) {
      if (status === 401) return 'ログインの有効期限が切れました。再度ログインしてください。'
      if (status === 422) return '検索語を確認し、100文字以内で入力してください。'
      if (status === 404 || status === 403) return '移動先を確認できません。元の一覧を維持しました。再検索してください。'
      return '通信できません。しばらくしてから再検索してください。'
    }
    let active = -1
    let timer
    let request
    let composing = false
    let pendingMove = null
    function closePicker() {
      clearTimeout(timer)
      request?.abort()
      request = null
      pendingMove = null
      active = -1
      input.removeAttribute('aria-activedescendant')
      input.setAttribute('aria-expanded', 'false')
      popup.hidden = true
      message.textContent = ''
      options.replaceChildren()
    }
    function describeCandidates(long = false) {
      const count = options.childElementCount
      const hint = long ? 'PageDown・PageUpで長い候補をスクロール。' : '上下キーで移動、Enterで選択。'
      const text = count ? `候補 ${total.toLocaleString('ja-JP')}件${total > count ? `のうち先頭${count.toLocaleString('ja-JP')}件` : ''}。${hint}` : '候補がありません。'
      if (message.textContent !== text) message.textContent = text
    }
    function move(index) {
      const rows = options.children
      if (active !== -1) rows[active].setAttribute('aria-selected', 'false')
      active = ((index % rows.length) + rows.length) % rows.length
      const row = rows[active]
      row.setAttribute('aria-selected', 'true')
      input.setAttribute('aria-activedescendant', row.id)
      const long = row.offsetHeight > options.clientHeight
      describeCandidates(long)
      row.scrollIntoView({ block: long ? 'start' : 'nearest', container: 'nearest' })
      popup.scrollIntoView({ block: 'nearest' })
    }
    async function choose(row) {
      closePicker()
      const url = new URL(input.form.action)
      if (!cross) {
        url.search = new URLSearchParams(new FormData(input.form))
        url.searchParams.set('id', row.dataset.id)
        url.hash = 'detail'
        location.assign(withLayout(url, true, true))
        return
      }
      // 現在の一覧を残したまま、候補の領域・所管・台帳 ID を再照合する。
      const { domain, department, id } = row.dataset
      url.search = new URLSearchParams({ page: 'ledger-search', domain, department_id: department, id })
      request = new AbortController()
      const { signal } = request
      popup.hidden = false
      message.textContent = '移動先を確認しています。'
      try {
        const response = await fetchSameOrigin(url, { signal })
        if (signal.aborted) return
        if (response.status !== 204) {
          message.textContent = requestError(response.status)
          return
        }
        url.search = new URLSearchParams({ page: domain === 'park' ? 'parks' : 'facilities', department_id: department, id })
        url.hash = 'detail'
        const origin = withLayout(new URL(location.href)).searchParams
        url.searchParams.set('from_domain', params.get('page') !== 'facilities' ? 'park' : 'facility')
        url.searchParams.set('from_department_id', document.querySelector('.ledger-search [name=department_id]').value)
        for (const key of ['id', 'q', 'area', 'type', 'management', 'group', 'status', 'judgement', 'daily', 'show', 'layout']) {
          if (origin.get(key)) url.searchParams.set('from_' + key, origin.get(key))
        }
        if (url.search.length - 1 > 2048) {
          message.textContent = '一覧の条件が長すぎます。閉じて検索語や絞り込みを減らしてください。'
          return
        }
        jump.close()
        location.assign(url)
      } catch {
        if (!signal.aborted) message.textContent = requestError()
      } finally {
        if (!signal.aborted) request = null
      }
    }
    async function suggest(direction = 0) {
      closePicker()
      const url = new URL(input.form.action)
      url.search = new URLSearchParams(new FormData(input.form))
      if (!cross && !fitsSearch(url.searchParams)) return
      if (!cross) url.searchParams.set('suggest', '1')
      request = new AbortController()
      pendingMove = direction ? (direction > 0 ? 0 : -1) : null
      const { signal } = request
      popup.hidden = false
      input.setAttribute('aria-expanded', 'true')
      message.textContent = '候補を検索中です。'
      try {
        const response = await fetchSameOrigin(url, { signal })
        if (signal.aborted) return
        if (!response.ok) {
          message.textContent = requestError(response.status)
          return
        }
        const { parks, count } = await response.json()
        if (signal.aborted) return
        total = count ?? parks.length
        const rows = document.createDocumentFragment()
        for (const park of parks) {
          const row = document.createElement('li')
          row.id = `${options.id}-${park.id}`
          row.dataset.id = park.id
          const domain = cross ? park.domain : (input.form.elements.page.value === 'parks' ? 'park' : 'facility')
          if (cross) {
            row.dataset.domain = domain
            row.dataset.department = park.department_id
          }
          row.setAttribute('role', 'option')
          row.setAttribute('aria-selected', 'false')
          row.className = 'record-row'
          const name = document.createElement('strong')
          name.textContent = park.status === 'active' ? park.name : `${park.name}（${statusLabels.get(park.status)}）`
          const type = document.createElement('span')
          type.className = 'record-type'
          type.textContent = park.type_master_id_name ?? '種別未設定'
          name.append(' ', type)
          const number = document.createElement('small')
          const code = document.createElement('code')
          code.textContent = park.management_no || '未設定'
          number.append('管理番号 ', code)
          const address = document.createElement('span')
          address.textContent = park.address || park.area_master_id_name || '所在地未設定'
          const info = document.createElement('small')
          info.textContent = `${domain === 'park' ? '公園' : '施設'} · ${park.department} · 台帳ID ${park.id}`
          row.append(name, number, address, info)
          rows.append(row)
        }
        options.append(rows)
        if (pendingMove !== null && parks.length) move(pendingMove)
        else describeCandidates()
      } catch {
        if (!signal.aborted) message.textContent = requestError()
      } finally {
        if (!signal.aborted) request = null
      }
    }
    function onInput() {
      closePicker()
      if (!composing && document.activeElement === input && input.value) timer = setTimeout(suggest, 200)
    }
    input.addEventListener('compositionstart', () => {
      composing = true
      closePicker()
    })
    input.addEventListener('compositionend', () => {
      composing = false
      onInput()
    })
    input.addEventListener('input', onInput)
    input.addEventListener('keydown', event => {
      if (composing || event.isComposing || event.keyCode === 229) return
      if (event.key === 'Escape' && !popup.hidden) {
        event.preventDefault()
        closePicker()
      } else if (cross && event.key === 'Escape') {
        event.preventDefault()
        jump.close()
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        const direction = event.key === 'ArrowDown' ? 1 : -1
        if (options.childElementCount) move(active === -1 && direction < 0 ? -1 : active + direction)
        else if (request) pendingMove = pendingMove === null ? (direction > 0 ? 0 : -1) : pendingMove + direction
        else suggest(direction)
      } else if (active !== -1 && (event.key === 'PageDown' || event.key === 'PageUp')) {
        const row = options.children[active]
        if (row.offsetHeight <= options.clientHeight) return
        event.preventDefault()
        const start = row.getBoundingClientRect().top - options.getBoundingClientRect().top + options.scrollTop
        const end = start + row.offsetHeight - options.clientHeight
        const step = options.clientHeight * .9 * (event.key === 'PageDown' ? 1 : -1)
        options.scrollTop = Math.max(start, Math.min(end, options.scrollTop + step))
      } else if (event.key === 'Enter') {
        event.preventDefault()
        if (active !== -1) choose(options.children[active])
        else if (!cross) input.form.requestSubmit()
      }
    })
    options.addEventListener('mousedown', event => event.preventDefault())
    options.addEventListener('click', event => {
      const row = event.target.closest('[role=option]')
      if (row) choose(row)
    })
    input.addEventListener('blur', closePicker)
    document.addEventListener('pointerdown', event => {
      if (!popup.hidden && !event.target.closest('.picker')) closePicker()
    })
    if (cross) {
      input.form.addEventListener('submit', event => event.preventDefault())
      jump.addEventListener('close', closePicker)
    } else input.form.addEventListener('submit', closePicker)
    window.addEventListener('pagehide', closePicker)
  }

  function setupPreference() {
    const preference = document.querySelector('#preference')
    if (!preference) return
    const button = document.querySelector('#favorite')
    const error = preference.querySelector('[role=alert]')

    async function save(action) {
      const body = new FormData(preference)
      body.set('action', action)
      const response = await fetchSameOrigin(preference.getAttribute('action'), { method: 'POST', body })
      if (response.status !== 204) throw new Error()
    }
    save('recent').catch(() => {
      preference.querySelector('[role=status]').textContent = '最近使用を記録できませんでした。'
    })
    preference.addEventListener('submit', async event => {
      event.preventDefault()
      // disabled は操作元のフォーカスを失う。送信だけ止め、応答時にもフォーカスを動かさない。
      if (button.ariaDisabled === 'true') return
      if (pendingRecord || lockedDialogs) {
        error.textContent = '一覧の更新中です。表示を確認してからもう一度操作してください。'
        return
      }
      button.ariaDisabled = 'true'
      error.textContent = ''
      preference.querySelector('[role=status]').textContent = ''
      try {
        const action = preference.elements.namedItem('action')
        const saving = save(action.value)
        savingPreference = saving
        try {
          await saving
        } finally {
          if (savingPreference === saving) savingPreference = null
        }
        if (!preference.isConnected) return
        if (params.get('show') !== 'favorite') {
          const added = action.value === 'favorite'
          action.value = added ? 'unfavorite' : 'favorite'
          button.textContent = added ? 'お気に入りから削除' : 'お気に入りに追加'
          preference.querySelector('[role=status]').textContent = added ? 'お気に入りに追加しました。' : 'お気に入りから削除しました。'
          button.removeAttribute('aria-disabled')
          return
        }
        // 履歴移動では既に URL が変わっているので書き換えない。
        if (lockedDialogs) return
        const url = new URL(location.href)
        if (action.value === 'unfavorite') {
          // 未適用の検索フォームではなく、現在の URL の条件で選択を外す。
          openList()
          url.searchParams.delete('id')
          url.hash = 'results'
          // 一覧更新中も検索や別行選択は許し、解除前の台帳へつながるリンクだけを止める。
          for (const link of document.querySelectorAll('#detail a, #ledger-menu a[data-register], .heading a[data-register]')) {
            link.inert = true
          }
          history.replaceState(history.state, '', withLayout(url, false))
          clearedFavorite = true
          // 別の行を選んだ場合は、その照会で一覧と登録先を更新する。
          if (!pendingRecord) await switchRecord(url, 'unfavorite')
          return
        }
        if (pendingRecord) return
        url.hash = 'favorite'
        history.replaceState(history.state, '', withLayout(url))
        location.reload()
      } catch {
        if (!preference.isConnected) return
        error.textContent = 'お気に入りの変更を確認できません。再読み込みして確認してください。'
        if (!peek.open && peek.contains(preference) && !pendingRecord) {
          panes.before(recordStatus)
          recordStatus.hidden = false
          recordStatus.textContent = error.textContent
        }
        button.removeAttribute('aria-disabled')
      }
    })
  }
})()
