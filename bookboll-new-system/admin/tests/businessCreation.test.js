import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript } from '@vue/compiler-sfc'
import { parse as parseJs } from '@babel/parser'
import * as vue from 'vue'
import * as permissions from '../src/lib/permissions.js'
import * as types from '../src/lib/businessTypes.js'
import * as team from '../src/lib/businessTeam.js'
import * as phone from '../src/lib/businessPhone.js'
import { usePagination } from '../src/lib/usePagination.js'
import * as finance from '../src/lib/finance.js'

let code = compileScript(parse(readFileSync(new URL('../src/pages/Team.vue', import.meta.url), 'utf8')).descriptor, { id: 'team' }).content
for (const node of parseJs(code, { sourceType: 'module' }).program.body.slice().reverse()) {
  if (node.type === 'ImportDeclaration') code = code.slice(0,node.start) + node.specifiers.map(s => `const ${s.local.name}=imports[${JSON.stringify(node.source.value)}][${JSON.stringify(s.type === 'ImportDefaultSpecifier' ? 'default' : s.imported.name)}];`).join('\n') + code.slice(node.end)
  else if (node.type === 'ExportDefaultDeclaration') code = code.slice(0,node.start) + 'return ' + code.slice(node.declaration.start)
}

function mount(t, { role = 'super_admin', fail = false, supported = true, route } = {}) {
  const scope = vue.effectScope(), requests = [], noop = () => {}
  const context = { loadUserContext: noop, isSuperAdmin: vue.ref(role === 'super_admin'), isCountryAdmin: vue.ref(false), role: vue.ref(role), currentUser: vue.ref({ id: 1 }), currentOwnerUserId: vue.ref(null), currentUsername: vue.ref(''), assignedCountryIds: vue.ref([]), assignedLocationIds: vue.ref([]) }
  const imports = new Proxy({
    vue: { ...vue, onMounted: noop },
    'vue-router': { useRoute: () => route },
    '../lib/businessTeam.js': team,
    '../lib/businessPhone.js': phone,
    '../lib/businessTypes.js': types,
    '../lib/permissions.js': permissions,
    '../lib/usePagination.js': { usePagination },
    '../lib/currentUser.js': { useCurrentUser: () => context },
    '../lib/audit.js': { logAudit: noop, AUDIT: {} },
    '../lib/finance.js': finance,
    '../lib/financeApi.js': { financeRequest:async(path,options={})=>{
      requests.push({path,...options})
      if(path.endsWith('/capabilities')) return {ok:supported,data:{create_without_owner:supported}}
      return fail ? {ok:false,message:'Username already exists.'} : {ok:true,data:{business:{id:44}}}
    } },
    '../lib/api.js': { apiFetch: async (path, options = {}) => {
      requests.push({ path, ...options })
      return fail && options.method === 'POST' ? { success: false, errors: { email: ['Email already exists.'] } } : { success: true, data: {} }
    } },
  }, { get: (o,k) => o[k] || new Proxy({}, { get: () => noop }) })
  const state = scope.run(() => new Function('imports', code)(imports).setup({}, { expose: noop }))
  t.after(() => scope.stop())
  return { state, requests }
}

