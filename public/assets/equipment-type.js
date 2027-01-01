(() => {
  'use strict';

  const { fetchSameOrigin } = window.FaciFolio

  const confirmation = document.querySelector('dialog[open]')
  if (confirmation) {
    confirmation.close()
    confirmation.showModal()
    const form = confirmation.querySelector('form')
    const revise = form.querySelector('button[value="revise"]')
    const buttons = form.querySelectorAll('button')
    const busy = confirmation.querySelector('#busy')
    confirmation.addEventListener('cancel', event => {
      event.preventDefault()
      if (!revise.disabled) form.requestSubmit(revise)
    })
    form.addEventListener('submit', async event => {
      event.preventDefault()
      if (revise.disabled || !event.submitter) return
      const body = new URLSearchParams(new FormData(form, event.submitter))
      busy.hidden = true
      const choices = form.querySelector('[data-share-choices]')
      if (choices) choices.inert = true
      const enabled = [...buttons].filter(button => !button.disabled)
      for (const button of enabled) button.disabled = true
      form.setAttribute('aria-busy', 'true')
      try {
        const response = await fetchSameOrigin(form.getAttribute('action'), {
          method: 'POST', body,
          headers: { 'X-FaciFolio-Save': form.dataset.page || 'equipment-type' },
        })
        if (response.status === 204) {
          location.replace(form.dataset.success ?? '/?page=equipment-settings')
          return
        }
        if (response.status === 503 && response.headers.get('X-FaciFolio-Error') === 'DB_BUSY_RETRYABLE') {
          // 確認画面を維持し、再試行にも二重送信防止と通信断時の案内を適用する。
          form.removeAttribute('aria-busy')
          for (const button of enabled) button.disabled = false
          busy.hidden = false
          busy.focus()
          return
        }
        if (response.ok || response.headers.has('X-FaciFolio-Error')) {
          const reply = new DOMParser().parseFromString(await response.text(), 'text/html')
          const selectionError = reply.querySelector('dialog [role="alert"][autofocus]')
          if (selectionError && form.dataset.page === 'sharing') {
            form.removeAttribute('aria-busy')
            for (const button of enabled) button.disabled = false
            form.querySelector('[role="alert"][autofocus]')?.remove()
            choices.replaceWith(reply.querySelector('[data-share-choices]'))
            form.prepend(selectionError)
            selectionError.focus()
            return
          }
          const target = reply.querySelector('main .alert, main #name, main #scope_department, main #share_file')
          if (target) {
            document.title = reply.title
            document.body.replaceWith(reply.body)
            document.dispatchEvent(new Event('facifolio:form'))
            target.focus()
            return
          }
        }
      } catch (error) {
        if (!(error instanceof TypeError) && error.name !== 'TimeoutError' && error.name !== 'AbortError') throw error
      } finally {
        if (choices) choices.inert = false
      }
      form.removeAttribute('aria-busy')
      const warning = confirmation.querySelector('#unknown')
      warning.hidden = false
      warning.focus()
      revise.disabled = false
    })
  }
})()
