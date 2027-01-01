(() => {
  'use strict';

  const { byId } = window.FaciFolio
  const form = byId('maintenance-form')
  if (!form) return

  // The contract editor owns the form, save key and conflict recovery for both pages.
  form.projectEditor = (get, show) => {
    const fields = form.elements
    const cases = get('targets')
    const repairs = byId('project-repairs')
    const links = byId('project-links')
    const impact = byId('project-impact')
    const confirmation = fields.confirm_link
    let linking = false
    let requiredLink = false
    let catalog

    function addCase(facility, options) {
      const row = facility.closest('fieldset')
      const list = row.querySelector('.project-options')
      function populate() {
        list.replaceChildren()
        if (!facility.value) return
        const assets = new Map()
        for (const label of options.get(facility.value) || []) {
          if (!label.matches('label')) continue
          const copy = label.cloneNode(true)
          list.append(copy)
          const box = copy.querySelector('input')
          if (box.hasAttribute('data-equipment')) assets.set(box.value, box)
        }
        if (!list.childElementCount) list.textContent = '選択できる設備・指摘はありません。'
        list.onchange = event => {
          const asset = assets.get(event.target.dataset.inspection)
          if (asset) {
            if (event.target.checked) asset.checked = true
            asset.disabled = !!list.querySelector(`[data-inspection="${asset.value}"]:checked`)
          }
          refreshLinks()
        }
      }
      facility.onchange = () => {
        populate()
        refreshLinks()
      }
      populate()
      return facility
    }

    function updateImpact() {
      confirmation.checked = false
      impact.replaceChildren()
      const amounts = new Map()
      for (const option of links.querySelectorAll('option:checked')) {
        if (!option.value) continue
        const { year, amount, source } = option.dataset
        const key = `${year}年度 ／ ${source}`
        amounts.set(key, source ? (amounts.get(key) || 0n) + BigInt(amount) : null)
        const line = document.createElement('p')
        line.textContent = option.textContent
        impact.append(line)
      }
      for (const [key, amount] of amounts) {
        const line = document.createElement('p')
        line.textContent = amount === null ? `${key}集計外のため、単独修繕の実績は変わりません。` :
          `${key} ／ 実績：単独修繕 ${amount.toLocaleString('ja-JP')}円 → 0円。工事の支払実績は変わりません。`
        impact.append(line)
      }
      show(confirmation.parentElement, amounts.size > 0)
      show(get('reason'), requiredLink || amounts.size > 0)
    }
    links.onchange = updateImpact

    function reconfirm() {
      for (const input of links.querySelectorAll('select')) {
        if (!input.value) continue
        input.selectedIndex = -1
        input.setCustomValidity('最新の登録状況を確認し、既存修繕を選び直してください。')
      }
      if (linking) updateImpact()
    }

    function refreshLinks() {
      if (!linking) return
      const previous = new Map([...links.querySelectorAll('select')].map(input => [input.dataset.facility, input]))
      links.replaceChildren()
      const add = (facility, title, orderId, equipmentIds) => {
        if (!facility) return
        const label = document.createElement('label')
        label.className = 'field'
        label.textContent = `${title} ／ 同じ費用の既存修繕${requiredLink ? '（必須）' : ''}`
        const input = document.createElement('select')
        input.dataset.facility = facility
        input.dataset.order = orderId
        input.required = requiredLink
        input.add(new Option(requiredLink ? '選択してください' : '該当なし', ''))
        for (const option of catalog.get(facility) || []) {
          const equipment = option.dataset.repairEquipment
          if (option.matches('option') && (!equipment || equipmentIds.has(equipment))) input.add(option.cloneNode(true))
        }
        const old = previous.get(facility)
        if (input.options.length === 1 && !old?.value && old?.selectedIndex !== -1) {
          const text = document.createElement('p')
          text.textContent = `${title}：関連付けできる修繕がありません。`
          links.append(text)
          return
        }
        input.value = old?.value || ''
        if (old?.selectedIndex === -1 || input.selectedIndex === -1) {
          input.selectedIndex = -1
          const warning = document.createElement('span')
          warning.className = 'alert'
          warning.textContent = old.validationMessage || '対象設備が変わりました。既存修繕または「該当なし」を選び直してください。'
          input.setCustomValidity(warning.textContent)
          label.append(warning)
          input.onchange = () => {
            input.setCustomValidity('')
            warning.remove()
          }
        } else {
          input.onchange = () => input.setCustomValidity('')
        }
        label.append(input)
        links.append(label)
      }
      if (fields.action.value === 'create') {
        for (const input of cases.querySelectorAll('[data-field="facility_id"]')) {
          const checked = input.closest('fieldset').querySelectorAll('[data-equipment]:checked')
          add(input.value, input.selectedOptions[0]?.textContent, '', new Set(Array.from(checked, box => box.value)))
        }
      } else {
        for (const row of get('detail').querySelectorAll('[data-order-id]')) {
          if (!requiredLink || row.dataset.orderId === fields.order_id.value) {
            add(row.dataset.facility, row.querySelector('h5').textContent, row.dataset.orderId, new Set(row.dataset.targetIds.split(',')))
          }
        }
      }
      updateImpact()
    }

    function reset() {
      linking = requiredLink = false
      links.replaceChildren()
      impact.replaceChildren()
      show(confirmation.parentElement, false)
    }

    function configure(action, opener, confirmed, options) {
      const row = opener.closest('[data-order-id]')
      if (row) {
        fields.order_id.value = row.dataset.orderId
        get('context').append(` ／ ${row.querySelector('h5').textContent} ／ ${row.querySelector('p').textContent}`)
        if (action === 'revise') {
          fields.completed_on.value = row.querySelector('time').textContent
          fields.content.value = row.querySelector('.project-content').textContent
        }
      }
      catalog = options
      requiredLink = action === 'link'
      linking = requiredLink || confirmed
      if (action === 'create') {
        show(repairs, confirmed)
        if (!confirmed) show(get('reason'), false)
      }
      refreshLinks()
    }

    function serialize(payload, action) {
      if (action === 'create') {
        const orders = []
        const targets = []
        for (const row of cases.children) {
          const order = Object.fromEntries([...row.querySelectorAll('[data-field]')].map(input => [input.dataset.field, input.value]))
          order.inspection_ids = Array.from(row.querySelectorAll('[data-inspection]:checked'), input => input.value)
          orders.push(order)
          const assets = Array.from(row.querySelectorAll('[data-equipment]:checked'), input => input.value)
          if (!assets.length) assets.push('')
          for (const equipment_id of assets) targets.push({ facility_id: order.facility_id, equipment_id })
        }
        payload.set('orders', JSON.stringify(orders))
        payload.set('targets', JSON.stringify(targets))
      }
      if (linking) {
        const rows = []
        for (const input of links.querySelectorAll('select')) {
          if (input.value) rows.push({ order_id: input.dataset.order, repair_id: input.value, facility_id: input.dataset.facility })
        }
        payload.set('links', JSON.stringify(rows))
      }
    }

    function errorField(name) {
      const match = /^(orders|links)(?:\.(\d+)(?:\.(\w+))?)?$/.exec(name)
      if (!match) return null
      const index = Number(match[2] || 0)
      if (match[1] === 'links') return [...links.querySelectorAll('select')].filter(input => input.value)[index] || links.querySelector('select')
      const row = cases.children[index]
      return row?.querySelector(match[3] === 'inspection_ids' ? '[data-inspection]' : `[data-field="${match[3] || 'facility_id'}"]`)
    }
    return { addCase, configure, reset, refreshLinks, reconfirm, serialize, errorField }
  }
})()
