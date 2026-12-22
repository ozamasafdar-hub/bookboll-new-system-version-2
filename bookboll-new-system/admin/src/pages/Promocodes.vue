<script setup>
import { ref, onMounted, onUnmounted, computed, watch } from 'vue'
import { askConfirm } from '../lib/confirm.js'
import { pushToast } from '../lib/toast.js'
import { markDirty, clearDirty, confirmDiscardIfDirty } from '../lib/unsavedGuard.js'
import {
  Search, Plus, Ticket, Trash2, Pencil, X, Copy, Check,
  ShieldCheck, Store, AlertCircle, BarChart3, Users, CalendarDays, CalendarRange,
  MapPin, Building2, GraduationCap, TicketPercent, Tag, Info, ChevronDown, SlidersHorizontal,
  CircleCheck, Clock, CirclePause, CalendarClock, CircleMinus, RefreshCw, ShoppingBag, Target,
} from 'lucide-vue-next'
import MarketingBanner from '../components/MarketingBanner.vue'
import { promoAmount, promoStatus, promoValue, redemptionTotals } from '../lib/promoDisplay.js'
import PaginationBar from '../components/PaginationBar.vue'
import EmptyState from '../components/EmptyState.vue'
import FilterBar from '../components/FilterBar.vue'
import MultiSelect from '../components/MultiSelect.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { usePremium } from '../lib/premium.js'
import { CAP } from '../lib/permissions.js'
import { logAudit, AUDIT } from '../lib/audit.js'
import {
  loadRedemptions, AUDIENCE_LABEL,
  fetchPromocodes, fetchPromocodeOptions,
  createPromocode, updatePromocode, deletePromocode, firstError,
} from '../lib/promocodes.js'

const { isSuperAdmin, isCountryAdmin, role: actorRole, isProviderScoped, currentOwnerUserId, currentCountryId,
  assignedCountryIds, assignedLocationIds, currentUser, can } = useCurrentUser()
const isPlatformAdmin = computed(() => isSuperAdmin.value || isCountryAdmin.value || actorRole.value === 'platform_staff')
const canManagePlatformPromos = computed(() => can(CAP.MANAGE_PROMOCODES_PLATFORM))
const canManageProviderPromos = computed(() => can(CAP.MANAGE_PROMOCODES))
const canManagePromos = computed(() => canManagePlatformPromos.value || canManageProviderPromos.value)
const { isPremium, requirePremium } = usePremium()
const canManageCode = (c) => c.recipient === 'bookboll' ? canManagePlatformPromos.value : canManageProviderPromos.value

const codes     = ref([])
const locations = ref([])
const listings  = ref([])
const programs  = ref([])
const customers = ref([])
const countries = ref([])
const cities    = ref([])
const businessOwners = ref([])
const loading   = ref(true)
const custSearch = ref('')
const search    = ref('')
const filterTab = ref('all')
const filterStatus = ref('')
const loadError = ref('')
const filterCountry = ref([])
const filterCity    = ref([])
const showModal = ref(false)
const editing   = ref(null)
const saving    = ref(false)
const formError = ref('')
const triedSave = ref(false)
const form      = ref(defaultForm())
const copied    = ref(null)
const needsCurrency = computed(() => form.value.discount_type === 'fixed' || Number(form.value.min_order) > 0 || Number(form.value.max_discount_amount) > 0)
const hasFilters = computed(() => Boolean(search.value.trim() || filterTab.value !== 'all' || filterStatus.value || filterCountry.value.length || filterCity.value.length))
function clearFilters() {
  filterTab.value = 'all'
  filterStatus.value = ''
  search.value = ''
  filterCountry.value = []
  filterCity.value = []
}

const promoPage = ref(1)
const promoPerPage = ref(25)
const promoTotal = ref(0)
const promoTotalPages = computed(() => Math.max(1, Math.ceil(promoTotal.value / promoPerPage.value) || 1))
const promoVisiblePages = computed(() => {
  const total = promoTotalPages.value
  const cur = promoPage.value
  if (total <= 7) return Array.from({ length: total }, (_, i) => i + 1)
  const pages = new Set([1, total, cur])
  if (cur > 1) pages.add(cur - 1)
  if (cur < total) pages.add(cur + 1)
  return Array.from(pages).sort((a, b) => a - b)
})

async function requestClose() {
  if (!saving.value && await confirmDiscardIfDirty()) showModal.value = false
}

function defaultForm() {
  return {
    code:           '',
    description:    '',
    discount_type:  'percentage',
    discount_value: 10,
    min_order:      0,
    currency:       '',
    max_discount_amount: null,
    usage_limit:    100,
    status:         'active',
    valid_from:     new Date().toISOString().slice(0, 10),
    valid_to:       '',
    // Architecture fields. Platform admins default to a Bookboll-fee code only if they
    // can manage those; otherwise a provider-share code.
    recipient:      isPlatformAdmin.value ? (canManagePlatformPromos.value ? 'bookboll' : 'provider') : 'provider',
    creator_role:   isPlatformAdmin.value ? actorRole.value : 'provider',
    owner_user_id:  isProviderScoped.value ? currentOwnerUserId.value : null,
    applicable_to:  'all',
    // Multi-scope (arrays). Empty = "any" on that dimension.
    owner_user_ids: [],   // businesses / providers (platform admins)
    location_ids:   [],   // locations
    listing_ids:    [],   // venue listings
    program_ids:    [],   // membership programs
    // Targeting
    audience:           'all',   // 'all' | 'new' | 'specific'
    target_emails:      [],      // selected customer emails (searchable picker)
    per_customer_limit: 0,       // 0 = unlimited per customer
  }
}

// Provider-plan promocodes: a super-admin-only discount on a business's Bookboll
// Premium upgrade. Always a Bookboll-fee code; booking scope doesn't apply.
const isProviderPlan = computed(() => form.value.applicable_to === 'provider_plan')
const applicableOptions = computed(() => {
  const base = [
    { value: 'all',      label: 'All',              desc: 'Bookings and memberships' },
    { value: 'facility', label: 'Bookings only',    desc: 'Venue bookings — courts, spaces, hourly rentals' },
    { value: 'program',  label: 'Memberships only', desc: 'Membership programs only' },
  ]
  if (isPlatformAdmin.value && canManagePlatformPromos.value)
    base.push({ value: 'provider_plan', label: 'Provider Premium plan', desc: 'Business upgrades to Premium' })
  return base
})
watch(() => form.value.applicable_to, (v) => {
  if (v === 'provider_plan') {
    form.value.recipient = 'bookboll'                 // always a Bookboll-fee discount
    form.value.owner_user_ids = []; form.value.location_ids = []
    form.value.listing_ids = []; form.value.program_ids = []
  }
})

// ── Data loading ──────────────────────────────────────────────────────────────
async function loadOptions() {
  const res = await fetchPromocodeOptions()
  if (!res.success) {
    pushToast(res.message || 'Could not load promocode options.', 'error')
    return
  }
  const d = res.data || {}
  locations.value = d.locations || []
  listings.value  = d.listings || []
  programs.value  = d.programs || []
  customers.value = d.customers || []
  countries.value = d.countries || []
  cities.value    = d.cities || []
  businessOwners.value = d.businesses || []
}

let requestId = 0
async function load(page = promoPage.value) {
  const id = ++requestId
  loadError.value = ''
  loading.value = true
  const res = await fetchPromocodes({
    page,
    records_per_page: promoPerPage.value,
    search: search.value.trim() || undefined,
    status: filterStatus.value || undefined,
    recipient: filterTab.value === 'all' ? undefined : filterTab.value,
    country_ids: filterCountry.value.length ? filterCountry.value : undefined,
    city_ids: filterCity.value.length ? filterCity.value : undefined,
  })
  if (id !== requestId) return
  loading.value = false
  if (!res.success) {
    loadError.value = res.message || 'Could not load promo codes.'
    codes.value = []
    promoTotal.value = 0
    return
  }
  codes.value = res.data?.promocodes || []
  const pagination = res.data?.pagination || {}
  promoTotal.value = Number(pagination.total ?? codes.value.length) || 0
  if (page > promoTotalPages.value) return load(promoTotalPages.value)
  if (pagination.current_page) promoPage.value = Number(pagination.current_page)
}

let searchTimer
onUnmounted(() => clearTimeout(searchTimer))
function scheduleLoad() {
  ++requestId
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    promoPage.value = 1
    load(1)
  }, 300)
}

