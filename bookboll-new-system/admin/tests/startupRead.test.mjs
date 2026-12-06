import test from 'node:test'
import assert from 'node:assert/strict'
import { createStartupRead } from '../src/lib/startupRead.js'

test('startup session check is consumed once by the same identity', async () => {
  const calls = [], read = createStartupRead(token => { calls.push(token); return Promise.resolve(token) })
  read.prime('provider-a')
  assert.equal(await read.take('provider-a'), 'provider-a')
  assert.deepEqual(calls, ['provider-a'])
  await read.take('provider-a')
  assert.equal(calls.length, 2)
})
test('account/support changes never consume the previous identity response', async () => {
  const calls = [], read = createStartupRead(token => { calls.push(token); return Promise.resolve(token) })
  read.prime('superadmin')
  assert.equal(await read.take('support-business-b'), 'support-business-b')
  assert.deepEqual(calls, ['superadmin', 'support-business-b'])
})
test('expired startup reads are replaced, and anonymous startup sends no request', async () => {
  let clock = 0
  const calls = [], read = createStartupRead(token => { calls.push(token); return Promise.resolve(token) }, () => clock)
  read.prime('')
  assert.equal(calls.length, 0)
  read.prime('a'); clock = 15000
  await read.take('a')
  assert.deepEqual(calls, ['a', 'a'])
})
