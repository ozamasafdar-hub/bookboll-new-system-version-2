import test from 'node:test'
import assert from 'node:assert/strict'
import { siteColorTokens, contrast, siteDesign, sectionOrder, SITE_PALETTES } from '../src/lib/siteDesign.js'
import * as admin from '../../admin/src/lib/siteDesign.js'
test('palettes and arbitrary colour combinations retain AA text and button contrast', () => {
  const colors = ['#000000','#ffffff','#777777','#888888','#808000','#ff00ff','#ffff00','#00ff00','#0000ff','#ff0000', ...SITE_PALETTES.flatMap(p => [p.background,p.primary])]
  for (const background of colors) for (const primary of colors) {
    const result = siteColorTokens(background, primary), t = result.tokens
    assert.deepEqual(result, admin.siteColorTokens(background, primary))
    assert.ok(contrast(t['--brand'], t['--brand-on']) >= 4.5, 'button contrast')
    for (const surface of ['--canvas','--surface','--brand-tint']) for (const text of ['--text','--text-muted','--brand-ink']) {
      assert.ok(contrast(t[surface], t[text]) >= 4.5, background + ' ' + primary + ' ' + text + ' on ' + surface)
    }
  }
})
test('unsafe and legacy design values fall back without losing existing sections', () => {
  assert.deepEqual(siteDesign({ theme:'unknown',background:'url(javascript:alert(1))' }), {theme:'clubhouse',background:'#ffffff'})
  assert.deepEqual(sectionOrder(['contact','contact','unknown','hero']), ['contact','hero','listings','programs','about','blog','locations'])
  assert.equal(siteDesign({background:'#abc'}).background, '#aabbcc')
  assert.deepEqual(sectionOrder(null), admin.SECTION_ORDER)
})