onMounted(async () => {
  await loadOptions()
  await load(1)
})
watch(() => currentUser.value?.id, async () => {
  await loadOptions()
  promoPage.value = 1
  await load(1)
})
watch(search, () => scheduleLoad())
watch([filterTab, filterStatus, filterCountry, filterCity, promoPerPage], () => {
  clearTimeout(searchTimer)
  promoPage.value = 1
  load(1)
})
function promoGoTo(p) {
  promoPage.value = p
  load(p)
}

// ── Jurisdiction (platform roles see only their countries / assigned venues) ──
const jurisdictionCountryIds = computed(() => {
  if (isSuperAdmin.value) return null
  const assigned = (assignedCountryIds.value || []).filter(Boolean)
  if (assigned.length) return new Set(assigned)
  if (currentCountryId.value) return new Set([currentCountryId.value])
  return new Set()
})
function ownerCountryId(ownerId) {
  return businessOwners.value.find(u => String(u.id) === String(ownerId))?.country_id || null
}
function locationCountryId(locId) {
  const loc = locations.value.find(l => l.id === locId)
  const city = loc && cities.value.find(c => c.id === loc.city_id)
  return city?.country_id || null
}
// The country a code belongs to: its location's country, else its owner's country, else
// null (a global / platform-wide code).
function codeCountryId(c) {
  if (c.location_id) return locationCountryId(c.location_id)
  if (c.owner_user_id) return ownerCountryId(c.owner_user_id)
  return null
}
function codeInJurisdiction(c) {
  if (isSuperAdmin.value) return true
  if (actorRole.value === 'platform_staff' && (assignedLocationIds.value || []).length) {
    const owners = new Set(locations.value.filter(l => assignedLocationIds.value.includes(Number(l.id))).map(l => l.owner_user_id))
    return (c.location_id && assignedLocationIds.value.includes(Number(c.location_id))) ||
           (c.owner_user_id && owners.has(c.owner_user_id)) || !codeCountryId(c)
  }
  const set = jurisdictionCountryIds.value
  if (!set) return true
  const cid = codeCountryId(c)
  return cid ? set.has(cid) : true   // global codes visible to platform admins
}

// ── Computed: locations available to scope a code to ──────────────────────────
// Super admin → all; other platform admins → locations in their jurisdiction;
// providers → their own.
const myLocations = computed(() => {
  if (isSuperAdmin.value) return locations.value
  if (isPlatformAdmin.value) {
    if (actorRole.value === 'platform_staff' && (assignedLocationIds.value || []).length) {
      return locations.value.filter(l => assignedLocationIds.value.includes(Number(l.id)))
    }
    const set = jurisdictionCountryIds.value
    if (!set) return locations.value
    return locations.value.filter(l => set.has(locationCountryId(l.id)))
  }
  if (!currentOwnerUserId.value) return []
  return locations.value.filter(l => l.owner_user_id === currentOwnerUserId.value)
})

// Locations for the currently-selected owner_user_id in the platform-admin form
const scopedLocations = computed(() => {
  if (!isPlatformAdmin.value) return myLocations.value
  if (!form.value.owner_user_id) return myLocations.value
  return myLocations.value.filter(l => l.owner_user_id === form.value.owner_user_id)
})
// Business owners the platform user may scope a code to (jurisdiction-limited).
const scopableOwners = computed(() => {
  if (isSuperAdmin.value) return businessOwners.value
  const set = jurisdictionCountryIds.value
  let list = businessOwners.value
  if (set) list = list.filter(o => set.has(o.country_id) || set.has(String(o.country_id)) || set.has(Number(o.country_id)))
  if (actorRole.value === 'platform_staff' && (assignedLocationIds.value || []).length) {
    const owners = new Set(locations.value.filter(l => assignedLocationIds.value.includes(Number(l.id))).map(l => l.owner_user_id))
    list = businessOwners.value.filter(o => owners.has(o.id) || owners.has(String(o.id)) || owners.has(Number(o.id)))
  }
  return list
})

// ── Multi-scope option lists (each narrows by the selection above it) ──────────
const ownerOptions = computed(() => scopableOwners.value.map(o => ({ value: o.id, label: o.full_name || o.username || 'Provider' })))
// Locations: providers → their own; platform → jurisdiction, narrowed to the picked businesses.
const scopeLocationsList = computed(() => {
  let list = myLocations.value
  if (isPlatformAdmin.value && form.value.owner_user_ids?.length) {
    const set = new Set(form.value.owner_user_ids)
    list = list.filter(l => set.has(l.owner_user_id))
  }
  return list
})
const locationOptions = computed(() => scopeLocationsList.value.map(l => ({ value: l.id, label: l.name })))
// Listings / programs: scoped to the same owner set, narrowed further by picked locations.
function scopeItems(items) {
  let list = items
  if (!isPlatformAdmin.value && currentOwnerUserId.value) list = list.filter(i => i.owner_user_id === currentOwnerUserId.value)
  else if (form.value.owner_user_ids?.length) { const s = new Set(form.value.owner_user_ids); list = list.filter(i => s.has(i.owner_user_id)) }
  if (form.value.location_ids?.length) { const s = new Set(form.value.location_ids); list = list.filter(i => s.has(i.location_id)) }
  return list
}
const listingOptions = computed(() => scopeItems(listings.value).map(l => ({ value: l.id, label: l.name })))
const programOptions = computed(() => scopeItems(programs.value).map(p => ({ value: p.id, label: p.name })))

// Searchable customer picker: matches on name/email, excludes already-picked, capped for perf.
const customerMatches = computed(() => {
  const q = custSearch.value.trim().toLowerCase()
  const chosen = new Set((form.value.target_emails || []).map(e => e.toLowerCase()))
  let list = customers.value.filter(c => c.email && !chosen.has(c.email.toLowerCase()))
  if (q) list = list.filter(c => (c.email || '').toLowerCase().includes(q) || (c.full_name || '').toLowerCase().includes(q))
  return list.slice(0, 8)
})
function addEmail(email) {
  const e = (email || '').trim().toLowerCase()
  if (!e) return
  if (!form.value.target_emails.includes(e)) form.value.target_emails.push(e)
  custSearch.value = ''
  markDirty()
}
function addTypedEmail() {
  const e = custSearch.value.trim().toLowerCase()
  if (/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(e)) addEmail(e)
}
function removeEmail(email) {
  form.value.target_emails = form.value.target_emails.filter(e => e !== email)
  markDirty()
}
function customerNameForEmail(email) {
  const c = customers.value.find(x => (x.email || '').toLowerCase() === (email || '').toLowerCase())
  return c?.full_name || ''
}

// ── Filtering ─────────────────────────────────────────────────────────────────
watch(() => (form.value.owner_user_ids || []).join(','), () => {
  if (!isPlatformAdmin.value) return
  const locOk = new Set(scopeLocationsList.value.map(l => l.id))
  form.value.location_ids = (form.value.location_ids || []).filter(id => locOk.has(id))
  const liOk = new Set(scopeItems(listings.value).map(i => i.id))
  form.value.listing_ids = (form.value.listing_ids || []).filter(id => liOk.has(id))
  const pgOk = new Set(scopeItems(programs.value).map(i => i.id))
  form.value.program_ids = (form.value.program_ids || []).filter(id => pgOk.has(id))
})

// ── Modal helpers ─────────────────────────────────────────────────────────────
function openNew() {
  if (!canManagePromos.value || !requirePremium('promocodes')) return
  custSearch.value = ''
  editing.value   = null
  form.value      = defaultForm()
  formError.value = ''
  triedSave.value = false
  clearDirty()
  showModal.value = true
}
function openEdit(c) {
  custSearch.value = ''
  editing.value   = c
  form.value      = {
    code:          c.code           ?? '',
    description:   c.description    ?? '',
    discount_type: c.discount_type  ?? 'percentage',
    discount_value: c.discount_value ?? 10,
    currency:      c.currency       ?? '',
    max_discount_amount: c.max_discount_amount ?? null,
    min_order:     c.min_order      ?? 0,
    usage_limit:   c.usage_limit    ?? 100,
    status:        c.status         ?? 'active',
    valid_from:    c.valid_from     ?? '',
    valid_to:      c.valid_to       ?? '',
    recipient:     c.recipient      ?? 'bookboll',
    creator_role:  c.creator_role   ?? 'super_admin',
    owner_user_id: c.owner_user_id  ?? null,
    applicable_to: c.applicable_to  ?? 'all',
    // Hydrate arrays; fall back to legacy single columns for pre-migration codes.
    owner_user_ids: (Array.isArray(c.owner_user_ids) && c.owner_user_ids.length) ? [...c.owner_user_ids] : (c.owner_user_id ? [c.owner_user_id] : []),
    location_ids:   (Array.isArray(c.location_ids) && c.location_ids.length) ? [...c.location_ids] : (c.location_id ? [c.location_id] : []),
    listing_ids:    Array.isArray(c.listing_ids) ? [...c.listing_ids] : [],
    program_ids:    Array.isArray(c.program_ids) ? [...c.program_ids] : [],
    audience:           c.audience  ?? 'all',
    target_emails:      Array.isArray(c.target_emails) ? [...c.target_emails] : [],
    per_customer_limit: c.per_customer_limit ?? 0,
  }
  formError.value = ''
  triedSave.value = false
  clearDirty()
  showModal.value = true
}

