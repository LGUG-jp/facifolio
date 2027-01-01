import { execFileSync } from 'node:child_process'
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { compileFunction } from 'node:vm'

const gap = String.raw`(?:\s|\/\*[\s\S]*?\*\/|\/\/[^\r\n]*)*`
const globalFetch = new RegExp(
  String.raw`\b(?:window|globalThis|self)${gap}(?:\??\.${gap}fetch\b|(?:\?\.${gap})?\[${gap}(['"\x60])fetch\1${gap}\])`, 'g')

function checkScope(file, common) {
  const source = readFileSync(file, 'utf8')
  const match = /^\s*\(\(\) => \{([\s\S]*)\}\)\(\);?\s*$/.exec(source)
  const body = match?.[1]
  // 後続の式と連結されないよう、ディレクティブはセミコロンで終える。
  if (!body || !/^\s*(['"])use strict\1\s*;/.test(body)) {
    throw Error(`${file}: 全体を use strict で始まる IIFE で囲んでください`)
  }
  // 外枠を外しても単一の関数本体になることを確認する。コードは実行しない。
  try {
    compileFunction(body)
  } catch (cause) {
    throw Error(`${file}: IIFE の外にコードがあります`, { cause })
  }

  if (file === common) return
  // 識別子の Unicode エスケープを正規化する。引用符などの構文文字は置き換えない。
  const normalized = body.replace(/\\u(?:([\da-f]{4})|\{([\da-f]+)\})/gi, (raw, fixed, variable) => {
    const code = parseInt(fixed ?? variable, 16)
    return code >= 97 && code <= 122 ? String.fromCharCode(code) : raw
  })
  // 予約語は通常のプロパティ名・メソッド名には使えるが、変数参照には使えない。
  // 文字列やコメントを実行せず、直接参照と明示的なグローバル参照を検査する。
  const masked = normalized.replace(globalFetch, '@').replace(/\bfetch\b/g, 'default')
  if (masked === normalized) return
  try {
    compileFunction(masked)
  } catch (cause) {
    throw Error(`${file}: fetch は common.js に集約してください`, { cause })
  }
}

export function checkPublicJs(root) {
  const assets = join(root, 'public', 'assets')
  const common = join(assets, 'common.js')
  let count = 0
  for (const entry of readdirSync(assets, { recursive: true, withFileTypes: true })) {
    if (!entry.isFile() || !entry.name.endsWith('.js')) continue
    const file = join(entry.parentPath, entry.name)
    execFileSync(process.execPath, ['--check', file], { stdio: 'pipe' })
    checkScope(file, common)
    count++
  }
  if (!count) throw Error(`${assets} に検査対象の JavaScript がありません`)
  return count
}
