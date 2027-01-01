// 通信やブラウザへの保存を使わず、このページ内で絞り込む。
const menu = document.querySelector('#menu')
const toggle = document.querySelector('.toggle')
const narrow = matchMedia('(max-width:68rem)')
function displayMenu(open) {
  if (menu.open) menu.close()
  if (open) {
    if (narrow.matches) menu.showModal()
    else menu.open = true
  }
  toggle.setAttribute('aria-expanded', String(open))
}
narrow.onchange = () => displayMenu(!narrow.matches)
displayMenu(!narrow.matches)
toggle.onclick = () => displayMenu(!menu.open)
menu.querySelector('.close').onclick = () => displayMenu(false)
menu.oncancel = () => toggle.setAttribute('aria-expanded', 'false')
document.querySelector('.print').onclick = () => window.print()

const form = document.querySelector('form')
if (form) {
  const input = form.querySelector('input')
  const tabs = document.querySelectorAll('[data-tab]')
  const panels = document.querySelectorAll('[data-role]')
  const normalize = text => text.normalize('NFKC').toLowerCase()
  function show(role) {
    const words = normalize(input.value).trim().split(/\s+/)
    let count = 0
    for (const tab of tabs) tab.setAttribute('aria-current', String(role === tab.dataset.tab))
    for (const panel of panels) {
      panel.hidden = panel.id !== role
      if (panel.hidden) continue
      for (const section of panel.querySelectorAll('section')) {
        let matches = 0
        for (const row of section.querySelectorAll('.topic')) {
          const text = normalize(section.querySelector('h2').textContent + row.textContent + row.dataset.key)
          row.hidden = !words.every(word => text.includes(word))
          if (!row.hidden) matches++
        }
        section.hidden = !matches
        count += matches
      }
    }
    document.querySelector('#count').textContent = count + ' 件'
    document.querySelector('#empty').hidden = count > 0
  }
  function restore() {
    const hash = location.hash.slice(1)
    if (hash === 'content' && document.querySelector('[data-role][hidden]')) return
    const link = document.getElementById(hash)
    const role = link?.closest('[data-role]')?.id || 'user'
    show(role)
    if (link?.matches('.topic')) {
      if (link.hidden) {
        input.value = ''
        show(role)
      }
      link.focus()
    } else window.scrollTo(0, 0)
  }
  input.oninput = () => show(document.querySelector('[data-role]:not([hidden])').id)
  form.onsubmit = event => {
    event.preventDefault()
    input.oninput()
    document.querySelector('[data-role]:not([hidden]) section:not([hidden]) .topic:not([hidden])')?.focus()
  }
  for (const tab of tabs) tab.onclick = event => {
    event.preventDefault()
    history.replaceState(null, '', tab.hash)
    show(tab.dataset.tab)
  }
  window.onhashchange = restore
  window.onpageshow = restore
  restore()
}
