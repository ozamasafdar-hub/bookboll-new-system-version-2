import { test } from 'node:test'
import assert from 'node:assert/strict'
import * as vue from 'vue'
import { setupComponent } from './helpers/componentSetup.mjs'

for (const canReadTransfer of [true, false]) {
  test('a failed funding request refreshes the reviewed transfer, detail available = ' + canReadTransfer, async t => {
    const requests = []
    const apiFetch = async (path, options) => {
      requests.push([path, options?.method || 'GET'])
      if (path.endsWith('/submit')) return { success:false, message:'Wise requires funding authorization.' }
      if (path.endsWith('/transfers/12')) {
        return canReadTransfer ? { success:true, data:{transfer:{id:12,status:'processing',external_id:'test-12'}} }
          : { success:false, message:'Details unavailable.' }
      }
      return { success:true, data:{ entries:{ data:[] } } }
    }
    const { state, stop } = setupComponent('../pages/BookbollBalance', {}, {
      vue:{ ...vue, onMounted() {}, onUnmounted() {} },
      'vue-router':{ useRoute:()=>({query:{}}), useRouter:()=>({}) },
      '../lib/currentUser.js':{ useCurrentUser:()=>({ can:()=>true }) },
      '../lib/api.js':{ apiFetch },
    })
    t.after(stop)
    state.mode.value = 'wise_sandbox'
    state.transfer.value = {transfer:{id:12,status:'quoted'},fingerprint:'reviewed'}
    state.confirmed.value = true
    await state.submit()
    assert.equal(state.error.value, 'Wise requires funding authorization.')
    assert.equal(state.confirmed.value, false)
    assert.equal(requests.filter(([,method])=>method==='POST').length, 1)
    if (canReadTransfer) {
      assert.equal(state.transfer.value.transfer.status, 'processing')
      assert.equal(state.transfer.value.transfer.external_id, 'test-12')
    } else {
      assert.equal(state.transfer.value, null)
      assert.equal(state.tab.value, 'transfers')
    }
  })
}
