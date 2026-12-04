import test from 'node:test'
import assert from 'node:assert/strict'
import { receiptActivity, staffActivity } from '../src/lib/memberActivity.js'

test('a subscription identifies the billing account and does not attribute the invoice to a staff member', () => {
  const event=receiptActivity({recorded_by:7,recorded_by_name:'Member',collection_origin:{
    subscription_invoice:true,customer_id:7,channel:'provider_site',
  }})
  assert.equal(event.actor,'Subscription billing')
  assert.match(event.role,/Member · Account #7/)
  assert.equal(event.channel,'Enrolled through Provider website')
  assert.equal(event.processor,'Stripe')
})

test('the creator of a dashboard payment link is labelled separately from the payer', () => {
  const event=receiptActivity({recorded_by:8,recorded_by_name:'Operator',collection_origin:{
    link_creator_id:8,channel:'platform_dashboard',
  }})
  assert.equal(event.actor,'Customer payment link')
  assert.equal(event.role,'Link created by Operator · Account #8')
  assert.equal(event.channel,'Platform dashboard')
  assert.equal(receiptActivity({recorded_by:8}).actor,'Initiating account unrecorded')
})

test('staff activity prefers the role and name saved with the event', () => {
  const event=staffActivity({actor_id:12,actor_name:'Later name',details:JSON.stringify({
    attribution:{name:'Original name',role:'super_admin',channel:'business_support'},
  })})
  assert.equal(event.actor,'Original name · Account #12')
  assert.equal(event.role,'super admin')
  assert.equal(event.channel,'Platform support in provider dashboard')
  assert.equal(staffActivity({actor_id:12,actor_name:'Staff',action:'Member added',details:'{}'}).channel,'Dashboard type unrecorded')
})
