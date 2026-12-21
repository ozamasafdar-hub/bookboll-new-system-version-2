// Persist only a resume point. Saved venues and listings always come from the
// authenticated catalogue, including after policy changes or a page reload.
function setupKey(user) {
  return user?.role === 'provider_admin' && user.id && user.business_id
    ? 'bb_provider_setup_'+user.id+'_'+user.business_id : ''
}
export function setupState(user) {
  const key = setupKey(user)
  try { return key ? JSON.parse(localStorage.getItem(key) || 'null') : null }
  catch { return null }
}
export function rememberSetup(user,venue,website = false) {
  const key = setupKey(user)
  if (!key) return
  try { localStorage.setItem(key,JSON.stringify({venue:String(venue || ''),website})) } catch { /* storage is optional */ }
}
export function completeSetup(user) {
  const key = setupKey(user)
  try { if (key) localStorage.removeItem(key) } catch { /* storage is optional */ }
}
export function venueForSetup(venues,preferred) {
  return String((venues.find(row=>String(row.id)===String(preferred)) || venues[0])?.id || '')
}
export function setupListings(refs,programs) {
  const venues = new Set(refs.venues.map(v=>String(v.id)))
  const collect = (row,kind) => ({
    kind, venue:String(row.location_id || row.venue_id), name:row.name, id:row.id,
    draft:!!row.is_draft, pending:row.approval_status==='pending', source:row,
  })
  return [...refs.listings.map(row=>collect(row,'Booking')), ...programs.map(row=>collect(row,'Membership'))]
    .filter(row=>venues.has(row.venue))
}

// Retain the original create-draft keys. Editing at the same venue must
// never offer to resume or clear a different listing's draft.
export function setupBookingDraftKey(ownerId, userId, venueId, listingId) {
  const key = `setup_listing_${ownerId}_${userId}_${venueId}`
  return listingId ? `${key}_edit_${listingId}` : key
}

export function setupBookingForEdit(detail, listingId, venueId) {
  const row = detail?.data?.listing
  if (!detail?.success || !row?.id || !row.location_id ||
      String(row.id) !== String(listingId) || String(row.location_id) !== String(venueId)) {
    throw new Error('Could not open this listing at the selected venue. Go back and refresh your listings.')
  }
  return row
}

export function setupAvailability(venue,cities = []) {
  const city = cities.find(c=>String(c.id)===String(venue?.city_id))
  return { booking: city?.module_listings !== false, membership: city?.module_classes !== false }
}
