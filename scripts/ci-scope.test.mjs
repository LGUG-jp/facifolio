import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, renameSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { isLight } from './ci-scope.mjs'

const script = fileURLToPath(new URL('./ci-scope.mjs', import.meta.url))

function repository(t) {
  const cwd = mkdtempSync(join(tmpdir(), 'facifolio-scope-'))
  t.after(() => rmSync(cwd, { recursive: true, force: true }))
  // 親のインデックスや作業ツリーを変更しない。
  const env = Object.fromEntries(Object.entries(process.env).filter(([key]) => !key.startsWith('GIT_')))
  const options = { cwd, env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
  const git = (...args) => execFileSync('git', ['-c', 'core.hooksPath=.no-hooks', ...args], options).trim()
  const add = path => {
    mkdirSync(dirname(join(cwd, path)), { recursive: true })
    writeFileSync(join(cwd, path), 'sample\n')
  }
  const commit = () => {
    git('add', '-A')
    git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
      '-c', 'commit.gpgsign=false', 'commit', '-qm', 'test')
    return git('rev-parse', 'HEAD')
  }
  git('init', '-q')
  add('src/app.php')
  const base = commit()
  const detect = (from = base) => execFileSync(process.execPath, [script, 'detect', from],
    options).trim()
  return { cwd, add, commit, detect }
}

test('文書・試作の混在と日本語・空白のあるパスは軽量検査', t => {
  const { add, commit, detect } = repository(t)
  add('README.md')
  add('docs/adr/試験 手順.md')
  commit()
  assert.equal(detect(), 'scope=light')
  add('prototype/design-system/catalog.html')
  add('prototype/design-system/tests/example.cjs')
  commit()
  assert.equal(detect(), 'scope=light')
})

test('Windows で展開できない名前や長いパスは文書・試作でも全検証', () => {
  for (const path of ['docs/12:30.md', 'docs/AuX.md', 'prototype/COM1.js', 'docs/nul /例.md',
    'docs/LPT0.md', 'docs/末尾./例.md', 'docs/ab\\cd.md', 'docs/a?.md', `docs/${'a'.repeat(215)}.md`]) {
    assert.equal(isLight(path), false, path)
  }
  assert.equal(isLight('docs/auxiliary/概要.md'), true)
})

test('最後のコミットが文書だけでも、先行する本体変更を含めて全検証', t => {
  const { add, commit, detect } = repository(t)
  add('public/assets/ledger.js')
  commit()
  add('docs/test.md')
  commit()
  assert.equal(detect(), 'scope=full')
})

test('本体から文書への移動では削除側も検査する', t => {
  const { cwd, commit, detect } = repository(t)
  renameSync(join(cwd, 'src/app.php'), join(cwd, 'README.md'))
  commit()
  assert.equal(detect(), 'scope=full')
})

test('配布対象の通知、検証設定、未知のファイルは個別に全検証', t => {
  const { add, commit, detect } = repository(t)
  let from
  for (const path of ['THIRD_PARTY_NOTICES.md', '.github/workflows/verify.yml', 'scripts/check.mjs',
    'docs/build.php', 'prototype/.gitattributes', 'other.md']) {
    add(path)
    const next = commit()
    assert.equal(detect(from), 'scope=full', path)
    from = next
  }
})

test('差分なし・不正な基点・取得できない基点は全検証', t => {
  const { detect } = repository(t)
  assert.equal(detect(), 'scope=full')
  assert.equal(detect(''), 'scope=full')
  assert.equal(detect('0'.repeat(40)), 'scope=full')
})

test('検査範囲の判定成功と、範囲ごとに必要な結果の組だけを許可する', () => {
  for (const [detection, mode, php, windows, expected] of [
    ['success', 'light', 'skipped', 'skipped', 0],
    ['success', 'full', 'success', 'success', 0],
    ['success', 'light', 'failure', 'skipped', 1],
    ['success', 'light', 'skipped', 'cancelled', 1],
    ['success', 'full', 'skipped', 'success', 1],
    ['success', 'full', 'success', 'skipped', 1],
    ['success', 'full', 'success', 'failure', 1],
    ['success', 'full', 'cancelled', 'success', 1],
    ['failure', 'light', 'skipped', 'skipped', 1],
    ['cancelled', 'full', 'success', 'success', 1],
    ['success', '', 'skipped', 'skipped', 1],
    ['success', 'unknown', 'success', 'success', 1],
  ]) {
    const args = [detection, mode, php, windows, 'success']
    const result = spawnSync(process.execPath, [script, 'verify', ...args])
    if (result.error) throw result.error
    assert.equal(result.status, expected, args.join('/'))
  }
  for (const mode of ['light', 'full']) {
    const required = mode === 'light' ? 'skipped' : 'success'
    for (const checks of ['failure', 'skipped', 'cancelled', '']) {
      const args = ['success', mode, required, required, checks]
      const result = spawnSync(process.execPath, [script, 'verify', ...args])
      if (result.error) throw result.error
      assert.equal(result.status, 1, args.join('/'))
    }
  }
})
