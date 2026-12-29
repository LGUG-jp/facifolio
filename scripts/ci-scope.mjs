import { execFileSync } from 'node:child_process'
import { writeSync } from 'node:fs'
import { pathToFileURL } from 'node:url'

// THIRD_PARTY_NOTICES.md は配布物に含む。ルートの文書は個別に列挙する。
const documents = new Set(['README.md', 'AGENTS.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'SECURITY.md'])

export function isLight(path) {
  // Linux で追加できても Windows で展開できない文書を、チェックアウトの対象から外さない。
  if (path.length > 220 || /[<>:"\\|?*\x00-\x1f\ufffd]/.test(path)) return false
  for (const name of path.split('/')) {
    if (/[. ]$/.test(name) || /^(con|prn|aux|nul|conin\$|conout\$|(?:com|lpt)[0-9¹²³]) *(?:\.|$)/i.test(name)) return false
  }
  return documents.has(path) ||
    (path.startsWith('docs/') && path.endsWith('.md')) ||
    (path.startsWith('prototype/') && /\.(md|html|css|js|cjs)$/.test(path))
}

function scope(base) {
  if (!/^[a-f0-9]{40}$/.test(base)) return 'full'
  // マージ結果とイベントの基点を比較する。移動は削除と追加に分け、両方を検査する。
  let diff
  try {
    diff = execFileSync('git', [
      'diff', '--no-renames', '--no-ext-diff', '--ignore-submodules=none',
      '--name-only', '-z', base, 'HEAD', '--',
    ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] })
  } catch {
    writeSync(2, '差分を取得できないため全検証を実行します\n')
    return 'full'
  }
  if (!diff.endsWith('\0')) return 'full'
  const paths = diff.slice(0, -1).split('\0')
  return paths.every(isLight) ? 'light' : 'full'
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [command, ...args] = process.argv.slice(2)
  if (command === 'detect' && args.length === 1) {
    writeSync(1, 'scope=' + scope(args[0]) + '\n')
  } else if (command === 'verify' && args.length === 5) {
    const [detection, mode, php, windows, checks] = args
    const expected = mode === 'light' ? 'skipped' : mode === 'full' ? 'success' : null
    if (detection !== 'success' || checks !== 'success' || !expected || php !== expected || windows !== expected) {
      throw new Error('検査範囲とジョブ結果が一致しません')
    }
    writeSync(1, mode === 'light'
      ? '文書・試作のみ。PHP、Windows、ZIP・Docker は対象外です\n'
      : '全検証。PHP、Windows、共通検査・配布検査の成功を確認しました\n')
  } else {
    throw new Error('使い方: detect BASE | verify DETECTION SCOPE PHP WINDOWS CHECKS')
  }
}
