import assert from 'node:assert/strict'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { checkPublicJs } from '../scripts/check-public-js.mjs'

const root = mkdtempSync(join(tmpdir(), 'facifolio-js-'))
const wrap = body => `(() => {\n  'use strict';\n  ${body}\n})()\n`
let checks = 0
try {
  const assets = join(root, 'public', 'assets')
  const direct = join(assets, 'new.js')
  const nested = join(assets, 'sub folder', 'nested.js')
  mkdirSync(join(assets, 'sub folder'), { recursive: true })
  for (const dir of ['prototype', 'tests']) {
    mkdirSync(join(root, dir))
    writeFileSync(join(root, dir, 'invalid.js'), 'const =')
  }
  writeFileSync(join(assets, 'other.css'), 'body {}')
  assert.throws(() => checkPublicJs(root), /検査対象の JavaScript がありません/)
  checks++
  writeFileSync(direct, wrap('// fetch()\n  window.enabled = true'))
  writeFileSync(nested, wrap(`document.title = "fetch()"; const pattern = /[}]/
    const options = { fetch: true }
    const source = { fetch() { return true } }
    if (options.fetch) source.fetch()`))
  assert.equal(checkPublicJs(root), 2)
  checks++
  rmSync(direct)
  assert.equal(checkPublicJs(root), 1)
  const common = join(assets, 'common.js')
  writeFileSync(common, wrap('fetch("/")'))
  assert.equal(checkPublicJs(root), 2)
  const impostor = join(assets, 'sub folder', 'common.js')
  for (const call of ['fetch("/")', 'window.fetch /* comment */ ("/")', 'globalThis["fetch"]("/")', '`${fetch("/")}`',
    'f\\u0065tch("/")', 'self["fet\\u{63}h"]("/")', 'window /* comment */ .fetch("/")', 'window?.fetch("/")']) {
    writeFileSync(impostor, wrap(call))
    assert.throws(() => checkPublicJs(root), /fetch/)
  }
  rmSync(impostor)
  checks++
  for (const source of [
    "'use strict'\nconst leaked = true",
    "(() => {\n  // 'use strict'\n})()",
    "(() => {\n  'use strict'\n  (function () {})()\n})()",
    wrap('const a = 1') + 'const leaked = true\n',
    wrap('const a = 1') + ';\nconst leaked = true\n' + wrap('const b = 2'),
  ]) {
    writeFileSync(nested, source)
    assert.throws(() => checkPublicJs(root), /IIFE/)
  }
  writeFileSync(nested, 'const =')
  assert.throws(() => checkPublicJs(root), error =>
    error.message.includes(nested) && error.message.includes('SyntaxError'))
  checks++
} finally {
  rmSync(root, { recursive: true, force: true })
}

// タイムアウトと画面側の取消のどちらも通信を止める。実時間や外部接続には依存しない。
const window = {}
const deadlines = []
runInNewContext(readFileSync(new URL('../public/assets/common.js', import.meta.url), 'utf8'), {
  window, fetch: (url, options) => new Request(url, options),
  AbortSignal: {
    any: signals => AbortSignal.any(signals),
    timeout(ms) {
      const controller = new AbortController()
      deadlines.push({ ms, controller })
      return controller.signal
    },
  },
})
const { fetchSameOrigin } = window.FaciFolio
const url = 'https://example.test/'
const save = fetchSameOrigin(url, { method: 'POST', body: 'test', redirect: 'follow', mode: 'cors' })
assert.equal(save.mode, 'same-origin')
assert.equal(save.redirect, 'error')
assert.equal(await save.text(), 'test')
assert.equal(deadlines[0].ms, 15000)
deadlines[0].controller.abort()
assert.ok(save.signal.aborted)
for (const cancel of [true, false]) {
  const selection = new AbortController()
  const request = fetchSameOrigin(url, { signal: selection.signal, redirect: 'manual', cache: 'no-store' })
  assert.equal(request.redirect, 'manual')
  assert.equal(request.cache, 'no-store')
  assert.equal(request.signal.aborted, false)
  if (cancel) selection.abort()
  else deadlines.at(-1).controller.abort()
  assert.ok(request.signal.aborted)
}
fetchSameOrigin(url, { timeout: 120000 })
assert.equal(deadlines.at(-1).ms, 120000)
checks++
console.log(`check-public-js: ${checks} 件検証`)
