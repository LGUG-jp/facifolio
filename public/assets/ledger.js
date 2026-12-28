// 詳細への移動・往復に開閉状態と一覧位置を引き継ぐ。部署切替や再検索には渡さない。
const nav = document.querySelector('nav details')
const results = document.querySelector('.results')
const list = results.querySelector('ul')
const links = document.querySelectorAll('nav a[href^="/?page=history&"], .missing-fields a, a[data-register], #detail .button, .equipment a[href*="#equipment-"]')
const layout = new URLSearchParams(location.search).get('layout')?.match(/^([01])([01])-(\d{1,9})$/)
if (/^#equipment-\d+$/.test(location.hash)) {
  const equipment = document.querySelector(location.hash)
  if (equipment) equipment.open = true
}
if (new URLSearchParams(location.search).get('missing') === '1') {
  const missing = document.querySelector('.missing-fields')
  if (missing) missing.open = true
}
let position = 0
if (layout) {
  nav.open = layout[1] === '1'
  results.open = layout[2] === '1'
  position = Number(layout[3])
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
}
for (const anchor of links) {
  anchor.addEventListener('click', () => {
    const link = new URL(anchor.href)
    link.searchParams.set('layout', `${Number(nav.open)}${Number(results.open)}-${position}`)
    if (anchor.closest('.missing-fields')) link.searchParams.set('missing', '1')
    anchor.href = link.href
  })
}
