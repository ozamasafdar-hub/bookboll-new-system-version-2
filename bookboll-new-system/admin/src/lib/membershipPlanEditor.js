import { coachProfiles, hasCoachDetails } from '../../../shared/membershipCoaches.mjs'

import { datedScheduleIssue, termIssue } from './membershipSchedule.js'
import { pendingListingContent } from './approvalState.js'

export const planIntervals = { weekly: 'Week', monthly: 'Month', yearly: 'Year', session: 'Session' }
export const audiences = {
  everyone: 'Everyone', kids_female: 'Girls', kids_male: 'Boys', kids_mixed: 'Kids · mixed',
  adults_female: 'Women', adults_male: 'Men', adults_mixed: 'Adults · mixed',
}
export const ageGroups = ['All ages', 'Under 6', '6–8', '9–12', '13–17', '18+', '18–34', '35–54', '55+']
export const weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
export const membershipFormats = {
  ongoing: {label:'Recurring membership', hint:'Sell access by the week, month or year.'},
  time_pass: {label:'Prepaid time pass', hint:'One payment buys a set number of days, weeks or calendar months.'},
  drop_in: {label:'Single visit', hint:'One payment buys admission to one visit.'},
  pack: {label:'Multi-visit pack', hint:'Set a single price for a bundle of visits.'},
  course: {label:'Course or academy term', hint:'Offer a course for one payment or collect fees by the period.'},
  camp: {label:'Camp or seasonal programme', hint:'Offer a camp for one payment or collect fees by the period.'},
  fixed_package: {label:'Fixed-term package', hint:'Offer a discounted term with monthly instalments, upfront payment, or both.'},
}
export const prepaidFormats = ['time_pass','drop_in','pack']
const recurringIntervals = ['weekly','monthly','yearly']
export function isDatedCourse(terms) {
  return terms.access_window === 'fixed' && ['camp','course'].includes(terms.type)
}
export function currentMembershipFormat(form) {
  const t = form.listing_details
  if (t.promotion === 'package' && !isDatedCourse(t)) return 'fixed_package'
  if (!t.type) return ''
  if (t.type === 'ongoing' && !recurringIntervals.includes(form.billing_interval)) return 'custom'
  if (['drop_in','pack'].includes(t.type) && form.billing_interval !== 'session') return 'custom'
  if (t.type === 'time_pass' && form.billing_interval !== 'term') return 'custom'
  return membershipFormats[t.type] ? t.type : 'custom'
}
const planFields = ['type','access_window','term_starts_on','term_ends_on','duration_unit','duration_count','session_count','billing_mode','promotion','trial_days','trial_months','trial_policy',
  'offer_price','offer_percent','offer_cycles','package_months','package_payments','package_cancel','package_monthly_price','package_upfront_price',
  'commitment_months','cancel_mode','pause_mode']
export function captureMembershipTerms(form) {
  return {monthly_price:form.monthly_price, billing_interval:form.billing_interval,
    terms:Object.fromEntries(planFields.map(key=>[key,form.listing_details[key]]))}
}
export function changeMembershipFormat(form, format, previous) {
  if (!membershipFormats[format] && !previous) return
  const base = { type:format, billing_mode:'manual', promotion:'none', trial_policy:'auto_charge', cancel_mode:'period_end', pause_mode:'disabled' }
  base.access_window = ['course','camp'].includes(format) ? 'fixed' : 'rolling'
  let interval = 'term'
  if (format === 'ongoing' || format === 'fixed_package') {
    interval = 'monthly'
    base.billing_mode = 'automatic'
    if (format === 'fixed_package') Object.assign(base,{type:'ongoing',promotion:'package',package_months:3,package_payments:'both',package_cancel:'term_end'})
  } else if (['pack','drop_in'].includes(format)) {
    interval = 'session'
    base.session_count = format === 'pack' ? 5 : 1
  } else {
    base.duration_unit = format === 'time_pass' ? 'days' : 'weeks'
    base.duration_count = format === 'course' ? 8 : 1
  }
  const state = previous || {monthly_price:'',billing_interval:interval,terms:base}
  form.monthly_price = state.monthly_price
  form.billing_interval = state.billing_interval
  for (const key of planFields) form.listing_details[key] = state.terms[key] ?? null
}
// Match App\Support\Money, including currencies where Intl uses a different exponent.
export function currencyDigits(currency) {
  if (['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF'].includes(currency)) return 0
  if (['BHD','IQD','JOD','KWD','LYD','OMR','TND'].includes(currency)) return 3
  return 2
}
export function percentagePrice(price, percent, currency) {
  if (!currency || !/^\d+(?:\.\d{1,2})?$/.test(String(percent)) || !(Number(percent)>0 && Number(percent)<100) || !(Number(price)>0)) return null
  // Membership prices and customer dues store at most two major-unit decimals.
  const factor = 10 ** Math.min(2,currencyDigits(currency))
  const regular = Math.round((Number(price)+Number.EPSILON) * factor)
  const basisPoints = Math.round(Number(percent)*100)
  return (regular - Math.round(regular*basisPoints/10000)) / factor
}
export const steps = [
  { id: 'details', title: 'Listing details', hint: 'Format, venue and photos' },
  { id: 'pricing', title: 'Pricing & policies', hint: 'Price, offers and payment terms' },
  { id: 'access', title: 'Member access', hint: 'Audience and visits' },
  { id: 'schedule', title: 'Class schedule', hint: 'Weekly classes and individual dates' },
  { id: 'review', title: 'Review & publish', hint: 'Check terms and visibility' },
]

