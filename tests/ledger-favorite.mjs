// 本体の送信処理に、応答の到着を制御できる架空フォームを渡す。
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

export async function verifyFavorite(check) {
  const script = readFileSync('public/assets/ledger.js', 'utf8')
  const setup = script.slice(script.indexOf('function setupPreference()'))
  for (const scene of ['解除', '失敗', '別の行を表示済み', '別の行を照会中', '通常一覧']) {
    const location = new URL('https://example.test/?page=parks&department_id=1&area=1.2&q=公園&id=3#detail')
    if (scene !== '通常一覧') location.searchParams.set('show', 'favorite')
    const response = Promise.withResolvers()
    const action = { value: 'unfavorite' }
    const button = { removeAttribute() { this.ariaDisabled = null } }
    const alert = {}, status = {}
    const form = {
      isConnected: true, elements: { namedItem: () => action },
      addEventListener(type, listener) { this.submit = () => listener({ preventDefault() {} }) },
      getAttribute: () => '/?page=ledger-preference',
      querySelector: selector => selector === '[role=alert]' ? alert : status,
    }
    let posts = 0, updated
    const context = {
      document: { querySelector: selector => selector === '#preference' ? form : button },
      URL, AbortSignal, FormData: class extends Map { constructor() { super() } }, location, params: location.searchParams,
      pendingRecord: null, savingRemoval: null, lockedDialogs: null, openList() {}, withLayout: url => url,
      switchRecord(url, mode) { updated = { url, mode } },
      fetch(url, { body }) {
        if (body.get('action') === 'recent') return { status: 204 }
        posts++
        return response.promise
      },
    }
    runInNewContext(setup + '\nsetupPreference()', context)
    const pending = form.submit()
    await form.submit()
    check(posts === 1 && button.ariaDisabled === 'true', scene + ' 応答待ちの二重送信を防ぐ')
    if (scene === '別の行を表示済み') form.isConnected = false
    if (scene === '別の行を照会中') context.pendingRecord = {}
    response.resolve({ status: scene === '失敗' ? 503 : 204 })
    await pending
    if (scene === '解除') {
      const p = updated?.url.searchParams
      check(updated?.mode === 'unfavorite' && !p.has('id') && p.get('q') === '公園'
        && p.get('area') === '1.2' && p.get('show') === 'favorite', '適用済み条件のまま選択を外して部分更新')
    } else if (scene === '失敗') {
      check(!updated && !button.ariaDisabled && action.value === 'unfavorite' && alert.textContent.includes('確認'),
        '失敗時は解除扱いにせず再操作できる')
    } else if (scene === '通常一覧') {
      check(!updated && action.value === 'favorite' && status.textContent.includes('削除'), '通常一覧はその場で変更')
    } else check(!updated, scene + ' のときに遅い解除応答で選択を戻さない')
  }
}
