// 作成端末用。アプリ・見本帳と同じ素材を読み、閉域端末用のフォルダーを作る。
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { comparison, sequence, example } from './diagrams.mjs'

const [, , out, onboarding] = process.argv
if (!out || process.argv.length > 4) throw Error('出力先と、必要なら導入資料のフォルダーを指定してください。')
const read = name => readFileSync(new URL(name, import.meta.url), 'utf8')
const asset = name => read('../../public/assets/' + name)
const layout = read('layout.html')
const catalog = read('../../prototype/design-system/catalog.html')
const town = catalog.match(/<svg class="ff-town".*?<\/svg>/s)?.[0]
if (!town) throw Error('見本帳の街並みを確認してください。')
const logo = asset('brand/FaciFolio-A5-dark.svg')
const icons = new Map()
for (const file of [catalog, asset('icons/ui.svg')]) {
  for (const [symbol, id] of file.matchAll(/<symbol id="([^"]+)".*?<\/symbol>/gs)) icons.set(id, symbol)
}
const icon = key => `<svg class="icon" aria-hidden="true"><use href="#i-${key}"/></svg>`
const files = new Map([
  ['guide.css', [asset('tokens.css'), asset('controls.css'), read('print.css')].join('\n')],
  ['guide.js', read('guide.js')],
])
const groups = new Map()
const topics = new Map()
const labels = { user: '利用者向け', admin: '管理者向け' }
const genreIcons = { U01: 'ledger', U04: 'inspection', U09: 'utility', U12: 'info',
  A01: 'account', A04: 'settings', A06: 'grid', S01: 'facility' }
const escape = s => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;')

function markdown(source, id) {
  return execFileSync('pandoc', [
    '-f', 'markdown-raw_html-raw_tex-smart+pipe_tables', '-t', 'html5',
    '--wrap=none', '--id-prefix=' + id + '-',
  ], { input: source, encoding: 'utf8' }).replace(/ style="width: [0-9]*%"/g, '')
}

