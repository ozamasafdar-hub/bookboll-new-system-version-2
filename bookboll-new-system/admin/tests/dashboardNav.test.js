import test from 'node:test'
import assert from 'node:assert/strict'
import { visibleNavigation, isCurrentItem } from '../src/lib/navGroups.js'
import { CAP, can, canAccessPage, PLATFORM_ROLES, PROVIDER_ROLES } from '../src/lib/permissions.js'
import { homeDirectory } from '../src/lib/homeDirectory.js'

const destinations = user => visibleNavigation(user).flatMap(g => g.to ? [g.to] : g.items.map(i => i.path))

test('every role has distinct, permitted destinations and the same directory on Home', () => {
  for (const role of [...PLATFORM_ROLES, ...PROVIDER_ROLES, 'guard','junior_employee','senior_employee','country_admin']) {
    const groups = visibleNavigation({role,owner_user_id:2})
    const pages = groups.flatMap(g => g.to ? [g.to] : g.items.map(i => i.path + (i.query ? '?' + new URLSearchParams(i.query) : '')))
    assert.equal(new Set(pages).size, pages.length, role)
    assert.ok(pages.every(path => canAccessPage(path.split('?')[0],role)), role)
    const { directory } = homeDirectory(groups,{provider:PROVIDER_ROLES.includes(role),can:key=>can(key,role),editSite:pages.includes('/brand')})
    assert.deepEqual(directory.flatMap(s=>s.pages.map(p=>p.to)).sort(),pages.filter(p=>p!=='/admin').sort(),role)
  }
  assert.deepEqual(destinations({role:'data_room'}),['/dashboard'])
  assert.deepEqual(visibleNavigation(null),[])
})

test('one blog and one wallet entry per audience, with scoped administration', () => {
  const platform = destinations({role:'super_admin'})
  const business = destinations({role:'provider_admin'})
  for (const path of ['/team/platform','/team/businesses','/payout-requests','/bookboll-balance','/blog-posts']) {
    assert.ok(platform.includes(path) && !business.includes(path),path)
  }
  for (const path of ['/team','/payment-setup','/email-sender','/website-blog','/website-embed']) {
    assert.ok(!platform.includes(path) && business.includes(path),path)
  }
  for (const role of ['admin','country_admin','platform_staff','platform_viewer']) {
    const scoped = destinations({role,platform_scope_all:false})
    assert.ok(!scoped.some(path=>['/brand','/website-domain','/tracking','/whatsapp','/payout-requests','/bookboll-balance','/payment-setup'].includes(path)),role)
  }
  const restricted = destinations({role:'facility_admin',owner_user_id:2,custom_permissions:{revoke:[CAP.MANAGE_WEBSITE,CAP.MANAGE_TEAM]}})
  assert.ok(!restricted.includes('/brand') && !restricted.includes('/team'))
  assert.ok(destinations({role:'staff',custom_permissions:{grant:[CAP.VIEW_WALLET]}}).includes('/payment-setup'))
})

test('redirects and listing types highlight exactly one destination', () => {
  const items = visibleNavigation({role:'super_admin'}).flatMap(g=>g.items || [g])
  const current = (path,query={}) => items.filter(item=>isCurrentItem(item,{path,query})).map(i=>i.label)
  assert.deepEqual(current('/payment-setup',{payouts:'1',business:'25'}),['Provider payouts'])
  assert.deepEqual(current('/listings'),['Venue listings'])
  assert.deepEqual(current('/listings',{type:'membership'}),['Membership listings'])
  assert.deepEqual(current('/team/businesses',{support:'ended'}),['Provider businesses'])
})

test('homepage site and listing shortcuts respect the same role and overrides as navigation', () => {
  const actions = (role, revoke = [], provider = true) => {
    const custom_permissions = { revoke }
    const groups = visibleNavigation({ role, owner_user_id: 2, custom_permissions })
    return homeDirectory(groups, {
      provider, can: key => can(key, role, custom_permissions),
      editSite: can(provider ? CAP.MANAGE_WEBSITE : CAP.MANAGE_PLATFORM_WEBSITE, role, custom_permissions),
    }).shortcuts
  }
  const listings = '/listings?type=venue'
  const domain = '/website-domain'
  const edit = '/brand'
  assert.deepEqual(actions('provider_admin'), { edit, listings, domain })
  assert.deepEqual(actions('facility_admin', [CAP.MANAGE_WEBSITE]), { edit: undefined, domain: undefined, listings })
  assert.deepEqual(actions('facility_admin', [CAP.MANAGE_LISTINGS]), { edit, domain, listings: undefined })
  assert.deepEqual(actions('staff'), { edit: undefined, listings: undefined, domain: undefined })
  assert.deepEqual(actions('super_admin', [], false), { edit, listings: undefined, domain: undefined })
  assert.deepEqual(actions('platform_viewer', [], false), { edit: undefined, listings: undefined, domain: undefined })
})
