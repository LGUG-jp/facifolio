// ファイルの送信を無効にした配布環境でも、直接入力と同じ経路で確認する。
const input = document.getElementById('csv')
if (input) {
  const checkSize = () => input.setCustomValidity(new Blob([input.value]).size > 262144
    ? 'CSVを256 KiB以内に分けてください。' : '')
  input.addEventListener('input', checkSize)
  checkSize()
}
const picker = document.getElementById('csv-file')
if (picker) {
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
    picker.disabled = input.readOnly = true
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
      picker.disabled = input.readOnly = false
    }
  })
}
