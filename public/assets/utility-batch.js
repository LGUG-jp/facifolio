(() => {
  'use strict';

  const { byId, normalizeSearch, fetchSameOrigin } = window.FaciFolio

  const form = byId('utility-batch')
  if (form) setupBatch()

  function setupBatch() {
    const editor = byId('editor')
    const review = byId('review')
    const notice = byId('notice')
    const narrow = byId('narrow')
    const include = byId('include')
    const table = editor.querySelector('.batch-table')
    const head = table.querySelector('thead')
    const resize = new ResizeObserver(() => {
      table.classList.toggle('pin-head', head.offsetHeight < table.clientHeight / 2)
      table.style.setProperty('--head-height', head.offsetHeight + 'px')
      table.style.setProperty('--first-width', head.rows[0].cells[0].offsetWidth + 'px')
    })
    resize.observe(table)
    resize.observe(head)
    resize.observe(head.rows[0].cells[0])
    table.addEventListener('focusin', event => {
      if (event.target !== table) event.target.scrollIntoView({ block: 'nearest', inline: 'nearest' })
    })

    const columns = ['usage_state', 'usage_amount', 'amount_yen']
    const labels = ['使用量の状態', '使用量', '料金']
    const states = new Map(Array.from(byId('bulk').options, option => [option.value, option.textContent]))
    function readRow(tr) {
      const fields = Object.fromEntries(Array.from(tr.querySelectorAll('[data-field]'), input => [input.dataset.field, input]))
      return { tr, fields, title: tr.querySelector('a').textContent, date: tr.querySelector('[data-reading]'),
        select: tr.querySelector('input[type=checkbox]'), overwritten: false }
    }
    const rows = Array.from(editor.querySelectorAll('tbody tr'), readRow)
    const editable = row => !!row.select
    const selected = row => row.select?.checked
    const visible = row => !row.tr.hidden
    const entered = row => editable(row) && Object.values(row.fields).some(input => input.value !== '')
    const dirty = row => selected(row) || entered(row)
    let filter = ''
    let retry = null
    let busy = false
    let uncertain = false

    function message(text, state = 'alert') {
      byId('operation-error').hidden = true
      notice.className = state === 'info' ? 'ff-progress' : state
      notice.setAttribute('role', state === 'alert' ? 'alert' : 'status')
      notice.replaceChildren(text)
      notice.hidden = false
      if (state !== 'info') notice.focus()
    }

    // 貼り付け等の失敗で未保存の内訳や競合の解決操作を消さない。
    function operationError(text) {
      if (!retry) return message(text)
      const alert = byId('operation-error')
      alert.textContent = text
      alert.hidden = false
      alert.focus()
    }

    function button(parent, text, action) {
      const node = document.createElement('button')
      node.className = 'secondary'
      node.textContent = text
      node.onclick = () => { if (!busy && !uncertain) return action() }
      parent.append(' ', node)
      return node
    }

    const digits = value => value.toLocaleString('ja-JP')
    const group = value => String(value).replace(/^\d+/, integer => integer.replace(/\B(?=(\d{3})+$)/g, ','))
    function counts() {
      const picks = rows.filter(selected)
      const shown = picks.filter(visible).length
      const selection = `選択 ${digits(picks.length)}件（表示中 ${digits(shown)}件・非表示 ${digits(picks.length - shown)}件）`
      byId('selection-summary').textContent = selection
      byId('counts').textContent = `表示 ${digits(rows.filter(visible).length)} / ${digits(rows.length)}件　${selection}`
      include.disabled = shown === picks.length || !!retry
      if (include.disabled) include.checked = false
      byId('include-label').textContent = `非表示の選択 ${digits(picks.length - shown)}件も含める`
      const target = include.checked ? picks.length : shown
      byId('preview').textContent = retry ? `元の対象 ${digits(retry.length)}件を再確認` : `登録内容を確認（${digits(target)}件）`
    }
    include.onchange = counts

    async function display(matches, text = '') {
      const hiding = rows.filter(row => visible(row) && dirty(row) && !matches(row))
      if (hiding.length && !await confirmAction('絞り込みの確認', `選択または入力中の ${digits(hiding.length)}件が非表示になります。入力を残して絞り込みますか？`, '絞り込む')) {
        narrow.value = filter
        return
      }
      filter = narrow.value = text
      include.checked = false
      for (const row of rows) row.tr.hidden = !matches(row)
      counts()
    }
    let composing = false
    let filtering = false
    narrow.addEventListener('compositionstart', () => { composing = true })
    narrow.addEventListener('compositionend', event => {
      composing = false
      if (event.data === '') narrow.value = filter
      return narrow.oninput(event)
    })
    narrow.onkeydown = event => {
      if (event.key === 'Enter' && !composing && !event.isComposing && event.keyCode !== 229) event.preventDefault()
    }
    narrow.oninput = async event => {
      // 確定直後に同じ input が続いても、確認中の条件を巻き戻さない。
      if (composing || event.isComposing || filtering || narrow.value === filter) return
      const text = narrow.value
      const term = normalizeSearch(text.trim())
      filtering = true
      try {
        await display(row => !term || normalizeSearch(row.title).includes(term), text)
      } finally {
        filtering = false
      }
    }
    byId('show').onclick = () => display(() => true)
    byId('errors').onclick = () => display(row => !!row.error)
    for (const id of ['all', 'none']) byId(id).onclick = () => {
      for (const row of rows) if (visible(row) && editable(row)) row.select.checked = id === 'all'
      include.checked = false
      counts()
    }

    function dialog(title, detail, items, next, action) {
      byId('review-title').textContent = title
      byId('breakdown').textContent = detail
      byId('summary').replaceChildren(...items.map(text => {
        const li = document.createElement('li')
        li.textContent = text
        return li
      }))
      byId('proceed').textContent = next
      byId('proceed').onclick = () => {
        review.close()
        return action()
      }
      review.showModal()
    }
    byId('revise').onclick = () => review.close()

    function operate(action, run, except = null) {
      const list = rows.filter(row => row !== except && selected(row) && (visible(row) || include.checked))
      include.checked = false
      counts()
      if (!list.length) return operationError('対象の入力可能な行を選択してください。')
      const hidden = list.filter(row => !visible(row))
      if (!hidden.length) return run(list)
      dialog(`非表示の選択 ${digits(hidden.length)}件も含める`, `${action}の対象は合計 ${digits(list.length)}件です。`,
        list.map(row => (visible(row) ? '表示中：' : '非表示：') + row.title), `含めて${action}`, () => run(list))
    }

    function change(list, values, start, operation) {
      const overwrites = list.map((row, i) => values[i].some((value, j) => {
        const current = row.fields[columns[start + j]].value
        return current !== '' && current !== value
      }))
      const count = overwrites.filter(Boolean).length
      const apply = () => {
        byId('operation-error').hidden = true
        list.forEach((row, i) => {
          values[i].forEach((value, j) => {
            const field = row.fields[columns[start + j]]
            if (field.value !== value) {
              field.value = value
              corrected(row, field)
            }
          })
          if (overwrites[i]) row.overwritten = true
        })
        list.find(visible)?.fields[columns[start]].focus()
      }
      if (!count && operation === '適用') return apply()
      dialog(`${operation}先を確認`, `${digits(list.length)}件のうち既入力の上書き ${digits(count)}件。空欄は消去します。`,
        list.map((row, i) => row.title + '：' + values[i].map((value, j) =>
          labels[start + j] + ' ' + (!value ? '空欄' : start + j === 0 ? states.get(value) : group(value))).join(' ／ ')),
        count ? `上書きして${operation}` : operation, apply)
    }
    byId('apply').onclick = () => {
      const state = byId('bulk').value
      if (!state) return operationError('一括設定する状態を選んでください。')
      operate('適用', list => change(list, list.map(() => [state]), 0, '適用'))
    }

    function paste(event, row, start) {
      const text = event.clipboardData.getData('text/plain')
      if (start && !/[\t\r\n]/.test(text)) return
      event.preventDefault()
      const lines = text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n')
      const shown = rows.filter(visible)
      const offset = shown.indexOf(row)
      const list = shown.slice(offset, offset + lines.length)
      const values = []
      for (const [i, line] of lines.entries()) {
        const cells = line.split('\t').map(cell => cell.trim())
        const at = `貼り付け ${i + 1}行目：`
        if (!list[i]?.select) return operationError(at + '参照行または表の範囲外です。')
        if (cells.length > columns.length - start) return operationError(at + `${columns.length - start + 1}列目が料金欄を超えています。`)
        if (start === 0 && cells[0]) {
          const match = [...states].find(([code, label]) => code && (cells[0] === label || cells[0] === code))
          if (!match) return operationError(at + '使用量の状態は実測・使用量不明・請求なしのいずれかです。')
          cells[0] = match[0]
        }
        values.push(cells)
      }
      change(list, values, start, '貼り付け')
    }

    rows.filter(editable).forEach(bind)
    function bind(row) {
      const { tr, fields } = row
      row.select.onchange = counts
      const input = event => {
        if (event.isComposing) return
        byId('operation-error').hidden = true
        corrected(row, event.target)
      }
      tr.oninput = input
      tr.addEventListener('compositionend', input)
      tr.querySelector('button').onclick = () => {
        const values = columns.map(name => fields[name].value)
        operate('複製', list => change(list, list.map(() => values), 0, '複製'), row)
      }
      const evidence = tr.querySelector('[data-evidence]')
      if (evidence) fields.source.onchange = () => { evidence.hidden = fields.source.value !== 'confirmed' }
      columns.forEach((name, index) => {
        fields[name].onpaste = event => paste(event, row, index)
        if (index) fields[name].onkeydown = event => {
          if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229) return
          event.preventDefault()
          const list = rows.filter(item => editable(item) && visible(item))
          list[list.indexOf(row) + (event.shiftKey ? -1 : 1)]?.fields[name].focus()
        }
      })
    }

    function record({ tr, date, fields }) {
      const data = tr.dataset
      const item = { contract_key: data.contractKey, facility_id: data.facilityId, facility_version: data.facilityVersion,
        reading_date: date.textContent, version: data.version, estimate_revision: data.estimateRevision,
        source: fields.source?.value ?? 'historical' }
      for (const name of columns) item[name] = fields[name].value.trim()
      if (item.source === 'confirmed') {
        item.grant_revision = data.grant
        for (const name of ['confirmation_reference', 'department_name_at_event', 'type_name_at_event']) {
          if (fields[name]) item[name] = fields[name].value
        }
      }
      return item
    }

    function history(row, item) {
      const snapshot = row.tr.querySelector('[data-snapshot]').textContent
      if (item.source === 'estimated') return '最古の履歴から推定 ／ ' + row.tr.querySelector('[data-estimate]').textContent
      if (item.source === 'confirmed') return `${snapshot} ／ 原資料確認：${item.confirmation_reference}` +
        (item.department_name_at_event ? ' ／ 所管：' + item.department_name_at_event : '') +
        (item.type_name_at_event ? ' ／ 種別：' + item.type_name_at_event : '')
      return (item.source === 'unknown' ? '当時情報不明：' : '当時の履歴：') + snapshot
    }

    function amounts(item) {
      const { usage_amount: usage, amount_yen: charge } = item
      return [states.get(item.usage_state), usage == null || usage === '' ? '—' : group(usage) + ' ' + form.dataset.unit,
        charge == null || charge === '' ? (item.usage_state === 'no_bill' ? '—' : '未入力') : group(charge) + ' 円']
    }

    function preview(list, body) {
      const shown = list.filter(visible).length
      const picks = rows.filter(selected)
      const selectedShown = picks.filter(visible).length
      const records = list.map(record)
      const results = [...states].filter(([key]) => key).map(([key, label]) =>
        `${label} ${records.filter(item => item.usage_state === key).length}件`)
      const detail = `選択：表示中 ${digits(selectedShown)}件・非表示 ${digits(picks.length - selectedShown)}件。保存：表示中 ${shown}件・非表示 ${list.length - shown}件。` +
        `対象外の入力・選択 ${digits(rows.filter(dirty).length - list.length)}件。未入力 ${digits(rows.filter(row => editable(row) && !entered(row)).length)}件。` +
        `入力の上書き ${list.filter(row => row.overwritten).length}件。${results.join(' ／ ')}。登録後は検針日と明細を変更できません。`
      byId('preview').focus({ preventScroll: true })
      dialog(`登録対象 ${list.length}件`, detail, list.map((row, i) => [visible(row) ? '表示中' : '非表示', row.title,
        row.date.textContent, ...amounts(records[i]), history(row, records[i])].join(' ／ ')), '登録を確定', () => {
        body.set('action', 'save')
        return request(list, body)
      })
    }

    // 再確認までは前回のエラー行を絞り込めるようにする。
    function corrected(row, field) {
      if (!row.validation || (field !== row.error && !(field === row.fields.source && row.error.closest('[data-evidence]')))) return
      if (field === row.error && field.value === row.errorValue) return
      row.error.removeAttribute('aria-invalid')
      row.error.removeAttribute('aria-describedby')
      row.inline.remove()
      row.validation = false
      row.detail.textContent = '入力変更済み。再確認してください。'
    }

    function clearErrors() {
      byId('operation-error').hidden = true
      for (const row of rows) if (row.error) {
        row.error.removeAttribute('aria-invalid')
        row.error.removeAttribute('aria-describedby')
        row.inline.remove()
        row.error = null
        row.errorValue = undefined
        row.validation = false
        row.detail = row.inline = null
      }
      byId('errors').hidden = true
    }

    function recovery(list) {
      retry = list.length ? list : null
      for (const row of rows) if (editable(row)) row.select.disabled = !!retry
      byId('all').disabled = byId('none').disabled = !!retry
      byId('reset-targets').hidden = !retry
      counts()
    }

    // 再認証と台帳の競合解決は同じ対象月・種別・職員の最新画面からだけ再開する。
    async function freshPage() {
      const response = await fetchSameOrigin(byId('latest').href)
      if (response.status === 401) return null
      if (!response.ok) throw Error()
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html')
      const fresh = doc.getElementById('utility-batch')
      if (!fresh || fresh.dataset.actor !== form.dataset.actor || fresh.getAttribute('action') !== form.getAttribute('action')
        || ['department_id', 'billing_ym', 'utility_type', 'revision'].some(name => fresh.elements[name].value !== form.elements[name].value)) throw Error()
      return fresh
    }

    function reauthenticate(pending, resumeAt = byId('preview')) {
      byId('reauth').hidden = false
      const status = byId('resume-status')
      status.textContent = ''
      byId('resume').onclick = async () => {
        if (busy) return
        busy = true
        try {
          const fresh = await freshPage()
          if (!fresh) {
            status.textContent = '別のタブで同じ職員としてログインしてください。'
            return
          }
          // 元の画面からも新しいセッションをログアウトできるようにする。
          const token = fresh.elements.csrf.value
          form.elements.csrf.value = token
          document.querySelector('header form.account').elements.csrf.value = token
          if (pending) pending.set('csrf', token)
          else form.elements.key.value = fresh.elements.key.value
          byId('reauth').hidden = true
          if (pending) notice.focus()
          else resumeAt.focus()
        } catch {
          status.textContent = '同じ職員と登録先の権限を確認できません。入力は保持しています。'
        } finally {
          busy = false
        }
      }
    }

    async function compare(row, parent, trigger) {
      busy = editor.inert = true
      let fresh
      try {
        const page = await freshPage()
        if (!page) {
          reauthenticate(null, trigger)
          byId('resume-status').textContent = 'セッションが切れました。再ログイン後にもう一度比較してください。'
          byId('reauth').querySelector('a').focus()
          return
        }
        const tr = page.ownerDocument.querySelector(`tr[data-contract-key="${row.tr.dataset.contractKey}"]`)
        if (!tr || tr.dataset.facilityId !== row.tr.dataset.facilityId) throw Error()
        fresh = readRow(tr)
      } catch {
        trigger.textContent = '最新の登録先を取得できません。再確認'
        return
      } finally {
        busy = editor.inert = false
      }
      const describe = item => `${item.title}（台帳版 ${item.tr.dataset.facilityVersion}）／ ${item.date.textContent} ／ ` +
        item.tr.querySelector('[data-snapshot]').textContent + ' ' + (item.tr.querySelector('[data-estimate]')?.textContent ?? '')
      const original = record(row)
      dialog('登録先と検針日当時の情報を比較', '使用量と料金は残ります。当時情報が不足している場合は、根拠を選び直してください。',
        ['入力時：' + describe(row), '入力した根拠：' + history(row, original), '最新：' + describe(fresh)], '最新の登録先を採用', () => {
          for (const name of columns) fresh.fields[name].value = row.fields[name].value
          fresh.select.checked = row.select.checked
          fresh.select.disabled = row.select.disabled
          fresh.overwritten = row.overwritten
          parent.textContent = `最新の登録先を採用しました。変更前：${history(row, original)}`
          row.tr.replaceWith(fresh.tr)
          Object.assign(row, fresh, { error: null, inline: null, detail: null, validation: false })
          bind(row)
          counts()
          const field = row.fields.source ?? row.fields.usage_state
          field.focus()
        })
    }

    function failed(list, data, status) {
      if (data.key) form.elements.key.value = data.key
      recovery(list)
      const match = /^row_(\d+)_(.+)$/.exec(data.field)
      const errors = data.latest?.errors ?? (match ? [{ ...data, line: Number(match[1]), field: match[2] }] : [])
      const conflicts = errors.length ? errors.filter(error => /CONFLICT|DUPLICATE/.test(error.reason)).length : status === 409 ? list.length : 0
      const affected = errors.length || (conflicts || list.length)
      message(`確認時の内訳：保存済み 0件 ／ 競合 ${conflicts}件 ／ エラー ${affected - conflicts}件 ／ その他の未保存 ${list.length - affected}件。` +
        (errors.length ? '' : data.message) + (data.request ? `（障害識別子 ${data.request}）` : '') + ' 入力を残しています。修正後に全対象を再確認してください。')
      for (const error of errors) {
        const row = list[error.line - 1]
        const field = row.fields[error.field] ?? (error.field === 'reading_date' ? row.date : row.tr.querySelector('a'))
        const name = labels[columns.indexOf(error.field)] ?? ({
          reading_date: '検針日', source: '根拠', confirmation_reference: '参照番号',
          department_name_at_event: '当時の所管', type_name_at_event: '当時の種別',
        })[error.field] ?? '契約'
        field.id = 'field-' + row.tr.dataset.contractKey + '-' + error.field
        const inline = document.createElement('p')
        inline.className = 'invalid'
        inline.id = 'error-' + row.tr.dataset.contractKey
        row.validation = !/CONFLICT|DUPLICATE/.test(error.reason)
        inline.textContent = (row.validation ? 'エラー：' : '要確認：') + error.message
        field.after(inline)
        field.setAttribute('aria-invalid', 'true')
        field.setAttribute('aria-describedby', inline.id)
        row.error = field
        row.errorValue = field.value
        row.inline = inline
        const p = document.createElement('p')
        notice.append(p)
        const link = document.createElement('a')
        link.href = '#' + field.id
        link.textContent = `${error.line}行目 ${name}（${row.title}）`
        link.onclick = event => {
          event.preventDefault()
          if (busy || uncertain) return
          row.tr.hidden = false
          counts()
          const target = field.closest('[hidden]') ? row.fields.source : field
          target.focus()
        }
        row.detail = document.createElement('span')
        row.detail.textContent = error.message
        p.append(link, '：', row.detail)
        const latest = error.latest
        if (error.field === 'reading_date' && latest?.reading_date && latest.estimate_revision === row.tr.dataset.estimateRevision) {
          p.append(` 入力時 ${row.date.textContent}（版 ${row.tr.dataset.version}）／ 最新 ${latest.reading_date}（版 ${latest.version}）`)
          const adopt = button(p, '最新の検針日と版を採用', () => {
            row.date.textContent = latest.reading_date
            row.tr.dataset.version = String(latest.version)
            field.removeAttribute('aria-invalid')
            field.removeAttribute('aria-describedby')
            inline.remove()
            row.detail.textContent = '最新の検針日と版を採用しました。入力内容を再確認してください。'
            adopt.disabled = true
          })
        } else if (error.reason === 'VERSION_CONFLICT') {
          const trigger = button(p, '最新の台帳・当時情報と比較', () => compare(row, p, trigger))
        } else if (/CONFLICT|DUPLICATE/.test(error.reason)) {
          p.append(' 別のタブで最新値を確認してください。')
          const exclude = button(p, '入力を残して対象から外す', async () => {
            if (!await confirmAction('再確認の対象を変更', `${row.title} を再確認の対象から外しますか？`, '対象から外す')) return
            row.select.checked = false
            recovery(retry.filter(item => item !== row))
            exclude.disabled = true
          })
        }
      }
      byId('errors').hidden = !errors.length
    }

    byId('reset-targets').onclick = async () => {
      if (!await confirmAction('再確認の対象を変更', '元の対象をまとめて再確認するのをやめ、選択を変更しますか？ 入力は残ります。', '選択を変更する')) return
      recovery([])
      clearErrors()
      notice.hidden = true
      byId('show').focus()
    }

    function saved(list, data) {
      form.elements.key.value = data.key
      for (const row of list) {
        const item = record(row)
        const cells = row.tr.cells
        cells[0].textContent = '登録済み'
        amounts(item).forEach((value, i) => { cells[i + 3].textContent = value })
        cells[6].textContent = history(row, item)
        cells[7].textContent = '参照のみ'
        row.select = null
        row.fields = {}
      }
      recovery([])
      const remaining = rows.filter(dirty)
      message(`保存済み ${data.saved}件。未保存の入力・選択 ${digits(remaining.length)}件。`, 'success')
      if (remaining.length) button(notice, '残りを再表示', () => display(dirty))
    }

    async function request(list, body) {
      if (busy) return
      busy = true
      editor.inert = true
      editor.setAttribute('aria-busy', 'true')
      const saving = body.get('action') === 'save'
      byId('reauth').hidden = true
      message(`対象 ${list.length}件を${saving ? '登録中' : '確認中'}です。`, 'info')
      let response, data
      try {
        response = await fetchSameOrigin(form.action, { method: 'POST', body, timeout: 30000 })
        data = await response.json()
      } catch {
        data = null
      } finally {
        busy = false
        editor.removeAttribute('aria-busy')
      }
      const denied = response?.status === 401 || response?.status === 403
      const keyConflict = response?.status === 409 && data?.reason === 'IDEMPOTENCY_CONFLICT'
      const unknown = saving && (keyConflict || data?.reason === 'IDEMPOTENCY_IN_PROGRESS' ||
        (response?.status >= 500 && data?.reason !== 'DB_BUSY_RETRYABLE') || (uncertain && !data?.latest?.unsaved))
      if (!data || (response.ok ? data[saving ? 'saved' : 'checked'] !== list.length : !data.message || unknown)) {
        uncertain = saving
        editor.inert = uncertain
        if (saving) {
          message(keyConflict
            ? 'この受付番号は再利用できません。入力を保持しています。別のタブで登録状況を確認してください。'
            : (data?.message ?? '') + '保存結果がわかりません。入力を保持しています。別のタブで登録状況を確認し、未反映の場合のみ同じ内容で再送してください。')
          for (const row of list) {
            const p = document.createElement('p')
            const item = record(row)
            p.textContent = [row.title, item.reading_date, ...amounts(item), history(row, item)].join(' ／ ')
            notice.append(p)
          }
          if (keyConflict) return
          const resend = document.createElement('button')
          resend.textContent = '同じ内容で再送'
          resend.onclick = () => request(list, body)
          notice.append(resend)
          if (denied) reauthenticate(body)
        } else {
          recovery(list)
          message('確認結果を取得できません。保存はしていません。対象を再確認してください。')
        }
        return
      }
      uncertain = editor.inert = false
      notice.hidden = true
      if (!response.ok) {
        failed(list, data, response.status)
        if (denied) reauthenticate(null)
      } else if (saving) saved(list, data)
      else preview(list, body)
    }

    function check(list) {
      if (list.length > 50) return message('一度に確認できるのは 50 件までです。')
      clearErrors()
      const body = new FormData(form)
      body.set('action', 'preview')
      body.set('rows', JSON.stringify(list.map(record)))
      return request(list, body)
    }
    byId('preview').onclick = () => {
      if (!retry) return operate('確認', check)
      display(() => true)
      return check(retry)
    }
    window.addEventListener('beforeunload', event => {
      if (busy || uncertain || rows.some(dirty)) {
        event.preventDefault()
        event.returnValue = true
      }
    })
    counts()
  }
})()
