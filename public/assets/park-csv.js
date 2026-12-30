// 確定時の競合では edit.js が本文だけを置き換える。
function initCsv() {
  const input = document.getElementById('csv')
  if (!input) return
  const alert = document.querySelector('main > .alert:not([hidden])')
  if (alert) csvCorrections(input, alert)
  const checkSize = () => input.setCustomValidity(new Blob([input.value]).size > 262144
    ? 'CSVを256 KiB以内に分けてください。' : '')
  input.addEventListener('input', checkSize)
  checkSize()
  // ファイルは送信せず、直接入力と同じ経路で確認する。
  const picker = document.getElementById('csv-file')
  if (!picker) return
  const message = document.getElementById('csv-message')
  picker.parentElement.hidden = false
  picker.addEventListener('change', async () => {
    const file = picker.files[0]
    if (!file) return
    if (input.value !== '') {
      message.textContent = '入力した内容を消してからファイルを選び直してください。'
      picker.value = ''
      return
    }
    const button = input.form.querySelector('button[value="columns"]')
    button.disabled = picker.disabled = input.readOnly = true
    try {
      if (file.size > 262144) throw Error()
      const csv = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer())
      if (!csv || csv.includes('\0')) throw Error()
      input.value = csv
      message.textContent = '読み込みました。内容を確認してください。'
    } catch {
      message.textContent = '読み込めません。UTF-8で256 KiB以内のCSVを選んでください。'
    } finally {
      picker.value = ''
      button.disabled = picker.disabled = input.readOnly = false
      checkSize()
    }
  })
}

// 位置の案内専用。引用符内のカンマと、新規登録で行ごとに報告される引用内改行を区別する。
function csvSelection(text, row, column, create) {
  let line = 1
  let field = 1
  let start = 0
  let quoted = false
  for (let i = 0; i <= text.length; i++) {
    // 列数の不一致など列を特定できない場合、先頭セルを上書きさせない。
    if (!column && line === row) return [start, start]
    const char = text[i]
    if (char === '"') quoted = !quoted
    const newline = char === '\n' && (!create || !quoted)
    if (newline || (char === ',' && !quoted) || i === text.length) {
      if (line === row && field === column) return [start, i]
      if (newline) {
        line++
        field = 1
        quoted = false
      } else field++
      start = i + 1
    }
  }
}

function csvCorrections(input, alert) {
  alert.id = 'csv-errors'
  for (const field of input.form.querySelectorAll('[aria-invalid=true]')) {
    field.setAttribute('aria-describedby', alert.id)
    if (field.matches('select')) {
      const link = document.createElement('a')
      link.href = '#' + field.id
      link.textContent = field.labels[0].textContent + 'を修正'
      alert.append(' ', link)
    }
  }
  if (!input.matches('[aria-invalid=true]')) return
  const headers = [...input.form.querySelectorAll('label[for^="column-"]')].map(label => label.textContent)
  const create = !!input.form.elements.namedItem('create')
  for (const match of alert.textContent.matchAll(/(?:^| )(\d+)行目(?:の(\d+)列目|の列数|「)/g)) {
    const row = Number(match[1])
    const rest = alert.textContent.slice(match.index + match[0].length)
    const index = headers.findIndex(header => rest.startsWith(header + '」：'))
    const column = Number(match[2]) || index + 1
    const link = document.createElement('a')
    link.href = '#csv'
    link.textContent = row + '行目' + (index >= 0 || match[2] ? '・' + column + '列目' : '') + 'を修正'
    link.addEventListener('click', event => {
      event.preventDefault()
      input.focus()
      const range = csvSelection(input.value, row, column, create)
      if (range) input.setSelectionRange(...range)
    })
    alert.append(' ', link)
  }
}

initCsv()
document.addEventListener('facifolio:form', initCsv)

// 入力・列対応・確認の間は通常のフォーム送信。確定だけは応答を受け取るまで画面を離れない。
let csvTransition = false
document.addEventListener('submit', event => {
  if (event.target.matches('.csv-form')) csvTransition = event.submitter?.value !== 'save'
})
window.addEventListener('pageshow', () => { csvTransition = false })
window.addEventListener('beforeunload', event => {
  if (csvTransition || !document.querySelector('.csv-form [name=csv]')?.value) return
  event.preventDefault()
  event.returnValue = true
})
