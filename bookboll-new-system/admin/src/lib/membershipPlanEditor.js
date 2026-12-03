export const planIntervals = { weekly: 'Week', monthly: 'Month', yearly: 'Year', session: 'Session' }
export const audiences = {
  everyone: 'Everyone', kids_female: 'Girls', kids_male: 'Boys', kids_mixed: 'Kids · mixed',
  adults_female: 'Women', adults_male: 'Men', adults_mixed: 'Adults · mixed',
}
export const ageGroups = ['All ages', 'Under 6', '6–8', '9–12', '13–17', '18+', '18–34', '35–54', '55+']
export const weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
export const steps = [
  { id: 'details', title: 'Listing details', hint: 'Venue, sport and photos' },
  { id: 'pricing', title: 'Price & billing', hint: 'Price and payment frequency' },
  { id: 'access', title: 'Member access', hint: 'Audience and visits' },
  { id: 'schedule', title: 'Class schedule', hint: 'Optional weekly timetable' },
  { id: 'offers', title: 'Offers & policies', hint: 'Trials, offers and cancellations' },
  { id: 'review', title: 'Review & publish', hint: 'Check terms and visibility' },
]

function audienceFor(program) {
  const gender = {ladies:'female', men:'male', women:'female'}[program.gender_policy] ||
    {ladies:'female', men:'male'}[program.audience] || 'mixed'
  if (program.audience === 'kids') return 'kids_' + gender
  if (['adults','ladies','men'].includes(program.audience) || gender !== 'mixed') return 'adults_' + gender
  return 'everyone'
}

export function editMembership(program = {}) {
  const form = JSON.parse(JSON.stringify(program))
  const terms = form.listing_details || {}
  return {
    ...form,
    name: form.name || '', monthly_price: form.monthly_price ?? '', location_id: String(form.location_id || form.venue_id || ''),
    category: form.category || 'academy', sport_category: form.sport_category || '', currency: form.currency || '',
    billing_interval: form.billing_interval || 'monthly', images: form.images || [],
    show_on_marketplace: Boolean(form.show_on_marketplace ?? true), show_on_provider_site: Boolean(form.show_on_provider_site ?? true),
    listing_details: {
      type: 'ongoing', duration_unit: null, age_group: 'All ages', audience_group: audienceFor(form), billing_mode: 'manual', promotion: 'none',
      trial_policy: 'expires', pause_mode:'disabled', cancel_mode: 'immediate', ...terms,
      schedule: Array.isArray(terms.schedule) ? terms.schedule.map(row => ({...row})) : [],
    },
  }
}

export function venueCurrency(venue, countries, cities) {
  if (!venue) return ''
  const city = cities.find(c => String(c.id) === String(venue.city_id))
  const country = countries.find(c => String(c.id) === String(venue.country_id || city?.country_id))
  return venue.currency_override || country?.currency_code || ''
}

export function membershipPayload(form, currency, draft) {
  const terms = { ...form.listing_details }
  const automatic = terms.billing_mode === 'automatic'
  if (automatic) {
    terms.duration_unit = null
    terms.duration_count = null
    terms.session_count = null
    terms.cancel_mode = 'period_end'
    terms.pause_mode = 'disabled'
  }
  if (!terms.duration_unit) terms.duration_count = null
  if (terms.promotion !== 'trial') {
    terms.trial_days = null
    terms.trial_months = null
  }
  if (!automatic || terms.promotion !== 'trial') terms.trial_policy = 'expires'
  if (terms.promotion !== 'offer') terms.offer_price = null
  if (terms.promotion !== 'offer' || !automatic) terms.offer_cycles = null
  if (!automatic || form.billing_interval !== 'monthly') terms.commitment_months = null
  const group = terms.audience_group || 'everyone'
  const audience = group === 'everyone' ? 'both' : group.split('_')[0]
  const gender = group.endsWith('_female') ? 'women' : group.endsWith('_male') ? 'men' : 'mixed'
  const payload = { ...form, audience, gender_policy: gender, currency, is_draft: draft, status: draft ? 'inactive' : 'active',
    monthly_price: Number(form.monthly_price || 0), location_id: form.location_id || null, listing_details:terms }
  delete payload.contact_phone
  return payload
}

export function scheduleIssue(rows) {
  const byDay = new Map()
  for (const row of rows) {
    if (!weekdays[row.weekday-1] || !/^\d{2}:\d{2}$/.test(row.start_time) || !/^\d{2}:\d{2}$/.test(row.end_time) || row.start_time >= row.end_time) return 'Choose a weekday and an end time after the start time for every class.'
    const others = byDay.get(row.weekday) || []
    if (others.some(other => row.start_time < other.end_time && row.end_time > other.start_time)) return 'Two classes overlap on ' + weekdays[row.weekday-1] + '. Choose separate times.'
    byDay.set(row.weekday, [...others, row])
  }
  return ''
}

const whole = (value, min, max) => Number.isInteger(Number(value)) && Number(value) >= min && Number(value) <= max
export function stepIssue(step, form, currency) {
  const t = form.listing_details
  if (step === 'details') {
    if (!form.name?.trim()) return 'Enter a membership name.'
    if (!form.location_id) return 'Choose the venue for this membership.'
    if (!form.sport_category) return 'Choose a sport or activity.'
  }
  if (step === 'pricing') {
    if (!currency) return 'Set the venue location to price this membership.'
    if (!(Number(form.monthly_price) > 0)) return 'Enter a price above zero.'
  }
  if (step === 'access' && t.billing_mode !== 'automatic') {
    if (t.duration_unit && !whole(t.duration_count, 1, 3650)) return 'Enter the number of days, weeks or months of access.'
    if ((t.session_count || form.billing_interval === 'session') && !whole(t.session_count, 1, 10000)) return 'Enter the number of visits included in this membership.'
  }
  if (step === 'schedule') return scheduleIssue(t.schedule)
  if (step === 'offers') {
    if (t.promotion === 'offer') {
      if (!(Number(t.offer_price)>0 && Number(t.offer_price)<Number(form.monthly_price))) return 'Enter an offer price above zero and below the standard price.'
      if (t.billing_mode === 'automatic' && !whole(t.offer_cycles, 1, form.billing_interval==='weekly' ? 1 : 12)) return 'Choose how many payments receive the offer.'
    }
    if (t.promotion === 'trial' && !(whole(t.trial_days, 1, 90) || whole(t.trial_months, 1, 3))) return 'Choose a trial of up to 90 days or three calendar months.'
    if (t.billing_mode === 'automatic' && form.billing_interval === 'monthly' && t.commitment_months && !whole(t.commitment_months, 1, 24)) return 'Choose a minimum commitment of 1 to 24 monthly payments.'
  }
  return ''
}
