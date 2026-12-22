// Run with --local <Vite outDir> for the built files or --preview for Railway.
// Both modes reject API calls, non-GET requests, redirects off preview and page errors.
import { chromium } from 'playwright-core'
import { strict as assert } from 'node:assert'
import { mkdir } from 'node:fs/promises'
import { resolve, sep } from 'node:path'

const origin = 'https://bookboll-marketplace-preview.up.railway.app'
const [mode, dir] = process.argv.slice(2)
if (mode !== '--preview' && !(mode === '--local' && dir)) throw Error('Use --preview or --local <build directory>')
const local = mode === '--local' ? resolve(dir) : null
const evidence = process.env.EVENT_EVIDENCE
if (evidence) await mkdir(evidence, { recursive: true })
const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL || 'chrome' })
const errors = []
const checked = []
const screens = ['host', 'player', 'confirmed', 'venue', 'wallet']
async function run(width, theme, lang, scale = 1) {
  const name = [width, theme, lang, scale > 1 ? 'large' : ''].filter(Boolean).join('-')
  const mobile = width < 600
  const context = await browser.newContext({
    viewport: { width, height: mobile ? 844 : 960 }, isMobile: mobile, hasTouch: mobile,
    colorScheme: theme, reducedMotion: 'reduce', locale: lang, serviceWorkers: 'block',
  })
  const page = await context.newPage()
  page.setDefaultTimeout(8000)
  page.on('pageerror', e => errors.push(name + ' ' + e.message))
  await page.route('**/*', async route => {
    const req = route.request()
    const url = new URL(req.url())
    if (req.method() === 'GET' && url.origin === origin &&
        /^\/(events-preview\/|logo\.svg|assets\/[\w.-]+)$/.test(url.pathname)) {
      if (!local) return route.continue()
      const file = resolve(local, '.' + url.pathname.replace(/\/$/, '/index.html'))
      assert(file.startsWith(local + sep))
      return route.fulfill({ path: file })
    }
    if (['fonts.googleapis.com', 'fonts.gstatic.com'].includes(url.hostname)) return local ? route.abort() : route.continue()
    errors.push(name + ' Unexpected resource ' + url.origin + url.pathname)
    return route.abort()
  })
  const click = selector => page.locator(selector).click()
  const exists = async selector => (await page.locator(selector).count()) > 0
  const read = selector => page.locator(selector).innerText()
  const shot = async screen => {
    await page.locator('.ticket').waitFor()
    const info = await page.evaluate(async () => {
      await Promise.all([...document.images].map(img => img.decode()))
      await document.fonts.ready
      const cut = [...document.querySelectorAll('button, .ev-card, .hero-copy, bdi, nav, .actions, .slot-info, .metadata, .row, .summary, .guidance')]
        // The decorative ticket notches project 2px beyond its padding box.
        .filter(el => el.clientWidth && el.scrollWidth > el.clientWidth + (el.matches('.ticket') ? 2 : 1))
        .map(el => el.className + ':' + el.textContent.slice(0, 35))
      return {
        overflow: document.documentElement.scrollWidth - innerWidth, cut,
        short: [...document.querySelectorAll('button')].filter(e => e.getClientRects().length && e.getBoundingClientRect().height < 44).length,
        art: document.querySelector('img.spot').getAttribute('src').length,
      }
    })
    assert(info.overflow <= 1 && !info.cut.length && !info.short && info.art > 1, name + ' ' + screen + ' ' + JSON.stringify(info))
    if (evidence && scale === 1 && [390,1440].includes(width)) {
      await page.screenshot({path: resolve(evidence, name + '-' + screen + '.png'), fullPage: false})
    }
    checked.push(name + ' ' + screen)
  }
  try {
    const response = await page.goto(origin + '/events-preview/?lang=' + lang, { waitUntil: 'domcontentloaded', timeout: 30000 })
    assert.equal(response.status(), 200)
    await page.locator('#preview-invite').waitFor()
    assert.equal(await page.getAttribute('html', 'dir'), lang === 'ar' ? 'rtl' : 'ltr')
    assert.equal(await exists('.ev-dark'), theme === 'dark')
    if (scale !== 1) await page.evaluate(v => { document.documentElement.style.fontSize = 100 * v + '%' }, scale)
    await shot(screens[0])
    await click('#extra')
    await click('#limit button:last-child')
    await click('#limit button:last-child')
    assert(await page.locator('#limit button:last-child').isDisabled())
    assert.equal(await read('#limit output'), '12')
    await click('#preview-invite')
    await shot(screens[1])
    assert.equal(await page.locator('.slot').count(), 2)
    assert.equal(await exists('#extra, #limit, .schedule button'), false)
    assert(!/BKN-|PAY-/.test(await read('main')))
    if (width <= 740) {
      await click('#review-terms')
      assert(await exists('#consent:focus'))
      assert(await page.locator('.terms').evaluate(el => el.getBoundingClientRect().top < innerHeight - 110))
    }
    assert((await read('#pay')).includes('QAR 50'))
    assert(await page.locator('#pay').isDisabled())
    await click('#consent')
    await click('#pay')
    await shot(screens[2])
    assert.equal(await exists('#pay'), false)
    assert((await page.locator('.ticket').ariaSnapshot()).includes('QAR 50'))
    await click('.ticket .primary')
    assert.equal(await page.locator('#extra').getAttribute('aria-pressed'), 'true')
    assert.equal(await read('#limit output'), '12')
    await click('[data-role=venue]')
    await shot(screens[3])
    assert((await read('.ticket')).includes('QAR 0'))
    assert((await read('.ticket')).includes('QAR 25'))
    await click('#wallet')
    await shot(screens[4])
    if (width <= 740) {
      assert(await page.locator('.ticket h2').evaluate(el => el.getBoundingClientRect().top < innerHeight / 2))
    }
    const wallet = await read('.ticket')
    for (const value of ['PAY-009','QAR 40','QAR 15','QAR 25','QAR 0']) assert(wallet.includes(value))
    assert(!wallet.includes('QAR 50'))
    await click('[data-line="BKN-101"]')
    assert((await read('.ticket')).includes('QAR 15'))
    await click('#wallet')
    await click('#back-booking')
    assert((await read('.ticket')).includes('BKN-101'))
    if (scale === 1 && [1440,390].includes(width)) {
      await click('#roster')
      await click('#scan')
      assert.equal(await page.locator('.person').count(),1)
      await click('.person button')
      assert(await exists('.person .is-admission'))
      await page.keyboard.press('Escape')
      await page.locator('dialog').waitFor({state:'detached'})
      if (!mobile) assert(await exists('#roster:focus'))
      for (const role of ['reception','finance','support','unrelated','owner']) {
        await click('#preview-settings')
        await page.locator('#staff').selectOption(role)
        await click('#staff-view')
        assert.equal(await exists('#roster'), ['reception','owner'].includes(role))
        assert.equal(await exists('#wallet'), ['finance','owner'].includes(role))
        if (role === 'unrelated') assert(!/BKN-|PAY-/.test(await read('main')))
      }
      for (const state of ['loading','empty','expired','full','offline']) {
        await click('#preview-settings')
        await click('[data-state=' + state + ']')
        assert(await exists('.interruption'))
        assert(!(await exists('#pay')))
        await click('.interruption button')
      }
      await click('#theme')
      assert.equal(await exists('.ev-dark'), theme !== 'dark')
      await click('#language')
      assert.equal(await page.getAttribute('html','dir'), lang === 'ar' ? 'ltr' : 'rtl')
      await click('#reset')
      assert.equal(await read('#limit output'), '10')
      await page.reload({waitUntil:'domcontentloaded'})
      await page.locator('#extra').waitFor()
      assert.equal(await page.locator('#extra').getAttribute('aria-pressed'), 'false')
    }
    console.log(name, 'PASS')
  } catch (error) {
    console.error(name,error.message)
    if (evidence) await page.screenshot({path: resolve(evidence,name + '-failed.png')})
    throw error
  } finally { await context.close() }
}

try {
  for (const width of [320,1440]) for (const lang of ['ar','en']) await run(width,'dark',lang,2)
  for (const width of [1440,390,320,768,430,720]) {
    await Promise.all(['en','ar'].map(async lang => {
      for (const theme of ['light','dark']) await run(width,theme,lang)
    }))
  }
  assert.deepEqual(errors, [])
  console.log(checked.length, 'screen checks passed, no unexpected requests or page errors')
} finally { await browser.close() }
