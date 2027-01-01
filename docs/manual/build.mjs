// 原稿を役割別の単一 HTML にする。アプリの実行時には使用しない。
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'

const out = process.argv[2]
if (!out || process.argv.length !== 3) throw Error('出力先を1つ指定してください。')
const read = file => readFileSync(new URL(file, import.meta.url), 'utf8')
const index = read('README.md')
const css = read('print.css')
const version = '3f47508'
const documents = []
for (const [role, prefix, title] of [['admin', 'A', '管理者向け操作マニュアル'], ['user', 'U', '利用者向け操作マニュアル']]) {
  const chapters = []
  const source = read(role + '.md').replace(/^## (.+)$/gm, (_, text) => {
    const id = text.slice(0, 3)
    if (!new RegExp('^' + prefix + '[0-9]{2}$').test(id) || chapters.includes(id)
      || !index.includes('| ' + id + ' |')) throw Error('章番号と対応表を確認してください。' + text)
    chapters.push(id)
    return '## ' + text + ' {#' + id + '}'
  })
  const mapped = [...index.matchAll(/^\| ([AU]\d{2}) \|/gm)].map(m => m[1]).filter(id => id.startsWith(prefix))
  if (!chapters.length || chapters.join() !== mapped.join()) throw Error('章の数または順序が対応表と異なります。')
  const html = execFileSync('pandoc', [
    '-f', 'markdown-raw_html-raw_tex-smart+pipe_tables', '-t', 'html5', '--wrap=none',
    '--section-divs', '--toc', '--toc-depth=2', '--template', fileURLToPath(new URL('layout.html', import.meta.url)),
    '-M', 'title=' + title, '-V', 'version=' + version, '-V', 'style=' + css,
  ], { input: source, encoding: 'utf8' })
  const ids = [...html.matchAll(/\sid="([^"]+)"/g)].map(m => m[1])
  const links = [...html.matchAll(/\shref="([^"]*)"/g)].map(m => m[1])
  if (new Set(ids).size !== ids.length || chapters.some(id => !links.includes('#' + id))
      || links.some(url => !url.startsWith('#') || !ids.includes(url.slice(1)))
      || /<(script|iframe|img|object|embed)\b|@import|url\(/i.test(html)) {
    throw Error('閉域用 HTML のリンクまたは埋め込みを確認してください。')
  }
  documents.push([role, html, chapters.length])
}
mkdirSync(out, { recursive: true })
for (const [role, html, count] of documents) {
  writeFileSync(join(out, role + '.html'), html, { flag: 'wx' })
  console.log(role, count, '章')
}
