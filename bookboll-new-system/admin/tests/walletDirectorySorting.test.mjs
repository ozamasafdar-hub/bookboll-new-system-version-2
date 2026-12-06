import test from 'node:test'
import assert from 'node:assert/strict'
import { sortWalletDirectory } from '../src/lib/walletDirectory.js'
const rows=[{business:{id:3,name:'No wallet'},wallet:null}, {business:{id:2,name:'Beta'},wallet:{id:2,minor_factor:100,balances:{month_end_minor:300,under_process_minor:100}}}, {business:{id:1,name:'Alpha'},wallet:{id:1,minor_factor:100,balances:{month_end_minor:100,under_process_minor:400}}}]
test('sorts the complete wallet directory in both directions without mutating it',()=>{
  assert.deepEqual(sortWalletDirectory(rows,'month_end_minor','desc').map(r=>r.business.id),[2,1,3])
  assert.deepEqual(sortWalletDirectory(rows,'under_process_minor','asc').map(r=>r.business.id),[2,1,3])
  assert.deepEqual(sortWalletDirectory(rows,'business','asc').map(r=>r.business.id),[1,2,3])
  assert.deepEqual(rows.map(r=>r.business.id),[3,2,1])
})
