(() => {
  'use strict';

  const { byId, fetchSameOrigin } = window.FaciFolio

  const budgetField = id => byId(`budget-${id}`)
  const form = budgetField('form')
  const saved = budgetField('saved')
  if (history.state?.budgetSaved) {
    history.replaceState({ ...history.state, budgetSaved: false }, '')
    saved.hidden = false
    saved.focus()
  }
  if (form) editBudget(form)

  function editBudget(form) {
    const grid = budgetField('grid')
    const body = grid.tBodies[0]
    const notice = budgetField('notice')
    const dialog = budgetField('review')
    const add = budgetField('add')
    const config = !budgetField('paste')
    const limit = add ? 50 : 1
    const cells = row => [...row.querySelectorAll('[data-field]')]
    const fields = row => Object.fromEntries(cells(row).map(cell => [cell.dataset.field, cell]))
    const label = cell => grid.tHead.rows[0].cells[cell.parentElement.cellIndex].textContent
    const money = amount => BigInt(amount).toLocaleString('ja-JP') + ' 円'
    let dirty = false
    // 補正の入力中は年度比較・絞り込み・明細を別タブで照会する。
    if (!config) form.parentElement.addEventListener('click', event => {
      if (!dirty && !form.inert) return
      const link = event.target.closest('[data-budget-toggle], #budget-overview a')
      if (link) {
        link.target = '_blank'
        link.rel = 'noopener'
      }
    })
    const search = budgetField('search')
    function syncExport() {
      const output = budgetField('export')
      if (!output) return
      const changed = ['year', 'kind'].some(key => search.elements[key].value !== output.elements[key].value)
      output.querySelector('button').disabled = changed
      output.querySelector('[role=status]').textContent = changed ? '条件を変更したら「表示」を押してください。' : ''
    }
    if (!config) {
      search.addEventListener('input', syncExport)
      window.addEventListener('pageshow', syncExport)
      search.addEventListener('submit', () => {
        search.target = dirty || form.inert ? '_blank' : '_self'
        search.rel = 'noopener'
      })
    }
    function beginRequest() {
      if (form.getAttribute('aria-busy') === 'true') return false
      form.setAttribute('aria-busy', 'true')
      form.inert = true
      return true
    }

    function message(text, status = false) {
      notice.className = status ? 'info' : 'alert'
      notice.setAttribute('role', status ? 'status' : 'alert')
      notice.textContent = text
      notice.hidden = false
      notice.focus()
    }

    function button(text, handler) {
      const control = document.createElement('button')
      control.className = 'secondary'
      control.textContent = text
      control.onclick = handler
      notice.append(control)
      return control
    }

    const rejectedValues = new WeakMap()
    function clearCell(cell) {
      rejectedValues.delete(cell)
      cell.removeAttribute('id')
      cell.removeAttribute('aria-invalid')
      cell.removeAttribute('aria-describedby')
      cell.nextElementSibling.remove()
    }

    function clear() {
      notice.hidden = true
      notice.replaceChildren()
      for (const row of body.rows) row.hidden = false
      for (const cell of body.querySelectorAll('[aria-invalid]')) clearCell(cell)
    }

    function errorTitle(count) {
      return body.rows.length === 1
        ? '入力内容を確認してください（未保存）'
        : `保存済み 0 件 ／ エラー ${count} 件 ／ その他の未保存 ${body.rows.length - count} 件`
    }

    function showErrors(problems) {
      const summary = document.createElement('div')
      summary.className = 'budget-problem'
      const heading = document.createElement('strong')
      heading.textContent = errorTitle(problems.length)
      summary.append(heading)
      for (const { cell, text } of problems) {
        const number = cell.closest('tr').sectionRowIndex + 1
        const detail = document.createElement('span')
        detail.className = 'invalid'
        detail.id = `budget-error-${number}`
        detail.textContent = `エラー：${text}`
        cell.after(detail)
        cell.id = `budget-invalid-${number}`
        cell.setAttribute('aria-invalid', 'true')
        cell.setAttribute('aria-describedby', detail.id)
        rejectedValues.set(cell, cell.value)
        const link = document.createElement('a')
        link.href = `#${cell.id}`
        link.textContent = `${cell.getAttribute('aria-label')}：${text}`
        link.onclick = event => {
          event.preventDefault()
          cell.focus()
        }
        summary.append(link)
      }
      notice.className = 'alert'
      notice.setAttribute('role', 'alert')
      notice.replaceChildren(summary)
      const toggle = button('エラー行だけを表示', event => {
        const filter = !body.querySelector('tr[hidden]')
        for (const row of body.rows) row.hidden = filter && !row.querySelector('[aria-invalid]')
        event.currentTarget.textContent = filter ? '全行を表示' : 'エラー行だけを表示'
      })
      toggle.hidden = body.rows.length === problems.length
      notice.hidden = false
      notice.focus()
    }

    function changed(cell) {
      dirty = true
      form.setAttribute('data-edited', '')
      saved.hidden = true
      if (notice.hidden) return
      const summary = notice.querySelector('.budget-problem')
      if (!cell || !summary) return clear()
      const invalid = cell.closest('tr').querySelector('[aria-invalid]')
      if (!invalid || (cell === invalid ? cell.value === rejectedValues.get(cell)
        : !['action', 'item', 'type'].includes(cell.dataset.field))) return
      const top = cell.getBoundingClientRect().top
      summary.querySelector(`a[href="#${invalid.id}"]`).remove()
      clearCell(invalid)
      const count = summary.querySelectorAll('a').length
      if (count) {
        summary.querySelector('strong').textContent = errorTitle(count)
        notice.querySelector('button').hidden = false
      } else clear()
      // 絞り込み解除で手前の行が戻っても、訂正中の欄を画面内に保つ。
      if (cell === document.activeElement) window.scrollBy(0, cell.getBoundingClientRect().top - top)
    }

    function numberRows() {
      for (const row of body.rows) {
        const number = row.sectionRowIndex + 1
        row.cells[0].textContent = number
        for (const cell of cells(row)) cell.setAttribute('aria-label', `${number}行目 ${label(cell)}`)
        for (const control of row.querySelectorAll('button')) {
          control.setAttribute('aria-label', `${number}行目を${control.textContent}`)
          control.disabled = control.hasAttribute('data-copy') ? body.rows.length === limit : body.rows.length === 1
        }
      }
      if (add) add.disabled = body.rows.length === limit
    }

    function update(row) {
      const f = fields(row)
      const action = f.action.value
      const item = f.item.selectedOptions[0]
      if (config) {
        const editing = action === 'item'
        f.item.options[0].textContent = editing ? '新規追加' : '選択'
        f.mode.disabled = editing
        f.mode.value = editing ? '' : item.dataset.mode || ''
        f.name.disabled = f.active.disabled = !editing
        f.name.value = editing && item.value ? item.textContent : ''
        f.active.value = editing ? item.dataset.active || '1' : ''
        return
      }
      for (const old of f.type.querySelectorAll('[data-retired]')) old.remove()
      if (action !== 'initial' && item.value) {
        for (const [id, name] of Object.entries(JSON.parse(item.dataset.retired))) {
          const option = new Option(`${name}（旧種別 ID ${id}）`, id)
          option.dataset.retired = ''
          f.type.add(option)
        }
      }
      const lump = item.dataset.mode === 'lump_sum'
      for (const option of f.type.options) {
        option.disabled = !!option.value && (lump ? option.value !== '0' : option.value === '0' || !item.dataset.mode)
      }
      f.type.value = lump ? '0' : ''
      f.date.disabled = f.reason.disabled = action === 'initial'
      f.amount.disabled = action === 'cancel'
      f.amount.placeholder = action === 'adjust' ? '例：-50000' : ''
    }

    function makeRow(source, template = budgetField('template')) {
      const row = document.importNode(template.content.querySelector('tr'), true)
      const f = fields(row)
      if (source) {
        f.action.value = source.action.value
        f.item.value = source.item.value
      }
      update(row)
      if (source) {
        for (const [name, cell] of Object.entries(f)) cell.value = source[name].value
      }
      return row
    }

    body.append(makeRow())
    numberRows()
    budgetField('check').disabled = false
    let beforeComposition
    body.addEventListener('compositionstart', event => { beforeComposition = event.target.value })
    body.oninput = event => {
      if (!event.isComposing && beforeComposition === undefined) changed(event.target)
    }
    body.addEventListener('compositionend', event => {
      if (beforeComposition !== event.target.value) changed(event.target)
      beforeComposition = undefined
    })
    body.onchange = event => {
      const cell = event.target
      if (['action', 'item'].includes(cell.dataset.field)) update(cell.closest('tr'))
      changed(cell)
    }
    body.onkeydown = event => {
      if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229 || !event.target.dataset.field) return
      event.preventDefault()
      const editable = cells(body).filter(cell => !cell.disabled && !cell.closest('tr').hidden)
      const next = editable.indexOf(event.target) + (event.shiftKey ? -1 : 1)
      const destination = editable[Math.max(0, next)] || budgetField('check')
      destination.focus()
    }
    if (add) {
      add.onclick = () => {
        changed()
        const row = makeRow()
        body.append(row)
        numberRows()
        fields(row).action.focus()
      }
      body.onclick = event => {
        const control = event.target.closest('button')
        if (!control) return
        changed()
        const row = control.closest('tr')
        let target
        if (control.hasAttribute('data-copy')) {
          target = makeRow(fields(row))
          row.after(target)
        } else {
          target = row.nextElementSibling || row.previousElementSibling
          row.remove()
        }
        numberRows()
        fields(target).action.focus()
      }
    }

    // 途中のセルで失敗しても入力を一部だけ置き換えないよう、表の外で全行を組み立てる。
    if (!config) budgetField('paste').onbeforeinput = event => event.preventDefault()
    if (!config) form.onpaste = async event => {
      const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').replace(/\n$/, '')
      const whole = event.target === budgetField('paste')
      if (!whole && !event.target.dataset.field) return
      if (!whole && !/[\t\n]/.test(text)) return
      event.preventDefault()
      const first = whole ? (add && dirty ? body.rows.length : 0) : event.target.closest('tr').sectionRowIndex
      const col = whole ? 0 : event.target.parentElement.cellIndex - 1
      const lines = text.split('\n')
      if (first + lines.length > limit) return message(`貼り付け後は最大 ${limit} 行までです。`)
      const staged = []
      for (const [index, line] of lines.entries()) {
        const old = body.rows[first + index]
        if (old?.hidden) {
          clear()
          return message('非表示の行に重なるため貼り付けませんでした。全行を表示しました。対象を確認してください。')
        }
        const row = makeRow(!whole && old ? fields(old) : null)
        const range = cells(row)
        for (const [offset, raw] of line.split('\t').entries()) {
          const cell = range[col + offset]
          const number = first + index + 1
          if (!cell) return message(`${number}行目が表の列数を超えています。`)
          let value = raw.trim()
          const invalid = () => message(`${number}行目 ${label(cell)}：「${value}」は貼り付けられません。元の表を修正してください。`)
          if (cell.disabled && value) return invalid()
          if (cell.tagName === 'SELECT') {
            const matches = [...cell.options].filter(option => !option.disabled && option.textContent === value)
            if (matches.length !== 1) return invalid()
            cell.value = matches[0].value
            if (cell.dataset.field !== 'type') update(row)
          } else {
            if (cell.dataset.field === 'amount' && /^[+-]?\d{1,3}(,\d{3})+$/.test(value)) value = value.replaceAll(',', '')
            cell.value = value
            if (cell.value !== value) return invalid()
          }
        }
        staged.push(row)
      }
      if (whole && dirty && !add && !await confirmAction('入力行の置き換え',
        '入力行を貼り付けた内容に置き換えますか？', '置き換える', { danger: true })) return
      changed()
      staged.forEach((row, index) => {
        const old = body.rows[first + index]
        if (old) old.replaceWith(row)
        else body.append(row)
      })
      numberRows()
      cells(staged[0])[col].focus()
    }

    function current(f) {
      const item = f.item.selectedOptions[0]
      if (!item?.value) return config && !f.item.value ? '新規追加' : '対象なし'
      const state = item.dataset.active === '1' ? '有効' : '無効'
      const mode = { by_type: '種別別管理', lump_sum: '一括管理' }[item.dataset.mode] || '方式未設定'
      if (config) return `${item.textContent} ／ ${state} ／ ${mode}`
      const value = JSON.parse(item.dataset.amounts)[f.type.value]
      return value === undefined ? '未設定' : money(value)
    }

    function describe(row) {
      return cells(row).filter(cell => !cell.disabled).map(cell => {
        const value = cell.selectedOptions ? cell.selectedOptions[0]?.textContent : cell.value.trim()
        if (cell.dataset.field === 'amount' && /^[+-]?\d{1,15}$/.test(value)) return `${label(cell)}：${money(value)}`
        return `${label(cell)}：${value || '未入力'}`
      }).join(' ／ ')
    }

    form.onsubmit = event => {
      event.preventDefault()
      if (form.inert) return
      clear()
      const rows = []
      const targets = new Set()
      const list = dialog.querySelector('ol')
      list.replaceChildren()
      // 依存する欄を重ねて指摘せず、各行で最初に直す欄を一度に案内する。
      const problems = []
      const error = (cell, text) => problems.push({ cell, text })
      function checkRow(row) {
        const f = fields(row)
        const entry = {}
        for (const [name, cell] of Object.entries(f)) {
          if (cell.disabled) continue
          entry[name] = cell.value.trim()
          if (!entry[name] && !(name === 'item' && entry.action === 'item')) {
            return error(cell, cell.tagName === 'SELECT' ? '選択してください。' : '入力してください。')
          }
          if (!config && name === 'item' && !cell.selectedOptions[0].dataset.mode) {
            return error(cell, '管理者による方式の設定が必要です。')
          }
          if (!cell.validity.valid) return error(cell, cell.validationMessage)
        }
        const item = f.item.selectedOptions[0]
        const li = document.createElement('li')
        li.textContent = `現在：${current(f)} ／ ${describe(row)}`
        if (config) {
          if (entry.action === 'item') li.textContent += '（この年度の全領域・全部署に適用）'
        } else {
          if (item.dataset.active !== '1' && entry.action !== 'cancel') return error(f.item, '無効な費目は取消のみ可能です。')
          const target = `${entry.item}:${entry.type}`
          if (targets.has(target)) return error(f.type, '同じ費目・対象が重複しています。')
          targets.add(target)
          const before = JSON.parse(item.dataset.amounts)[entry.type]
          if ((before === undefined) !== (entry.action === 'initial')) return error(f.action, before === undefined ? '当初額を先に登録してください。' : '当初額は登録済みです。')
          if (entry.action === 'cancel') li.textContent += ' → 未設定（予算を取り消します）'
          else {
            const pattern = entry.action === 'initial' ? /^\d{1,15}$/ : /^[+-]?\d{1,15}$/
            if (!pattern.test(entry.amount)) return error(f.amount, '当初額は符号なし、増減額は符号付きも可。15桁以内の整数で入力してください。')
            const after = BigInt(before ?? 0) + BigInt(entry.amount)
            if (after < 0n || after > 999999999999999n) return error(f.amount, '変更後の額が0円以上、15桁以内になるよう入力してください。')
            if (entry.action === 'adjust' && BigInt(entry.amount) === 0n) return error(f.amount, '増減額は0円以外で入力してください。')
            li.textContent += ` → 変更後：${money(after)}`
          }
        }
        rows.push(entry)
        list.append(li)
      }
      for (const row of body.rows) checkRow(row)
      if (problems.length) return showErrors(problems)
      const payload = new FormData(form)
      payload.set('rows', JSON.stringify(rows))
      budgetField('title').textContent = `${rows.length}行の保存内容を確認`
      dialog.querySelector('.secondary').onclick = () => dialog.close()
      budgetField('submit').onclick = () => {
        dialog.close()
        return save(payload)
      }
      dialog.showModal()
    }

    function latestLink() {
      const link = document.createElement('a')
      link.href = form.dataset.latest
      link.target = '_blank'
      link.rel = 'noopener'
      link.textContent = '別のタブで最新の状態を確認'
      notice.append(link)
    }

    // 同じ職員・領域・部署・年度の画面からだけ新しい版を取得する。
    async function compare(pending) {
      if (!beginRequest()) return
      message('最新の権限と登録内容を確認中です。', true)
      try {
        const response = await fetchSameOrigin(form.dataset.latest)
        if (!response.ok) throw Error()
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
        const fresh = doc.getElementById('budget-form')
        if (!fresh || fresh.dataset.actor !== form.dataset.actor || fresh.getAttribute('action') !== form.getAttribute('action') ||
          ['year', 'department_id'].some(name => fresh.elements[name].value !== form.elements[name].value)) throw Error()
        const token = fresh.elements.csrf.value
        for (const input of document.querySelectorAll('input[name=csrf]')) input.value = token
        if (pending) {
          pending.set('csrf', token)
          message('登録状況を確認し、未反映の場合のみ同じ内容で再送してください。')
          latestLink()
          button('同じ内容で再送', () => save(pending, true))
          return
        }
        const template = doc.getElementById('budget-template')
        let compatible = Boolean(add) === Boolean(doc.getElementById('budget-add')) &&
          budgetField('context').textContent === doc.getElementById('budget-context').textContent
        message('最新の登録内容と入力を比較してください。まだ保存されていません。')
        for (const row of body.rows) {
          const old = fields(row)
          const next = fields(makeRow(old, template))
          const line = document.createElement('p')
          line.textContent = `${row.sectionRowIndex + 1}行目　入力：${describe(row)} ／ 変更前：${current(old)} ／ 最新：${current(next)}`
          if (!config && old.action.value !== 'initial') {
            const id = f => JSON.parse(f.item.selectedOptions[0]?.dataset.ids ?? '{}')[f.type.value]
            if (id(old) !== id(next)) {
              compatible = false
              line.textContent += ' ／ 元の予算が取り消されたため、この入力は再適用できません。'
            }
          }
          notice.append(line)
          if (old.item.selectedOptions[0]?.dataset.mode !== next.item.selectedOptions[0]?.dataset.mode ||
            Object.keys(old).some(name => old[name].value !== next[name].value || old[name].disabled !== next[name].disabled ||
            old[name].selectedOptions?.[0]?.textContent !== next[name].selectedOptions?.[0]?.textContent || next[name].selectedOptions?.[0]?.disabled)) compatible = false
        }
        if (compatible) button('最新の状態で再編集', () => {
          const rows = [...body.rows].map(row => makeRow(fields(row), template))
          budgetField('template').replaceWith(template)
          budgetField('overview').replaceWith(doc.getElementById('budget-overview'))
          if (search.elements.kind) {
            search.elements.kind.replaceWith(doc.getElementById('budget-search').elements.kind)
            syncExport()
          }
          body.replaceChildren(...rows)
          numberRows()
          for (const name of ['revision', 'key']) form.elements[name].value = fresh.elements[name].value
          form.inert = false
          clear()
          fields(body.rows[0]).action.focus()
        })
        else notice.append('対象候補または権限が変わりました。必要な入力を控えてから最新の画面を開いてください。')
        latestLink()
        button('入力を破棄して再読込', () => location.replace(form.dataset.latest))
      } catch {
        message('同じ職員・年度・部署の編集権限を確認できません。入力を保持しています。')
        resume(pending)
      } finally {
        form.removeAttribute('aria-busy')
      }
    }

    function resume(pending) {
      const login = document.createElement('a')
      login.href = '/?page=login'
      login.target = '_blank'
      login.rel = 'noopener'
      login.textContent = '別のタブで同じ職員としてログイン'
      notice.append(login)
      button('権限と最新の状態を確認', () => compare(pending))
    }

    async function save(payload, retry = false) {
      if (!beginRequest()) return
      message(`${body.rows.length}行を保存中です。`, true)
      let response, data
      try {
        response = await fetchSameOrigin(form.action, { method: 'POST', body: payload, timeout: 30000 })
        data = await response.json()
      } catch {
        data = null
      } finally {
        form.removeAttribute('aria-busy')
      }
      if (response?.ok && data?.ok === true) {
        dirty = false
        history.replaceState({ ...history.state, budgetSaved: true }, '', form.dataset.latest)
        history.scrollRestoration = 'manual'
        location.reload()
        return
      }
      const denied = [401, 403].includes(response?.status)
      // 再送時、受付履歴の照合前に失敗しても初回は確定している可能性がある。
      const rejected = (response?.status === 409 && data?.reason === 'VERSION_CONFLICT') ||
        (response?.status === 422 && data?.field?.startsWith('rows.'))
      if (response?.status === 409 && data?.reason === 'IDEMPOTENCY_CONFLICT') {
        message('この受付番号は再利用できません。入力を保持しています。別のタブで登録状況を確認してください。')
        latestLink()
        return
      }
      if (response?.ok || !data?.message || data.reason === 'IDEMPOTENCY_IN_PROGRESS' ||
        (response.status >= 500 && data.reason !== 'DB_BUSY_RETRYABLE') || (retry && !rejected)) {
        message(`保存結果が不明です。入力を保持しています。登録状況を確認し、未反映の場合のみ同じ内容で再送してください。${data?.request ? `（障害識別子 ${data.request}）` : ''}`)
        latestLink()
        button('同じ内容で再送', () => save(payload, true))
        if (denied) resume(payload)
        return
      }
      form.elements.key.value = data.key
      const match = response.status === 422 && /^rows\.(\d+)\.(\w+)$/.exec(data.field)
      const cell = match && body.rows[match[1]] && fields(body.rows[match[1]])[match[2]]
      if (cell && !cell.disabled) {
        form.inert = false
        return showErrors([{ cell, text: data.message.replace(/^\d+行目：/, '') }])
      }
      message(`${data.message} 保存済み 0 件。未保存の ${body.rows.length} 行を保持しています。`)
      if (denied) return resume(null)
      if (response.status === 409) {
        button('最新の状態と比較', () => compare(null))
        latestLink()
        return
      }
      form.inert = false
      if (response.status === 503) button('再確認して保存', () => form.requestSubmit())
    }

    window.addEventListener('beforeunload', event => {
      if (dirty || form.getAttribute('aria-busy') === 'true') {
        event.preventDefault()
        event.returnValue = true
      }
    })
  }
})()
