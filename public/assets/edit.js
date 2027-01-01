(() => {
  'use strict';

  const { fetchSameOrigin, addErrorDescription, removeErrorDescription, validationExplanation } = window.FaciFolio

  // 保存結果を受け取るまでは入力を画面に残す。自動再送や端末への永続保存はしない。
  const pendingSaves = new WeakMap()
  if (document.querySelector('.ledger-form')) {
    // エラー応答で body が入れ替わるため、現在のフォームを参照する。
    document.addEventListener('input', event => {
      if (event.target.id === 'department_id' && document.querySelector('#department-change')) return
      const status = event.target.closest('.ledger-form')?.querySelector('.unsaved')
      if (status) status.hidden = false
    })
    document.addEventListener('click', event => {
      const link = event.target.closest('.ledger-form .discard a')
      if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        link.closest('form').dataset.discard = 'true'
      }
    })
    window.addEventListener('beforeunload', event => {
      // 権限失効時は入力控えのみ、読取不能時は再送フォームだけが残る。
      const form = document.querySelector('main form.fields')
      if (form?.dataset.saved || form?.dataset.discard) return
      if (pendingSaves.has(form) || document.querySelector('.unsaved:not([hidden]), [data-retained-input]')) {
        event.preventDefault()
        event.returnValue = true
      }
    })
  }
  const billing = document.querySelector('form[data-billing]')
  if (billing) {
    const warn = event => {
      if (billing.dataset.saved || billing.dataset.discard) return
      event.preventDefault()
      event.returnValue = true
    }
    billing.addEventListener('input', () => window.addEventListener('beforeunload', warn), { once: true })
  }

  // 検針日の変更で当時の所管・種別や選べる根拠が変わる。金額・使用量は置き換えない。
  async function refreshBillingHistory(form, alert) {
    let fresh
    try {
      const result = await fetchSameOrigin(location.href, {
        cache: 'no-store',
      })
      if (result.ok) fresh = new DOMParser().parseFromString(await result.text(), 'text/html').querySelector('form[data-billing]')
    } catch (error) {
      if (!(error instanceof TypeError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
    }
    if (!fresh || fresh.elements.contract_key.value !== form.elements.contract_key.value
      || fresh.elements.billing_ym.value !== form.elements.billing_ym.value) {
      alert.append(' 最新の入力欄を取得できません。入力を控えて登録状況と権限を確認してください。')
      alert.focus()
      return false
    }
    const history = form.querySelector('[data-history]')
    const updated = fresh.querySelector('[data-history]')
    for (const field of history.querySelectorAll('input[type="text"]')) {
      if (!field.value) continue
      const target = fresh.elements.namedItem(field.name)
      if (target) target.value = field.value
      else alert.append(` 入力していた${field.labels[0].textContent}：${field.value}`)
    }
    history.replaceWith(updated)
    form.closest('section').querySelector('[data-reading]').textContent = form.elements.reading_date.value
    alert.append(` 適用する検針日：${form.elements.reading_date.value}。当時情報を確認してください。`)
    return true
  }

  // 再送時の障害や受付照合前の拒否では初回の成否は分からない。元の入力と確認先を保つ。
  async function keepUnknownSave(response, form, button, inlineSave) {
    const reason = response.headers.get('X-FaciFolio-Error')
    const retryable = response.status >= 500
    let cause = {
      401: 'セッションが切れました。再度ログインしてください。',
      403: '操作する権限がありません。',
      404: '対象が見つかりません。',
    }[response.status]
    if (reason === 'IDEMPOTENCY_CONFLICT') cause = 'この受付番号は再利用できません。'
    if (inlineSave && reason === 'DELETED_CONFLICT') cause = '台帳が廃止されました。'
    // 光熱費の確認資格は受付照合前に検査される。検針日や当時情報の競合は通常の再編集へ戻す。
    if (inlineSave && reason === 'VERSION_CONFLICT' && (await response.clone().json()).field === 'grant_revision') {
      cause = '原資料確認資格が変わりました。'
    }
    if (!retryable && !cause) return false
    const warning = inlineSave ? form.querySelector('.alert') : document.querySelector('#unknown')
    if (retryable) {
      const message = document.createElement('p')
      message.dataset.retryFailure = ''
      message.textContent = reason === 'DB_BUSY_RETRYABLE'
        ? 'ほかの処理が続いているため再送できませんでした。' : '再送できませんでした。'
      if (response.status === 500 && reason) {
        const id = inlineSave ? (await response.json()).request
          : new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('main p code')?.textContent
        if (id) message.textContent += ' 障害識別子 ' + id
      }
      warning.querySelector('[data-retry-failure]')?.remove()
      warning.prepend(message)
      button.textContent = '同じ内容で再送'
      button.disabled = false
    } else {
      const link = warning.querySelector('a')
      warning.replaceChildren('初回の保存結果がわかりません。', cause, '一覧や履歴で確認してください。')
      if (link) warning.append(' ', link)
      if (response.status === 401) {
        const login = document.createElement('a')
        login.href = '/?page=login'
        login.textContent = 'ログインへ'
        login.target = '_blank'
        login.rel = 'noopener'
        warning.append(' ', login)
      }
      button.textContent = '再送できません'
    }
    form.removeAttribute('aria-busy')
    warning.focus()
    return true
  }

  function attachmentError(field, message) {
    const form = field.form
    const alert = form.querySelector('.alert')
    const detail = document.createElement('small')
    detail.className = 'invalid'
    detail.id = `error-${field.id}`
    detail.textContent = message
    field.after(detail)
    addErrorDescription(field, detail.id)
    const link = document.createElement('a')
    link.href = '#' + field.id
    const id = form.elements.attachment_id?.value
    link.textContent = (id ? `添付 ID ${id}・` : '') + field.labels[0].firstChild.textContent.split('（')[0]
    alert.replaceChildren('入力エラー：', link, ' ', message)
    alert.hidden = false
    alert.focus()
  }

  function clearAttachmentError(form) {
    const detail = form.querySelector('.field .invalid')
    if (!detail) return
    const field = detail.previousElementSibling
    detail.remove()
    removeErrorDescription(field, detail.id)
    form.querySelector('.alert').hidden = true
  }

  document.addEventListener('invalid', event => {
    const field = event.target
    if (!field.form?.hasAttribute('data-attachment')) return
    event.preventDefault()
    clearAttachmentError(field.form)
    attachmentError(field, validationExplanation(field))
  }, true)
  document.addEventListener('input', event => {
    const form = event.target.form
    if (form?.hasAttribute('data-attachment')) clearAttachmentError(form)
  })

  document.addEventListener('submit', async event => {
    const form = event.target
    const csv = form.matches('form[action="/?page=park-csv"], form[action="/?page=facility-csv"], form[action^="/?page=history-import&"]')
    const attachment = form.hasAttribute('data-attachment')
    const inlineSave = attachment || form.hasAttribute('data-utility')
    if (csv) {
      if (event.defaultPrevented) return
      if (form.getAttribute('aria-busy') === 'true') return event.preventDefault()
      if ((event.submitter?.value || form.elements.namedItem('action')?.value) !== 'save') {
        if (pendingSaves.has(form)) event.preventDefault()
        return
      }
    } else if (!inlineSave && !form.matches('form[action="/?page=facility-new"], form[action="/?page=facility-edit"], form[action="/?page=edit"], form[action="/?page=equipment"], form[action="/?page=fields"], form[action="/?page=new"]')) return
    event.preventDefault()
    const button = event.submitter ?? form.querySelector('button')
    if (!button || button.disabled) return
    if (inlineSave) {
      // 別の保存が未確定なら、確認画面を開く前に再送先へ戻す。
      const pending = [...document.querySelectorAll('form[data-utility], form[data-attachment]')].find(other => other !== form && pendingSaves.has(other))
      if (pending) {
        const details = attachment && pending.closest('details')
        if (details) details.open = true
        pending.querySelector('.alert:not([hidden])')?.focus()
        return
      }
    }
    const retryAttachment = attachment && pendingSaves.has(form)
    if (attachment && !retryAttachment) clearAttachmentError(form)
    if (attachment && ['delete', 'restore'].includes(form.elements.action.value) && !retryAttachment) {
      const dialog = document.querySelector('#media-confirm')
      const reason = form.elements.reason?.value
      dialog.querySelector('#media-target').textContent = [
        document.querySelector('#media-park').textContent,
        form.closest('.media-item').querySelector('h3').textContent,
        reason && `削除理由：${reason}`,
      ].filter(Boolean).join('\n')
      // close は遅れて届くので、Esc 直後に開き直した別の確認と混同しない。
      const confirmation = dialog.querySelector('form')
      const confirmed = await new Promise(resolve => {
        dialog.oncancel = () => resolve(false)
        confirmation.onsubmit = event => resolve(event.submitter?.value === 'confirm')
        dialog.showModal()
      })
      dialog.oncancel = confirmation.onsubmit = null
      if (!confirmed) return
    }
    // CSV の操作ボタンも name="action" のため、フォームの属性から送信先を読む。
    const destination = new URL(form.getAttribute('action'), document.baseURI)
    const page = destination.searchParams.get('page')
    const body = pendingSaves.get(form) ?? (attachment ? new FormData(form) : new URLSearchParams(new FormData(form, event.submitter)))
    if (attachment && body.has('file') && !retryAttachment) {
      const field = form.elements.file
      const limit = Number((form.elements.attachment_kind?.selectedOptions[0] ?? field).dataset.limit)
      if (body.get('file').size > limit) {
        attachmentError(field, `ファイルは ${limit.toLocaleString('ja-JP')} バイト以下にしてください。`)
        return
      }
    }
    const retrying = !attachment && pendingSaves.has(form)
    pendingSaves.set(form, body)
    if (inlineSave && !attachment) form.dataset.savePending = 'true'
    form.setAttribute('aria-busy', 'true')
    for (const control of form.elements) {
      if (control.type === 'text') control.readOnly = true
      else control.disabled = true
    }
    const caption = retrying && inlineSave ? form.dataset.saveCaption : button.textContent
    button.textContent = '保存中…'
    let reply
    try {
      const response = await fetchSameOrigin(destination, {
        method: 'POST', body,
        headers: { 'X-FaciFolio-Save': page }, timeout: attachment ? 120000 : 15000,
      })
      if (retrying && !response.ok && await keepUnknownSave(response, form, button, inlineSave)) return
      const detail = response.headers.get('X-FaciFolio-Detail')
      const continuing = page === 'equipment' && body.get('continue') === '1'
      const prefix = inlineSave ? `/?page=${page}&` : continuing ? '/?page=equipment&mode=new&' : page.startsWith('facility-') ? '/?page=facilities&' : '/?page=parks&'
      if (response.status === 204 && detail?.startsWith(prefix)) {
        form.dataset.saved = 'true'
        if (inlineSave) {
          // フラグメントだけ変わる場合も候補と版を再取得する。
          history.replaceState(null, '', detail)
          location.reload()
        } else {
          location.replace(continuing || detail.includes('#') ? detail : detail + '#detail')
        }
        return
      }
      const rejected = attachment && response.status === 413
      if (rejected || (inlineSave && response.headers.has('X-FaciFolio-Error'))) {
        const failure = rejected ? { field: 'file', message: 'サーバーの受信上限を超えました。小さいファイルに変更してください。' } : await response.json()
        form.removeAttribute('aria-busy')
        const alert = form.querySelector('.alert')
        // 再送の失敗では初回の成否は分からない。原本と受付番号を固定したまま一覧へ案内する。
        if (retryAttachment) {
          alert.replaceChildren(document.querySelector('#attachments-unknown').content.cloneNode(true))
          if (response.status >= 500) {
            button.disabled = false
            button.textContent = caption
            alert.append(' 再送に失敗しました。', failure.message)
            if (response.status === 500) alert.append(` 識別子：${failure.request}`)
          } else {
            const reason = rejected || response.status === 422 ? '再送した内容を受け付けられませんでした。' : failure.message
            alert.querySelector('[data-save-unknown]').replaceChildren(
              '初回の保存結果がわかりません。再送できません。', reason, ' ', alert.querySelector('a'))
            button.textContent = '再送できません'
          }
          alert.focus()
          return
        }
        pendingSaves.delete(form)
        delete form.dataset.savePending
        for (const control of form.elements) {
          control.disabled = false
          control.readOnly = false
          // 前回の応答への参照だけを外し、ファイル上限などの説明は残す。
          if (alert.id && control.getAttribute('aria-describedby')?.split(/\s+/).includes(alert.id)) {
            removeErrorDescription(control, alert.id)
          }
        }
        button.textContent = caption
        alert.hidden = false
        alert.id = `error-${body.get('action')}-${body.get('contract_key') || body.get('attachment_id') || 'new'}`
        alert.textContent = failure.message
        if (response.status === 422 || response.status === 409) form.elements.key.value = failure.key
        if (attachment && failure.reason === 'VERSION_CONFLICT') {
          button.disabled = true
          if (failure.latest?.target_version) {
            const { target_version: version, label } = failure.latest
            alert.append(` 最新：${label}（第${version}版）／ 入力時：第${body.get('target_version')}版。`)
            const revise = document.createElement('button')
            revise.type = 'button'
            revise.textContent = '最新の添付先を確認して再編集'
            revise.onclick = () => {
              document.querySelector('#media-subject').textContent = label
              form.elements.target_version.value = version
              button.disabled = false
              revise.remove()
              ;(form.elements.file ?? form.elements.reason ?? button).focus()
            }
            alert.append(revise)
          } else if (failure.latest) {
            const { version, deleted, filename } = failure.latest
            alert.append(` 最新：${filename}（操作版 ${version}、${deleted ? '削除済み' : '登録済み'}）／ 入力時：操作版 ${body.get('version')}。`)
            if (!deleted && body.get('action') === 'replace') {
              alert.append(` 差替え予定：${body.get('file').name}。`)
              const revise = document.createElement('button')
              revise.type = 'button'
              revise.textContent = '最新の原本を確認して再編集'
              revise.onclick = () => {
                form.elements.version.value = version
                button.disabled = false
                revise.remove()
                form.elements.file.focus()
              }
              alert.append(revise)
            }
          }
          const latest = document.createElement('a')
          latest.href = location.href
          latest.target = '_blank'
          latest.rel = 'noopener'
          latest.textContent = '別のタブで最新の内容を確認'
          alert.append(latest)
        } else if (failure.reason === 'VERSION_CONFLICT') {
          if (failure.latest) alert.append(` 最新：${failure.latest.reading_date} ／ 入力：${body.get('reading_date')} `)
          const revise = document.createElement('button')
          revise.type = 'button'
          revise.textContent = '最新値を確認して再編集'
          button.disabled = true
          revise.onclick = async () => {
            if (form === billing) {
              revise.disabled = true
              if (!await refreshBillingHistory(form, alert)) {
                revise.disabled = false
                return
              }
              const source = form.querySelector('input[name="source"][type="radio"]')
              ;(source ?? form.elements.usage_state).focus()
            } else {
              form.elements.version.value = failure.latest.version
              form.elements.reading_date.focus()
            }
            button.disabled = false
            revise.remove()
          }
          if (!failure.latest?.recorded) alert.append(revise)
        }
        const alreadyRecorded = page === 'utility' && failure.reason === 'BUSINESS_DUPLICATE'
        if (alreadyRecorded || (page === 'utility' && failure.reason === 'DELETED_CONFLICT')) button.disabled = true
        if (alreadyRecorded || response.status === 409 || response.status >= 500) {
          const reload = document.createElement('a')
          // 添付はフラグメント移動ではなく、共通の離脱確認を経て同じ一覧を再取得する。
          reload.href = attachment ? location.pathname + location.search : location.href
          reload.textContent = '入力を破棄して最新値を再読込'
          if (!attachment) {
            reload.onclick = event => {
              event.preventDefault()
              if (form === billing) form.dataset.discard = 'true'
              location.reload()
            }
          }
          alert.append(' ', reload)
        }
        if (response.status === 500) alert.append(` 識別子：${failure.request}`)
        const field = form.elements.namedItem(failure.field)
        if (field?.id) {
          if (attachment && (rejected || response.status === 422)) {
            attachmentError(field, failure.message)
            return
          }
          addErrorDescription(field, alert.id)
          const link = document.createElement('a')
          link.href = '#' + field.id
          link.textContent = '入力欄へ'
          alert.append(' ', link)
        }
        alert.focus()
        return
      }
      if ((csv && response.ok) || response.headers.has('X-FaciFolio-Error')) {
        reply = new DOMParser().parseFromString(await response.text(), 'text/html')
      }
    } catch (error) {
      if (!(error instanceof TypeError) && !(inlineSave && error instanceof SyntaxError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
    }
    form.removeAttribute('aria-busy')
    const outcome = reply?.querySelector(csv ? '#csv-saved, main .alert:not([hidden])' : 'main .alert:not([hidden])')
    if (outcome) {
      document.title = reply.title
      document.body.replaceWith(reply.body)
      document.dispatchEvent(new Event('facifolio:form'))
      outcome.focus()
      return
    }
    if (inlineSave) {
      const alert = form.querySelector('.alert')
      alert.replaceChildren(document.querySelector(`#${page}-unknown`).content.cloneNode(true))
      alert.hidden = false
      alert.focus()
      // 光熱費の再送で入力エラーが確定したら、訂正後の操作名も元に戻す。
      if (!attachment && !retrying) form.dataset.saveCaption = caption
      button.textContent = '同じ内容で再送'
      button.disabled = false
      return
    }
    const warning = document.querySelector('#unknown')
    if (warning) {
      if (page === 'facility-new') {
        const list = warning.querySelector('a')
        const url = new URL(list.href)
        url.searchParams.set('department_id', body.get('department_id'))
        list.href = url
      }
      // 直前の競合通知は「未保存」と断定しているため、結果不明の案内と併記しない。
      for (const previous of document.querySelectorAll('main > .alert:not(#unknown), .comparison, .comparison + p, form[action="/?page=facility-edit"] .choice, form[action="/?page=edit"] .choice')) {
        previous.hidden = true
      }
      if (!warning.querySelector('dl')) {
        const values = document.createElement('dl')
        for (const select of form.querySelectorAll('select')) {
          if (select.closest('[hidden]')) continue
          const label = document.createElement('dt')
          label.textContent = select.labels[0].firstChild.textContent
          const selected = document.createElement('dd')
          selected.textContent = select.selectedOptions[0]?.textContent ?? ''
          values.append(label, selected)
        }
        if (values.childElementCount) warning.append(values)
      }
      for (const notice of document.querySelectorAll('.ledger-form .unsaved, .ledger-form .choice:has(#reviewed)')) {
        notice.hidden = true
      }
      warning.hidden = false
      warning.focus()
    } else {
      document.querySelector('main .alert').textContent = '保存結果がわかりません。一覧で確認してください。'
    }
    button.textContent = '同じ内容で再送'
    button.disabled = false
  })

  // 確認処理が使えるまでは、通常の POST で削除・復元を確定させない。
  if (document.querySelector('#media-confirm')?.showModal) {
    document.querySelector('#media-unavailable').hidden = true
    for (const button of document.querySelectorAll('form[data-attachment] button[aria-haspopup="dialog"]')) {
      button.disabled = false
    }
  }
})()
