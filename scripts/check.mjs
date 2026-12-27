import { execFileSync } from 'node:child_process'
import { lstatSync, readFileSync, writeSync } from 'node:fs'
import { posix } from 'node:path'
import { Script } from 'node:vm'

function checkDocs() {
  // 新規文書もステージする前から検査する。Git のパス区切りは Windows でも /。
  const paths = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard'], {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'inherit'],
  })
  const files = new Set(paths.split('\0').filter(Boolean))
  const docs = [...files].filter(path => path.endsWith('.md'))
  const missing = []
  let count = 0

  for (const path of docs) {
    if (!lstatSync(path).isFile()) throw new Error(`通常のファイルではありません（${path}）`)
    const markdown = readFileSync(path, 'utf8')
    let inCode = false
    for (const [index, line] of markdown.split('\n').entries()) {
      if (/^ {0,3}```/.test(line)) {
        inCode = !inCode
        continue
      }
      if (inCode) continue
      const content = line.replace(/`[^`]*`/g, '')
      for (const [, href] of content.matchAll(/\[[^\]]*\]\(([^()\s]+)\)/g)) {
        const [target] = href.split(/[?#]/)
        if (!target || /^(?:[a-z][a-z0-9+.-]*:|\/)/i.test(target)) continue
        const file = posix.join(posix.dirname(path), decodeURIComponent(target))
        count++
        if (!files.has(file) || !lstatSync(file, { throwIfNoEntry: false })?.isFile()) {
          missing.push(`${path}:${index + 1} リンク先が見つかりません（${target}）`)
        }
      }
    }
  }

  if (!count) throw new Error('検査する相対リンクがありません')
  if (missing.length) throw new Error(missing.join('\n'))
  writeSync(1, `Markdown ${docs.length} ファイルの相対リンク ${count} 件を確認しました\n`)
}

function checkPrototype() {
  const path = 'prototype/facifolio-mockup-v0.7.html'
  const html = readFileSync(path, 'utf8')
  // コメントと script を出現順に読み、JavaScript 内のコメント記号や元の行番号を保つ。
  const elements = /<!--[\s\S]*?(?:--!?>|$)|<script>([\s\S]*?)<\/script>|<script\b/gi
  let count = 0
  for (const match of html.matchAll(elements)) {
    if (match[0].startsWith('<!--')) continue
    const source = match[1]
    if (source === undefined) throw new Error('属性のない <script> と </script> の組を確認してください')
    if (!source.trim()) throw new Error('空のスクリプトがあります')
    const lineOffset = html.slice(0, match.index).split('\n').length - 1
    new Script(source, { filename: path, lineOffset })
    count++
  }
  if (!count) throw new Error('属性のない <script> 要素がありません')
  writeSync(1, `JavaScript ${count} 件の構文を確認しました\n`)
}

const args = process.argv.slice(2)
if (args.length > 1 || (args.length && !['docs', 'prototype'].includes(args[0]))) {
  throw new Error('使い方: node scripts/check.mjs [docs|prototype]')
}
if (!args.length || args[0] === 'docs') checkDocs()
if (!args.length || args[0] === 'prototype') checkPrototype()
