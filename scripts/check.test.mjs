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
  const write = (name, content) => writeFileSync(join(cwd, name), content)
  mkdirSync(join(cwd, 'prototype/design-system/brand'), { recursive: true })
  mkdirSync(join(cwd, 'public/assets/brand'), { recursive: true })
  mkdirSync(join(cwd, 'templates'))
  write(html, '<script>1</script>')
  write('public/assets/tokens.css', ':root { --ink: blue }\r\n')
  write('public/assets/controls.css', '.btn { color: var(--ink) }\r\n')
  let catalog = '<script>throw Error()</script>\n<style data-file="tokens.css">\n:root { --ink: blue }\n</style>'
    + '<style data-file="components.css">\n.btn { color: var(--ink) }\n/* ここまで controls.css */\n.example { display: flex }</style>'
  for (const [dir, variants] of [['public/assets', ['dark', 'favicon', 'light']], ['prototype/design-system', ['symbol']]]) {
    for (const variant of variants) {
      const file = `FaciFolio-A5-${variant}.svg`
      const svg = `<svg id="${variant}"/>`
      write(`${dir}/brand/${file}`, `${svg}\r\n`)
      catalog += `<a href="data:image/svg+xml;base64,${Buffer.from(`${svg}\n`).toString('base64')}" download="${file}"></a>`
    }
  }
  write(catalogPath, catalog)
  return {
    write, catalog,
    check(...args) {
      const result = spawnSync(process.execPath, [script, ...args], {
        cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'],
      })
      if (result.error) throw result.error
      return result
    },
  }
}

const html = 'prototype/design-system/facifolio-v4.5.html'
const catalogPath = 'prototype/design-system/catalog.html'

for (const [name, change, error] of [
  ['見本帳の構文エラー', s => s.replace('throw Error()', 'const = "private"'), /catalog\.html:1/],
  ['見本帳にスクリプトがない', s => s.replace(/<script>.*?<\/script>/, ''), /属性のない/],
  ['見本帳の外部 CSS', s => s + '<style>@import "https://example.org/a.css";</style>', /CSS に外部読込/],
  ['トークンの追加漏れ', s => s.replace('blue', 'blue; --accent: red'), /tokens\.css/],
  ['共通部品が先頭にない', s => s.replace('.btn', '.extra {} .btn'), /controls\.css/],
  ['見本帳にだけ末尾の規則が残る', s => s.replace('/* ここまで', '.error { color: red }\n/* ここまで'), /controls\.css/],
  ['トークンの重複', s => s + '<style data-file="tokens.css"></style>', /tokens\.css/],
  ['コメント内だけの部品', s => s.replace(/<style data-file="components.css">.*?<\/style>/s, '<!--$&-->'), /components\.css/],
  ['ロゴの保存名が逆', s => s.replace(/-(dark|light)\.svg/g, (_, v) => v === 'dark' ? '-light.svg' : '-dark.svg'), /dark\.svg/],
  ['同名の保存リンクが重複', s => s + '<a download="FaciFolio-A5-symbol.svg"></a>', /symbol\.svg/],
  ['タブ用アイコンが保存できない', s => s.replace('download="FaciFolio-A5-favicon.svg"', ''), /favicon\.svg/],
]) {
  test(name, t => {
    const { write, check, catalog } = fixture(t)
    write(catalogPath, change(catalog))
    const result = check('prototype')
    assert.equal(result.status, 1)
    assert.match(result.stderr, error)
    assert.doesNotMatch(result.stderr, /private|<svg|PHN2Zy/)
  })
}

test('相対リンクと複数のスクリプトを確認し、コードは実行しない', t => {
  const { write, check } = fixture(t)
  write('prototype/README.md', '[参照](../a%20b.txt#section) [外部](https://example.org/)')
  write('a b.txt', 'sample')
  write('templates/table.php', `<table><thead><tr><!-- <th>非表示</th> -->
    <?php if ($config): ?><th data-label="<?= html($label) ?>" scope="col">状態</th>
    <?php else: ?><th
      scope='col'>対象</th><?php endif ?>
    </tr></thead><tbody><tr><th scope="row">行</th></tr></tbody></table>`)
  write(html, '<a href="https://example.org/">参考</a><link href="https://example.org/" rel="canonical"><style>svg { fill: url(#ink) }</style>'
    + '<script>throw Error()</script><script>const s = \'import("./x")\'; // import("./y")\n</script>')
  const result = check()
  assert.equal(result.status, 0, result.stderr)
  assert.match(result.stdout, /相対リンク 1 件/)
  assert.match(result.stdout, /列見出し 2 件/)
  assert.match(result.stdout, /facifolio-v4\.5\.html: JavaScript 2 件/)
  assert.match(result.stdout, /catalog\.html: JavaScript 1 件/)
})

test('PHP 分岐内の列見出しの scope 漏れと行指定を元の行番号で示す', t => {
  const { write, check } = fixture(t)
  write('README.md', '[参照](README.md)')
  write('templates/table.php', `<table><thead><tr>
    <?php if ($config): ?><th>状態</th>
    <?php else: ?><th data-scope="col" title='例 scope="col"' scope="row">対象</th><?php endif ?>
    </tr></thead></table>`)
  const result = check()
  assert.equal(result.status, 1)
  assert.match(result.stderr, /templates\/table\.php:2 .*scope="col"/)
  assert.match(result.stderr, /templates\/table\.php:3 .*scope="col"/)
})

test('リンク切れの行を示し、後続の検査を成功扱いしない', t => {
  const { write, check } = fixture(t)
  write('README.md', '[正常](README.md)\n[不明](absent.md)')
  const result = check()
  assert.equal(result.status, 1)
  assert.match(result.stderr, /README.md:2 .*absent.md/)
  assert.doesNotMatch(result.stdout, /JavaScript/)
})

test('コード例だけの文書では相対リンクが 0 件のため失敗する', t => {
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
  ['コメントの後の構文エラー', '<!--\n<script>1</script>\n-->\n<script>const = 1</script>', /v4\.5\.html:4/],
  ['スクリプトが空', '<script> </script>', /空のスクリプト/],
  ['2 件目が対象外', '<script>1</script><script src="a.js"></script>', /属性のない/],
  ['2 件目が構文エラー', '<script>1</script>\n<script>const = 1</script>', /v4\.5\.html:2/],
  ['外部スクリプト', '<script>1</script><script src="https://example.org/a.js"></script>', /属性のない/],
  ['外部モジュール', '<script>import("https://example.org/a.js")</script>', /import に外部読込/],
  ['コメントを挟んだ外部モジュール', '<script>import(/* 注記 */ "./x.js")</script>', /import に外部読込/],
  ['外部スタイルシート', '<script>1</script><link rel="stylesheet" href="//example.org/a.css">', /link に外部読込/],
  ['外部フォント', '<script>1</script><style>@font-face { src: url("https://example.org/a.woff2") }</style>', /CSS に外部読込/],
]) {
  test(name, t => {
    const { write, check } = fixture(t)
    write(html, source)
    const result = check('prototype')
    assert.equal(result.status, 1)
    assert.match(result.stderr, error)
  })
}
