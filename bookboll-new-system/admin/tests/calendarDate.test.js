import test from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { groupCalendarDates } from '../src/lib/calendarDate.js'

test('schedule preview preserves skipped dates and separates calendar years', () => {
  assert.deepEqual(groupCalendarDates(['2027-01-01', '2026-12-31', '2026-12-28', '2026-12-30', '2026-12-28']), [
    { key: '2026-12', label: 'December 2026', days: '28, 30–31' },
    { key: '2027-01', label: 'January 2027', days: '1' },
  ])
  assert.deepEqual(groupCalendarDates([]), [])
})

const moduleUrl = new URL('../src/lib/calendarDate.js', import.meta.url).href
for (const [zone, instant, expected] of [
  ['Asia/Qatar', '2026-10-13T22:00:00Z', '2026-10-14'],
  ['America/Los_Angeles', '2026-10-14T02:00:00Z', '2026-10-13'],
  ['UTC', '2026-01-01T00:00:00Z', '2026-01-01'],
]) {
  test(`booking date keeps the local calendar day in ${zone}`, () => {
    const source = `import {localCalendarDate} from ${JSON.stringify(moduleUrl)}; process.stdout.write(localCalendarDate(new Date(${JSON.stringify(instant)})))`
    const result = execFileSync(process.execPath, ['--input-type=module', '-e', source], { env: { ...process.env, TZ: zone }, encoding: 'utf8' })
    assert.equal(result, expected)
  })
}

test('toolbar steps by local days and weeks across daylight saving and month ends', () => {
  const source = `
    import { stepCalendarDate as step } from ${JSON.stringify(moduleUrl)}
    process.stdout.write(JSON.stringify([
      step('2026-03-08', 'day', 1), step('2026-11-01', 'day', -1),
      step('2026-12-27', 'week', 1), step('2027-01-03', 'week', -1),
      step('2026-01-31', 'month', 1), step('2027-01-31', 'month', -1),
    ]))
  `
  for (const TZ of ['America/Los_Angeles', 'Asia/Qatar', 'Pacific/Auckland']) {
    const output = execFileSync(process.execPath, ['--input-type=module', '-e', source], { env: { ...process.env, TZ } })
    assert.deepEqual(JSON.parse(output.toString()), [
      '2026-03-09', '2026-10-31', '2027-01-03', '2026-12-27', '2026-02-01', '2026-12-01',
    ], TZ)
  }
})
