// 作成端末だけで実行する。章の順序と分類は README の対応表を使う。
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const out = process.argv[2]
if (!out || process.argv.length !== 3) throw Error('空の出力先を1つ指定してください。')
const read = name => readFileSync(new URL(name, import.meta.url), 'utf8')
const layout = read('layout.html')
const css = read('print.css')
const labels = { user: '利用者', admin: '管理者' }
const pages = new Map()
const topics = new Map()
const groups = new Map()

function add(key, title, role, body) {
  if (pages.has(key)) throw Error('ページの重複 ' + key)
  const values = { title, body, role, css }
  pages.set(key, layout.replace(/{{(\w+)}}/g, (_, field) => values[field]))
}

for (const [, id, genre] of read('README.md').matchAll(/^\| ([AU]\d{2}) \| ([^|]+) \|/gm)) {
  const role = id.startsWith('A') ? 'admin' : 'user'
  const source = read(role + '/' + id + '.md')
  const title = source.match(/^## [AU]\d{2} (.+)$/m)?.[1]
  if (!title || !source.startsWith('## ' + id + ' ') || topics.has(id)
    || /[<>&]/.test(title + genre) || source.match(/^## /gm).length !== 1) {
    throw Error('章番号と見出しを確認してください ' + id)
  }
  const key = role + '-' + genre
  if (!groups.has(key)) groups.set(key, { key: 'group-' + id, role, genre, items: [] })
  const group = groups.get(key)
  const item = { id, title, group, source: source.slice(source.indexOf('\n')) }
  group.items.push(item)
  topics.set(id, item)
}

function article(item, print = false) {
  const heading = print ? 'h2' : 'h1'
  const content = print ? item.html : item.html.replace(/<(\/?)h3\b/g, '<$1h2')
  const text = content.replace(/\b[AU]\d{2}\b(?!-)/g, id => {
    if (!topics.has(id)) throw Error('参照先のない章 ' + id)
    return '<a href="' + (print ? '#' + id : id + '.html') + '">' + id + '</a>'
  })
  return `<article id="${item.id}"><small>${item.id}　／　${item.group.genre}</small>
    <${heading}>${item.title}</${heading}>${text}</article>`
}

for (const item of topics.values()) {
  item.html = execFileSync('pandoc', [
    '-f', 'markdown-raw_html-raw_tex-smart+pipe_tables', '-t', 'html5',
    '--wrap=none', '--id-prefix=' + item.id + '-',
  ], { input: item.source, encoding: 'utf8' })
    .replace(/<blockquote>\s*<p>([^<]+→[^<]+)<\/p>\s*<\/blockquote>/g, (_, text) =>
      '<ol class="flow" aria-label="作業の流れ">' +
      text.split('→').map(step => '<li>' + step.trim() + '</li>').join('') + '</ol>')
}

function list(group, current) {
  return group.items.map(({ id, title }) =>
    `<a href="${id}.html"${id === current ? ' aria-current="page"' : ''}><b>${id}</b>${title}</a>`).join('')
}

let home = '<div class="intro"><small>FaciFolio</small><h1>どの操作を調べますか？</h1></div>'
for (const [role, label] of Object.entries(labels)) {
  const categories = [...groups.values()].filter(g => g.role === role)
  const items = categories.flatMap(g => g.items)
  const files = readdirSync(new URL(role + '/', import.meta.url)).filter(f => f.endsWith('.md'))
  if (!items.length || files.length !== items.length) throw Error('対応表と原稿数が異なります ' + role)
  let cards = ''
  for (const group of categories) {
    const { key, genre } = group
    const trail = `<nav class="trail" aria-label="現在地"><a href="index.html#${role}">${label}</a> ／ <a href="${key}.html">${genre}</a></nav>`
    cards += `<section class="card"><h3><a href="${key}.html">${genre}<span aria-hidden="true">↗</span></a></h3>${list(group)}</section>`
    add(key, genre, role, `${trail}<div class="topics"><h1>${genre}</h1>${list(group)}</div>`)
    for (const item of group.items) {
      const side = `<nav class="side" aria-label="関連操作"><strong>${genre}</strong>${list(group, item.id)}<a href="index.html#${role}">← 全ジャンル</a></nav>`
      add(item.id, item.title, role, `${trail}<div class="reader">${side}${article(item)}</div>`)
    }
  }
  home += `<section class="${role}" id="${role}"><div class="row"><h2>${label}向け</h2><a href="print-${role}.html">印刷用の目次 →</a></div><div class="cards">${cards}</div></section>`
  const title = label + '向け操作マニュアル'
  const toc = items.map(t => `<a href="#${t.id}"><b>${t.id}</b>${t.title}</a>`).join('')
  add('print-' + role, title, role, `<div class="print"><h1>${title}</h1><nav>${toc}</nav>${items.map(t => article(t, true)).join('')}</div>`)
}
add('index', '目次', 'home', home)

const ids = new Map()
for (const [key, html] of pages) {
  const anchors = [...html.matchAll(/\sid="([^"]+)"/g)].map(m => m[1])
  if (new Set(anchors).size !== anchors.length || /<(script|iframe|img|object|embed)\b|@import|url\(/i.test(html)) {
    throw Error('識別子または埋め込みを確認してください ' + key)
  }
  ids.set(key, new Set(anchors))
}
for (const [key, html] of pages) {
  for (const [, link] of html.matchAll(/\shref="([^"]*)"/g)) {
    const match = link.match(/^(?:([\w-]+)\.html)?(?:#([\w-]+))?$/)
    const target = match && ids.get(match[1] || key)
    if (!link || !target || (match[2] && !target.has(match[2]))) throw Error(key + ' 参照先不明 ' + link)
  }
}
mkdirSync(out, { recursive: true })
if (readdirSync(out).length) throw Error('空の出力先を指定してください。')
for (const [key, html] of pages) writeFileSync(join(out, key + '.html'), html, { flag: 'wx' })
console.log(groups.size, '分類', topics.size, '操作', pages.size, 'ページ')
