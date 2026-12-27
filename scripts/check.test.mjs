import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const script = fileURLToPath(new URL('./check.mjs', import.meta.url))

function fixture(t) {
  const cwd = mkdtempSync(join(tmpdir(), 'facifolio-check-'))
  t.after(() => rmSync(cwd, { recursive: true, force: true }))
  execFileSync('git', ['init', '-q'], { cwd, stdio: 'ignore' })
  mkdirSync(join(cwd, 'prototype'))
  return {
    write: (name, content) => writeFileSync(join(cwd, name), content),
    check(...args) {
      const result = spawnSync(process.execPath, [script, ...args], {
        cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'],
      })
      if (result.error) throw result.error
      return result
    },
  }
}

const html = 'prototype/facifolio-mockup-v0.7.html'

test('相対リンクと複数のスクリプトを確認し、コードは実行しない', t => {
  const { write, check } = fixture(t)
  write('prototype/README.md', '[参照](../a%20b.txt#section) [外部](https://example.org/)')
  write('a b.txt', 'sample')
  write(html, '<script>throw Error()</script><script>const n = 1</script>')
  const result = check()
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /相対リンク 1 件/)
  assert.match(result.stdout, /JavaScript 2 件/)
})

test('リンク切れの行を示し、後続の検査を成功扱いしない', t => {
  const { write, check } = fixture(t)
  write('README.md', '[正常](README.md)\n[不明](absent.md)')
  write(html, '<script>const n = 1</script>')
  const result = check()
  assert.equal(result.status, 1)
  assert.match(result.stderr, /README.md:2 .*absent.md/)
  assert.doesNotMatch(result.stdout, /JavaScript/)
})

test.skip('コード例だけの文書では相対リンクが 0 件のため失敗する', t => {
  const { write, check } = fixture(t)
  write('README.md', '```md\n[例](README.md)\n```')
  const result = check('docs')
  assert.equal(result.status, 1)
  assert.match(result.stderr, /検査する相対リンクがありません/)
})

test('HTML コメントだけを除外し、スクリプト内のコメント記号を残す', t => {
  const { write, check } = fixture(t)
  write(html, '<!-- <script src="a.js"></script> -->\n<script>const marker = "<!--"</script>\n<!-- <script>const = 1</script> -->')
  const result = check('prototype')
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /JavaScript 1 件/)
})

for (const [name, source, error] of [
  ['スクリプトが 0 件', '<p>sample</p>', /属性のない/],
  ['コメント内にしかない', '<!-- <script>const x = 1</script> -->', /属性のない/],
  ['コメントの後の構文エラー', '<!--\n<script>1</script>\n-->\n<script>const = 1</script>', /v0\.7\.html:4/],
  ['スクリプトが空', '<script> </script>', /空のスクリプト/],
  ['2 件目が対象外', '<script>1</script><script src="a.js"></script>', /属性のない/],
  ['2 件目が構文エラー', '<script>1</script>\n<script>const = 1</script>', /v0\.7\.html:2/],
]) {
  test(name, t => {
    const { write, check } = fixture(t)
    write(html, source)
    const result = check('prototype')
    assert.equal(result.status, 1)
    assert.match(result.stderr, error)
  })
}
