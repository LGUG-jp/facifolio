// 詳細への移動・往復に開閉状態と一覧位置を引き継ぐ。部署切替や再検索には渡さない。
const nav = document.querySelector('#ledger-menu')
const panes = document.querySelector('.panes')
const drawer = document.querySelector('#menu-drawer')
const menuButton = document.querySelector('#menu-toggle')
const compact = matchMedia('(max-width: 68rem)')
const results = document.querySelector('.results')
const list = results.querySelector('.result-list')
const groups = results.querySelectorAll('[data-group]')
const params = new URLSearchParams(location.search)
const layout = params.get('layout')?.match(/^([01])([01])-(\d{1,9})((?:\.\d+)*)(?:-([a-z]+))?$/)
// 収納式ではリンクから戻っても本文を覆わない。広い画面の開閉は別に保持する。
let expanded = !layout || layout[1] === '1'
function syncMenu() {
  nav.hidden = !compact.matches && !expanded
  menuButton.setAttribute('aria-expanded', String(compact.matches ? drawer.open : expanded))
}
function placeMenu() {
  if (compact.matches) {
    if (nav.contains(document.activeElement)) menuButton.focus()
    drawer.append(nav)
  } else if (drawer.contains(nav)) {
    drawer.close()
    panes.prepend(nav)
  }
  syncMenu()
}
menuButton.hidden = false
menuButton.addEventListener('click', () => {
  if (compact.matches) drawer.showModal()
  else expanded = !expanded
  syncMenu()
  if (!compact.matches && expanded) nav.querySelector('summary').focus()
})
drawer.querySelector('button').addEventListener('click', () => drawer.close())
drawer.addEventListener('close', syncMenu)
nav.addEventListener('click', event => {
  if (drawer.open && event.target.closest('a')) drawer.close()
})
compact.addEventListener('change', placeMenu)
placeMenu()

if (/^#equipment-\d+$/.test(location.hash)) {
  const equipment = document.querySelector(location.hash)
  if (equipment) equipment.open = true
}
if (params.get('missing') === '1') {
  const missing = document.querySelector('.missing-fields')
  if (missing) missing.open = true
}
let position = 0
if (layout) {
  if (layout[5]) {
    for (const section of nav.querySelectorAll('details')) section.open = section.dataset.section === layout[5]
  }
  results.open = layout[2] === '1'
  position = Number(layout[3])
  const closed = new Set(layout[4].split('.'))
  for (const group of groups) group.open = !closed.has(group.dataset.group)
}
if (list) {
  const restore = () => {
    if (results.open) list.scrollTop = position
  }
  if (layout) restore()
  results.addEventListener('toggle', restore)
  list.addEventListener('scroll', () => {
    if (results.open) position = Math.max(0, Math.round(list.scrollTop))
  })
  document.querySelector('#detail a[href^="#park-"]')?.addEventListener('click', event => {
    const row = document.querySelector(event.currentTarget.hash)
    results.open = true
    const group = row.closest('[data-group]')
    if (group) group.open = true
    row.focus()
    position = Math.max(0, Math.round(list.scrollTop))
  })
}
function withLayout(url) {
  let state = `${Number(expanded)}${Number(results.open)}-${position}`
  for (const group of groups) {
    if (!group.open) state += '.' + group.dataset.group
  }
  const section = nav.querySelector('details[open]')
  url.searchParams.set('layout', state + '-' + (section?.dataset.section ?? 'none'))
  return url
}
const links = document.querySelectorAll('nav a[href^="/?page=history&"], .missing-fields a, a[data-register], #detail a.button, .equipment a[href*="#equipment-"], .result-list a, a[href$="#results"]')
for (const anchor of links) {
  anchor.addEventListener('click', () => {
    const link = withLayout(new URL(anchor.href))
    if (anchor.closest('.missing-fields')) link.searchParams.set('missing', '1')
    anchor.href = link.href
  })
}

