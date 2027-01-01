(() => {
  'use strict';

  // 検索中の値と表示済みの絞り込みを混ぜず、訂正からは検索結果の位置へ戻す。
  const panel = document.querySelector('#work-search')
  const url = new URL(location.href)
  const position = url.searchParams.get('scroll')
  if (position && /^\d{1,9}$/.test(position) && !document.querySelector('.alert')) {
    window.scrollTo(0, Number(position))
  }
  for (const link of document.querySelectorAll('[data-work-entry]')) {
    link.addEventListener('click', () => {
      const entry = new URL(link.href)
      const filters = new URLSearchParams(entry.searchParams.get('history'))
      filters.set('closed', panel.open ? '0' : '1')
      filters.set('scroll', String(Math.max(0, Math.round(window.scrollY))))
      entry.searchParams.set('history', filters)
      link.href = entry.href
    })
  }

  const output = document.querySelector('#work-export')
  if (output) {
    const form = panel.querySelector('form')
    const changed = () => {
      const dirty = [...new FormData(form)].some(([name, value]) =>
        output.elements.namedItem(name) && output.elements.namedItem(name).value !== value)
      for (const button of output.querySelectorAll('button')) button.disabled = dirty
      output.querySelector('[role=status]').textContent = dirty ? '条件を変えたら、検索してから出力してください。' : ''
    }
    form.addEventListener('input', changed)
    window.addEventListener('pageshow', changed)
  }
})()
