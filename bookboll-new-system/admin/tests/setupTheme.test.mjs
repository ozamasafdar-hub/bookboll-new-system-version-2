import 'vue'
import test from 'node:test'
import assert from 'node:assert/strict'

test('setup starts light, keeps a deliberate switch across registration and restores the dashboard', async t => {
  function storage() {
    const values = new Map()
    return { getItem:k=>values.get(k), setItem:(k,v)=>values.set(k,v), removeItem:k=>values.delete(k) }
  }
  const classes = new Set()
  for (const [key,value] of Object.entries({
    localStorage:storage(), sessionStorage:storage(),
    document:{documentElement:{classList:{toggle:(name,on)=>on ? classes.add(name) : classes.delete(name)}}},
  })) {
    const previous = Object.getOwnPropertyDescriptor(globalThis,key)
    Object.defineProperty(globalThis,key,{configurable:true,value})
    t.after(()=>previous ? Object.defineProperty(globalThis,key,previous) : delete globalThis[key])
  }
  localStorage.setItem('bb_admin_theme','dark')
  const signup = await import('../src/lib/adminTheme.js?signup')
  assert.equal(signup.adminTheme.value,'dark')
  signup.setSetupMode(true)
  assert.equal(signup.adminTheme.value,'light')
  assert.ok(!classes.has('adm-dark'))
  signup.toggleSetupTheme()
  assert.ok(classes.has('adm-dark'))
  const setup = await import('../src/lib/adminTheme.js?after-registration')
  setup.setSetupMode(true)
  assert.equal(setup.adminTheme.value,'dark')
  setup.toggleSetupTheme()
  assert.equal(setup.adminTheme.value,'light')
  assert.equal(localStorage.getItem('bb_admin_theme'),'dark')
  setup.setSetupMode(false)
  assert.equal(setup.adminTheme.value,'dark')
  assert.ok(classes.has('adm-dark'))
  assert.equal(sessionStorage.getItem('bb_setup_theme'),undefined)
  sessionStorage.setItem('bb_setup_theme','dark')
  const dashboard = await import('../src/lib/adminTheme.js?direct-dashboard')
  dashboard.setSetupMode(false)
  assert.equal(sessionStorage.getItem('bb_setup_theme'),undefined)
  assert.equal(dashboard.adminTheme.value,'dark')
  dashboard.setSetupMode(true)
  assert.equal(dashboard.adminTheme.value,'light')
  dashboard.setSetupMode(false)
  setup.toggleAdminTheme()
  assert.equal(localStorage.getItem('bb_admin_theme'),'light')
})
