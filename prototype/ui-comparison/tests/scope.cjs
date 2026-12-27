const { chromium } = require('playwright'),
  assert = require('node:assert/strict'),
  fs = require('node:fs')
const html = fs.readFileSync(require('node:path').join(__dirname, '..', 'facifolio-12.html'), 'utf8')
;(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined })
  try {
    const errors = []
    const requests = []
    for (const mode of 'ABC') {
      const p = await b.newPage({ viewport: { width: 1024, height: 768 }, locale: 'ja-JP', offline: true })
      p.on('pageerror', (e) => errors.push(String(e)))
      p.on('request', (r) => requests.push(r.url()))
      p.setDefaultTimeout(5000)
      await p.setContent(html)
      const l = (s) => p.locator(s),
        click = (s) => l(s).click(),
        select = (s, v) => l(s).selectOption(v),
        text = (s) => l(s).innerText()
      const open = async (pId) => {
        await click('[data-park=' + pId + ']')
        await click(mode === 'B' ? '#accept' : '#start')
      }
      await click('[data-plan=' + mode + ']')
      if (mode === 'A') {
        await click('#toggle')
        assert.equal(await l('dialog nav').isVisible(), true)
        await p.keyboard.press('Escape')
        assert(await l('#toggle').evaluate((x) => document.activeElement === x))
      }
      for (const v of ['0', '1', '2']) {
        await click('#tools')
        await select('#access', v)
        await click('#accept')
        assert.equal(await l('#switch').count(), v === '2' ? 1 : 0)
        assert.equal(await l('.park').count(), v === '0' ? 0 : 300)
      }
      await select('#switch', 'facility')
      assert.equal(await l('.park').count(), 0)
      assert.match(await text('main'), /閲覧のみ/)
      await select('#switch', 'park')
      await l('#query').fill('ミドリ')
      await select('#area', '西部')
      assert.equal(await l('.park').count(), 1)
      await open('P-0002')
      await click('#all')
      await click('#apply')
      await click('#cancel')
      assert.equal(await l('[data-i="2"] select').inputValue(), '')
      await click('#apply')
      await click('#accept')
      await select('#filter', 'first')
      await click('#cancel')
      assert.equal(await l('.pick').count(), 10)
      await select('#filter', 'first')
      await click('#accept')
      await click('#preview')
      assert.equal(await l('#include').isChecked(), false)
      await click('#accept')
      assert.match(await text('#modal'), /登録対象 3 件/)
      await click('#accept')
      assert.equal(await l('.pick:disabled').count(), 3)
      assert.equal(await l('.pick:enabled').count(), 7)
      assert.equal(await l('[data-i="8"] select').inputValue(), '異常なし')
      assert.match(await text('#status'), /未保存の判定 7 件/)
      await select('#switch', 'facility')
      await click('#cancel')
      assert.equal(await l('#switch').inputValue(), 'park')
      assert.equal(await l('[data-i="8"] select').inputValue(), '異常なし')
      await select('#filter', 'first')
      await click('#accept')
      await click('#preview')
      await click('#include')
      await click('#accept')
      assert.match(await text('#modal'), /登録対象 7 件/)
      await click('#accept')
      assert.equal(await l('.pick:disabled').count(), 10)
      await select('#switch', 'facility')
      await select('#switch', 'park')
      await open('P-0001')
      assert.equal(await l('.pick:disabled').count(), 0)
      assert.equal(await l('[data-i="8"] select').inputValue(), '')
      await l('[data-i="0"] input:not(.pick)').fill('テスト入力')
      await p.keyboard.press('Enter')
      assert(await l('[data-i="1"] select').evaluate((x) => document.activeElement === x))
      await select('#switch', 'facility')
      await click('#accept')
      assert.equal(await l('.inspect').count(), 0)
      assert.equal(await l('.park').count(), 0)
      console.log(mode, 'OK')
      await p.close()
    }
    assert.deepEqual(errors, [])
    assert.deepEqual(requests, [])
  } finally {
    await b.close()
  }
})()