async function save() {
  if (saving.value) return
  formError.value = ''
  triedSave.value = true
  if (!form.value.code.trim())              { formError.value = 'Code is required.'; return }
  if (!form.value.discount_value || Number(form.value.discount_value) <= 0)
                                            { formError.value = 'Discount value must be greater than 0.'; return }
  if (form.value.discount_type === 'percentage' && Number(form.value.discount_value) > 100)
                                            { formError.value = 'Percentage cannot exceed 100%.'; return }

  if (needsCurrency.value && !form.value.currency) {
    formError.value = 'Choose a currency for fixed amounts and spending limits.'
    return
  }
  if (form.value.valid_from && form.value.valid_to && form.value.valid_to < form.value.valid_from) {
    formError.value = 'Choose an end date on or after the start date.'
    return
  }
  if (form.value.audience === 'specific' && !form.value.target_emails.length) {
    formError.value = 'Select at least one customer or add an email address.'
    return
  }

  // Provider codes discount the price before percentage fees; fixed deposits stay fixed. A Premium-plan code is a
  // Bookboll-fee discount (it reduces what a business pays Bookboll for its subscription).
  const recipient    = form.value.applicable_to === 'provider_plan'
    ? 'bookboll'
    : (isPlatformAdmin.value ? form.value.recipient : 'provider')
  const creator_role = isPlatformAdmin.value ? actorRole.value : 'provider'
  // Creator ownership (legacy single column): providers → their id; platform → the single
  // scoped business if exactly one, else null (a global / multi-business code).
  const owner_user_id = isPlatformAdmin.value
    ? ((form.value.owner_user_ids || []).length === 1 ? form.value.owner_user_ids[0] : null)
    : currentOwnerUserId.value
  // Fee-type capability guard: Bookboll-fee codes need the platform cap, provider-share
  // codes need the provider cap.
  if (recipient === 'bookboll' && !canManagePlatformPromos.value) {
    formError.value = "You don't have permission to create Bookboll-fee codes."; return
  }
  if (recipient === 'provider' && !canManageProviderPromos.value) {
    formError.value = "You don't have permission to create provider-share codes."; return
  }

  const payload = {
    code:           form.value.code.toUpperCase().trim(),
    description:    form.value.description.trim(),
    discount_type:  form.value.discount_type,
    discount_value: Number(form.value.discount_value),
    currency:       form.value.currency || null,
    max_discount_amount: form.value.max_discount_amount ? Number(form.value.max_discount_amount) : null,
    min_order:      Number(form.value.min_order) || 0,
    usage_limit:    Number(form.value.usage_limit) || 0,
    status:         form.value.status,
    valid_from:     form.value.valid_from || null,
    valid_to:       form.value.valid_to   || null,
    recipient,
    creator_role,
    owner_user_id,
    applicable_to:  form.value.applicable_to,
    // Multi-scope arrays (the new source of truth) + legacy singles kept in sync (first id)
    // so existing display / geo-filter / jurisdiction keep working.
    owner_user_ids: isPlatformAdmin.value ? [...(form.value.owner_user_ids || [])] : [],
    location_ids:   [...(form.value.location_ids || [])],
    listing_ids:    [...(form.value.listing_ids || [])],
    program_ids:    [...(form.value.program_ids || [])],
    location_id:    (form.value.location_ids || [])[0] || null,
    audience:       form.value.audience || 'all',
    target_emails:  form.value.audience === 'specific'
      ? [...new Set((form.value.target_emails || []).map(e => String(e).trim().toLowerCase()).filter(Boolean))]
      : [],
    per_customer_limit: Number(form.value.per_customer_limit) || 0,
  }

  saving.value = true
  const res = editing.value
    ? await updatePromocode(editing.value.id, payload)
    : await createPromocode(payload)
  saving.value = false

  if (!res.success) {
    formError.value = firstError(res)
    pushToast('Could not save promocode.', 'error')
    return
  }
  clearDirty()
  logAudit({
    action: editing.value ? AUDIT.UPDATED : AUDIT.CREATED,
    entity_type: 'promocode', entity_id: editing.value?.id || payload.code,
    details: `${editing.value ? 'Updated' : 'Created'} ${recipient === 'bookboll' ? 'Bookboll-fee' : 'provider-share'} promocode ${payload.code} (${payload.discount_type === 'percentage' ? payload.discount_value + '%' : payload.discount_value} off)`,
  })
  pushToast(editing.value ? 'Promocode updated' : 'Promocode created', 'success')
  showModal.value = false
  load()
}

async function remove(id) {
  if (!(await askConfirm({
    title: 'Delete promocode?',
    message: 'This promocode will be permanently removed and can no longer be redeemed.',
    confirmText: 'Delete',
  }))) return
  const codeStr = codes.value.find(c => c.id === id)?.code || id
  const res = await deletePromocode(id)
  if (!res.success) { pushToast(res.message || 'Could not delete promocode.', 'error'); return }
  logAudit({ action: AUDIT.DELETED, entity_type: 'promocode', entity_id: id, details: `Deleted promocode ${codeStr}` })
  pushToast('Promocode deleted', 'success')
  load()
}

async function copy(code) {
  try {
    await navigator.clipboard.writeText(code)
    copied.value = code
    setTimeout(() => { if (copied.value === code) copied.value = null }, 1800)
  } catch {
    pushToast('Clipboard access is blocked. Select the code to copy it manually.', 'error')
  }
}

// ── Usage / redemption tracking drawer ─────────────────────────────────────────
const usageCode = ref(null)
const usageRows = ref([])
const usageLoading = ref(false)
async function openUsage(c) {
  usageCode.value = c; usageRows.value = []; usageLoading.value = true
  const rows = await loadRedemptions(c.id)
  if (usageCode.value?.id !== c.id) return
  usageRows.value = rows
  usageLoading.value = false
}
function closeUsage() { usageCode.value = null }
const usageTotals = computed(() => redemptionTotals(usageRows.value))
function audienceLabel(a) { return AUDIENCE_LABEL[a] || 'Everyone' }
function fmtDateTime(d) { return d ? new Date(d).toLocaleString() : '—' }

// ── Display helpers ───────────────────────────────────────────────────────────
function recipientLabel(r)  {
  return r === 'bookboll' ? 'Bookboll fee' : 'Provider discount'
}
function applicableLabel(a) {
  return { all: 'Bookings & memberships', facility: 'Bookings only', program: 'Memberships only', provider_plan: 'Premium plan' }[a] || a
}
function providerName(ownerId) {
  if (!ownerId) return 'Super Admin (global)'
  const o = businessOwners.value.find(u => String(u.id) === String(ownerId))
  return o ? (o.full_name || o.username || 'Provider') : 'Provider'
}
function locationName(locId) {
  if (!locId) return null
  return locations.value.find(l => String(l.id) === String(locId))?.name || null
}
function listingName(id) { return listings.value.find(l => String(l.id) === String(id))?.name || null }
function programName(id) { return programs.value.find(p => String(p.id) === String(id))?.name || null }
// Compact scope summary for a code card (multi-scope aware, with legacy fallback).
function scopeSummary(c) {
  const out = []
  const owners = (c.owner_user_ids?.length ? c.owner_user_ids : (c.owner_user_id ? [c.owner_user_id] : []))
  const locs = (c.location_ids?.length ? c.location_ids : (c.location_id ? [c.location_id] : []))
  if (owners.length) out.push({ icon: Building2, name: owners.length === 1 ? providerName(owners[0]) : `${owners.length} businesses` })
  if (locs.length) out.push({ icon: MapPin, name: locs.length === 1 ? locationName(locs[0]) || '1 location' : `${locs.length} locations` })
  const listingIds = c.listing_ids || []
  const programIds = c.program_ids || []
  if (listingIds.length) out.push({ icon: CalendarDays, name: listingIds.length === 1 ? listingName(listingIds[0]) || '1 listing' : `${listingIds.length} listings` })
  if (programIds.length) out.push({ icon: GraduationCap, name: programIds.length === 1 ? programName(programIds[0]) || '1 program' : `${programIds.length} programs` })
  return out
}
const statusIcon = { Active: CircleCheck, Inactive: CirclePause, Scheduled: CalendarClock, Expired: Clock, 'Fully used': CircleMinus }
const dateFormat = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
function dateLabel(c) {
  const from = c.valid_from && dateFormat.format(new Date(c.valid_from))
  const to = c.valid_to && dateFormat.format(new Date(c.valid_to))
  if (from && to) return from === to ? from : `${from} – ${to}`
  if (to) return `Until ${to}`
  if (from) return `From ${from}`
  return 'No expiry'
}
function usagePercent(c) {
  if (!c.usage_limit) return 0
  return Math.min(100, Math.round((c.usage_count / c.usage_limit) * 100))
}
</script>

