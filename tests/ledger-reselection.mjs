// 台帳の行選択と履歴処理に、架空の DOM と順序を制御できる応答を渡す。
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import { setImmediate } from 'node:timers/promises'

export async function verifyReselection(check) {
  const script = readFileSync('public/assets/ledger.js', 'utf8')
  const selection = script.slice(script.indexOf('const layoutLinks ='), script.indexOf("const input = document.querySelector('#q')"))
  for (const page of ['parks', 'facilities']) {
    const url = id => new URL('https://example.test/?page=' + page + '&department_id=1&id=' + id + '#detail')
    const location = url(1)
    const entries = [location.href]
    const requests = []
    const listeners = {}
    const elements = { page: { value: page }, department_id: { value: '1' } }
    const noop = () => {}
    const status = {}
    const list = {
      querySelector: () => list.row, querySelectorAll: () => [],
      replaceChildren(row) { list.row = row },
    }
    const row = id => ({ id: 'park-' + id, href: url(id).href, closest: selector => selector === '.result-list' ? list : null })
    const detail = {
      querySelector: () => ({}), focus: noop, scrollIntoView: noop,
      replaceChildren(value) { detail.value = value },
    }
    const document = {
      body: {}, activeElement: { closest: noop }, querySelectorAll: () => [],
      addEventListener(type, fn) { listeners[type] = fn },
      querySelector(selector) {
        if (selector === '#account-options') return account
        if (selector === '#record-status') return status
        if (selector === '#record-retry') return { querySelector: () => ({}), contains: () => false }
      },
    }
    const account = { textContent: '', replaceChildren(text) { this.textContent = text } }
    const context = {
      URL, AbortController, AbortSignal, document, window: document, location, list, detail, selectedRow: row(1),
      params: location.searchParams, position: 0, recent: false, two: false, peek: { addEventListener: noop },
      withLayout: url => url, input: { form: { elements } }, fields: { csrf: { value: 'fixture' } },
      nav: { replaceChildren: noop }, panes: { before: noop }, summary: { firstElementChild: {} },
      notices: [], messageDisplay: {}, restoreOrder: noop, restoreLayout: noop, readLayout: noop,
      setupDetail: noop, setupDisplay: noop, syncList: noop, openTarget: noop, showDetail: noop,
      history: {
        replaceState(state, title, url) { location.href = entries[entries.length - 1] = url.href },
        pushState(state, title, url) { entries.push(location.href = url.href) },
      },
      fetch(url, { signal, cache }) {
        const request = Promise.withResolvers()
        requests.push({ ...request, url, signal, cache })
        return request.promise
      },
      DOMParser: class {
        parseFromString({ id, value }) {
          const nodes = {
            '#detail': { childNodes: [value], querySelector: () => ({ value: String(id) }) },
            '.result-list': { childNodes: [row(id)], querySelector: () => row(id) },
            '#account-options': { textContent: value, childNodes: [value] },
            '#ledger-menu': { childNodes: [] }, '.ledger-search': { elements },
            '#display-form [name=csrf]': context.fields.csrf, '#results > span': {},
          }
          return { querySelector: selector => nodes[selector] }
        }
      },
    }
    runInNewContext(selection, context)
    let prevented
    function click(anchor, ctrlKey = false) {
      prevented = false
      listeners.click({ target: { closest: () => anchor }, button: 0, ctrlKey, preventDefault() { prevented = true } })
      return requests.at(-1)
    }
    async function respond(request, value) {
      request.resolve({ ok: true, status: 200, text: () => ({ id: request.url.searchParams.get('id'), value }) })
      await setImmediate()
    }
    await respond(click(row(2)), '変更前')
    click(list.row, true)
    check(!prevented && entries.length === 2 && requests.length === 1, page + ' 別タブ操作は横取りしない')
    const refresh = click(list.row)
    check(prevented && requests.length === 2 && refresh.cache === 'no-store', page + ' 同一行を1回再照会')
    await respond(refresh, '変更後')
    check(account.textContent === '変更後', page + ' 部分更新で本人メニューも最新の権限へ切替')
    check(detail.value === '変更後' && list.row.id === 'park-2' && entries.join() === [url(1), url(2)].join(),
      page + ' 最新の詳細を表示し履歴は A → B のまま')
    click(list.row).reject(new Error())
    await setImmediate()
    check(!status.hidden && status.textContent.includes('最新') && status.textContent.includes('もう一度'),
      page + ' 通信失敗時は未確認と再試行を案内')
    const late = click(list.row)
    await respond(click(row(3)), '新しい選択')
    await respond(late, '遅延した応答')
    check(late.signal.aborted && detail.value === '新しい選択' && list.row.id === 'park-3' && location.href === url(3).href,
      page + ' 同一行の遅延応答が別の選択を上書きしない')
    let reloaded = false
    location.reload = () => { reloaded = true }
    click(list.row).resolve({ status: 403 })
    await setImmediate()
    check(document.body.inert && reloaded, page + ' 失効時は旧詳細を操作不能にして通常画面で再認可')
  }
}