const input = document.querySelector('#q')
const popup = document.querySelector('.popup')
const message = popup.querySelector('[role=status]')
const options = document.querySelector('#suggestions')
const statusLabels = new Map(Array.from(input.form.elements.status.options, option => [option.value, option.textContent]))
let active = -1
let timer
let request
let composing = false
let pendingMove = 0
function closePicker() {
  clearTimeout(timer)
  request?.abort()
  request = null
  pendingMove = 0
  active = -1
  input.removeAttribute('aria-activedescendant')
  input.setAttribute('aria-expanded', 'false')
  popup.hidden = true
  message.textContent = ''
  options.replaceChildren()
}
function move(direction) {
  const rows = options.children
  if (active !== -1) rows[active].setAttribute('aria-selected', 'false')
  active = active === -1 && direction < 0 ? rows.length - 1 : (active + direction + rows.length) % rows.length
  const row = rows[active]
  row.setAttribute('aria-selected', 'true')
  input.setAttribute('aria-activedescendant', row.id)
  row.scrollIntoView({ block: 'nearest' })
}
function choose(row) {
  const url = new URL(input.form.action)
  url.search = new URLSearchParams(new FormData(input.form))
  url.searchParams.set('id', row.dataset.id)
  url.hash = 'detail'
  closePicker()
  location.assign(withLayout(url))
}
async function suggest(direction = 0) {
  closePicker()
  const url = new URL(input.form.action)
  url.search = new URLSearchParams(new FormData(input.form))
  url.searchParams.set('suggest', '1')
  request = new AbortController()
  pendingMove = direction
  const { signal } = request
  popup.hidden = false
  input.setAttribute('aria-expanded', 'true')
  message.textContent = '候補を検索中です。'
  try {
    const response = await fetch(url, { signal: AbortSignal.any([signal, AbortSignal.timeout(15000)]) })
    if (!response.ok) throw new Error()
    const { parks } = await response.json()
    if (signal.aborted) return
    const rows = document.createDocumentFragment()
    for (const park of parks) {
      const row = document.createElement('li')
      row.id = `candidate-${park.id}`
      row.dataset.id = park.id
      row.setAttribute('role', 'option')
      row.setAttribute('aria-selected', 'false')
      row.textContent = park.status === 'active' ? park.name : `${park.name}（${statusLabels.get(park.status)}）`
      const info = document.createElement('small')
      info.textContent = `台帳ID ${park.id} ／ ${park.department} ／ 管理番号 ${park.management_no || '未設定'} ／ ${park.address || park.area_master_id_name || '所在地未設定'}`
      row.append(info)
      rows.append(row)
    }
    options.append(rows)
    message.textContent = parks.length ? `候補 ${parks.length}件。上下キーで移動、Enterで選択。` : '候補がありません。'
    if (pendingMove && parks.length) move(pendingMove)
  } catch {
    if (!signal.aborted) message.textContent = '候補を取得できません。検索ボタンで確認してください。'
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
  if (event.key === 'Escape') {
    event.preventDefault()
    closePicker()
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    const direction = event.key === 'ArrowDown' ? 1 : -1
    if (options.childElementCount) move(direction)
    else if (request) pendingMove = direction
    else suggest(direction)
  } else if (event.key === 'Enter' && active !== -1) {
    event.preventDefault()
    choose(options.children[active])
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
input.form.addEventListener('submit', closePicker)
document.querySelector('.scope')?.addEventListener('change', closePicker)
window.addEventListener('pagehide', closePicker)

const preference = document.querySelector('#preference')
if (preference) {
  const button = document.querySelector('#favorite')
  const error = preference.querySelector('[role=alert]')
  let leaving = false
  document.addEventListener('submit', event => {
    if (event.target !== preference) leaving = true
  })
  document.addEventListener('click', event => {
    if (event.target.closest('a[href^="/"]') && !event.ctrlKey && !event.metaKey && !event.shiftKey) leaving = true
  }, true)
  window.addEventListener('pageshow', () => {
    leaving = false
    button.disabled = false
  })
  async function save(action) {
    const body = new FormData(preference)
    body.set('action', action)
    const response = await fetch(preference.getAttribute('action'), { method: 'POST', body, signal: AbortSignal.timeout(15000) })
    if (response.status !== 204) throw new Error()
  }
  save('recent').catch(() => {
    preference.querySelector('[role=status]').textContent = '最近使用を記録できませんでした。'
  })
  preference.addEventListener('submit', async event => {
    event.preventDefault()
    if (button.disabled) return
    button.disabled = true
    error.textContent = ''
    try {
      await save(preference.elements.namedItem('action').value)
      if (leaving) return
      const url = withLayout(new URL(location.href))
      url.hash = 'favorite'
      history.replaceState(null, '', url)
      location.reload()
    } catch {
      error.textContent = 'お気に入りの変更を確認できません。再読み込みして確認してください。'
      button.disabled = false
      button.focus()
    }
  })
}
