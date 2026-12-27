const { chromium } = require('playwright'),
  assert = require('node:assert/strict'),
  fs = require('node:fs')
const html = fs.readFileSync(require('node:path').join(__dirname, '..', 'facifolio-12.html'), 'utf8')

// 単色で不透明な背景を持つ代表部品だけを対象にする。
function contrast(el) {
  function luminance(rgb) {
    const channels = rgb.match(/^rgb\((\d+), (\d+), (\d+)\)$/)
    if (!channels) throw new Error('単色の RGB を指定してください: ' + rgb)
    const [r, g, b] = channels.slice(1).map((value) => {
      const c = Number(value) / 255
      return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
    })
    return 0.2126 * r + 0.7152 * g + 0.0722 * b
  }
  const style = getComputedStyle(el)
  const fg = luminance(style.color),
    bg = luminance(style.backgroundColor)
  return (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05)
}

;(async () => {
  const browser = await chromium.launch({
    executablePath: process.env.CHROMIUM_PATH || undefined,
    headless: true,
  })
  const errors = [],
    requests = []
  try {
    for (const width of [1366, 1024, 1920]) {
      for (const plan of 'ABCD') {
        const height = width === 1920 ? 1080 : 768
        const p = await browser.newPage({ viewport: { width, height }, locale: 'ja-JP', offline: true })
        p.setDefaultTimeout(5000)
        p.on('pageerror', (e) => errors.push(String(e)))
        p.on('request', (r) => requests.push(r.url()))
        await p.setContent(html)
        let actions = 0
        const l = (s) => p.locator(s),
          text = (s) => l(s).innerText()
        const click = (s) => {
          actions++
          return l(s).click()
        }
        const key = (k) => {
          actions++
          return p.keyboard.press(k)
        }
        const select = (s, v) => {
          actions++
          return l(s).selectOption(v)
        }
        const checkWidth = async () =>
          assert.equal(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true)
        const count = (selector) =>
          l(selector).evaluateAll(
            (els) =>
              els.filter((el) => {
                const r = el.getBoundingClientRect()
                return (
                  r.top >= 0 &&
                  r.bottom <= innerHeight &&
                  r.bottom <= (el.closest('aside,dialog')?.getBoundingClientRect().bottom ?? innerHeight)
                )
              }).length,
          )
        const active = (s) => l(s).evaluate((el) => document.activeElement === el)

        const result = { width, plan }
        await click('[data-plan=' + plan + ']')
        await checkWidth()
        assert.equal(await l('.park').count(), 300)
        const split = plan === 'C' || plan === 'D'
        result.list = await count(split ? '.park' : 'tbody tr')
        result.longName = await l('[data-park=P-0003]').evaluate(
          (el) => el.scrollWidth <= el.clientWidth && el.scrollHeight <= el.clientHeight,
        )
        assert(result.longName)
        if (plan === 'A') {
          await click('#density')
          result.compact = await count('tbody tr')
          await click('#density')
        }
        await l('#query').fill('該当なし')
        assert.equal(await l('.park').count(), 0)
        await l('#query').fill('みどり')
        await click('[data-park=P-0001]')
        if (plan === 'B') await key('Escape')
        if (plan === 'A') await click('#breadcrumb')
        assert.equal(await l('#query').inputValue(), 'みどり')
        if (split) assert.match(await text('main dl'), /P-0001/)
        assert.equal(await l('.park').count(), 2)
        await l('#query').focus()
        actions = 0
        await key('ArrowDown')
        assert(await active('[data-park=P-0001]'))
        await key('ArrowDown')
        assert(await active('[data-park=P-0002]'))
        await key('Enter')
        const detail = plan === 'B' ? 'dialog' : 'main'
        assert.match(await text(detail + ' dl'), /P-0002/)
        await checkWidth()
        result.detail = await count(detail + ' tbody tr')

        const start = plan === 'B' ? '#accept' : '#start'
        while (!(await active(start)) && actions < 15) {
          await key('Tab')
        }
        assert(await active(start))
        await key('Enter')
        assert.match(await text('main .head:first-child'), /P-0002/)
        if (plan === 'D') assert.equal(actions, 5)
        result.keysToBatch = actions
        actions = 0
        await checkWidth()

        const ratios = []
        for (const selector of ['body', '.bar', '#preview', '#filter', '#date']) {
          const ratio = await l(selector).evaluate(contrast)
          assert(ratio >= 4.5, selector + ' の文字コントラスト ' + ratio)
          ratios.push(ratio)
        }
        result.minContrast = Math.min(...ratios).toFixed(2)
        assert(
          await l('input,select').evaluateAll((fields) =>
            fields.every(
              (el) =>
                el.getAttribute('aria-label')?.trim() ||
                [...el.labels].some((label) => label.textContent.trim()),
            ),
          ),
        )
        assert.equal(await l('.inspect tr:has(.pick:checked)').count(), 0)
        assert.equal(await l('.inspect tbody tr').count(), 10)
        result.batch = await count('.inspect tbody tr')
        result.scroll = await l('.inspect').evaluate(
          (el) => el.parentElement.scrollWidth - el.parentElement.clientWidth,
        )
        assert.equal(await l('.pick:checked').count(), 0)
        assert.equal(
          await p.evaluate(() => [...document.querySelectorAll('.inspect select')].every((s) => !s.value)),
          true,
        )
        await click('#all')
        await select('#filter', 'first')
        assert.match(await text('#modalTitle'), /非表示/)
        await click('#accept')
        await click('#apply')
        assert.equal(await l('#include').isChecked(), false)
        await click('#accept')
        assert.match(await text('#modalTitle'), /既入力/)
        await click('#accept')
        assert.match(await text('#stats'), /3 \/ 10/)
        await select('#filter', 'all')
        assert.equal(await l('[data-i="2"] input:not(.pick)').inputValue(), '塗装の剥がれ')
        assert.equal(await l('[data-i="3"] select').inputValue(), '')
        await click('[data-i="9"] .pick')
        await click('[data-i="8"] .pick')
        await click('#apply')
        await click('#accept')
        assert.match(await text('#stats'), /8 \/ 10/)
        // 競合を発生させる検証設定は利用者の操作数に含めない。
        const beforeSetup = actions
        await click('#tools')
        await click('#conflict')
        await click('#accept')
        actions = beforeSetup
        await click('#preview')
        assert.match(await text('#modal'), /登録対象 8 件/)
        await click('#accept')
        result.toFirstSubmit = actions
        assert.match(await text('#modal'), /保存済み 0 件/)
        if (plan === 'B') await key('Escape')
        else await click('#accept')
        assert.equal(await l('[data-i="0"] select').inputValue(), '異常なし')
        await select('[data-i="0"] select', { label: '要修繕' })
        await click('#preview')
        assert.match(await text('#modal'), /登録対象 8 件/)
        await click('#accept')
        result.withRetry = actions
        assert(await active('#status'))
        assert.match(await text('#status'), /8 件を保存/)
        assert.equal(await l('.pick:disabled').count(), 8)
        assert.equal(await l('.pick:enabled').count(), 2)
        if (plan === 'D') {
          assert.equal(result.scroll, 0)
          await click('#back')
          assert.match(await text('main tbody'), /要修繕/)
          assert.equal(await l('#query').inputValue(), 'みどり')
          assert.equal(await l('.park[aria-current=true]').getAttribute('data-park'), 'P-0002')
        }
        await checkWidth()
        console.log(result)
        await p.close()
      }
    }
    assert.deepEqual(errors, [])
    assert.deepEqual(requests, [])
  } finally {
    await browser.close()
  }
})()
