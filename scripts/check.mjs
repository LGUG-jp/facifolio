import { execFileSync } from 'node:child_process'
import { lstatSync, readFileSync, writeSync } from 'node:fs'
import { posix } from 'node:path'
import { Script } from 'node:vm'

function projectFiles() {
  // 新規ファイルもステージする前から検査する。Git のパス区切りは Windows でも /。
  const paths = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard'], {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'inherit'],
  })
  return new Set(paths.split('\0').filter(Boolean))
}

function checkDocs(files) {
  let docs = 0
  const missing = []
  let count = 0

  for (const path of files) {
    if (!path.endsWith('.md')) continue
    const stat = lstatSync(path, { throwIfNoEntry: false })
    if (!stat) continue // 削除をステージする前も、残った文書からのリンクは下で検査する。
    if (!stat.isFile()) throw new Error(`通常のファイルではありません（${path}）`)
    docs++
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
  writeSync(1, `Markdown ${docs} ファイルの相対リンク ${count} 件を確認しました\n`)
}

function readText(path) {
  return readFileSync(path, 'utf8').replaceAll('\r\n', '\n')
}

function checkTableHeaders(files) {
  let count = 0
  const missing = []
  for (const path of files) {
    if (!path.startsWith('templates/') || !path.endsWith('.php')) continue
    const stat = lstatSync(path, { throwIfNoEntry: false })
    if (!stat) continue
    if (!stat.isFile()) throw new Error(`通常のファイルではありません（${path}）`)
    // PHP を実行せず、分岐の両側を検査する。属性内の ?> でタグを切らず、行番号も保つ。
    const html = readText(path).replace(/<\?(?:php|=)[\s\S]*?(?:\?>|$)|<!--[\s\S]*?-->/gi,
      block => block.replace(/[^\n]+/g, ' '))
    let inHead = false
    for (const tag of html.matchAll(/<(\/?thead|th)(?=[\s>])(?:[^>"']|"[^"]*"|'[^']*')*>/gi)) {
      const name = tag[1].toLowerCase()
      if (name !== 'th') {
        inHead = name === 'thead'
        continue
      }
      if (!inHead) continue
      count++
      const scope = tag[0].match(/(?:^<th)(?:[^>"']|"[^"]*"|'[^']*')*?\sscope\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/i)
      if (!/^("col"|'col'|col)$/i.test(scope?.[1])) {
        const line = html.slice(0, tag.index).split('\n').length
        missing.push(`${path}:${line} <thead> 内の <th> に scope="col" が必要です`)
      }
    }
  }
  if (!count) throw new Error('検査する列見出しがありません')
  if (missing.length) throw new Error(missing.join('\n'))
  writeSync(1, `テンプレートの列見出し ${count} 件を確認しました\n`)
}

// 単一ファイルでの利用を前提に、静的に記述された import の読込先を調べる。
function checkImports(source, path) {
  const tokens = /\/\/[^\r\n]*|\/\*[\s\S]*?\*\/|"(?:\\[\s\S]|[^"\\])*"|'(?:\\[\s\S]|[^'\\])*'|`(?:\\[\s\S]|[^`\\])*`|\w+|\S/g
  let previous = ''
  let before = ''
  for (const [token] of source.matchAll(tokens)) {
    if (token.startsWith('//') || token.startsWith('/*')) continue
    if (before === 'import' && previous === '(' && /^["'`]/.test(token) && !/^data:/i.test(token.slice(1).trimStart())) {
      throw new Error(`${path}: import に外部読込があります`)
    }
    before = previous
    previous = token
  }
}

function checkPrototype(path, catalog = false) {
  const html = readText(path)
  // コメントと script を出現順に読み、JavaScript 内のコメント記号や元の行番号を保つ。
  const elements = /<!--[\s\S]*?(?:--!?>|$)|<script>([\s\S]*?)<\/script>|<script\b|<style\b([^>]*)>([\s\S]*?)<\/style>|<a\s([^>]*)>|<link\s([^>]*)>/gi
  const styles = []
  const downloads = []
  let count = 0
  for (const match of html.matchAll(elements)) {
    if (match[0].startsWith('<!--')) continue
    const [, source, style, css, link, resource] = match
    if (resource !== undefined) {
      const href = resource.match(/(?:^|\s)href\s*=\s*["']?\s*([^\s"']+)/i)?.[1]
      const rel = resource.match(/(?:^|\s)rel\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i)
      const loads = (rel?.[1] ?? rel?.[2] ?? rel?.[3] ?? '').split(/\s+/).some(token =>
        /^(?:stylesheet|icon|apple-touch-icon|preload|modulepreload|prefetch|preconnect|dns-prefetch|manifest)$/i.test(token))
      if (loads && href && !/^(?:data:|#)/i.test(href)) throw new Error(`${path}: link に外部読込があります`)
      continue
    }
    if (style !== undefined) {
      const rules = css.replace(/\/\*[\s\S]*?\*\//g, '')
      if (/@import\b/i.test(rules) || /\burl\(\s*["']?\s*(?!data:|#)[^\s"')]/i.test(rules)) {
        throw new Error(`${path}: CSS に外部読込があります`)
      }
      if (catalog) styles.push({ name: style.match(/\sdata-file\s*=\s*(["'])(.*?)\1/i)?.[2], css })
      continue
    }
    if (link !== undefined) {
      const name = catalog && link.match(/(?:^|\s)download\s*=\s*(["'])(.*?)\1/i)?.[2]
      if (name) downloads.push({ name, href: link.match(/(?:^|\s)href\s*=\s*(["'])(.*?)\1/i)?.[2] })
      continue
    }
    if (source === undefined) throw new Error('属性のない <script> と </script> の組を確認してください')
    if (!source.trim()) throw new Error('空のスクリプトがあります')
    checkImports(source, path)
    const lineOffset = html.slice(0, match.index).split('\n').length - 1
    try {
      new Script(source, { filename: path, lineOffset })
    } catch (error) {
      if (!(error instanceof SyntaxError)) throw error
      // VM のスタックには埋め込みデータを含む行全体が出るため、位置だけを示す。
      throw new Error(`${error.stack.split('\n', 1)[0]} JavaScript 構文エラー`)
    }
    count++
  }
  if (!count) throw new Error('属性のない <script> 要素がありません')
  if (catalog) checkCatalog(styles, downloads)
  writeSync(1, `${path}: JavaScript ${count} 件の構文を確認しました\n`)
}

function unique(items, name) {
  const matches = items.filter(item => item.name === name)
  if (matches.length !== 1) throw new Error(`catalog.html: ${name} が ${matches.length} 件です（1 件必要）`)
  return matches[0]
}

function checkCatalog(styles, downloads) {
  const parts = unique(styles, 'components.css').css.split('/* ここまで controls.css */')
  if (parts.length !== 2) throw new Error('catalog.html: controls.css の終了位置を 1 か所指定してください')
  for (const [file, css] of [['tokens.css', unique(styles, 'tokens.css').css], ['controls.css', parts[0]]]) {
    const shared = readText(`public/assets/${file}`)
    if (!shared.trim() || css.replace(/^\n/, '') !== shared) {
      throw new Error(`catalog.html: ${file} の共通 CSS が一致しません`)
    }
  }

  for (const variant of ['dark', 'favicon', 'light', 'symbol']) {
    const file = `FaciFolio-A5-${variant}.svg`
    const dir = variant === 'symbol' ? 'prototype/design-system' : 'public/assets'
    const { href } = unique(downloads, file)
    const svg = readText(`${dir}/brand/${file}`)
    const url = text => `data:image/svg+xml;base64,${Buffer.from(text).toString('base64')}`
    if (!svg.trim() || (href !== url(svg) && href !== url(svg.replaceAll('\n', '\r\n')))) {
      throw new Error(`catalog.html: ${file} のダウンロード内容が一致しません`)
    }
  }
}

const args = process.argv.slice(2)
if (args.length > 1 || (args.length && !['docs', 'prototype'].includes(args[0]))) {
  throw new Error('使い方: node scripts/check.mjs [docs|prototype]')
}
if (!args.length || args[0] === 'docs') {
  const files = projectFiles()
  checkDocs(files)
  if (!args.length) checkTableHeaders(files)
}
if (!args.length || args[0] === 'prototype') {
  checkPrototype('prototype/design-system/facifolio-v4.5.html')
  checkPrototype('prototype/design-system/catalog.html', true)
}
