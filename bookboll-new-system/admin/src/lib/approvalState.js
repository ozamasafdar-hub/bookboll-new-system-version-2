// Older setup forms sent "pending" for every new venue, even when
// no one submitted it for review. Keep real restrictions and notes visible.
export function venueNotice(venue) {
  if (venue.eligibility_status === 'paused') return 'Venue paused by Bookboll.'
  if (venue.eligibility_status === 'ineligible' || venue.approval_status === 'rejected') return 'Venue restricted by Bookboll.'
  if (venue.approval_status === 'changes_requested') return 'Bookboll requested changes to this venue.'
  if (venue.approval_status === 'pending') {
    if (venue.submitted_at || venue.submitted_by_name || venue.previous_snapshot) return 'Venue changes submitted to Bookboll.'
    if (venue.admin_note?.trim()) return 'Note from Bookboll'
  }
  return ''
}

export function rowState(row) {
  const eligibility = row?.eligibility_status || 'eligible'
  const approval = row?.approval_status || 'approved'
  const hasSnapshot = !!row?.previous_snapshot

  if (eligibility === 'paused' && approval === 'pending' && hasSnapshot) return 'resubmitted'
  if (eligibility === 'paused') return 'paused'
  if (approval === 'pending') return 'pending_new'
  return 'active'
}

// An approved row remains the public copy. The editor resumes the submitted copy.
export function pendingListingContent(item) {
  if (item?.is_draft || (item?.approval_status || 'approved') !== 'approved') return null
  const pending = item?.pending_content
  return pending && typeof pending === 'object' && !Array.isArray(pending) && Object.keys(pending).length
    ? pending : null
}

export function bookingEditorChanges(pending) {
  const fields = {}
  if (pending.name != null) fields.name = pending.name
  if (Object.hasOwn(pending, 'description')) fields.description = pending.description ?? ''
  // An empty gallery means the provider removed the last photo. Never fall back
  // to the approved cover when re-opening this edit.
  if (Array.isArray(pending.photos) || Object.hasOwn(pending, 'photo_url')) {
    fields.photos = Array.isArray(pending.photos) ? [...pending.photos] : (pending.photo_url ? [pending.photo_url] : [])
    fields.photo_url = fields.photos[0] || ''
  }
  return fields
}

export function membershipMarketplaceStatus(program) {
  if (!program.show_on_marketplace) return 'Not selected'
  if (program.is_draft) return 'Draft'
  if (['paused', 'ineligible'].includes(program.eligibility_status)) return 'Paused by Bookboll'
  if (['rejected', 'changes_requested'].includes(program.approval_status)) return 'Changes required'
  if (program.status !== 'active') return 'Hidden'
  if (program.approval_status === 'pending') return 'Awaiting review'
  return program.marketplace_live ? 'Live' : 'Not visible'
}

// Only CONTENT that could be inappropriate needs Bookboll approval (title, description,
// photos) — operational edits (schedule, pricing, slots…) go live instantly. This tells
// whether the submitted content differs from the live/approved content, so a content edit
// can be STAGED for review (in pending_content) while the live row keeps serving.
export function contentChanged(next, live, keys = ['name', 'description', 'photo_url', 'photos']) {
  const asArr = v => (Array.isArray(v) ? v : [])
  const asStr = v => (v == null ? '' : String(v))
  for (const k of keys) {
    const a = next?.[k], b = live?.[k]
    if (Array.isArray(a) || Array.isArray(b)) {
      const aa = asArr(a), bb = asArr(b)
      if (aa.length !== bb.length || aa.some((x, i) => x !== bb[i])) return true
    } else if (asStr(a) !== asStr(b)) return true
  }
  return false
}

export const TRIAL_TERMS_VERSION = '2026-05-11-v1'
export const PLATFORM_COMMISSION = 15
export const DEFAULT_TRIAL_DAYS = 14

// Free-trial length scales with the billing commitment: longer commitments earn
// longer trials. Super Admins can override the auto-filled value per program.
export const TRIAL_DAYS_BY_INTERVAL = {
  weekly:    3,
  biweekly:  7,
  monthly:   14,
  quarterly: 30,
  yearly:    30,
}

export function trialDaysForInterval(interval) {
  return TRIAL_DAYS_BY_INTERVAL[interval] ?? DEFAULT_TRIAL_DAYS
}

// Providers may pick a free-trial length from a small set of options per interval.
// The interval's default (TRIAL_DAYS_BY_INTERVAL) is the recommended choice.
export const TRIAL_OPTIONS_BY_INTERVAL = {
  weekly:    [3, 7],
  biweekly:  [7, 14],
  monthly:   [7, 14, 30],
  quarterly: [14, 30, 60],
  yearly:    [30, 60, 90],
}

export function trialOptionsForInterval(interval) {
  const opts = TRIAL_OPTIONS_BY_INTERVAL[interval] || [trialDaysForInterval(interval)]
  const rec = trialDaysForInterval(interval)
  // Always include the recommended value, sorted ascending.
  return [...new Set([...opts, rec])].sort((a, b) => a - b)
}
