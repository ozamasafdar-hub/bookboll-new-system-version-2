const channels = {
  platform_dashboard:'Platform dashboard', provider_dashboard:'Provider dashboard',
  business_support:'Platform support in provider dashboard', dashboard:'Staff dashboard',
  marketplace:'Bookboll marketplace', provider_site:'Provider website', customer_account:'Customer account',
}

function account(name, id) {
  return [name, id ? 'Account #' + id : ''].filter(Boolean).join(' · ') || 'Account unrecorded'
}

export function staffActivity(event) {
  let details = event.details || {}
  if (typeof details === 'string') {
    try { details = JSON.parse(details) || {} } catch { details = {} }
  }
  const saved = details.attribution || {}
  const customer = event.action?.startsWith('Customer membership ')
  return {
    actor: account(saved.name || event.actor_name, event.actor_id),
    role: saved.role?.replaceAll('_',' ') || (customer ? 'Customer' : ''),
    channel: channels[saved.channel] || (customer ? 'Customer account' : 'Dashboard type unrecorded'),
  }
}

export function receiptActivity(payment) {
  const origin = payment.collection_origin || {}
  const buyer = origin.customer_id
  const accountName = id => id && Number(id) === Number(payment.recorded_by) ? payment.recorded_by_name : ''
  const channel = channels[origin.channel] || 'Channel unrecorded'
  if (origin.subscription_invoice) return {
    actor:'Subscription billing', role:buyer ? 'Billing account · ' + account(accountName(buyer),buyer) : '',
    channel:'Enrolled through ' + channel, processor:'Stripe',
  }
  if (origin.link_creator_id) return {
    actor:'Customer payment link', role:'Link created by ' + account(accountName(origin.link_creator_id),origin.link_creator_id),
    channel, processor:'Stripe',
  }
  return {
    actor:buyer ? account(accountName(buyer),buyer) : 'Initiating account unrecorded',
    role:buyer ? 'Customer checkout' : '', channel, processor:'Stripe',
  }
}