const example = { phone: '+97455500001', business_name: 'Example Club', full_name: 'Example Owner', email: 'owner@example.test', username: 'example-club', business_types: ['sports_facility'], country_id: 1 }
test('business creation submits a business without creating an owner account', async t => {
  const { state: s, requests } = mount(t)
  s.openBusinessNew(); s.adminForm.value.role='provider_admin'; s.showModal.value=true; await s.reviewBusiness()
  assert.equal(s.businessReview.value, false)
  assert.equal(requests.length, 0)
  Object.assign(s.adminForm.value, example,{full_name:'',email:''})
  await s.reviewBusiness()
  assert.equal(s.businessReview.value, true)
  assert.equal(requests.filter(r=>r.method==='POST').length, 0)
  await s.saveAdmin()
  const writes = requests.filter(r => r.method === 'POST')
  assert.equal(writes.length, 1)
  assert.equal(writes[0].path, '/admin/businesses')
  assert.equal('role' in writes[0].body, false)
  assert.equal('name' in writes[0].body, false)
  assert.equal('email' in writes[0].body, false)
  assert.equal(writes[0].body.business_name, 'Example Club')
  assert.equal(writes[0].body.phone, '+97455500001')
  assert.deepEqual(writes[0].body.business_types, ['sports_facility'])
  assert.equal(writes[0].body.owner_user_id, null)
  assert.equal('assigned_location_ids' in writes[0].body, false)
  assert.equal(s.showModal.value, false)
})
test('server validation errors retain the business draft', async t => {
  const { state: s } = mount(t, { fail: true })
  s.openBusinessNew(); s.adminForm.value.role='provider_admin'; s.showModal.value=true; Object.assign(s.adminForm.value, example); await s.reviewBusiness()
  await s.saveAdmin()
  assert.equal(s.showModal.value, true)
  assert.match(s.formError.value, /Username already exists/)
  assert.equal(s.adminForm.value.business_name, 'Example Club')
  assert.equal(s.saving.value, false)
})
test('old backend cannot fall back to creating a fake owner',async t=>{
  const {state:s,requests}=mount(t,{supported:false})
  s.openBusinessNew(); s.adminForm.value.role='provider_admin'; s.showModal.value=true;Object.assign(s.adminForm.value,example);await s.reviewBusiness();await s.saveAdmin()
  assert.equal(s.showModal.value,true)
  assert.equal(requests.filter(r=>r.method==='POST').length,0)
})
test('a provider staff role cannot create a business owner', async t => {
  const { state: s, requests } = mount(t, { role: 'staff' })
  s.openBusinessNew(); s.adminForm.value.role='provider_admin'; s.showModal.value=true; Object.assign(s.adminForm.value, example); await s.saveAdmin()
  assert.equal(requests.length, 0)
  assert.match(s.formError.value, /permission/)
})
test('ordinary user editor cannot move a platform account into a business without review',async t=>{
  const {state:s,requests}=mount(t)
  s.openAdminEdit({id:7,role:'platform_staff',full_name:'Example',email:'example@example.test',owner_user_id:null})
  s.adminForm.value.owner_user_id=9;s.adminForm.value.role='staff'
  await s.saveAdmin();assert.equal(requests.length,0);assert.match(s.formError.value,/reviewed assignment/)
})


test('provider owners can invite co-owners, managers cannot choose Owner',async t=>{
  const {state:s,requests}=mount(t,{role:'provider_admin'})
  s.openTeamNew();Object.assign(s.teamForm.value,{full_name:'QA Co-owner',email:'co@example.test',role:'provider_admin'})
  await vue.nextTick();await s.saveTeam()
  const write=requests.find(r=>r.method==='POST')
  assert.equal(write.path,'/business/team');assert.equal(write.body.role,'provider_admin')
  assert.equal('assigned_location_ids' in write.body,false)
  assert.ok(s.assignableRoles.value.includes('provider_admin'))
  const manager=mount(t,{role:'facility_admin'}).state
  assert.equal(manager.assignableRoles.value.includes('provider_admin'),false)
})

test('superadmin can promote existing business staff without sending an account move',async t=>{
  const {state:s,requests}=mount(t)
  s.openAdminEdit({id:7,business_id:44,owner_user_id:5,role:'staff',full_name:'QA Member',email:'member@example.test'})
  assert.ok(s.inviteRoles.value.includes('provider_admin'))
  s.adminForm.value.role='provider_admin';await vue.nextTick();await s.saveAdmin()
  const write=requests.find(r=>r.method==='PUT')
  assert.equal(write.path,'/admin/users/7');assert.equal(write.body.role,'provider_admin')
  assert.equal('owner_user_id' in write.body,false)
})

test('promoting a provider team member clears the old staff restrictions',async t=>{
  const {state:s,requests}=mount(t,{role:'provider_admin'})
  s.openTeamEdit({id:8,role:'facility_admin',full_name:'QA Manager',email:'manager@example.test',assigned_location_ids:[4],custom_permissions:{revoke:['manage_team'],grant:[]}})
  s.teamForm.value.role='provider_admin';await vue.nextTick();await s.saveTeam()
  const write=requests.find(r=>r.method==='PUT')
  assert.equal(write.path,'/business/team/8');assert.deepEqual(write.body.custom_permissions,{grant:[],revoke:[]})
  assert.equal('assigned_location_ids' in write.body,false)
})