function audienceFor(program) {
  const gender = {ladies:'female', men:'male', women:'female'}[program.gender_policy] ||
    {ladies:'female', men:'male'}[program.audience] || 'mixed'
  if (program.audience === 'kids') return 'kids_' + gender
  if (['adults','ladies','men'].includes(program.audience) || gender !== 'mixed') return 'adults_' + gender
  return 'everyone'
}

export function editMembership(program = {}, resumeUpdate = true) {
  // Apply the proposal before normalising the gallery, terms and coaches. Keep
  // the source row intact so closing the editor still shows the live listing.
  const pending = resumeUpdate ? pendingListingContent(program) : null
  const form = JSON.parse(JSON.stringify({ ...program, ...pending }))
  delete form.pending_content
  const terms = form.listing_details || {}
  const coaches = coachProfiles(form).map(coach => ({
    name: coach.name || '', message: coach.message || '', photo_url: coach.photo_url || '',
  }))
  const newListing = !form.id && !form.uuid && !form.billing_interval && !form.listing_details
  const images = Array.isArray(form.images) ? form.images : []
  const photos = [...new Set([form.photo_url, ...images].map(photo => typeof photo === 'string' ? photo : photo?.url)
    .filter(url => typeof url === 'string' && url.trim()).map(url => url.trim()))]
  return {
    ...form,
    color: /^#[0-9a-f]{6}$/i.test(form.color || '') ? form.color : '#7c3aed',
    name: form.name || '', monthly_price: form.monthly_price ?? '', location_id: String(form.location_id || form.venue_id || ''),
    category: form.category || 'academy', sport_category: form.sport_category || '', currency: form.currency || '',
    billing_interval: form.billing_interval || 'monthly', images: photos, photo_url: photos[0] || '',
    show_on_marketplace: Boolean(form.show_on_marketplace ?? true), show_on_provider_site: Boolean(form.show_on_provider_site ?? true),
    listing_details: {
      type: newListing ? null : 'ongoing', duration_unit: null, age_group: 'All ages', audience_group: audienceFor(form),
      billing_mode: newListing ? 'automatic' : 'manual', promotion: 'none',
      pause_mode:'disabled', cancel_mode: 'immediate', ...terms,
      coach_enabled: terms.coach_enabled == null ? Boolean(coaches.length) : [true, 1, '1'].includes(terms.coach_enabled),
      coaches,
      commitment_months: Number(terms.commitment_months) === 0 ? null : terms.commitment_months ?? null,
      offer_cycles: terms.offer_cycles ?? (terms.promotion === 'offer' && terms.billing_mode === 'automatic' ? 1 : null),
      ...(terms.promotion === 'package' ? {package_cancel: terms.package_cancel ?? (isDatedCourse(terms) ? 'term_end' : 'period_end')} : {}),
      // A stored trial without a policy has always been opt-in. On other
      // promotions the saved value is just a placeholder for an unused option.
      trial_policy: terms.promotion !== 'trial' || terms.trial_policy === 'auto_charge' ? 'auto_charge' : 'expires',
      access_window: terms.access_window === 'fixed' ? 'fixed' : 'rolling',
      dated_sessions: Array.isArray(terms.dated_sessions) ? terms.dated_sessions.map(row => ({...row})) : [],
      schedule: Array.isArray(terms.schedule) ? terms.schedule.map(row => ({...row})) : [],
      level: terms.level || 'All levels',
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
  const recurring = ['weekly','monthly','yearly'].includes(form.billing_interval)
  if (!recurring) terms.billing_mode = 'manual'
  const automatic = terms.billing_mode === 'automatic'
  if (automatic) {
    terms.duration_unit = null
    terms.duration_count = null
    terms.session_count = null
    terms.cancel_mode = 'period_end'
    terms.pause_mode = 'disabled'
  }
  if (terms.access_window === 'fixed') {
    terms.duration_unit = null
    terms.duration_count = null
  } else {
    terms.term_starts_on = null
    terms.term_ends_on = null
  }
  if (!terms.duration_unit) terms.duration_count = null
  if (terms.promotion !== 'trial') {
    terms.trial_days = null
    terms.trial_months = null
  } else if (terms.trial_months) {
    // The editor and historic checkout both use calendar months when present.
    terms.trial_days = null
  }
  if (!automatic || terms.promotion !== 'trial') terms.trial_policy = 'expires'
  if (terms.promotion !== 'offer') { terms.offer_price = null; terms.offer_percent = null }
  else if (terms.offer_percent != null) terms.offer_price = percentagePrice(form.monthly_price,terms.offer_percent,currency)
  if (terms.promotion !== 'offer' || !automatic) terms.offer_cycles = null
  if (!automatic || form.billing_interval !== 'monthly') terms.commitment_months = null
  if (terms.promotion === 'package') {
    terms.commitment_months = null
    if (terms.package_payments === 'upfront') {
      terms.package_monthly_price = null
      terms.package_cancel = 'term_end'
    }
    if (terms.package_payments === 'monthly') terms.package_upfront_price = null
  } else {
    for (const key of ['package_months','package_payments','package_monthly_price','package_upfront_price','package_cancel']) delete terms[key]
  }
  terms.coaches = terms.coach_enabled ? terms.coaches.map(coach => ({
    name: coach.name.trim(), message: coach.message.trim(), photo_url: coach.photo_url.trim(),
  })) : []
  terms.coach_message = terms.coaches[0]?.message || null
  terms.coach_photo_url = terms.coaches[0]?.photo_url || null
  const group = terms.audience_group || 'everyone'
  const audience = group === 'everyone' ? 'both' : group.split('_')[0]
  const gender = group.endsWith('_female') ? 'women' : group.endsWith('_male') ? 'men' : 'mixed'
  const payload = { ...form, audience, gender_policy: gender, currency, is_draft: draft, status: draft ? 'inactive' : 'active',
    monthly_price: Number(form.monthly_price || 0), location_id: form.location_id || null, listing_details:terms,
    coach_name: terms.coaches[0]?.name || '' }
  delete payload.call_to_subscribe
  delete payload.subscription_phone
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
const validPackagePrice = (amount, regular) =>
  /^\d+(?:\.\d{1,2})?$/.test(String(amount)) && Number(amount) >= 0.01 && Number(amount) < regular
function validTermPrice(value, currency) {
  const digits = Math.min(2,currencyDigits(currency))
  return Number(value)>0 && Number(value)<=1000000 && /^\d+(?:\.\d{1,2})?$/.test(String(value))
    && (digits!==0 || Number.isInteger(Number(value)))
}
export function stepIssue(step, form, currency) {
  const t = form.listing_details
  if (step === 'details') {
    if (!t.type) return 'Choose the membership format.'
    if (!form.name?.trim()) return 'Enter a membership name.'
    if (!form.location_id) return 'Choose the venue for this membership.'
    if (!form.sport_category) return 'Choose a sport or activity.'
    const format=currentMembershipFormat(form)
    const windowError = termIssue(t)
    if (windowError) return windowError
    if (t.access_window !== 'fixed' && format==='time_pass' && (!['days','weeks','months'].includes(t.duration_unit) || !whole(t.duration_count,1,3650))) return 'Set the access length and unit for this prepaid pass.'
    if (prepaidFormats.includes(format)) {
      if (format==='pack' && !whole(t.session_count,1,10000)) return 'Enter between 1 and 10,000 visits for this pack.'
      if (format==='drop_in' && !whole(t.session_count,1,1)) return 'A single visit includes one admission.'
      if (t.duration_unit && !whole(t.duration_count,1,3650)) return 'Enter the length of access before the pass expires.'
    }
  }
  if (step === 'access' && t.billing_mode !== 'automatic') {
    if (t.duration_unit && !whole(t.duration_count, 1, 3650)) return 'Enter the number of days, weeks or months of access.'
    if ((t.session_count || form.billing_interval === 'session') && !whole(t.session_count, 1, 10000)) return 'Enter the number of visits included in this membership.'
  }
  if (step === 'schedule') return scheduleIssue(t.schedule) || datedScheduleIssue(t.dated_sessions, t.schedule, t)
  if (step === 'access' && t.coach_enabled) {
    if (!t.coaches?.length) return 'Add a coach profile or turn off coach profiles.'
    const blank = t.coaches.findIndex(coach => !hasCoachDetails(coach))
    if (blank >= 0) return 'Add a name, message or photo for coach '+(blank+1)+', or remove the profile.'
  }
  if (step === 'pricing') {
    if (!currency) return 'Set the venue location to price this membership.'
    const regular = Number(form.monthly_price)
    if (!(regular > 0 && regular <= 1000000)) return 'Enter a regular price above zero and no more than 1,000,000.'
    if (t.promotion === 'package') {
      if (isDatedCourse(t)) {
        if (form.billing_interval !== 'term' || t.billing_mode !== 'manual') return 'Use term billing for a programme with calendar dates.'
        if (!['upfront','monthly','both'].includes(t.package_payments)) return 'Choose how customers can pay for the term.'
        if (!validTermPrice(form.monthly_price,currency)) return 'Enter the regular full-term price in your currency.'
        if (t.package_payments !== 'monthly' && !validTermPrice(t.package_upfront_price,currency)) return 'Enter the upfront price for the whole term in your currency.'
        if (t.package_payments !== 'upfront') {
          if (!whole(t.package_months,2,24)) return 'Choose between 2 and 24 monthly instalments.'
          if (!validTermPrice(t.package_monthly_price,currency)) return 'Enter the amount of each monthly instalment in your currency.'
          if (!['period_end','term_end'].includes(t.package_cancel)) return 'Choose the cancellation policy for unpaid instalments.'
        }
        return ''
      }
      if (t.billing_mode !== 'automatic' || form.billing_interval !== 'monthly') return 'Choose monthly billing and automatic payments to offer a fixed-term package.'
      if (!whole(t.package_months, 2, 24)) return 'Enter a package length between 2 and 24 months.'
      if (!['monthly','upfront','both'].includes(t.package_payments)) return 'Choose how customers can pay for this package.'
      if (t.package_payments !== 'upfront' && !validPackagePrice(t.package_monthly_price, regular)) return 'Enter a discounted monthly payment below the standard monthly price, with up to two decimal places.'
      if (t.package_payments !== 'monthly' && !validPackagePrice(t.package_upfront_price, Math.round(regular*Number(t.package_months)*100)/100)) return 'Enter an upfront price below the full standard price for the term, with up to two decimal places.'
      if (t.package_payments !== 'upfront' && !['period_end','term_end'].includes(t.package_cancel)) return 'Choose when a customer can end monthly instalments.'
      return ''
    }
    if (t.promotion === 'offer') {
      if (t.offer_percent != null && percentagePrice(regular,t.offer_percent,currency)==null) return 'Enter a discount from 0.01% to 99.99%, with up to two decimal places.'
      if (t.offer_percent != null && (Math.round(regular*100)/100!==regular || currencyDigits(currency)===0 && !Number.isInteger(regular))) return 'Enter a regular price in payable units for the venue currency.'
      if (!(Number(t.offer_price)>0 && Number(t.offer_price)<regular)) return 'Enter an offer price above zero and below the standard price.'
      if (t.billing_mode === 'automatic' && !whole(t.offer_cycles, 1, form.billing_interval==='weekly' ? 1 : 12)) return 'Choose how many payments receive the offer.'
    }
    if (t.promotion === 'trial' && !(whole(t.trial_days, 1, 90) || whole(t.trial_months, 1, 3))) return 'Choose a trial of up to 90 days or three calendar months.'
    if (t.billing_mode === 'automatic' && form.billing_interval === 'monthly' && t.commitment_months != null && !whole(t.commitment_months, 1, 24)) return 'Choose a minimum commitment of 1 to 24 monthly payments.'
  }
  return ''
}
