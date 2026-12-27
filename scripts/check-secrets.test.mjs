import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const script = fileURLToPath(new URL('./check-secrets.mjs', import.meta.url))

function fixture(t) {
  const cwd = mkdtempSync(join(tmpdir(), 'facifolio-secrets-'))
  t.after(() => rmSync(cwd, { recursive: true, force: true }))
  // 検査用の履歴は一時リポジトリ内だけで作る。
  const env = { ...process.env }
  for (const key of Object.keys(env)) {
    if (key.startsWith('GIT_')) delete env[key]
  }
  const options = { cwd, env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
  const git = (...args) => execFileSync('git', [
    '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
    '-c', 'commit.gpgSign=false', '-c', 'core.hooksPath=.no-hooks', ...args,
  ], options).trim()
  git('init', '-q')
  const write = (name, text) => writeFileSync(join(cwd, name), text)
  // 実在する認証情報を使わず、標準ルールが検出する形式を実行時に組み立てる。
  const value = 'ghp_' + randomBytes(18).toString('hex')
  return {
    value, write, git,
    mkdir: name => mkdirSync(join(cwd, name)),
    commit(text, message = 'fixture') {
      write('sample.txt', text)
      git('add', 'sample.txt')
      git('commit', '-qm', message)
      return git('rev-parse', 'HEAD')
    },
    check(status, ...args) {
      const result = spawnSync(process.execPath, [script, ...args], options)
      if (result.error) throw result.error
      assert.ok(!(result.stdout + result.stderr).includes(value), '検査用の値が出力されました')
      assert.equal(result.status, status, result.stderr)
      if (status === 1) assert.match(result.stderr, /候補を検出/)
      if (status === 0) assert.match(result.stdout, /検出は 0 件/)
      return result.stderr
    },
  }
}

test('途中で追加して削除した値を検出し、最終状態と区別する', t => {
  const { commit, value, check } = fixture(t)
  const base = commit('clean\n')
  commit('token = ' + value + '\n')
  const tip = commit('clean\n')
  check(0, 'git', base)
  check(1, 'git', base, tip)
  check(1, 'git', tip)
  check(0, 'dir', '.')
})

test('件名だけにある値を検出し、検査範囲の基点より前には遡らない', t => {
  const { commit, value, check } = fixture(t)
  const base = commit('first\n', 'token = ' + value)
  const tip = commit('second\n', '通常の変更')
  check(1, 'git', tip)
  check(0, 'git', base, tip)
})

test('途中のコミット本文だけにある値を検出し、作業ディレクトリと区別する', t => {
  const { commit, value, check } = fixture(t)
  const base = commit('first\n')
  commit('second\n', '更新\n\ntoken = ' + value)
  const tip = commit('third\n')
  check(1, 'git', base, tip)
  check(0, 'dir', '.')
})

test('ファイルとメッセージに含まれない作成者名の値も検出する', t => {
  const { git, value, write, check } = fixture(t)
  write('sample.txt', 'clean\n')
  git('add', 'sample.txt')
  git('commit', '-qm', 'fixture', '--author', `Fixture ${value} <fixture@example.invalid>`)
  check(1, 'git', 'HEAD')
})

test('生成物だけに含まれる値を、対象内の除外指定にかかわらず検出する', t => {
  const { commit, check, mkdir, value, write } = fixture(t)
  const tip = commit('clean\n')
  mkdir('dist')
  write('dist/.gitleaks.toml', '[allowlist]\npaths = ["bundle.js"]\n')
  write('dist/bundle.js', 'const token = "' + value + '"; // gitleaks:allow\n')
  check(0, 'git', tip)
  check(1, 'dir', 'dist')
})

test('0 コミット、存在しない参照、空のディレクトリは未検証とする', t => {
  const { commit, check, mkdir } = fixture(t)
  const tip = commit('clean\n')
  check(2, 'git', tip, tip)
  check(2, 'git', 'missing-ref')
  mkdir('empty')
  check(2, 'dir', 'empty')
})

test('Git と検査結果のコミット数が異なる場合は未検証とする', t => {
  const { commit, git, check } = fixture(t)
  commit('clean\n')
  git('commit', '--allow-empty', '-qm', 'empty')
  assert.match(check(2, 'git', 'HEAD'), /コミット数/)
})

test('Git の差分表示を無効にしたテキストの途中の値も検出する', t => {
  const { commit, git, write, check, value } = fixture(t)
  write('.gitattributes', 'hidden.txt -diff\n')
  git('add', '.gitattributes')
  const base = commit('initial\n')
  write('hidden.txt', 'token = ' + value + '\n')
  git('add', 'hidden.txt')
  commit('second\n')
  write('hidden.txt', 'clean\n')
  git('add', 'hidden.txt')
  const tip = commit('final\n')
  check(1, 'git', base, tip)
  check(0, 'dir', '.')
})