test('directory filters surface missing active owners and phone numbers and reset pagination',async t=>{
  const {state:s}=mount(t)
  s.businesses.value=Array.from({length:12},(_,i)=>({id:i+1,name:`Club ${String(i).padStart(2,'0')}`,active_owner_count:i%2,phone:i%2?'+97455500001':''}))
  assert.equal(s.filteredProviderGroups.value.length,12)
  assert.equal(s.paginatedBusinesses.value.length,10)
  s.businessGoTo(2);assert.equal(s.paginatedBusinesses.value.length,2)
  s.businessQuickFilter.value='no_owner';await vue.nextTick()
  assert.equal(s.businessPage.value,1);assert.equal(s.filteredProviderGroups.value.length,6)
  assert.ok(s.filteredProviderGroups.value.every(g=>!g.provider.active_owner_count))
  s.businessQuickFilter.value='no_phone';assert.equal(s.filteredProviderGroups.value.length,6)
  s.businessSort.value='newest';assert.equal(s.filteredProviderGroups.value[0].provider.business_id,11)
  s.clearBusinessFilters();assert.equal(s.filteredProviderGroups.value.length,12)
})
test('directory uses business and venue geography, independent of where staff live', t => {
  const {state:s}=mount(t)
  s.countries.value=[{id:2,name:'Canada'}]
  s.businesses.value=[{id:10,name:'Central',country_id:'2',cities:[{id:5,country_id:2,name:'Edmonton'},{id:6,country_id:3,name:'Doha'}]}]
  s.allUsers.value=[{id:19,role:'staff',business_id:10,city_id:9,country_id:4,full_name:'Sam'}]
  s.filterCity.value=['9']
  assert.equal(s.filteredProviderGroups.value.length,0)
  s.filterCity.value=['5']
  s.filterCountry.value=[3]
  assert.equal(s.filteredProviderGroups.value.length,0)
  s.filterCountry.value=['2']
  assert.equal(s.filteredProviderGroups.value.length,1)
  for(const query of ['Canada','Edmonton','Sam']){
    s.search.value=query
    assert.equal(s.filteredProviderGroups.value.length,1)
  }
  s.search.value='...'
  assert.equal(s.filteredProviderGroups.value.length,0)
})
test('business filters and counts reflect search, dates, and listing totals', t => {
  const {state:s}=mount(t)
  s.businesses.value=[
    {id:1,name:'New Club',username:'newclub',phone:'+97455500001',created_at:'2026-11-15',listing_count:3,status:'suspended'},
    {id:3,name:'Other Club',created_at:'2025-01-01',listing_count:6,status:'active'},
    {id:7,name:'Legacy',listing_count:0,status:'approved'}
  ]
  s.businessSort.value='newest'
  const ids=()=>s.filteredProviderGroups.value.map(g=>g.provider.business_id)
  assert.deepEqual(ids(),[1,3,7])
  s.businessSort.value='listings'
  assert.deepEqual(ids(),[3,1,7])
  s.filterState.value='active'
  assert.deepEqual(ids(),[3,7])
  s.clearBusinessFilters()
  assert.deepEqual(s.businessTabs.value.map(tab=>tab.key), ['all','suspended','no_owner','no_phone'])
  s.businessQuickFilter.value='suspended'
  assert.deepEqual(ids(),[1])
  s.search.value='+974 5550 0001'
  assert.deepEqual(ids(),[1])
  s.search.value='@newclub'
  assert.deepEqual(ids(),[1])
  s.search.value='other'
  assert.deepEqual(s.businessTabs.value.map(t=>t.count),[1,0,1,1])
})
test('a signup alert finds exactly its business in the permitted directory', t => {
  const {state:s}=mount(t,{ route:{path:'/team/businesses',query:{business:'12'}} })
  assert.equal(s.search.value,'#12')
  s.businesses.value=[{id:123,name:'Team #12',status:'active'}]
  assert.equal(s.filteredProviderGroups.value.length,0)
  s.businesses.value.push({id:12,name:'New signup',status:'active'})
  assert.deepEqual(s.filteredProviderGroups.value.map(g=>g.provider.business_id),[12])
  s.clearBusinessFilters()
  assert.equal(s.filteredProviderGroups.value.length,2)
})
test('venue filtering includes full-access owners and handles string venue IDs',t=>{
  const {state:s}=mount(t,{role:'provider_admin'})
  s.team.value=[{id:2,role:'staff',assigned_location_ids:[5]},{id:3,role:'staff',assigned_location_ids:[6]},{id:4,role:'provider_admin',assigned_location_ids:[6]}]
  s.filterLoc.value='5';assert.deepEqual(s.filteredTeam.value.map(u=>u.id),[4,2])
})
test('provider invitation errors stay inline and preserve the draft',async t=>{
  const {state:s,requests}=mount(t,{role:'provider_admin',fail:true})
  s.openTeamNew();Object.assign(s.teamForm.value,{full_name:'Co-owner',email:'invalid',role:'provider_admin'})
  await s.saveTeam();assert.equal(requests.length,0);assert.match(s.formError.value,/valid email/)
  s.teamForm.value.email='co@example.test';await s.saveTeam()
  assert.match(s.formError.value,/Email already exists/);assert.equal(s.teamForm.value.full_name,'Co-owner');assert.equal(s.showModal.value,true);assert.equal(s.saving.value,false)
})

