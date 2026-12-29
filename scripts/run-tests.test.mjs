import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { copyFileSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { test } from 'node:test'

const header = "import test, { describe } from 'node:test'\n"
const passingTests = count => header + "test('ok', () => {})\n".repeat(count)
const passing = passingTests(12)

for (const [name, source, status] of [
  ['全件成功', passing, 0],
  ['必須ファイル欠落', undefined, 1],
  ['空のファイル', '', 1],
  ['件数不足', header + "test('one', () => {})", 1],
  ['一部スキップ', passing + "test.skip('skip', () => {})", 1],
  ['全件スキップ', header + "test.skip('skip', () => {})", 1],
  ['グループのスキップ', passing + "describe.skip('group', () => { test('pending', () => {}) })", 1],
  ['グループの未実装', passing + "describe.todo('group', () => {})", 1],
  ['取消', passing + "test('cancel', {signal: AbortSignal.abort()}, () => {})", 1],
  ['未実装', passing + "test.todo('later')", 1],
  ['失敗', passing + "test('fail', () => { throw Error() })", 1],
  ['集計前の終了', passing + 'process.exit(0)', 1],
]) {
  test(name, t => {
    const cwd = mkdtempSync(join(tmpdir(), 'facifolio-runner-'))
    t.after(() => rmSync(cwd, { recursive: true, force: true }))
    copyFileSync(new URL('./run-tests.mjs', import.meta.url), join(cwd, 'run-tests.mjs'))
    writeFileSync(join(cwd, 'check.test.mjs'), passingTests(19))
    writeFileSync(join(cwd, 'ci-scope.test.mjs'), passing)
    writeFileSync(join(cwd, 'run-tests.test.mjs'), passing)
    if (source !== undefined) writeFileSync(join(cwd, 'check-secrets.test.mjs'), source)
    const result = spawnSync(process.execPath, ['run-tests.mjs'], {
      cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'],
    })
    if (result.error) throw result.error
    assert.equal(result.status, status, result.stdout + result.stderr)
    if (status === 0) assert.match(result.stdout, /成功 55、失敗 0/)
  })
}
