import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as businessPhone from '../../admin/src/lib/businessPhone.js'
import * as businessTypes from '../../admin/src/lib/businessTypes.js'

// Run the actual dashboard signup script with a fresh browser and API per test.
const source = readFileSync(new URL('../../admin/src/pages/ProviderSignup.vue', import.meta.url), 'utf8')
const { descriptor } = parse(source)
let code = compileScript(descriptor, { id:'signup' }).content
for (const node of parseJs(code, { sourceType:'module' }).program.body.reverse()) {
  if (node.type === 'ImportDeclaration') {
    const bindings = node.specifiers.map(s => {
      const name = s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name
      return 'const ' + s.local.name + '=imports[' + JSON.stringify(node.source.value) + '][' + JSON.stringify(name) + '];'
    })
    code = code.slice(0,node.start) + bindings.join('\n') + code.slice(node.end)
  } else if (node.type === 'ExportDefaultDeclaration') {
    code = code.slice(0,node.start) + 'return ' + code.slice(node.declaration.start)
  }
}
const component = new Function('imports','window','localStorage','sessionStorage',code)
const created = { success:true, data:{token:'signup-session'} }
const available = { success:true, data:{available:true} }

async function signup(t, overrides={}) {
  const cleanups = [], mounted = [], scope = vue.effectScope()
  const calls = [], registrations = [], writes = [], redirects = []
  const authUser = vue.ref(null)
  let token = ''
  const noop = () => {}
  const storage = { setItem:(key,value) => writes.push([key,value]) }
  const browser = { scrollTo:noop, location:{replace:path => redirects.push(path)}, localStorage:storage, sessionStorage:storage }
  const imports = new Proxy({
    vue:{...vue, onMounted:fn=>mounted.push(fn), onBeforeUnmount:fn=>cleanups.push(fn)},
    '../lib/businessPhone.js':businessPhone,
    '../lib/businessTypes.js':businessTypes,
    '../lib/auth.js':{ authUser, signOut:noop },
    '../lib/venues.js':{ firstError:(res,fallback)=>Object.values(res.errors || {}).flat()[0] || res.message || fallback },
    '../lib/api.js':{
      getAdminToken:()=>token,
      setAdminToken:value=>{ writes.push(['admin',value]); if (!overrides.blockStorage) token=value },
      async apiFetch(path, options) {
        calls.push(path)
        assert.equal(options.token,'', 'public requests must be anonymous')
        if (path === '/business/countries') return { success:true, data:{countries:[{id:1,iso2:'QA',name:'Qatar'}]} }
        if (path === '/business/username-available') return overrides.lookup?.(options.query.username) ?? available
        assert.equal(path,'/business/register')
        assert.equal(options.method,'POST')
        registrations.push(options.body)
        return overrides.register?.() ?? created
      },
    },
  }, { get:(obj,key)=>obj[key] || new Proxy({}, {get:()=>noop}) })
  const state = scope.run(()=>component(imports,browser,storage,storage).setup({}, {expose:noop}))
  t.after(()=>{cleanups.forEach(fn=>fn());scope.stop()})
  for (const start of mounted) await start()
  return {state,calls,registrations,writes,redirects,authUser,setSession:value=>{token=value}}
}

async function business(s) {
  s.businessName.value = ' Example Club '
  s.businessTypes.value = ['gym','classes']
  s.businessPhone.value = '+974 5550 0001'
  s.countryId.value = '1'
  await vue.nextTick()
}

async function account(s) {
  await business(s)
  await s.submit()
  assert.equal(s.panel.value,'account')
  s.fullName.value = ' Owner Name '
  s.email.value = ' owner@example.test '
  s.password.value = 'test-only-password'
}

test('checks each form before proceeding and keeps business details when editing',async t=>{
  const {state:s,registrations} = await signup(t)
  await s.submit()
  assert.equal(s.panel.value,'business')
  for (const key of ['businessName','username','businessPhone','businessTypes']) assert.ok(s.invalid(key))
  await business(s)
  assert.equal(s.username.value,'example-club')
  assert.equal(s.phoneCountryIso.value,'QA')
  await s.submit()
  assert.equal(s.panel.value,'account')
  s.email.value = 'invalid'
  s.password.value = 'short'
  await s.submit()
  for (const key of ['fullName','email','password']) assert.ok(s.invalid(key))
  s.reveal.value = true
  await s.go('business')
  assert.equal(s.reveal.value,false)
  assert.equal(s.username.value,'example-club')
  assert.deepEqual(s.businessTypes.value,['gym','classes'])
  assert.equal(registrations.length,0)
})