function register(role, genre, id, title, source) {
  const key = role + '-' + genre
  if (!groups.has(key)) groups.set(key, { key: 'group-' + id, role, genre, icon: genreIcons[id], items: [] })
  const group = groups.get(key)
  const flows = [...source.matchAll(/^> (.*→.*)$/gm)]
  if (!title || topics.has(id) || !group.icon || flows.length !== 1 || /[<>&"]/.test(title + genre)) {
    throw Error('章番号・分類・図解を確認してください ' + id)
  }
  const steps = flows[0][1].split('→').map(s => escape(s.trim()))
  if (steps.length < 3 || steps.length > 5 || steps.some(s => !s || s.length > 12)) throw Error('図の長さ ' + id)
  const html = markdown(source.replace(flows[0][0], ''), id)
  const figure = id === 'U02' ? comparison() : sequence(steps)
  const item = { id, title, group, html, figure, keywords: steps.join(' ') }
  group.items.push(item)
  topics.set(id, item)
}

for (const [, id, genre] of read('README.md').matchAll(/^\| ([AU]\d{2}) \| ([^|]+) \|/gm)) {
  const role = id.startsWith('A') ? 'admin' : 'user'
  const source = read(role + '/' + id + '.md')
  if (!source.startsWith('## ' + id + ' ') || source.match(/^## /gm).length !== 1) throw Error('章見出し ' + id)
  register(role, genre, id, source.slice(7, source.indexOf('\n')), source.slice(source.indexOf('\n')))
}

let intro = ''
let printIntro = ''
if (onboarding) {
  labels.setup = '導入ガイド'
  const source = readFileSync(join(onboarding, 'README.md'), 'utf8').replaceAll('\r\n', '\n')
  const [lead, ...chapters] = source.split(/^## /m)
  if (chapters.length !== 5) throw Error('導入ガイドの章数を確認してください。')
  for (const file of ['onboarding.xlsx', 'parks.csv']) files.set(file, readFileSync(join(onboarding, file)))
  // リポジトリ内の技術資料は閉域配布物の外にあるため、参照名だけ残す。
  intro = markdown(lead.slice(lead.indexOf('\n')).replace(/\[([^\]]+)\]\(\.\.\/([\w-]+\.md)\)/g, '$1'), 'intro')
  // 印刷用 HTML は PDF に変換しても作成端末の URL を持ち出さない。
  printIntro = intro.replace(/<a href="(onboarding\.xlsx|parks\.csv)">([^<]+)<\/a>/g, '$2（$1）')
  for (const [n, chapter] of chapters.entries()) {
    const match = chapter.match(/^(\d)　(.+)$/m)
    if (!match || Number(match[1]) !== n + 1) throw Error('導入ガイドの章順を確認してください。')
    register('setup', '設定とデータ移行', 'S0' + match[1], match[2], chapter.slice(chapter.indexOf('\n')))
  }
}

const byRole = role => [...groups.values()].filter(g => g.role === role)
const link = (key, text) => `<a href="${key}.html">${text}</a>`
const navLink = (key, name, symbol, current) =>
  `<a class="ff-nav-item" href="${key}.html"${current === key ? ' aria-current="page"' : ''}>${icon(symbol)}${name}</a>`

function page(key, title, body, current = key, parent = '') {
  const nav = navLink('index', '目次', 'home', current) + Object.entries(labels).map(([role, name]) =>
    '<h2>' + name + '</h2>' + byRole(role).map(g => navLink(g.key, g.genre, g.icon, current)).join('')).join('')
  const crumb = [link('index', '操作ガイド'), parent, '<b>' + title + '</b>'].filter(Boolean).join(icon('right'))
  const values = { logo, title, nav, body, crumb, close: icon('close'), ok: icon('ok'), panel: icon('panel'), print: icon('print') }
  const html = layout.replace(/{{(\w+)}}/g, (_, field) => field === 'symbols' ? '{{symbols}}' : values[field])
  const used = new Set([...html.matchAll(/<use href="#(i-[\w-]+|scene-[\w-]+)"/g)].map(m => m[1]))
  const symbols = []
  for (const name of used) {
    const symbol = icons.get(name)
    if (!symbol) throw Error('図形がありません ' + name)
    symbols.push(symbol)
    for (const [, ref] of symbol.matchAll(/<use href="#([^"]+)"/g)) used.add(ref)
  }
  if (files.has(key + '.html')) throw Error('重複 ' + key)
  files.set(key + '.html', html.replace('{{symbols}}', () => symbols.join('')))
}

function article(item, print = false) {
  const { id, group, title, figure } = item
  const heading = print ? 'h2' : 'h1'
  const source = print ? item.html : item.html.replace(/<(\/?)h3\b/g, '<$1h2')
  const html = source.replace(/\b[AU]\d{2}\b(?!-)/g, ref => {
    if (!topics.has(ref)) throw Error('参照先のない章 ' + ref)
    return '<a href="' + (print && topics.get(ref).group.role === group.role ? '#' + ref : ref + '.html') + '">' + ref + '</a>'
  })
  const scene = ['U02','U04','U05','U06','U08','S04'].includes(id) ? 'park'
    : ['A05','S02'].includes(id) ? 'facility' : ''
  const art = scene ? `<svg aria-hidden="true" viewBox="0 0 132 72"><use href="#scene-${scene}"/></svg>` : ''
  const text = html.split('<blockquote>')[0]
  const note = html.slice(text.length).trim()
  return `<article id="${id}"><div class="summary"><div><div class="eyebrow">${labels[group.role]}　/　${id}</div>
    <${heading}>${title}</${heading}></div>${art}</div>
    <div class="split"><div class="copytext">${text}</div><div class="figures">${figure}${example(id)}</div></div>
    ${note ? '<aside>' + icon('info') + note + '</aside>' : ''}</article>`
}

function list(g) {
  return g.items.map(t => `<a class="topic" data-key="${t.id} ${t.keywords}" id="to-${t.id}" href="${t.id}.html">${t.title}${icon('right')}</a>`).join('')
}
const back = (url, label) => `<a href="${url}" class="ff-btn back">${icon('left')}${label}</a>`
let tabs = ''
let panels = ''
for (const [role, label] of Object.entries(labels)) {
  const categories = byRole(role)
  const items = categories.flatMap(g => g.items)
  if (role !== 'setup') {
    const count = readdirSync(new URL(role + '/', import.meta.url)).filter(f => f.endsWith('.md')).length
    if (!count || count !== items.length) throw Error('対応表と原稿数が異なります ' + role)
  }
  tabs += `<a href="#${role}" data-tab="${role}">${label}</a>`
  const columns = ['', '']
  for (const [index, g] of categories.entries()) {
    const heading = icon(g.icon) + g.genre
    columns[index % 2] += `<section><h2>${link(g.key, heading)}</h2>${list(g)}</section>`
    page(g.key, g.genre, `<h1>${heading}</h1>${list(g)}${role === 'setup' ? intro : ''}${back('index.html#' + role, '目次に戻る')}`)
    for (const t of g.items) {
      page(t.id, t.title, article(t) + back('index.html#to-' + t.id, '目次に戻る'), g.key, link(g.key, g.genre))
    }
  }
  if (role === 'setup') columns[1] = '<div class="intro">' + intro + '</div>'
  const title = role === 'setup' ? label : label + '操作マニュアル'
  panels += `<div id="${role}" data-role><div class="columns"><div>${columns.join('</div><div>')}</div></div>
    <a class="ff-btn" href="print-${role}.html">${icon('print')}${title}をまとめて印刷</a></div>`
  const toc = items.map(t => `<a class="topic" href="#${t.id}">${t.id}　${t.title}</a>`).join('')
  page('print-' + role, title, `<div class="book"><h1>${title}</h1><nav>${toc}</nav>
    ${role === 'setup' ? printIntro : ''}${items.map(t => article(t, true)).join('')}</div>`)
}

page('index', '目次', `<div class="cover"><div class="copy"><div class="eyebrow">FACIFOLIO　/　HELP</div>
  <h1>操作ガイド</h1><form role="search"><input type="search" class="ff-control" placeholder="操作名やキーワードを入力" aria-label="操作名やキーワード">
  <button class="ff-btn ff-main">${icon('search')}検索</button></form></div>${town}</div>
  <nav class="tabs" aria-label="読者">${tabs}<span id="count" role="status"></span></nav>${panels}
  <p id="empty" hidden>該当する操作がありません。キーワードを短くして検索してください。</p>`)

// 出力前に全リンク、SVG の参照先、原稿由来の埋め込みを検査する。
for (const [file, html] of files) {
  if (!file.endsWith('.html')) continue
  const ids = [...html.matchAll(/\sid="([^"]+)"/g)].map(m => m[1])
  if (ids.length !== new Set(ids).size || /<(iframe|img|object|embed|script(?! defer src="guide.js">))\b/i.test(html)) throw Error(file)
  for (const [, url] of html.matchAll(/\b(?:href|src)="([^"]*)"/g)) {
    const [path, hash] = url.split('#')
    const target = files.get(path || file)
    if (!url || !target || (hash && !target.includes('id="' + hash + '"'))) throw Error(file + ' 参照先不明 ' + url)
  }
}
mkdirSync(out, { recursive: true })
if (readdirSync(out).length) throw Error('空の出力先を指定してください。')
for (const [key, data] of files) writeFileSync(join(out, key), data, { flag: 'wx' })
console.log(groups.size, '分類', topics.size, '操作', [...files.keys()].filter(k => k.endsWith('.html')).length, 'ページ')
