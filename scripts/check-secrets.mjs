import { execFileSync, spawnSync } from 'node:child_process'
import { lstatSync, mkdtempSync, rmSync, writeSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'

function git(...args) {
  return execFileSync('git', args, {
    encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'],
  }).trim()
}

function history(refs) {
  if (git('rev-parse', '--is-shallow-repository') !== 'false') {
    throw new Error('履歴が浅いため検査できません。完全な履歴を取得してください')
  }
  // log-opts には Git で解決したコミット ID だけを渡す。
  const range = refs.map(ref =>
    git('rev-parse', '--verify', '--end-of-options', ref + '^{commit}')
  ).join('..')
  const count = Number(git('rev-list', '--count', range))
  if (!(count > 0)) throw new Error('検査するコミットがありません')
  writeSync(1, `検査範囲 ${range}（${count} コミット）\n`)
  return {
    // .gitattributes の -diff によるテキストの検査漏れを防ぐ。
    args: ['git', '--log-opts=--full-history -m --text --no-ext-diff --no-textconv ' + range, '.'],
    expectedCommits: count,
    range,
  }
}

function scanMetadata({ range, expectedCommits }) {
  // Git の差分には件名・本文や作成者情報が含まれない。生の内容は標準入力だけで渡す。
  const input = execFileSync('git', [
    'log', '--no-patch', '--no-notes', '--no-show-signature', '--no-color',
    '-z', '--format=tformat:%an%n%ae%n%cn%n%ce%n%B', range, '--',
  ], { stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024 })

  // tformat の終端を数え、検査時はテキストの区切りに戻す。
  let count = 0
  for (let i = input.indexOf(0); i !== -1; i = input.indexOf(0, i + 1)) {
    input[i] = 10
    count++
  }
  if (count !== expectedCommits) throw new Error('コミット情報の取得件数が指定範囲と一致しません')
  writeSync(1, `コミット情報 ${count} 件を検査します\n`)
  return scan({ args: ['stdin'], input })
}

function target([mode, ...args]) {
  if (mode === 'git' && [1, 2].includes(args.length) && args.every(Boolean)) {
    return history(args)
  }
  if (mode === 'dir' && args.length === 1 && args[0]) {
    if (!lstatSync(args[0]).isDirectory()) throw new Error('検査対象にディレクトリを指定してください')
    return { args: ['dir', resolve(args[0])] }
  }
  throw new Error('使い方: node scripts/check-secrets.mjs git [BASE] TIP または dir TARGET')
}

function scan({ args, expectedCommits, input }) {
  // 検査対象の設定ファイルや除外指定で検査範囲を狭めない。
  const empty = mkdtempSync(join(tmpdir(), 'facifolio-gitleaks-'))
  try {
    const env = { ...process.env, GITLEAKS_CONFIG_TOML: '[extend]\nuseDefault = true' }
    delete env.GITLEAKS_CONFIG
    const result = spawnSync('gitleaks', [
      ...args, '--redact', '--no-banner', '--no-color', '--exit-code=42',
      '--ignore-gitleaks-allow', '--gitleaks-ignore-path', empty,
    ], { env, input, encoding: 'utf8', stdio: ['pipe', 'ignore', 'pipe'] })

    if (result.error?.code === 'ENOENT') throw new Error('PATH に gitleaks がありません')
    if (result.status === 42) {
      writeSync(2, '秘密情報の候補を検出しました。公開を止め、非公開で確認してください\n')
      return 1
    }
    // Gitleaks 8.30.1 は 0 バイトでも成功する。集計を確認できない場合も未検証とする。
    const bytes = result.stderr?.match(/INF scanned ~(\d+) bytes\b/)?.[1]
    if (result.error || result.status !== 0 || !Number(bytes) || /\b(WRN|ERR|FTL)\b/.test(result.stderr)) {
      throw new Error('Gitleaks の検査が未完了です。対象の内容、読み取り権限、CLI の版を確認してください')
    }
    if (input && Number(bytes) !== input.length) {
      throw new Error('コミット情報の検査量が取得したバイト数と一致しません')
    }
    if (expectedCommits !== undefined) {
      const scanned = result.stderr.match(/INF (\d+) commits scanned\b/)?.[1]
      if (Number(scanned) !== expectedCommits) {
        throw new Error(`検査したコミット数（${scanned ?? '不明'}）が指定範囲と一致しません。空コミットや未検査の差分を確認してください`)
      }
    }
    const label = input ? 'コミット情報' : expectedCommits ? 'ファイル差分' : 'ディレクトリ'
    writeSync(1, `${label}：Gitleaks の検査量は約 ${bytes} バイト、検出は 0 件です\n`)
    return 0
  } finally {
    rmSync(empty, { recursive: true, force: true })
  }
}

try {
  const source = target(process.argv.slice(2))
  const metadataStatus = source.range ? scanMetadata(source) : 0
  process.exitCode = metadataStatus || scan(source)
} catch (error) {
  // Git や OS のエラー出力は公開ログに転記しない。
  writeSync(2, (error.code || error.cmd ? 'Git の履歴と検査対象のパスを確認してください' : error.message) + '\n')
  process.exitCode = 2
}
