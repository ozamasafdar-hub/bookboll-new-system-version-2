import test from 'node:test'
import assert from 'node:assert/strict'
import { calendarEventColors } from '../src/lib/calendarColor.js'
import { contrast } from '../src/lib/siteDesign.js'

test('booking and class colours keep their solid swatch with the more legible text colour', () => {
  const palette = {
    '#000000': ['#10b981', '#0891b2', '#d97706', '#3b82f6', '#94a3b8', '#f59e0b'],
    '#ffffff': ['#2563eb', '#7c3aed', '#dc2626', '#db2777', '#475569', '#64748b'],
  }
  for (const [text, colors] of Object.entries(palette)) {
    for (const color of colors) {
      assert.deepEqual(calendarEventColors(color, '#fff'), { '--c': color, '--tc': text })
      assert.ok(contrast(color, text) >= 4.5)
    }
  }
})

test('custom colours use relative luminance even at the black and white crossover', () => {
  assert.equal(calendarEventColors('#757575')['--tc'], '#ffffff')
  assert.equal(calendarEventColors('#767676')['--tc'], '#000000')
  assert.deepEqual(calendarEventColors(' #0F0 '), { '--c': '#00ff00', '--tc': '#000000' })
  assert.deepEqual(calendarEventColors('#00F'), { '--c': '#0000ff', '--tc': '#ffffff' })
})

test('invalid or translucent colours fall back before computing the label contrast', () => {
  for (const color of [null, undefined, 123, ['#fff'], '', 'transparent', '#fff0', '#ff000080', 'var(--accent)', '#xyz']) {
    assert.deepEqual(calendarEventColors(color, '#F59E0B'), { '--c': '#f59e0b', '--tc': '#000000' })
  }
  assert.deepEqual(calendarEventColors(null, 'transparent'), { '--c': '#64748b', '--tc': '#ffffff' })
})
