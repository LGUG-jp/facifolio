// 同じ詳細への往復だけに開閉状態と一覧位置を引き継ぐ。部署切替や再検索には渡さない。
const nav = document.querySelector('nav details')
const results = document.querySelector('.results')
const list = results.querySelector('ul')
const edit = document.querySelector('#detail .button')
const layout = new URLSearchParams(location.search).get('layout')?.match(/^([01])([01])-(\d{1,9})$/)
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
edit?.addEventListener('click', () => {
  const link = new URL(edit.href)
  link.searchParams.set('layout', `${Number(nav.open)}${Number(results.open)}-${position}`)
  edit.href = link.href
})
