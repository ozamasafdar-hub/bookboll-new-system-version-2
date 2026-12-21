export const LISTING_STEPS = [
  { id: 'details', label: 'Listing details', hint: 'Name, category & photos', sections: ['basic', 'images'] },
  { id: 'availability', label: 'Availability', hint: 'Booking length & opening hours', sections: ['timeslot', 'schedule'] },
  { id: 'pricing', label: 'Pricing', hint: 'Base & time-based prices', sections: ['pricing'] },
  { id: 'extras', label: 'Offers & extras', hint: 'Offers, add-ons & resources', sections: ['extras', 'addons', 'extensions', 'resources'] },
  { id: 'payments', label: 'Placements and payments', hint: 'Where to book & how to pay', sections: ['placement'] },
  { id: 'review', label: 'Review', hint: 'Check before you save', sections: [] },
]
export const VENUE_STEPS = [
  { id: 'details', label: 'Venue details', hint: 'Name, city & introduction' },
  { id: 'map', label: 'Venue location', hint: 'Help customers find you' },
  { id: 'schedule', label: 'Opening hours', hint: 'Weekly operating schedule' },
  { id: 'review', label: 'Review', hint: 'Check before you save' },
]
export function listingStepFor(section) {
  return LISTING_STEPS.find(step => step.sections.includes(section))?.id
}
const filled = value => String(value ?? '').trim().length > 0
export function listingStepIssue(step, { form, hours = [], hoursOutOfBounds = [], paymentError = '', customSlotErrors = [] }) {
  if (step === 'details' && !['name', 'location_id', 'category', 'sport_category', 'description'].every(key => filled(form[key]))) {
    return { section: 'basic', message: 'Add a listing name, venue, type and description to continue.' }
  }
  if (step === 'availability') {
    // Custom slots ARE the listing's hours, so the weekly schedule is not required then.
    const customSlots = form.start_time_mode === 'custom'
    if (!customSlots && !hours.some(day => day.is_open && day.periods?.length)) return { section: 'schedule', message: 'Open at least one day and add its opening hours.' }
    if (!customSlots && hoursOutOfBounds.length) return { section: 'schedule', message: `These hours are outside the venue schedule: ${hoursOutOfBounds[0]}. Adjust the listing or venue hours.` }
    if (!Number.isFinite(Number(form.slot_duration)) || Number(form.slot_duration) <= 0) return { section: 'timeslot', message: 'Choose how long one booking lasts.' }
    if (form.start_time_mode === 'flexible' && !form.fixed_start_times?.length) return { section: 'timeslot', message: 'Select at least one custom start time.' }
    if (form.start_time_mode === 'custom') {
      if (!(Array.isArray(form.custom_slots) && form.custom_slots.length)) return { section: 'timeslot', message: 'Add at least one custom time slot, or switch back to automatic slots.' }
      if (customSlotErrors.length) return { section: 'timeslot', message: customSlotErrors[0] }
    }
  }
  if (step === 'pricing' && (!Number.isFinite(Number(form.base_price)) || Number(form.base_price) <= 0)) return { section: 'pricing', message: 'Enter a price greater than 0 for one booking.' }
  if (step === 'extras') {
    const offer = form.last_minute_offer
    if (offer?.enabled && (!(Number(offer.discount_pct)>0 && Number(offer.discount_pct)<=100) || !Number.isInteger(Number(offer.window_minutes)) || Number(offer.window_minutes)<1 || Number(offer.window_minutes)>10080)) return {section:'extras', message:'Set a last-minute discount above 0% up to 100% and a window from 1 minute to 168 hours.'}
    const comeback = form.comeback_offer
    if (comeback?.enabled && (!(Number(comeback.discount_pct)>0 && Number(comeback.discount_pct)<=100) || (comeback.max_discount != null && !(Number(comeback.max_discount)>0)))) return {section:'extras', message:'Set a comeback discount above 0% up to 100%, and clear the maximum or enter a positive amount.'}
  }
  if (step === 'payments' && paymentError) return { section: 'placement', message: paymentError }
  return null
}
export function validVenuePin({ latitude, longitude }) {
  const coordinate = (value, limit) => (typeof value === 'number' || typeof value === 'string') &&
    filled(value) && Math.abs(Number(value)) <= limit
  return coordinate(latitude, 90) && coordinate(longitude, 180) &&
    (Number(latitude) !== 0 || Number(longitude) !== 0)
}
export function venueIssue(form, detailsOnly = false) {
  if (!filled(form.name) || !filled(form.city_id)) return { step: 'details', message: 'Add a venue name and select its city.' }
  if (!detailsOnly && !validVenuePin(form)) return { step: 'map', message: 'Choose a point on the map, use your location or add a Google Maps link.' }
  return null
}
