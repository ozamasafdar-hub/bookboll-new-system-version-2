import test from 'node:test'
import assert from 'node:assert/strict'
import { homeDirectory } from '../src/lib/homeDirectory.js'
import { matchFeatures } from '../src/lib/featureSearch.js'
import { canAccessPage, can, CAP } from '../src/lib/permissions.js'

const nav = [
  { key:'home', to:'/admin' },
  { key:'bookings', to:'/bookings', label:'Bookings' },
  { key:'listings', items:['venue','membership'].map(type=>({ path:'/listings', query:{type}, label:type+' listings' })) },
  { key:'website', items:[{ path:'/brand', label:'Site Editor' }] },
  { key:'settings', items:[{ path:'/settings', label:'General' }] },
  { key:'extra', items:[{ path:'/new', label:'New feature' }] },
]
test('search retains both listing types and finds editor and individual account settings', () => {
  const { searchable, directory } = homeDirectory(nav, {provider:true, editSite:true, can:cap=>can(cap,'provider_admin')})
  assert.equal(directory.flatMap(g=>g.pages).length, 6)
  for (const [term, link] of Object.entries({'opening hours':'/listings?type=venue','membership listings':'/listings?type=membership','SEO':'/brand?tab=settings','password':'/settings?tab=security','tax':'/settings?tab=taxes','billing':'/settings?tab=plan','new feature':'/new'})) {
    assert.equal(matchFeatures(term, searchable)[0]?.to, link, term)
  }
})
test('search cannot add destinations removed by the sidebar or expose restricted settings', () => {
  const { searchable } = homeDirectory(nav, {provider:true, editSite:false, can:()=>false})
  for (const term of ['logo','site editor','payouts','tax groups','Bookboll balance']) assert.deepEqual(matchFeatures(term,searchable),[])
  assert.equal(canAccessPage('/admin','data_room'),false)
  for (const role of ['platform_staff','platform_viewer','staff','provider_viewer']) {
    assert.equal(canAccessPage('/admin',role),true)
    assert.equal(canAccessPage('/dashboard',role),false)
    assert.equal(canAccessPage('/dashboard',role,{grant:[CAP.VIEW_ANALYTICS]}),true)
  }
})
