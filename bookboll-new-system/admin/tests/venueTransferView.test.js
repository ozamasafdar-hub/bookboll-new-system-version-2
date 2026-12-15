// Exercise the current operating-business review. A financial handover is a separate action.
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

const SOURCE = readFileSync(new URL('../src/components/VenueTransfer.vue', import.meta.url), 'utf8')

function setup(t) {
  const calls = []
  const { state, stop } = setupComponent('VenueTransfer', {venueId:1, currentOwner:'Bookboll'}, {
    vue: {...vue, onMounted(){}},
    '../lib/api.js': {apiFetch: async (path,{body}) => {
      calls.push({path, body})
      return {success:true,data:{
        preview_token:'review-test',
        transfer:{status:'review', to_business_id:body.business_id, effective_at:body.effective_at},
        impact:{bookings:0, memberships:3, blockers:[]},
      }}
    }},
  })
  t.after(stop)
  state.options.value={businesses:[{id:20,name:'Al Hilal sports hub'}],programs:[],transfers:[]}
  state.business.value='20'
  return {state,calls}
}

test('a scheduled transfer requires a future time before requesting a review',async t=>{
  const {state:s,calls}=setup(t)
  s.when.value='scheduled'
  for (const invalid of ['2000-01-01T09:00','invalid']) {
    s.effective.value=invalid
    assert.match(s.dateIssue.value,/future/)
    await s.preview()
  }
  assert.equal(calls.length,0)
  s.effective.value='2099-01-01T09:00'
  await s.preview()
  assert.equal(s.dateIssue.value,'')
  assert.equal(calls[0].body.effective_at,new Date(s.effective.value).toISOString())
})

test('dates stay quiet until entered and an immediate change ignores a stale schedule',async t=>{
  const {state:s,calls}=setup(t)
  s.when.value='scheduled'
  assert.equal(s.dateIssue.value,'')
  s.effective.value='2000-01-01T09:00'
  s.when.value='now'
  assert.equal(s.dateIssue.value,'')
  const before=Date.now()
  await s.preview()
  assert.ok(Date.parse(calls[0].body.effective_at)>=before)
})

test('review explicitly distinguishes ownership, collections and payouts',()=>{
  assert.match(SOURCE,/moves no money and creates no payout/)
  assert.match(SOURCE,/Financial handovers require separate approval/)
  assert.match(SOURCE,/Unpaid arrival balances remain collectible by the original business/)
  assert.match(SOURCE,/review\.impact\.financial_effect/)
})

test('the review names the destination and displays the server effective time',async t=>{
  const {state:s}=setup(t)
  await s.preview()
  assert.equal(s.destinationName(s.review.value.transfer.to_business_id),'Al Hilal sports hub')
  assert.equal(s.destinationName(null),'Bookboll')
  assert.match(SOURCE,/new Date\(review\.transfer\.effective_at\)\.toLocaleString\(\)/)
})

test('the financial handover control is only available once the change is active',()=>{
  assert.match(SOURCE,/<FinancialHandoverReview v-if="review\?\.transfer.status==='active'"/)
})

test('a missing impact count remains distinct from a verified zero',async t=>{
  const {state:s}=setup(t)
  await s.preview()
  assert.deepEqual(s.counts.value.map(item=>item.value),[0,3,'—','—'])
})

test('every token the dialog reads is defined by the theme, in both palettes', () => {
  const styles = SOURCE.slice(SOURCE.indexOf('<style'))
  const theme = readFileSync(new URL('../src/dashboardTheme.css', import.meta.url), 'utf8')
  const [light, dark] = theme.split('html.adm-dark')
  const tokens = [...new Set([...styles.matchAll(/var\((--[a-z0-9-]+)/g)].map(m => m[1]))]

  assert.ok(tokens.length > 8, 'the style block should be reading theme tokens, not literals')
  for (const token of tokens) {
    assert.ok(light.includes(`${token}:`), `${token} is used but never defined`)
    assert.ok(dark.includes(`${token}:`), `${token} has no dark value — the panel would stay light`)
  }

  // Backgrounds are stated, not inherited: these panels keep their own colour
  // in both themes, so their text has to be stated against it.
  for (const rule of ['.transfer-dialog', '.transfer-impact div', '.transfer-warning', '.transfer-error']) {
    assert.match(styles, new RegExp(`\\${rule}[^}]*background:`), `${rule} must paint its own background`)
  }
})