test('a manually chosen address survives name edits and stale availability responses',async t=>{
  let resolve
  const {state:s} = await signup(t,{lookup:name=>name==='example-club' ? new Promise(r=>{resolve=r}) : available})
  await business(s)
  const stale = s.checkUsername()
  s.editAddress({target:{value:'My-NEW-club!'}})
  s.businessName.value = 'Updated name'
  await vue.nextTick()
  await s.checkUsername()
  resolve({success:true,data:{available:false}})
  await stale
  assert.equal(s.username.value,'my-new-club')
  assert.equal(s.status.value,'ok')
})

test('blocks unavailable addresses before account entry',async t=>{
  const {state:s,registrations} = await signup(t,{lookup:()=>({success:true,data:{available:false}})})
  await business(s)
  await s.submit()
  assert.equal(s.panel.value,'business')
  assert.ok(s.invalid('username'))
  assert.equal(registrations.length,0)
})

test('submits once without collecting a bank and passes only the session to setup',async t=>{
  let resolve
  const {state:s,registrations,writes,redirects} = await signup(t,{register:()=>new Promise(r=>{resolve=r})})
  await account(s)
  assert.doesNotMatch(descriptor.template.content,/BusinessBankFields|bank-fields|IBAN|routing number/i)
  const pending = s.submit()
  assert.equal(s.busy.value,true)
  await s.submit()
  assert.equal(registrations.length,1)
  assert.deepEqual(registrations[0],{
    name:'Owner Name', email:'owner@example.test', password:'test-only-password', password_confirmation:'test-only-password',
    business_name:'Example Club', business_types:['gym','classes'], phone:'+97455500001', username:'example-club', country_id:1,
  })
  assert.deepEqual(writes,[])
  assert.deepEqual(redirects,[])
  resolve(created)
  await pending
  await s.submit()
  assert.equal(registrations.length,1)
  assert.equal(s.password.value,'')
  assert.equal(s.busy.value,false)
  assert.deepEqual(writes,[['admin','signup-session']])
  assert.deepEqual(redirects,['/setup'])
})

test('routes API validation to the correct form and allows correction',async t=>{
  let response = { success:false, errors:{email:['Account already exists']} }
  const {state:s,redirects,writes} = await signup(t,{register:()=>response})
  await account(s)
  await s.submit()
  assert.equal(s.error.value,'Account already exists')
  assert.equal(s.panel.value,'account')
  response = { success:false, errors:{username:['Address was claimed']} }
  await s.submit()
  assert.equal(s.panel.value,'business')
  assert.equal(s.error.value,'Address was claimed')
  assert.equal(s.status.value,'taken')
  assert.deepEqual(redirects,[])
  assert.deepEqual(writes,[])
  s.editAddress({target:{value:'other-club'}})
  await s.submit()
  assert.equal(s.panel.value,'account')
  assert.equal(s.error.value,'')
})

test('requires sign out when a session already exists before registration',async t=>{
  const {state:s,authUser,setSession,registrations} = await signup(t)
  await account(s)
  authUser.value = {id:2}
  await s.submit()
  assert.match(s.error.value,/sign out/i)
  authUser.value = null
  setSession('another-session')
  await s.submit()
  assert.equal(registrations.length,0)
})

test('never overwrites another session that appears during registration',async t=>{
  let resolve
  const {state:s,setSession,writes,redirects} = await signup(t,{register:()=>new Promise(r=>{resolve=r})})
  await account(s)
  const pending = s.submit()
  setSession('other-user')
  resolve(created)
  await pending
  assert.equal(s.registered.value,true)
  assert.equal(s.password.value,'')
  assert.deepEqual(writes,[])
  assert.deepEqual(redirects,[])
})

test('stays on the sign-in fallback if the new session cannot be stored',async t=>{
  const {state:s,registrations,redirects} = await signup(t,{blockStorage:true})
  await account(s)
  await s.submit()
  await s.submit()
  assert.equal(s.registered.value,true)
  assert.equal(s.password.value,'')
  assert.equal(registrations.length,1)
  assert.deepEqual(redirects,[])
})