<template>
  <div class="page promo-workspace">
    <MarketingBanner kind="promo" title="Promo codes">
      <template #summary>{{ isPlatformAdmin ? 'Manage Bookboll and provider discounts and track redemptions.' : 'Offer discounts and see how customers use them.' }}</template>
      <template v-if="canManagePromos" #actions>
        <button class="btn btn-primary" @click="openNew"><Plus :size="17" />New promo code<span v-if="!isPremium" class="prem-lock">Premium</span></button>
      </template>
    </MarketingBanner>

    <div class="promo-tools">
      <FilterBar
        v-model:search="search"
        v-model:country="filterCountry"
        v-model:city="filterCity"
        :countries="countries" :cities="cities"
        :extra-count="filterStatus ? 1 : 0"
        search-placeholder="Search codes or descriptions"
        @clear="filterStatus = ''"
      >
        <div class="lf-row">
          <span class="lf-label">Status</span>
          <div class="lf-chips">
            <button v-for="option in ['', 'active', 'inactive']" :key="option" type="button"
              :aria-pressed="filterStatus === option" :class="{ on: filterStatus === option }"
              @click="filterStatus = option">
              {{ option === 'active' ? 'Enabled' : option === 'inactive' ? 'Disabled' : 'All' }}
            </button>
          </div>
        </div>
        <template #actions>
          <div v-if="isPlatformAdmin" class="funding-tabs" role="group" aria-label="Discount funding">
            <button :aria-pressed="filterTab === 'all'" @click="filterTab = 'all'"><Ticket :size="17" />All codes</button>
            <button :aria-pressed="filterTab === 'bookboll'" @click="filterTab = 'bookboll'"><ShieldCheck :size="17" />Bookboll fee</button>
            <button :aria-pressed="filterTab === 'provider'" @click="filterTab = 'provider'"><Store :size="17" />Provider discount</button>
          </div>
        </template>
      </FilterBar>
    </div>

    <div class="voucher-heading">
      <h2 aria-live="polite">{{ loading ? 'Loading…' : promoTotal === 1 ? '1 code' : `${promoTotal.toLocaleString()} codes` }}</h2>
      <span v-if="filterStatus" class="status-filter">{{ filterStatus === 'active' ? 'Enabled' : 'Disabled' }}</span>
      <button v-if="hasFilters" class="reset-search" @click="clearFilters"><X :size="14" />Clear filters</button>
      <details class="funding-guide" v-if="isPlatformAdmin">
        <summary><Info :size="15" />Who funds the discount?<ChevronDown :size="14" /></summary>
        <div>
          <p><ShieldCheck :size="17" /><span><strong>Bookboll fee</strong>Bookboll covers this discount from its commission.</span></p>
          <p><Store :size="17" /><span><strong>Provider discount</strong>The price drops before Bookboll calculates its percentage fee. Fixed deposits stay the same.</span></p>
        </div>
      </details>
    </div>

    <section class="voucher-list" aria-label="Discount codes" :aria-busy="loading">
      <EmptyState v-if="loadError" :icon="AlertCircle" title="Couldn’t load promo codes" :message="loadError" action-label="Try again" @action="load()" compact />
      <div v-else-if="loading" class="voucher-wait"><RefreshCw :size="17" />Loading codes…</div>
      <EmptyState v-else-if="!codes.length && hasFilters" :icon="Search"
        title="No matching promo codes" message="Try another search or change your filters."
        action-label="Clear filters" @action="clearFilters" compact />
      <EmptyState v-else-if="!codes.length" :icon="TicketPercent"
        title="No promo codes yet" :message="canManagePromos ? 'Offer your first discount to customers.' : 'Your discounts will appear here.'"
        :action-label="canManagePromos ? 'New promo code' : ''" @action="openNew" />
      <template v-else>
        <article v-for="c in codes" :key="c.id" class="voucher" :data-funding="c.recipient" :aria-label="c.code">
          <div class="voucher-stub">
            <span><ShieldCheck v-if="c.recipient === 'bookboll'" :size="16" /><Store v-else :size="16" />{{ recipientLabel(c.recipient) }}</span>
            <strong>{{ promoValue(c) }} <small>off</small></strong>
            <i aria-hidden="true"></i>
          </div>
          <div class="voucher-info">
            <div class="voucher-head">
              <h3>
                <button type="button" class="voucher-copy" :aria-label="`Copy code ${c.code}`" @click="copy(c.code)" title="Copy code">
                  <bdi>{{ c.code }}</bdi>
                  <Check v-if="copied === c.code" :size="16" class="copy-check" />
                  <Copy v-else :size="16" />
                </button>
              </h3>
              <span v-if="copied === c.code" role="status" class="copy-check">Copied</span>
              <span class="voucher-status" :data-status="promoStatus(c)"><component :is="statusIcon[promoStatus(c)]" :size="14" />{{ promoStatus(c) }}</span>
            </div>
            <p v-if="c.description">{{ c.description }}</p>
            <div class="voucher-scope">
              <span><Ticket :size="15" />{{ applicableLabel(c.applicable_to) }}</span>
              <span><Users :size="15" />{{ audienceLabel(c.audience) }}</span>
              <span v-for="(scope, i) in scopeSummary(c)" :key="i"><component :is="scope.icon" :size="15" />{{ scope.name }}</span>
            </div>
          </div>

          <div class="voucher-terms">
            <div class="voucher-uses">
              <BarChart3 :size="16" />
              <strong>{{ c.usage_count || 0 }}{{ c.usage_limit ? ` of ${c.usage_limit}` : '' }}</strong>
              {{ !c.usage_limit && c.usage_count === 1 ? 'redemption' : 'redemptions' }}
            </div>
            <div class="usage-track" v-if="c.usage_limit"><i :style="{width: usagePercent(c) + '%'}"></i></div>
            <span><CalendarRange :size="15" />{{ dateLabel(c) }}</span>
            <span v-if="c.min_order"><ShoppingBag :size="15" />Min. order {{ promoAmount(c.min_order, c.currency) }}</span>
            <span v-if="c.max_discount_amount"><Tag :size="15" />Max. discount {{ promoAmount(c.max_discount_amount, c.currency) }}</span>
          </div>

          <div class="voucher-actions">
            <button class="usage-link" @click="openUsage(c)" title="View redemptions"><BarChart3 :size="16" />Usage</button>
            <button v-if="canManageCode(c)" @click="openEdit(c)"><Pencil :size="15" />Edit</button>
            <button v-if="canManageCode(c)" class="voucher-remove" :aria-label="`Delete code ${c.code}`" title="Delete code" @click="remove(c.id)"><Trash2 :size="16" /></button>
            <span v-else>View only</span>
          </div>
        </article>
      </template>
    </section>

    <PaginationBar
      v-if="!loading && promoTotal > 10"
      :page="promoPage" :perPage="promoPerPage" :totalPages="promoTotalPages"
      :total="promoTotal" :visiblePages="promoVisiblePages"
      @update:perPage="promoPerPage = $event"
      @goTo="promoGoTo"
    />

    <!-- ── Modal ────────────────────────────────────────────────────────────── -->
    <teleport to="body">
    <div v-if="showModal" class="bb-drawer-backdrop" style="z-index:3000" @click.self="requestClose">
      <div class="bb-drawer promo-editor" v-dialog="requestClose" @input="markDirty" @change="markDirty">
        <div class="bb-drawer-header">
          <span class="editor-icon"><TicketPercent :size="24" /></span>
          <div>
            <div class="bb-drawer-title">{{ editing ? 'Edit promo code' : 'New promo code' }}</div>
            <div class="bb-drawer-subtitle">Set a discount and choose who can redeem it.</div>
          </div>
          <button class="bb-drawer-close" @click="requestClose" aria-label="Close"><X :size="18" /></button>
        </div>

        <div class="bb-drawer-body">

          <!-- ── Basic ─────────────────────────────────────────────────── -->
          <div class="offer-preview" :class="{ funded: form.recipient === 'provider' }">
            <strong>{{ promoValue(form) }} off</strong>
            <span>{{ form.code.trim().toUpperCase() || 'Your code' }}</span>
            <small>{{ recipientLabel(form.recipient) }}</small>
          </div>
          <h3 class="form-section-label"><Ticket :size="18" />Code details</h3>
          <div class="grid grid-2">
            <div class="form-group">
              <label for="promo-code" class="form-label">Code <span class="req">*</span></label>
              <input id="promo-code" v-model="form.code" maxlength="50" required class="code-input" :class="{ 'input-invalid': triedSave && !form.code.trim() }" placeholder="e.g. SUMMER20" />
              <div v-if="triedSave && !form.code.trim()" class="field-error-text"><AlertCircle :size="12" />Code is required</div>
              <div class="form-hint">Codes save in uppercase.</div>
            </div>
            <div class="form-group">
              <label for="promo-status" class="form-label">Status</label>
              <select id="promo-status" v-model="form.status">
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label for="promo-description" class="form-label">Description</label>
            <input id="promo-description" v-model="form.description" maxlength="500" placeholder="Internal note for your team" />
          </div>

          <!-- ── Discount ───────────────────────────────────────────────── -->
          <h3 class="form-section-label"><Tag :size="18" />Discount</h3>
          <div class="grid grid-3">
            <div class="form-group">
              <label for="promo-discount_type" class="form-label">Type</label>
              <select id="promo-discount_type" v-model="form.discount_type">
                <option value="percentage">Percentage (%)</option>
                <option value="fixed">Fixed amount</option>
              </select>
            </div>
            <div class="form-group">
              <label for="promo-discount_value" class="form-label">Value <span class="req">*</span></label>
              <input id="promo-discount_value" type="number" required v-model="form.discount_value" :class="{ 'input-invalid': triedSave && (!form.discount_value || Number(form.discount_value) <= 0) }" min="0.01" :max="form.discount_type === 'percentage' ? 100 : undefined" step="0.01" />
              <div v-if="triedSave && (!form.discount_value || Number(form.discount_value) <= 0)" class="field-error-text"><AlertCircle :size="12" />Enter a value greater than 0</div>
            </div>
            <div class="form-group">
              <label for="promo-min_order" class="form-label">Minimum order</label>
              <input id="promo-min_order" type="number" v-model="form.min_order" min="0" step="0.01" placeholder="0 = no minimum" />
            </div>
          </div>

          <!-- ── Usage & Validity ───────────────────────────────────────── -->
          <div class="grid grid-3">
            <div class="form-group">
              <label for="promo-currency" class="form-label">Currency <span v-if="needsCurrency" class="req">*</span></label>
              <select id="promo-currency" v-model="form.currency" :required="needsCurrency" :class="{ 'input-invalid': triedSave && needsCurrency && !form.currency }">
                <option value="">Choose currency</option>
                <option v-for="currency in ['QAR','AUD','AED','USD','GBP','EUR','PKR','JPY','KWD','BHD','OMR']" :key="currency" :value="currency">{{ currency }}</option>
              </select>
            </div>
            <div class="form-group">
              <label for="promo-max_discount_amount" class="form-label">Maximum discount</label>
              <input id="promo-max_discount_amount" type="number" v-model="form.max_discount_amount" min="0" step="0.01" placeholder="No maximum">
            </div>
          </div>
          <h3 class="form-section-label"><CalendarDays :size="18" />Usage and dates</h3>
          <div class="grid grid-3">
            <div class="form-group">
              <label for="promo-usage_limit" class="form-label">Total uses</label>
              <input id="promo-usage_limit" type="number" v-model="form.usage_limit" min="0" placeholder="0 = unlimited" /><div class="form-hint">0 allows unlimited uses.</div>
            </div>
            <div class="form-group">
              <label for="promo-valid_from" class="form-label">Start date</label>
              <input id="promo-valid_from" type="date" v-model="form.valid_from" />
            </div>
            <div class="form-group">
              <label for="promo-valid_to" class="form-label">End date</label>
              <input id="promo-valid_to" type="date" v-model="form.valid_to" :min="form.valid_from || undefined" />
            </div>
          </div>

          <!-- ── Recipient & Scope ──────────────────────────────────────── -->
          <h3 class="form-section-label"><SlidersHorizontal :size="18" />Discount rules</h3>

          <!-- Recipient selector — platform admins; each option needs the matching cap.
               Premium-plan codes are always Bookboll-fee, so the picker is hidden for them. -->
          <div v-if="isPlatformAdmin && !isProviderPlan" class="recipient-picker">
            <button
              v-if="canManagePlatformPromos"
              class="recipient-btn"
              :class="{ active: form.recipient === 'bookboll' }"
              :aria-pressed="form.recipient === 'bookboll'"
              @click="form.recipient = 'bookboll'; markDirty()"
              type="button"
            >
              <div class="rb-icon bookboll"><ShieldCheck :size="18" /></div>
              <div class="rb-text">
                <div class="rb-title">Bookboll fee</div>
                <div class="rb-desc">Bookboll covers the discount from its commission.</div>
              </div>
              <div class="rb-check"><Check :size="14" /></div>
            </button>
            <button
              v-if="canManageProviderPromos"
              class="recipient-btn"
              :class="{ active: form.recipient === 'provider' }"
              :aria-pressed="form.recipient === 'provider'"
              @click="form.recipient = 'provider'; markDirty()"
              type="button"
            >
              <div class="rb-icon provider"><Store :size="18" /></div>
              <div class="rb-text">
                <div class="rb-title">Provider discount</div>
                <div class="rb-desc">Discount the booking price first, then calculate Bookboll's percentage. Fixed deposits stay fixed.</div>
              </div>
              <div class="rb-check"><Check :size="14" /></div>
            </button>
          </div>

          <!-- Provider role: show read-only label -->
          <div v-else-if="!isProviderPlan" class="recipient-note">
            <Store :size="14" />
            Your code reduces the booking price first. Bookboll's percentage fee uses that discounted price. Fixed deposits stay the same. The discount cannot exceed the remaining venue share.
          </div>

          <!-- Applies to -->
          <div class="form-group" style="margin-top:14px">
            <label class="form-label">Applicable To</label>
            <div class="applicable-picker">
              <label class="ap-option" v-for="opt in applicableOptions" :key="opt.value">
                <input type="radio" name="promo-scope" v-model="form.applicable_to" :value="opt.value" />
                <div class="ap-label">
                  <span class="ap-title">{{ opt.label }}</span>
                  <span class="ap-desc">{{ opt.desc }}</span>
                </div>
              </label>
            </div>
            <div v-if="isProviderPlan" class="recipient-note" style="margin-top:10px">
              <Store :size="14" />
              This discount applies to Bookboll Premium upgrades.
            </div>
          </div>

          <!-- ── Targeting ─────────────────────────────────────────────── -->
          <h3 class="form-section-label"><Target :size="18" />Audience</h3>
          <div class="form-group">
            <label class="form-label">Who can use this code</label>
            <div class="applicable-picker">
              <label class="ap-option" v-for="opt in [
                { value:'all',      label:'Everyone',           desc:'Any customer can redeem' },
                { value:'new',      label:'New customers',      desc:'First-time customers only' },
                { value:'specific', label:'Specific customers', desc:'Only the emails you list' },
              ]" :key="opt.value">
                <input type="radio" name="promo-audience" v-model="form.audience" :value="opt.value" />
                <div class="ap-label">
                  <span class="ap-title">{{ opt.label }}</span>
                  <span class="ap-desc">{{ opt.desc }}</span>
                </div>
              </label>
            </div>
          </div>
          <div v-if="form.audience === 'specific'" class="form-group">
            <label for="promo-customers" class="form-label">Allowed customers</label>
            <div class="cust-picker">
              <!-- selected chips -->
              <div v-if="form.target_emails.length" class="cust-chips">
                <span v-for="em in form.target_emails" :key="em" class="cust-chip">
                  <span class="cust-chip-txt">{{ customerNameForEmail(em) || em }}<em v-if="customerNameForEmail(em)"> · {{ em }}</em></span>
                  <button type="button" @click="removeEmail(em)" :aria-label="`Remove ${em}`"><X :size="12" /></button>
                </span>
              </div>
              <!-- search box -->
              <div class="cust-search">
                <Search :size="14" />
                <input id="promo-customers" v-model="custSearch" placeholder="Search customers by name or email…" @keydown.enter.prevent="addTypedEmail" />
              </div>
              <!-- matches dropdown -->
              <div v-if="custSearch.trim()" class="cust-matches">
                <button v-for="c in customerMatches" :key="c.id" type="button" class="cust-match" @click="addEmail(c.email)">
                  <span class="cust-match-name">{{ c.full_name || c.email }}</span>
                  <span class="cust-match-email">{{ c.email }}</span>
                </button>
                <div v-if="!customerMatches.length" class="cust-none">
                  No customer found. <button type="button" v-if="/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(custSearch.trim())" class="cust-add-raw" @click="addTypedEmail">Add “{{ custSearch.trim().toLowerCase() }}”</button>
                </div>
              </div>
            </div>
            <div class="form-hint">Search &amp; pick customers, or type an email and press Enter. Matched against the email on their booking / membership.</div>
          </div>
          <div class="grid grid-2">
            <div class="form-group">
              <label for="promo-per_customer_limit" class="form-label">Max uses per customer <span class="form-opt">optional</span></label>
              <input id="promo-per_customer_limit" type="number" v-model="form.per_customer_limit" min="0" placeholder="0 = unlimited" />
            </div>
          </div>

          <!-- Scope — each dropdown is multi-select; leave empty for "any". Each narrows the next.
               (Hidden for Premium-plan codes, which target the subscription, not venues.) -->
          <template v-if="!isProviderPlan">
          <h3 class="form-section-label"><MapPin :size="18" />Where it applies</h3>
          <p class="form-hint">Leave these fields empty to include all available locations and listings.</p>
          <div class="grid grid-2">
            <div v-if="isPlatformAdmin" class="form-group">
              <label class="form-label">Businesses</label>
              <MultiSelect v-model="form.owner_user_ids" @update:model-value="markDirty" :options="ownerOptions" placeholder="All businesses" />
              <div class="form-hint">Redeemable only at the selected businesses.</div>
            </div>
            <div class="form-group">
              <label class="form-label">Locations</label>
              <MultiSelect v-model="form.location_ids" @update:model-value="markDirty" :options="locationOptions" placeholder="Any location" />
              <div class="form-hint">Limit to specific venues/locations.</div>
            </div>
            <div class="form-group">
              <label class="form-label">Listings</label>
              <MultiSelect v-model="form.listing_ids" @update:model-value="markDirty" :options="listingOptions" placeholder="All listings" />
              <div class="form-hint">Limit to specific court/venue listings.</div>
            </div>
            <div class="form-group">
              <label class="form-label">Membership programs</label>
              <MultiSelect v-model="form.program_ids" @update:model-value="markDirty" :options="programOptions" placeholder="All programs" />
              <div class="form-hint">Limit to specific membership programs.</div>
            </div>
          </div>
          </template>

        </div>

        <div v-if="formError" role="alert" class="form-error">
          <AlertCircle :size="15" />{{ formError }}
        </div>
        <div class="bb-drawer-footer">
          <button class="btn btn-secondary" @click="requestClose">Cancel</button>
          <button class="btn btn-primary" :disabled="saving" @click="save">
            {{ saving ? 'Saving…' : editing ? 'Save changes' : 'Create promo code' }}
          </button>
        </div>
      </div>
    </div>
    </teleport>

    <!-- ── Usage / redemptions drawer ─────────────────────────────────────── -->
    <Teleport to="body">
    <div v-if="usageCode" class="modal-backdrop promo-usage" @click.self="closeUsage">
      <div class="modal modal-lg" v-dialog="closeUsage">
        <div class="modal-header">
          <h2 class="modal-title"><BarChart3 :size="19" />Usage for {{ usageCode.code }}</h2>
          <button class="btn-icon" @click="closeUsage" aria-label="Close"><X :size="18" /></button>
        </div>
        <div class="modal-body">
          <div class="usage-stats">
            <div class="usage-stat"><strong>{{ usageCode.usage_count || 0 }}<span v-if="usageCode.usage_limit"> / {{ usageCode.usage_limit }}</span></strong>Redemptions</div>
            <div class="usage-stat"><strong>{{ usageCode.recipient === 'bookboll' ? 'Bookboll' : 'Provider' }}</strong>Funded by</div>
            <div class="usage-stat"><strong><span v-for="row in usageTotals" :key="row.currency">{{ promoAmount(row.discounts, row.currency) }}</span>{{ usageTotals.length ? '' : '—' }}</strong>Discounts</div>
            <div class="usage-stat"><strong><span v-for="row in usageTotals" :key="row.currency">{{ promoAmount(row.orders, row.currency) }}</span>{{ usageTotals.length ? '' : '—' }}</strong>Order value</div>
          </div>

          <div v-if="usageLoading" class="muted" style="padding:18px;text-align:center">Loading…</div>
          <div v-else-if="!usageRows.length" class="muted" style="padding:18px;text-align:center">No redemption details available.</div>
          <div v-else class="table-wrap">
            <table class="usage-table">
              <thead><tr><th>When</th><th>Customer</th><th>Type</th><th style="text-align:right">Order</th><th style="text-align:right">Discount</th></tr></thead>
              <tbody>
                <tr v-for="r in usageRows" :key="r.id">
                  <td>{{ fmtDateTime(r.redeemed_at) }}</td>
                  <td>{{ r.customer_name || r.customer_email || '—' }}</td>
                  <td><span class="source-chip" :class="r.source_type === 'subscription' ? 'sub' : 'booking'">{{ r.source_type === 'subscription' ? 'Membership' : 'Booking' }}</span></td>
                  <td style="text-align:right">{{ promoAmount(r.order_amount, r.currency) }}</td>
                  <td style="text-align:right;font-weight:700;color: var(--positive-ink)">− {{ promoAmount(r.discount_amount, r.currency) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" @click="closeUsage">Close</button>
        </div>
      </div>
    </div>
    </Teleport>
  </div>
</template>

<style scoped>
.promo-workspace { container: promo / inline-size; }
.promo-tools :deep(.lf-shell) { margin-bottom: 0; }
.promo-tools :deep(.lf-search-wrap) { min-width: 0; flex: 1 1 0; }
.promo-tools :deep(.lf-search) { min-width: 0; }
.promo-tools :deep(.lf-search input) { height: 42px; }
.promo-tools :deep(.lf-spacer) { display: none; }
.promo-tools :deep(.lf-toggle) { flex: none; min-height: 42px; }
.promo-tools :deep(.lf-selects) { grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr)); }
.funding-tabs {
  order: -1; display: flex; align-items: stretch; background: var(--surface); color: var(--text-muted);
  padding: 4px; border: 1px solid var(--border); border-radius: 12px; gap: 3px; margin-inline-end: clamp(0px, 8cqi - 65px, 58px);
}
.funding-tabs button {
  display: flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 14px;
  font-size: 13px; font-weight: 600; border-radius: 8px; color: var(--text-secondary); line-height: 1.25;
}
.funding-tabs button:hover { background: var(--surface-hover); }
.funding-tabs [aria-pressed=true] { color: var(--purple-ink); background: var(--purple-bg); }
.funding-tabs [aria-pressed=true]:last-child { color: var(--positive-ink); background: var(--positive-bg); }
.voucher-heading { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin-block: 20px 12px; font-size: 13px; }
.voucher-heading h2 { font-size: 16px; font-weight: 660; color: var(--text); }
.status-filter { color: var(--text-muted); }
.reset-search, .funding-guide summary {
  display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--text-secondary);
  cursor: pointer; min-height: 32px; list-style: none; font-weight: 500;
}
.reset-search { color: var(--primary-ink); }
.funding-guide { margin-inline-start: auto; }
.funding-guide[open] { flex: 1 1 100%; }
.funding-guide summary { width: fit-content; margin-inline-start: auto; }
.funding-guide summary:hover, .funding-guide[open] summary { color: var(--purple-ink); }
.funding-guide summary::-webkit-details-marker { display: none; }
.funding-guide[open] summary svg:last-child { transform: rotate(180deg); }
.funding-guide > div { display: flex; flex-wrap: wrap; gap: 16px; margin-block-start: 8px; padding: 18px; border: 1px solid var(--border); background: var(--surface); border-radius: 12px; }
.funding-guide p { flex: 1 1 280px; display: flex; gap: 10px; color: var(--text-secondary); line-height: 1.5; margin: 0; }
.funding-guide p svg { flex: none; margin-block-start: 2px; color: var(--purple-ink); }
.funding-guide p:last-child svg { color: var(--positive-ink); }
.funding-guide strong { display: block; color: var(--text); }

