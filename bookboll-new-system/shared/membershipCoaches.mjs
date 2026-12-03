export function coachProfiles(program = {}) {
  const terms = program?.listing_details || {}
  if (terms.coach_enabled != null && ![true, 1, '1'].includes(terms.coach_enabled)) return []
  if (Array.isArray(terms.coaches)) return terms.coaches
  const legacy = { name: program?.coach_name, message: terms.coach_message, photo_url: terms.coach_photo_url }
  return hasCoachDetails(legacy) ? [legacy] : []
}

export function hasCoachDetails(coach) {
  return [coach?.name, coach?.message, coach?.photo_url].some(value => typeof value === 'string' && value.trim())
}
