import test from 'node:test'
import assert from 'node:assert/strict'
import { normalizeWaNumber } from '../src/lib/whatsappNumber.js'

test('WhatsApp uses the contact region only for unprefixed local numbers', () => {
  assert.equal(normalizeWaNumber('5000 0123', 'QA'), '97450000123')
  assert.equal(normalizeWaNumber('5000 0123'), '50000123')
  assert.equal(normalizeWaNumber('+971 50 000 0123', 'QA'), '971500000123')
  assert.equal(normalizeWaNumber('00971 50 000 0123', 'QA'), '971500000123')
  assert.equal(normalizeWaNumber('+678 12345', 'QA'), '67812345')
  for (const invalid of ['sample:974:00000123','+974 5••• 0123','5000 0123 ext 2','++97412345678','1234567890123456']) {
    assert.equal(normalizeWaNumber(invalid,'QA'), '')
  }
})