test('staff directory filters by resolved venue access, including empty and unrestricted scopes', t => {
  const {state:s}=mount(t)
  s.locations.value=[{id:5, name:'West',country_id:1,city_id:11},{id:6,name:'East',country_id:2,city_id:22}]
  s.allUsers.value=[
    {id:1,role:'super_admin',status:'active',allowed_venue_ids:null},
    {id:2,role:'platform_staff',status:'inactive',allowed_venue_ids:['5'],last_login:'2026-01-01'},
    {id:3,role:'platform_viewer',status:'active',allowed_venue_ids:[],country_id:1},
    {id:4,role:'admin',status:'active',allowed_venue_ids:[6],last_login:'2026-02-01'},
  ]
  const ids=()=>s.filteredPlatformTeam.value.map(u=>u.id)
  assert.deepEqual(ids(),[1,3,4,2])
  assert.equal(s.filteredPlatformTeam.value[1].access.label,'No matching venues')
  s.filterCountry.value=['1']
  s.filterCity.value=['11']
  assert.deepEqual(ids(),[1,2])
  s.filterCity.value=[22]
  assert.deepEqual(ids(),[])
  s.clearBusinessFilters()
  s.search.value='west'
  assert.deepEqual(ids(),[2])
  s.clearBusinessFilters()
  s.staffSort.value='recent'
  assert.deepEqual(ids().slice(0,2),[4,2])
  s.directoryLogin.value='never'
  s.directoryRole.value='platform_viewer'
  assert.deepEqual(ids(),[3])
  assert.equal(s.staffTabs.value[0].count,2)
})
test('platform admins see the two team pages and can edit platform staff within their role', t => {
  const {state: s} = mount(t, {role:'admin'})
  assert.equal(permissions.canAccessPage('/team/platform', 'admin'),true)
  assert.equal(permissions.canAccessPage('/team/businesses', 'super_admin'),true)
  assert.equal(permissions.canAccessPage('/team/platform', 'provider_admin'),false)
  assert.equal(permissions.canAccessPage('/team/businesses', 'facility_admin'),false)
  assert.equal(s.mayEditAccount({id:2, role:'admin'}),false)
  s.openAdminEdit({id:4, role:'platform_staff', status:'active'})
  assert.equal(s.adminForm.value.role,'platform_staff')
  assert.ok(s.inviteRoles.value.includes('platform_staff'))
  assert.ok(!s.inviteRoles.value.includes('admin'))
  assert.ok(!s.inviteRoles.value.includes('super_admin'))
  assert.equal(s.mayEditAccount({id:3, role:'super_admin'}), false)
})
