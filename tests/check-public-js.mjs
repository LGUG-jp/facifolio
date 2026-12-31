import assert from 'node:assert/strict'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { checkPublicJs } from '../scripts/check-public-js.mjs'

const root = mkdtempSync(join(tmpdir(), 'facifolio-js-'))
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
  writeFileSync(direct, 'window.enabled = true')
  writeFileSync(nested, 'document.title = "test"')
  assert.equal(checkPublicJs(root), 2)
  checks++
  rmSync(direct)
  assert.equal(checkPublicJs(root), 1)
  checks++
  writeFileSync(nested, 'const =')
  assert.throws(() => checkPublicJs(root), error =>
    error.message.includes(nested) && error.message.includes('SyntaxError'))
  checks++
} finally {
  rmSync(root, { recursive: true, force: true })
}
console.log(`check-public-js: ${checks} 件検証`)
