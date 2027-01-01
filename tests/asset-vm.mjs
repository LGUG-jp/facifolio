import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createContext, Script } from 'node:vm'

const assets = new URL('../public/assets/', import.meta.url)
const source = name => readFileSync(new URL(name, assets), 'utf8')
const common = new Script(source('common.js'), { filename: 'common.js' })

// テスト用の関数は VM 内の IIFE の戻り値で取り出し、配布する JS には公開しない。
export function loadAsset(name, { functions = [], from, until } = {}) {
  let code = source(name)
  if (functions.length || from) {
    const end = code.lastIndexOf('})()')
    assert.ok(end > 0, `${name}: IIFE の終端`)
    if (from) {
      // 台帳は共通関数の取り込みを残し、画面全体の初期化を架空の DOM・状態に置き換える。
      const header = code.indexOf('const nav =')
      const start = code.indexOf(from)
      const stop = until ? code.indexOf(until, start) : end
      assert.ok(header > 0 && header < start && start < stop, `${name}: ${from} の抽出範囲`)
      code = code.slice(0, header) + code.slice(start, stop)
    } else {
      code = code.slice(0, end)
    }
    code += `\n  return { ${functions.join(', ')} }\n})()`
  }
  const script = new Script(code, { filename: name })
  return (context = {}) => {
    context.window ??= context
    const vm = createContext(context)
    common.runInContext(vm)
    return script.runInContext(vm)
  }
}