.voucher-list { display: grid; grid-template-columns: minmax(0,1fr); gap: 14px; }
.voucher-list :deep(.empty-state), .voucher-wait { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; }
.voucher-wait { display: flex; gap: 10px; padding: 52px 12px; align-items: center; justify-content: center; color: var(--text-muted); font-size: 14px; }
.voucher {
  --stub-bg: #eeeaff; --stub-color: #5139ac; --stub-rule: #c4b9f6;
  display: grid; grid-template-columns: clamp(170px, 18cqi, 230px) minmax(0, 1fr) minmax(204px, 22%) auto;
  align-items: center; gap: 0 clamp(16px, 2cqi, 32px);
  background: var(--surface); border: 1px solid var(--border); border-radius: 16px;
  padding-inline-end: clamp(16px, 2cqi, 32px); overflow: hidden; overflow-wrap: anywhere;
  font-size: 13px; line-height: 1.5; box-shadow: var(--shadow-sm);
}
.voucher[data-funding=provider] { --stub-bg: #dff6ed; --stub-color: #086751; --stub-rule: #9ddac8; }
html.adm-dark .voucher { --stub-bg: #302950; --stub-color: #d0c5ff; --stub-rule: #6b5da3; }
html.adm-dark .voucher[data-funding=provider] { --stub-bg: #123c3b; --stub-color: #8fe8d1; --stub-rule: #317568; }
.voucher svg { flex: none; }
.voucher-stub {
  position: relative; display: flex; flex-direction: column; align-items: center; justify-content: center;
  align-self: stretch; gap: 10px; padding: 22px 14px; min-height: 150px;
  background: var(--stub-bg); color: var(--stub-color); text-align: center;
  border-inline-end: 2px dashed var(--stub-rule);
}
.voucher-stub::before, .voucher-stub::after {
  content: ""; width: 20px; height: 20px; border-radius: 50%; background: var(--bg);
  border: 1px solid var(--border); position: absolute; inset-inline-end: -11px;
}
.voucher-stub::before { top: -11px; }
.voucher-stub::after { bottom: -11px; }
.voucher-stub span { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; }
.voucher-stub strong { font-size: clamp(26px, 2.6cqi, 34px); font-weight: 760; line-height: 1.14; letter-spacing: -.04em; }
.voucher-stub small { font-size: .66em; letter-spacing: -.02em; }
.voucher-stub i {
  width: 92px; height: 16px; margin-block-start: 4px; opacity: .47;
  background: repeating-linear-gradient(90deg,currentColor 0 2px,transparent 2px 5px,currentColor 5px 6px,transparent 6px 8px,currentColor 8px 12px,transparent 12px 15px,currentColor 15px 16px,transparent 16px 18px,currentColor 18px 20px,transparent 20px 22px);
}
.voucher-info { min-width: 0; padding-block: 22px; }
.voucher-head { display: flex; flex-wrap: wrap; align-items: center; gap: 7px 13px; }
.voucher-head h3 { min-width: 0; max-width: 100%; }
.voucher-copy { display: flex; align-items: center; gap: 9px; min-height: 36px; font-size: 20px; font-weight: 700; letter-spacing: -.018em; line-height: 1.2; color: var(--text); text-align: start; }
.voucher-copy bdi { user-select: text; }
.voucher-copy svg { color: var(--text-muted); }
.voucher-copy:hover, .voucher-copy:hover svg { color: var(--primary-ink); }
.copy-check, .voucher-copy .copy-check { color: var(--positive-ink); }
.voucher-status { display: inline-flex; align-items: center; gap: 5px; border-radius: 99px; font-size: 12px; font-weight: 600; padding: 3px 9px; background: var(--bg-subtle); color: var(--text-secondary); }
.voucher-status[data-status=Active] { background: var(--positive-bg); color: var(--positive-ink); }
.voucher-status[data-status=Scheduled] { background: var(--info-bg); color: var(--info-ink); }
.voucher-status[data-status=Expired], .voucher-status[data-status="Fully used"] { background: var(--warning-bg); color: var(--warning-ink); }
.voucher-info p { margin: 1px 0 0; color: var(--text-secondary); font-size: 14px; }
.voucher-scope { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-block-start: 12px; font-size: 12.5px; color: var(--text-secondary); }
.voucher-scope span, .voucher-terms span, .voucher-uses { display: flex; align-items: center; gap: 7px; min-width: 0; }
.voucher-scope svg { color: var(--stub-color); }
.voucher-terms { display: grid; gap: 8px; color: var(--text-secondary); border-inline-start: 1px solid var(--border); padding-inline-start: clamp(16px, 2cqi, 32px); margin-block: 20px; }
.voucher-terms svg { color: var(--text-muted); }
.voucher-uses { flex-wrap: wrap; }
.voucher-uses strong { color: var(--text); font-variant-numeric: tabular-nums; font-size: 15px; }
.usage-track { height: 5px; background: var(--border); border-radius: 5px; }
.usage-track i { display: block; height: 100%; border-radius: inherit; background: var(--stub-color); }
.voucher-actions { display: flex; gap: 7px; align-items: center; flex-wrap: wrap; color: var(--text-muted); }
.voucher-actions button { display: flex; align-items: center; justify-content: center; gap: 7px; font-size: 13px; font-weight: 600; padding-inline: 12px; min-height: 38px; color: var(--text-secondary); border: 1px solid var(--border); border-radius: 9px; }
.voucher-actions button:hover { border-color: var(--border-strong); color: var(--text); background: var(--surface-hover); }
.voucher-actions .usage-link { background: var(--primary-soft); color: var(--primary-ink); border-color: transparent; }
.voucher-actions .usage-link:hover { border-color: var(--primary-border); background: var(--primary-soft); color: var(--primary-ink); }
.voucher-actions .voucher-remove { padding-inline: 9px; border-color: transparent; color: var(--text-muted); }
.voucher-actions .voucher-remove:hover { border-color: var(--danger-border); color: var(--danger-ink); background: var(--danger-bg); }

@container promo (max-width: 980px) {
  .voucher { grid-template-columns: 170px minmax(0,1fr) 220px; }
  .voucher-stub { grid-row: span 2; }
  .voucher-actions { grid-column: 2 / -1; padding-block: 12px; border-top: 1px solid var(--border); }
  .voucher-info { padding-block: 15px; }
  .voucher-terms { margin-block: 14px; }
}
@container promo (max-width: 860px) {
  .funding-tabs { width: 100%; margin: 0; }
  .funding-tabs button { flex: auto; padding-inline: 8px; }
}
@container promo (max-width: 710px) {
  .voucher { grid-template-columns: 170px minmax(0, 1fr); }
  .voucher-stub { grid-row: span 3; }
  .voucher-terms { padding: 0 0 14px; margin: 0; border: none; gap: 5px; }
}
@container promo (max-width: 520px) {
  .voucher-heading { margin-block: 10px; gap: 6px; }
  .voucher-heading h2 { font-size: 14px; }
  .funding-guide summary, .reset-search { font-size: 12px; min-height: 36px; }
  .funding-tabs button { padding: 6px 2px; gap: 4px; font-size: 12px; flex-direction: column; }
  .promo-tools :deep(.lf-search input) { padding-inline-end: 5px; text-overflow: ellipsis; }
  .promo-tools :deep(.lf-toggle) { padding-inline: 10px; }
  .promo-tools :deep(.lf-toggle-chev) { display: none; }
  .voucher { grid-template-columns: minmax(0, 1fr); padding: 0; }
  .voucher-stub { grid-row: auto; min-height: 0; flex-direction: row-reverse; justify-content: space-between; padding: 18px; border-inline-end: 0; border-block-end: 2px dashed var(--stub-rule); }
  .voucher-stub::before, .voucher-stub::after { top: auto; bottom: -11px; }
  .voucher-stub::before { inset-inline-start: -11px; }
  .voucher-stub strong { text-align: start; }
  .voucher-stub span { text-align: end; }
  .voucher-stub i { display: none; }
  .voucher-info, .voucher-terms { padding-inline: 18px; }
  .voucher-actions { margin-inline: 18px; grid-column: auto; }
  .voucher-actions button { min-height: 42px; padding-inline: 10px; }
  .voucher-actions .voucher-remove { margin-inline-start: auto; }
}

/* Usage and editing */
.promo-usage { z-index: 3000; }
.promo-usage .modal-lg { max-width: 800px; }
.promo-usage .modal-title { display: flex; align-items: center; gap: 10px; overflow-wrap: anywhere; }
.promo-usage .modal-title svg { color: var(--purple-ink); flex: none; }
.usage-stats { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: 12px; margin-bottom: 18px; }
.usage-stat { display: flex; flex-direction: column-reverse; justify-content: flex-end; gap: 5px; padding: 12px; background: var(--bg-subtle); border-radius: 10px; font-size: 12px; color: var(--text-muted); overflow-wrap: anywhere; }
.usage-stat strong { color: var(--text); font-size: 16px; }
.usage-stat strong span:only-of-type { display: inline; }
.usage-stat strong span { display: block; }
.usage-stat:nth-child(3) strong { color: var(--positive-ink); }
.promo-usage .table-wrap { overflow-x: auto; }
.usage-table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 550px; }
.usage-table th, .usage-table td { text-align: start; border-bottom: 1px solid var(--border); padding: 12px 10px; white-space: normal; overflow-wrap: anywhere; }
.usage-table th { text-transform: none; letter-spacing: 0; }
.source-chip { font-size: 12px; color: var(--primary-ink); }
.source-chip.sub { color: var(--positive-ink); }
.promo-editor { max-width: 810px; }
.promo-editor .bb-drawer-header { align-items: center; gap: 12px; }
.promo-editor .bb-drawer-close { margin-inline-start: auto; }
.editor-icon { display: grid; place-items: center; flex: none; width: 42px; height: 42px; background: var(--purple-bg); color: var(--purple-ink); border-radius: 12px; }
.promo-editor .bb-drawer-body { background: var(--surface); }
.promo-editor .grid { gap: 0 16px; }
.promo-editor .form-group { min-width: 0; }
.promo-editor button:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 2px; }
.offer-preview { display: flex; gap: 16px; align-items: center; padding: 15px 18px; background: var(--purple-bg); color: var(--purple-ink); border-radius: 12px; font-size: 15px; overflow-wrap: anywhere; }
.offer-preview.funded { background: var(--positive-bg); color: var(--positive-ink); }
.offer-preview strong { font-size: 20px; letter-spacing: -.03em; padding-inline-end: 16px; border-inline-end: 1px dashed currentColor; }
.offer-preview span { color: var(--text); font-weight: 600; }
.offer-preview small { margin-inline-start: auto; font-weight: 500; }
.form-section-label { font-size: 16px; font-weight: 650; color: var(--text); display: flex; gap: 9px; align-items: center; padding-block: 16px; border-block-start: 1px solid var(--border); margin-block-start: 6px; }
.form-section-label svg { color: var(--purple-ink); }
.offer-preview + .form-section-label { border: none; }
.form-section-label + p.form-hint { margin: -8px 0 14px; }
@media (max-width: 700px) {
  .usage-stats { grid-template-columns: repeat(2,minmax(0,1fr)); }
  .usage-stat { padding: 9px; }
  .usage-stat strong { font-size: 14px; }
  .offer-preview { gap: 10px; }
  .offer-preview small { display: none; }
  .promo-editor .ap-option { min-width: 100%; }
  .promo-editor .bb-drawer-footer { flex-wrap: wrap; }
  .promo-editor .bb-drawer-footer > .btn { flex: auto; }
}
.req { color: var(--danger-ink, #ef4444); }
.form-opt { font-size: 11px; font-weight: 400; color: var(--text-muted); margin-left: 4px; }
.form-hint { font-size: 11.5px; color: var(--text-muted); margin-top: 4px; }
.form-error {
  display: flex; align-items: center; gap: 7px;
  padding: 10px 13px; background: var(--danger-bg, #fef2f2); border: 1px solid var(--danger-border, #fecaca);
  border-radius: 8px; font-size: 13px; color: var(--danger-ink, #dc2626); margin: 8px 12px;
}

/* Recipient picker */
.recipient-picker { display: flex; flex-direction: column; gap: 8px; }
.recipient-btn {
  display: flex; align-items: center; gap: 12px;
  padding: 12px 14px; border-radius: 10px;
  border: 1.5px solid var(--border); background: var(--bg);
  cursor: pointer; text-align: left; transition: all .15s; width: 100%;
}
.recipient-btn:hover  { border-color: #94a3b8; background: var(--surface-hover, #f8fafc); }
.recipient-btn.active { border-color: var(--primary); background: var(--info-bg, #f0f9ff); }
.rb-icon {
  width: 36px; height: 36px; border-radius: 8px;
  display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.rb-icon.bookboll { background: var(--purple-bg, #ede9fe); color: var(--purple-ink, #4f46e5); }
.rb-icon.provider  { background: var(--positive-bg, #d1fae5); color: var(--positive-ink, #059669); }
.rb-text { flex: 1; }
.rb-title { font-size: 13.5px; font-weight: 600; color: var(--text); }
.rb-desc  { font-size: 12px; color: var(--text-muted); margin-top: 2px; line-height: 1.4; }
.rb-check {
  width: 20px; height: 20px; border-radius: 50%;
  border: 1.5px solid var(--border); background: var(--surface, #ffffff);
  display: flex; align-items: center; justify-content: center;
  color: transparent; flex-shrink: 0;
}
.recipient-btn.active .rb-check {
  background: var(--primary); border-color: var(--primary); color: #fff;
}

/* Provider note */
.recipient-note {
  display: flex; align-items: flex-start; gap: 8px;
  padding: 11px 14px; background: var(--positive-bg, #f0fdf4); border: 1px solid var(--positive-border, #bbf7d0);
  border-radius: 9px; font-size: 13px; color: var(--positive-ink, #166534);
}
.recipient-note svg { color: var(--positive-ink, #16a34a); flex-shrink: 0; margin-top: 1px; }

/* Applicable picker */
.applicable-picker { display: flex; gap: 8px; flex-wrap: wrap; }
.ap-option {
  display: flex; align-items: flex-start; gap: 8px;
  padding: 10px 13px; border-radius: 9px;
  border: 1.5px solid var(--border); background: var(--bg);
  cursor: pointer; flex: 1; min-width: 130px;
  transition: border-color .12s, background .12s;
}
.ap-option:has(input:checked) { border-color: var(--primary); background: var(--info-bg, #f0f9ff); }
.ap-option input { margin-top: 2px; flex-shrink: 0; accent-color: var(--primary); }
.ap-title { font-size: 13px; font-weight: 600; color: var(--text); display: block; }
.ap-desc  { font-size: 11.5px; color: var(--text-muted); display: block; margin-top: 2px; line-height: 1.3; }

.grid-3 { grid-template-columns: repeat(3, 1fr); }

/* Searchable customer picker */
.cust-picker { border: 1px solid var(--border); border-radius: 10px; padding: 8px; background: var(--bg); }
.cust-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.cust-chip { display: inline-flex; align-items: center; gap: 6px; background: var(--info-bg, #eff6ff); color: var(--info-ink, #1d4ed8); border: 1px solid var(--info-border, #bfdbfe); border-radius: 999px; padding: 3px 6px 3px 10px; font-size: 12.5px; font-weight: 600; }
.cust-chip-txt em { color: var(--text-muted, #64748b); font-style: normal; font-weight: 500; }
.cust-chip button { display: inline-flex; align-items: center; justify-content: center; width: 17px; height: 17px; border-radius: 50%; border: none; background: var(--info-bg, #dbeafe); color: var(--info-ink, #1d4ed8); cursor: pointer; }
.cust-chip button:hover { background: #1d4ed8; color: #fff; }
.cust-search { display: flex; align-items: center; gap: 8px; padding: 8px 10px; background: var(--surface, #ffffff); border: 1px solid var(--border); border-radius: 8px; color: var(--text-muted); }
.cust-search input { flex: 1; border: none; outline: none; font: inherit; font-size: 14px; background: transparent; color: var(--text); }
.cust-matches { margin-top: 6px; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--surface, #ffffff); }
.cust-match { display: flex; flex-direction: column; gap: 1px; width: 100%; text-align: left; padding: 8px 11px; border: none; border-bottom: 1px solid var(--border); background: var(--surface, #ffffff); cursor: pointer; }
.cust-match:last-child { border-bottom: none; }
.cust-match:hover { background: var(--surface-hover, #f8fafc); }
.cust-match-name { font-size: 13.5px; font-weight: 600; color: var(--text); }
.cust-match-email { font-size: 12px; color: var(--text-muted); }
.cust-none { padding: 9px 11px; font-size: 13px; color: var(--text-muted); }
.cust-add-raw { border: none; background: none; color: var(--primary-ink); font-weight: 700; cursor: pointer; font-size: 13px; }

/* Code input (was inline style — moved to a class so phone media can override) */
.code-input { text-transform: uppercase; font-family: monospace; font-size: 14px; letter-spacing: .05em; }

/* ── Phone (≤700px) ─────────────────────────────────────────── */
@media (max-width: 700px) {
  /* 16px input font prevents iOS auto-zoom on focus */
  .code-input { font-size: 16px; }
  /* long "Name · email" chips wrap instead of pushing sideways scroll */
  .cust-chip { max-width: 100%; }
  .cust-chip-txt { min-width: 0; overflow-wrap: anywhere; word-break: break-word; }
  .cust-chip button { flex-shrink: 0; }
}
</style>
