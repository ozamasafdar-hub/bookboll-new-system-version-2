<script setup>
/**
 * Moderation.vue — Bookboll platform admins review user-hosted events (games &
 * tournaments) and take down indecent / spam ones.
 *
 *   • Flag    → internal "needs review" marker; the event stays live.
 *   • Remove  → hidden from the customer storefront + the host is notified
 *               (a derived notice appears in their bell, see notifications.js).
 *   • Restore → back to active / live.
 *
 * Events + Communities moderation state lives on Laravel; the storefront reads
 * moderation_status off the same rows, so a change here is live immediately.
 */
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import { loadReferenceData } from '../lib/referenceData.js'
import { apiFetch } from '../lib/api.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { useJurisdiction } from '../lib/jurisdiction.js'
import { useConfirm } from '../lib/confirm.js'
import { useInputPrompt } from '../lib/inputPrompt.js'
import { useToast } from '../lib/toast.js'
import { webBaseUrl } from '../lib/appBase.js'
import WhatsappIcon from '../components/WhatsappIcon.vue'
import {
  Flag, Search, MapPin, CalendarDays, Users, Gift, Trophy, Eye, Trash2,
  RotateCcw, AlertTriangle, ShieldCheck, X, ChevronLeft, ChevronRight,
  ExternalLink, RefreshCw, Layers3, Ticket, UserRound, CreditCard, Clock3, MessageSquareText, Phone,
} from 'lucide-vue-next'
import ReviewBanner from '../components/ReviewBanner.vue'
import { CAP } from '../lib/permissions.js'
import FilterBar from '../components/FilterBar.vue'
import EventPaymentDetails from '../components/EventPaymentDetails.vue'
import EventCancellationDialog from '../components/EventCancellationDialog.vue'
import { eventMoney, eventPaymentModes, eventPaymentTerms } from '../lib/eventPayments.js'
import { matchesCityGeo } from '../lib/geoFilter.js'
import { fmt12, fmtRange12 } from '../lib/slots.js'
import {
  fetchEventModerationDashboard,
  flagEvent as apiFlagEvent,
  removeEvent as apiRemoveEvent,
  restoreEvent as apiRestoreEvent,
  firstError as modErr,
} from '../lib/moderationEvents.js'
import {
  fetchCommunityModerationDashboard,
  flagCommunity as apiFlagCommunity,
  removeCommunity as apiRemoveCommunity,
  restoreCommunity as apiRestoreCommunity,
  firstError as commErr,
} from '../lib/communityModeration.js'

const { currentUser, isSuperAdmin, can } = useCurrentUser()
const canModerate = computed(() => can(CAP.MODERATE_EVENTS))
const confirm = useConfirm()
const inputPrompt = useInputPrompt()
const toast = useToast()
const route = useRoute()

const rows = ref([])
const cities = ref([])
const countries = ref([])
// Venue payloads carry city_id / country_id as strings, reference-data cities[] and
// countries[] carry integers — a strict === between them never matches. Same helper
// as Wallet.vue and Listings.vue.
const cid = v => (v === null || v === undefined || v === '') ? '' : String(v)
// All venues (id, city_id) — loaded for country_admin / platform_staff so the
// jurisdiction helper can map each venue to its country.
const scopedIds = ids => ids && new Set(Array.from(ids, cid))
const allLocations = ref([])
const { isPlatformRole: isPlatformAdmin, allowedLocationIds, jurisdictionCountryIds, scopeCountries, scopeCities } = useJurisdiction({ locations: allLocations, cities })
// Filter dropdown options honour the jurisdiction too (a country admin's
// filters must not advertise other countries).
const jCountries = computed(() => scopeCountries(countries.value))
const jCities = computed(() => scopeCities(cities.value))
const loading = ref(true)
const tab = ref('all')          // all | active | flagged | removed
const section = ref('events')   // events | communities (platform admins only)
const search = ref('')
const filterCountry = ref([])
const filterCity = ref([])
const paymentMode = ref('')
const financialsVisible = ref(false)
const commRows = ref([])        // communities (+ member/post counts), platform-admin only

const detail = ref(null)        // event open in the detail modal (a row ref)

// fullscreen image lightbox
const lbList = ref([])
const lbIdx = ref(0)
const lbOpen = ref(false)

const communities = computed(() => section.value === 'communities')
const entries = computed(() => communities.value ? commFiltered.value : filtered.value)
const statuses = [
  { key: 'all', label: 'All', icon: Layers3 },
  { key: 'active', label: 'Live', icon: ShieldCheck },
  { key: 'flagged', label: 'Flagged', icon: Flag },
  { key: 'removed', label: 'Removed', icon: Trash2 },
]
const statusOf = row => statuses.find(item => item.key === row.moderation_status) || { icon: AlertTriangle, label: 'Unknown' }
const displayTitle = g => communities.value ? g.name : titleOf(g)
const hasSearch = computed(() => Boolean(search.value.trim() || filterCountry.value.length || filterCity.value.length || paymentMode.value))
const brokenImages = ref(new Set())
const eventError = ref('')
const communityError = ref('')
const loadError = computed(() => communities.value ? communityError.value : eventError.value)
function resetFilters() {
  tab.value = 'all'
  search.value = paymentMode.value = ''
  filterCountry.value = []
  filterCity.value = []
}
function switchSection(next) {
  if (next === section.value) return
  resetFilters()
  section.value = next
}
function datePart(g, part) {
  return new Date(g.game_date + 'T00:00:00').toLocaleDateString('en-US', { [part]: part === 'month' ? 'short' : 'numeric' })
}

// ── load ──────────────────────────────────────────────────────────────────────
async function load() {
  loading.value = true
  eventError.value = communityError.value = ''
  brokenImages.value.clear()
  try {
    await loadQueues()
  } catch {
    eventError.value = communityError.value = 'Could not load moderation data.'
  } finally {
    loading.value = false
  }
}

async function loadQueues() {
  // reference-data is already scoped by the API: a provider gets only the venues
  // their business owns, a platform admin gets their jurisdiction.
  const ref = await loadReferenceData()
  cities.value = ref.cities
  countries.value = ref.countries
  allLocations.value = ref.venues

  let scopedLocationIds = null
  if (!isPlatformAdmin.value) {
    scopedLocationIds = ref.venues.map(l => String(l.id))
    if (!scopedLocationIds.length) {   // provider with no venues → nothing to moderate
      rows.value = []; return
    }
  }

  const dash = await fetchEventModerationDashboard()
  financialsVisible.value = Boolean(dash.success && dash.data?.event_financials_visible)

  let games = []
  const joinStats = dash.success ? (dash.data?.join_stats || {}) : {}
  if (!dash.success) {
    eventError.value = modErr(dash, 'Could not load events.')
  } else {
    games = dash.data?.games || []
  }

  if (scopedLocationIds) {
    const allow = new Set(scopedLocationIds.map(String))
    games = games.filter(x => x.location_id && allow.has(String(x.location_id)))
  }

  // Jurisdiction (country_admin / platform_staff): only events at venues in scope,
  // plus custom-location events whose city is inside the jurisdiction's countries.
  if (isPlatformAdmin.value && !isSuperAdmin.value) {
    const allowed = scopedIds(allowedLocationIds.value)
    const cSet = scopedIds(jurisdictionCountryIds.value)
    if (allowed) games = games.filter(x => x.location_id
      ? allowed.has(cid(x.location_id))
      : cSet?.has(cid(cities.value.find(c => cid(c.id) === cid(x.city_id))?.country_id)))
  }

  const locName = id => allLocations.value.find(l => String(l.id) === String(id))?.name || ''

  rows.value = games.map(x => {
    const stats = joinStats[x.id] || joinStats[String(x.id)] || {}
    return {
      ...x,
      moderation_status: x.moderation_status || 'active',
      locationName: locName(x.location_id),
      cityName: cities.value.find(c => cid(c.id) === cid(x.city_id))?.name || '',
      joinedCount: stats.accepted || 0,
      pendingCount: stats.pending || 0,
    }
  })
  openRequestedEvent()

  // Communities (platform admins) — Laravel + owner names from Supabase customers.
  if (isPlatformAdmin.value) {
    try {
      const cDash = await fetchCommunityModerationDashboard()
      if (!cDash.success) {
        communityError.value = commErr(cDash, 'Could not load communities.')
        commRows.value = []
      } else {
        let comms = cDash.data?.communities || []
        const memberStats = cDash.data?.member_stats || {}
        if (!isSuperAdmin.value) {
          const cSet = scopedIds(jurisdictionCountryIds.value)
          if (cSet) comms = comms.filter(x => !x.country_id || cSet.has(cid(x.country_id)))
        }
        commRows.value = comms.map(x => {
          const stats = memberStats[x.id] || memberStats[String(x.id)] || {}
          return {
            ...x,
            moderation_status: x.moderation_status || 'active',
            cityName: x.city_name || cities.value.find(c => cid(c.id) === cid(x.city_id))?.name || '',
            countryName: x.country_name || countries.value.find(k => cid(k.id) === cid(x.country_id || cities.value.find(c => cid(c.id) === cid(x.city_id))?.country_id))?.name || '',
            ownerName: x.owner_name || 'Player',
            memberCount: stats.accepted || 0,
          }
        })
        fillMissingCities(commRows.value)
      }
    } catch {
      communityError.value = 'Could not load communities.'
      commRows.value = []
    }
  }
}
onMounted(load)
onUnmounted(() => document.removeEventListener('keydown', onLbKey))

// ── derived ─────────────────────────────────────────────────────────────────
const counts = computed(() => {
  const src = section.value === 'communities' ? commRows.value : rows.value
  const c = { all: src.length, active: 0, flagged: 0, removed: 0 }
  src.forEach(r => { c[r.moderation_status] = (c[r.moderation_status] || 0) + 1 })
  return c
})

const commFiltered = computed(() => {
  const q = search.value.toLowerCase().trim()
  return commRows.value.filter(r => {
    if (tab.value !== 'all' && r.moderation_status !== tab.value) return false
    if ((filterCountry.value.length || filterCity.value.length) && !matchesCityGeo(r.city_id, cities.value, filterCountry.value, filterCity.value)) return false
    if (q) {
      const hay = `${r.name || ''} ${r.sport || ''} ${r.ownerName || ''} ${r.cityName} ${r.countryName || ''}`.toLowerCase()
      if (!hay.includes(q)) return false
    }
    return true
  })
})

const filtered = computed(() => {
  const q = search.value.toLowerCase().trim()
  return rows.value.filter(r => {
    if (paymentMode.value && eventPaymentTerms(r).mode !== paymentMode.value) return false
    if (tab.value !== 'all' && r.moderation_status !== tab.value) return false
    if ((filterCountry.value.length || filterCity.value.length) && !matchesCityGeo(r.city_id, cities.value, filterCountry.value, filterCity.value)) return false
    if (q) {
      const hay = `${r.title || ''} ${r.sport || ''} ${r.host_name || ''} ${r.locationName} ${r.custom_location_name || ''} ${r.cityName}`.toLowerCase()
      if (!hay.includes(q)) return false
    }
    return true
  })
})

// ── helpers ─────────────────────────────────────────────────────────────────
function imagesOf(g) {
  if (communities.value) return g.cover_image ? [g.cover_image] : []
  let v = g?.images
  if (!v) return []
  if (typeof v === 'string') { try { v = JSON.parse(v) } catch { return v ? [v] : [] } }
  return Array.isArray(v) ? v.filter(Boolean) : []
}
const coverOf = g => imagesOf(g).find(url => !brokenImages.value.has(url)) || ''
const typeLabel = g => (g.game_type === 'tournament' ? 'Tournament' : 'Game')
// Reference data carries only cities that have a venue, so a community based in
// a city with none (a Lahore cricket club, say) resolves its country but not its
// city. Fetch those few by id from the public catalogue and patch the rows —
// once per id, in the background, never blocking the queue.
const cityById = new Map()
async function fillMissingCities(rows) {
  const ids = [...new Set(rows.filter(r => !r.cityName && r.city_id).map(r => String(r.city_id)))]
  await Promise.all(ids.map(async id => {
    if (!cityById.has(id)) {
      cityById.set(id, apiFetch(`/marketplace/cities/${encodeURIComponent(id)}`).then(res => (res.success ? res.data?.city || null : null)).catch(() => null))
    }
    const city = await cityById.get(id)
    if (!city) return
    for (const r of rows) {
      if (String(r.city_id) !== id) continue
      r.cityName = r.cityName || city.name || ''
      r.countryName = r.countryName || city.country?.name || ''
    }
  }))
}
const titleOf = g => g.title || g.sport || (g.game_type === 'tournament' ? 'Tournament' : 'Pickup game')
const firstName = g => (g.host_name || 'there').trim().split(' ')[0]

function whenLabel(g) {
  if (!g.game_date) return 'Flexible date'
  const d = new Date(g.game_date + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
  const t = g.start_time ? ` · ${g.end_time ? fmtRange12(g.start_time, g.end_time) : fmt12(g.start_time)}` : ''
  return d + t
}
function placeLabel(g) { return g.custom_location_name || g.locationName || g.cityName || 'Location not set' }
function spotsLabel(g) {
  const j = g.joinedCount || 0
  return Number(g.max_players) ? `${j}/${g.max_players} joined` : `${j} joined`
}
function fmtDate(d) { return d ? new Date(d).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '' }
function timeAgo(d) {
  if (!d) return ''
  const s = Math.max(0, (Date.now() - new Date(d).getTime()) / 1000)
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}
// Communities and public profiles live on the customer web app, not here: a
// relative href opened admin.bookboll.com/communities/7, which has no route
// and rendered blank.
const profileHref = id => (id ? `${webBaseUrl()}/u/${id}` : '')
// The public page resolves by uuid only (CustomerCommunityService::show), never
// the numeric id the moderation rows are keyed by.
const communityHref = c => (c?.uuid ? `${webBaseUrl()}/communities/${c.uuid}` : '')
function waLink(num, msg) {
  const digits = String(num || '').replace(/[^\d]/g, '')
  if (!digits) return ''
  return `https://wa.me/${digits}${msg ? '?text=' + encodeURIComponent(msg) : ''}`
}
function hostMsg(g) {
  const f = firstName(g)
  const t = titleOf(g)
  if (g.moderation_status === 'removed') {
    return `Hi ${f}, this is the Bookboll team about your event “${t}”.${g.moderation_reason ? ' It was taken down because: ' + g.moderation_reason + '.' : ''} Please reach out if you have any questions.`
  }
  return `Hi ${f}, this is the Bookboll team about your event “${t}”.`
}

// ── lightbox ────────────────────────────────────────────────────────────────
function openLightbox(list, idx) {
  if (!list || !list.length) return
  lbList.value = list; lbIdx.value = idx || 0; lbOpen.value = true
  document.addEventListener('keydown', onLbKey)
}
function closeLb() { lbOpen.value = false; document.removeEventListener('keydown', onLbKey) }
function lbPrev() { lbIdx.value = (lbIdx.value - 1 + lbList.value.length) % lbList.value.length }
function lbNext() { lbIdx.value = (lbIdx.value + 1) % lbList.value.length }
function onLbKey(e) {
  if (e.key === 'ArrowLeft') lbPrev()
  else if (e.key === 'ArrowRight') lbNext()
}

// ── detail modal ────────────────────────────────────────────────────────────
function openDetail(g) { detail.value = g }
function closeDetail() { detail.value = null }
function openRequestedEvent() {
  const event = rows.value.find(row => String(row.id) === String(route.query.event || ''))
  if (event) { switchSection('events'); detail.value = event }
}
watch(() => route.query.event, openRequestedEvent)
const canRestore = event => event.moderation_status !== 'active' && !(Number(event.payment_model_version)>=2 && event.status==='cancelled')

// ── moderation actions (events → Laravel) ────────────────────────────────────
async function applyModeration(g, status, reason) {
  let res
  if (status === 'flagged') res = await apiFlagEvent(g.id, reason)
  else if (status === 'removed') res = await apiRemoveEvent(g.id, reason)
  else res = await apiRestoreEvent(g.id)

  if (!res.success) {
    toast.error(modErr(res, "Couldn't save — please try again."))
    return false
  }
  const updated = res.data?.game || {}
  Object.assign(g, {
    ...updated,
    moderation_status: updated.moderation_status ?? status,
    moderation_reason: updated.moderation_reason ?? (reason ?? null),
    moderated_at: updated.moderated_at ?? new Date().toISOString(),
    moderated_by: updated.moderated_by ?? (currentUser.value?.id || currentUser.value?.full_name || 'admin'),
  })
  return true
}

async function flagEvent(g) {
  const reason = await inputPrompt({
    title: `Flag “${titleOf(g)}”`,
    message: 'Marks the event for review. It stays visible on the storefront until you remove it.',
    label: 'Reason (internal note for the team)',
    placeholder: 'e.g. Looks like spam — double-check before removing',
    multiline: true, required: true, confirmText: 'Flag for review',
  })
  if (reason === null) return
  if (await applyModeration(g, 'flagged', reason)) toast.info('Event flagged for review.')
}

const cancelling = ref(null)
const canCancel = g => isSuperAdmin.value && Number(g.payment_model_version) === 2 && g.status !== 'cancelled'
function cancellationDone(result, both) {
  Object.assign(cancelling.value, result.game, { joinedCount: 0, pendingCount: 0 })
  cancelling.value = null
  closeDetail()
  const message = both ? 'Event and venue booking cancelled.' : 'Event cancelled. Venue booking unchanged.'
  const pending = Object.values(result.refunds || {}).filter(state => !['succeeded', 'not_required'].includes(state))
  if (pending.length) toast.error(message + ' Check ' + pending.length + ' outstanding player refund(s).')
  else toast.success(message)
}

async function removeEvent(g) {
  if (canCancel(g)) {
    cancelling.value = g
    return
  }
  const hasJoinPayments = eventPaymentTerms(g).mode !== 'legacy'
  const reason = await inputPrompt({
    title: `Remove “${titleOf(g)}”`,
    message: hasJoinPayments
      ? 'This cancels the event, stops new joins and starts refunds for online joiner payments. Host credit is reversed. The event cannot be restored.'
      : 'This hides the event from the customer storefront and notifies the host with your reason.',
    label: 'Reason (shown to the host)',
    placeholder: 'e.g. Contains inappropriate content / not a genuine public event',
    multiline: true, required: true, confirmText: hasJoinPayments ? 'Cancel event & refund' : 'Remove & notify host',
  })
  if (reason === null) return
  if (await applyModeration(g, 'removed', reason)) toast.success(hasJoinPayments ? 'Event cancelled. Online payments are being refunded.' : 'Event removed from the site — the host has been notified.')
}

async function restoreEvent(g) {
  if (!(await confirm({
    title: g.moderation_status === 'flagged' ? 'Clear the flag on this event?' : `Restore “${titleOf(g)}”?`,
    message: g.moderation_status === 'flagged' ? 'The event will stay visible to players.' : 'The event will be visible on the customer storefront again.',
    danger: false, confirmText: g.moderation_status === 'flagged' ? 'Clear flag' : 'Restore event',
  }))) return
  if (await applyModeration(g, 'active', null)) toast.success('Event restored — it’s live again.')
}

// ── community moderation (Laravel) ──────────────────────────────────────────
async function applyCommunityMod(c, status, reason) {
  let res
  if (status === 'flagged') res = await apiFlagCommunity(c.id, reason)
  else if (status === 'removed') res = await apiRemoveCommunity(c.id, reason)
  else res = await apiRestoreCommunity(c.id)

  if (!res.success) {
    toast.error(commErr(res, "Couldn't save — please try again."))
    return false
  }
  const updated = res.data?.community || {}
  Object.assign(c, {
    moderation_status: updated.moderation_status ?? status,
    moderation_reason: updated.moderation_reason ?? (reason ?? null),
    moderated_at: updated.moderated_at ?? new Date().toISOString(),
    moderated_by: updated.moderated_by ?? (currentUser.value?.id || currentUser.value?.full_name || 'admin'),
  })
  return true
}
async function flagCommunity(c) {
  const reason = await inputPrompt({
    title: `Flag “${c.name}”`,
    message: 'Marks the community for review. It stays visible until you remove it.',
    label: 'Reason (internal note for the team)', placeholder: 'e.g. Reported by users — verify content',
    multiline: true, required: true, confirmText: 'Flag for review',
  })
  if (reason === null) return
  if (await applyCommunityMod(c, 'flagged', reason)) toast.info('Community flagged for review.')
}
async function removeCommunity(c) {
  const reason = await inputPrompt({
    title: `Remove “${c.name}”`,
    message: 'Hides the community (and its feed/meetups entry point) from the marketplace.',
    label: 'Reason', placeholder: 'e.g. Spam / inappropriate content',
    multiline: true, required: true, confirmText: 'Remove community',
  })
  if (reason === null) return
  if (await applyCommunityMod(c, 'removed', reason)) toast.success('Community removed from the site.')
}
async function restoreCommunity(c) {
  const flagged = c.moderation_status === 'flagged'
  if (!(await confirm({
    title: flagged ? 'Clear the flag on this community?' : `Restore “${c.name}”?`,
    message: flagged ? 'The community will stay visible to players.' : 'The community will be visible on the marketplace again.',
    danger: false, confirmText: flagged ? 'Clear flag' : 'Restore community',
  }))) return
  if (await applyCommunityMod(c, 'active', null)) toast.success('Community restored — it’s live again.')
}
</script>

<template>
  <div class="page moderation-page">
    <EventCancellationDialog v-if="cancelling" :event="cancelling" @close="cancelling = null" @done="cancellationDone" />
    <ReviewBanner title="Event moderation" variant="moderation">
      <nav v-if="isPlatformAdmin" class="mod-sections" aria-label="Moderation areas">
        <button type="button" class="mod-section" :aria-current="!communities ? 'page' : undefined" @click="switchSection('events')">
          <CalendarDays :size="17" /><b>Events</b><span>{{ loading ? '…' : rows.length }}</span>
        </button>
        <button type="button" class="mod-section" :aria-current="communities ? 'page' : undefined" @click="switchSection('communities')">
          <Users :size="17" /><b>Communities</b><span>{{ loading ? '…' : commRows.length }}</span>
        </button>
      </nav>
    </ReviewBanner>

    <section class="mod-inbox" :aria-label="communities ? 'Communities' : 'Events'" :aria-busy="loading">
      <FilterBar
        v-model:search="search"
        v-model:country="filterCountry"
        v-model:city="filterCity"
        :countries="jCountries"
        :cities="jCities"
        :search-placeholder="communities ? 'Search communities' : 'Search events or hosts'"
        :extra-count="paymentMode ? 1 : 0"
        @clear="paymentMode = ''"
      >
        <label v-if="!communities" class="mod-payment-filter">Payment option
          <select v-model="paymentMode">
            <option value="">All payment options</option>
            <option v-for="[value,label] in eventPaymentModes" :key="value" :value="value">{{ label }}</option>
          </select>
        </label>
        <template #actions>
          <button type="button" class="mod-btn mod-refresh" :disabled="loading" @click="load" aria-label="Refresh" title="Refresh">
            <RefreshCw :size="16" :class="{ spin: loading }"/><span>Refresh</span>
          </button>
        </template>
      </FilterBar>

      <div class="mod-stats" role="group" aria-label="Filter by moderation status">
        <button v-for="status in statuses" :key="status.key" type="button"
          :class="['mod-stat', status.key]" :aria-pressed="tab === status.key" @click="tab = status.key">
          <component :is="status.icon" :size="16" aria-hidden="true" />
          <span class="mod-stat-l">{{ status.label }}</span>
          <span class="mod-stat-n">{{ loading ? '…' : counts[status.key] }}</span>
        </button>
        <span class="mod-count" aria-live="polite">{{ loading ? 'Loading…' : entries.length + (entries.length === 1 ? ' result' : ' results') }}</span>
      </div>
      <div v-if="loading" class="mod-empty" role="status">
        <RefreshCw class="spin" :size="25"/>Loading {{ section }}…
      </div>
      <div v-else-if="loadError" class="mod-empty" role="alert">
        <AlertTriangle :size="32" /><strong>{{ loadError }}</strong>
        <button class="mod-btn ghost" type="button" @click="load">Try again</button>
      </div>
      <div v-else-if="!entries.length" class="mod-empty">
        <span><component :is="hasSearch ? Search : ShieldCheck" :size="30"/></span>
        <strong>{{ hasSearch ? 'No matching ' + section : tab === 'flagged' ? 'Nothing flagged' : tab === 'removed' ? 'Nothing removed' : 'No ' + (tab === 'active' ? 'live ' : '') + section }}</strong>
        <button v-if="hasSearch || tab !== 'all'" type="button" class="mod-btn ghost" @click="resetFilters">
          <RotateCcw :size="15" />{{ hasSearch ? 'Clear filters' : 'Show all ' + section }}
        </button>
      </div>
      <div v-else class="mod-list">
        <article v-for="g in entries" :key="section + g.id" class="mod-card" :class="'is-' + g.moderation_status">
          <button v-if="coverOf(g)" class="mod-cover photo" type="button" :aria-label="'View photos of ' + displayTitle(g)"
            @click="openLightbox(imagesOf(g), 0)">
            <img :src="coverOf(g)" alt="" loading="lazy" @error="brokenImages.add(coverOf(g))" />
            <span v-if="imagesOf(g).length > 1" class="mod-cover-n">+{{ imagesOf(g).length - 1 }}</span>
          </button>
          <time v-else-if="!communities && g.game_date" class="mod-cover event-date" :datetime="g.game_date" :title="whenLabel(g)">
            <span>{{ datePart(g, 'month') }}</span><b>{{ datePart(g, 'day') }}</b>
          </time>
          <span v-else class="mod-cover mod-symbol"><component :is="communities ? Users : Trophy" :size="26" /></span>

          <div class="mod-row1">
            <span class="mod-status" :class="g.moderation_status">
              <component :is="statusOf(g).icon" :size="13" />{{ statusOf(g).label }}
            </span>
            <span class="mod-type" v-if="!communities">
              <component :is="g.game_type === 'tournament' ? Trophy : Ticket" :size="14"/>{{ typeLabel(g) }}
            </span>
            <span v-if="g.sport && g.sport !== displayTitle(g)" class="mod-sport">{{ g.sport }}</span>
            <span v-if="communities" class="mod-sport">{{ timeAgo(g.created_at) }}</span>
          </div>
          <h2 class="mod-title">{{ displayTitle(g) }}</h2>

          <div class="mod-body">
            <template v-if="communities">
              <div class="mod-meta">
                <span><UserRound :size="14"/>{{ g.ownerName }}</span>
                <span><Users :size="14"/>{{ g.memberCount }} {{ g.memberCount === 1 ? 'member' : 'members' }}</span>
                <span :class="{ 'mod-warn': !g.cityName && !g.countryName }"><MapPin :size="14"/>{{ [g.cityName, g.countryName].filter(Boolean).join(', ') || 'No location set' }}</span>
              </div>
              <p v-if="g.description" class="mod-desc">{{ g.description }}</p>
            </template>
            <template v-else>
              <div class="mod-meta">
                <span><Clock3 :size="14" />{{ whenLabel(g) }}</span>
                <span><MapPin :size="14" />{{ [placeLabel(g), g.cityName !== placeLabel(g) && g.cityName].filter(Boolean).join(', ') }}</span>
                <span><Users :size="14"/>{{ spotsLabel(g) }}{{ g.pendingCount ? ', ' + g.pendingCount + ' pending' : '' }}</span>
                <span v-if="Number(g.prize_pot) > 0"><Gift :size="14" /> {{ g.currency }} {{ Number(g.prize_pot).toLocaleString() }}</span>
              </div>
              <div class="mod-meta mod-payment-line">
                <span class="mod-host">
                  <UserRound :size="14" />
                  <a v-if="g.host_customer_id" :href="profileHref(g.host_customer_id)" target="_blank" rel="noopener" class="mod-host-link">
                    {{ g.host_name || 'A player' }} <ExternalLink :size="11" />
                  </a>
                  <template v-else>{{ g.host_name || 'A player' }}</template>
                  <a v-if="g.host_whatsapp" :href="waLink(g.host_whatsapp, hostMsg(g))" target="_blank" rel="noopener" class="mod-wa"
                     aria-label="Message host on WhatsApp" title="Message host on WhatsApp"><WhatsappIcon :size="17"/></a>
                </span>
                <span><CreditCard :size="14" />{{ eventMoney(g.price_per_person,g.currency) }} / spot</span>
                <span class="mod-payment-badge" :class="eventPaymentTerms(g).mode">{{ eventPaymentTerms(g).label }}</span>
              </div>
            </template>
            <div v-if="g.moderation_status !== 'active' && g.moderation_reason" class="mod-flagbox" :class="g.moderation_status">
              <MessageSquareText :size="14" /><span>{{ g.moderation_reason }}</span>
            </div>
          </div>
          <div class="mod-actions">
            <a v-if="communities && g.uuid" :href="communityHref(g)" target="_blank" rel="noopener" class="mod-btn ghost">View community <ExternalLink :size="15" /></a>
            <button v-if="!communities" class="mod-btn ghost" @click="openDetail(g)">View details <ChevronRight :size="16" /></button>
            <div v-if="canModerate" class="mod-decisions">
              <button v-if="g.moderation_status === 'active'" class="mod-btn warn" @click="communities ? flagCommunity(g) : flagEvent(g)">
                <Flag :size="15"/>Flag
              </button>
              <button v-if="communities ? g.moderation_status !== 'active' : canRestore(g)" class="mod-btn ok"
                @click="communities ? restoreCommunity(g) : restoreEvent(g)">
                <RotateCcw :size="15"/>{{ g.moderation_status === 'flagged' ? 'Clear flag' : 'Restore' }}
              </button>
              <button v-if="g.moderation_status !== 'removed'" class="mod-btn danger" @click="communities ? removeCommunity(g) : removeEvent(g)">
                <Trash2 :size="15"/>{{ !communities && canCancel(g) ? 'Cancel event' : 'Remove' }}
              </button>
            </div>
          </div>
        </article>
      </div>
    </section>

    <!-- detail modal -->
    <Teleport to="body">
      <div v-if="detail && !cancelling" class="mod-overlay" @click.self="closeDetail">
        <div class="mod-modal" v-dialog="closeDetail" role="dialog" aria-modal="true" aria-labelledby="event-title">
          <button type="button" class="mod-modal-x" @click="closeDetail" aria-label="Close"><X :size="18" /></button>

          <div class="mod-modal-head">
            <span class="mod-type"><Trophy :size="15" />{{ typeLabel(detail) }}{{ detail.sport ? ' · ' + detail.sport : '' }}</span>
            <span class="mod-status" :class="detail.moderation_status">
              <component :is="statusOf(detail).icon" :size="13"/>{{ statusOf(detail).label }}
            </span>
          </div>
          <h2 id="event-title" class="mod-modal-title">{{ titleOf(detail) }}</h2>

          <!-- gallery -->
          <div v-if="imagesOf(detail).length" class="mod-gallery">
            <button v-for="(img, i) in imagesOf(detail)" :key="i" class="mod-thumb" @click="openLightbox(imagesOf(detail), i)">
              <img :src="img" :alt="`Photo ${i + 1}`" />
            </button>
          </div>

          <dl class="mod-facts">
            <div><dt><CalendarDays :size="14"/>When</dt><dd>{{ whenLabel(detail) }}</dd></div>
            <div><dt><MapPin :size="14"/>Where</dt><dd>{{ [placeLabel(detail), detail.cityName !== placeLabel(detail) && detail.cityName].filter(Boolean).join(', ') }}<template v-if="detail.custom_location_address"> — {{ detail.custom_location_address }}</template></dd></div>
            <div><dt><Users :size="14"/>Players</dt><dd>{{ spotsLabel(detail) }}<span v-if="detail.pendingCount"> · {{ detail.pendingCount }} pending</span></dd></div>
            <div v-if="Number(detail.prize_pot) > 0"><dt><Gift :size="14"/>Prize</dt><dd>{{ detail.currency }} {{ Number(detail.prize_pot).toLocaleString() }}<span v-if="detail.prize_note"> — {{ detail.prize_note }}</span></dd></div>
            <div><dt><UserRound :size="14"/>Host</dt><dd>
              <a v-if="detail.host_customer_id" :href="profileHref(detail.host_customer_id)" target="_blank" rel="noopener" class="mod-host-link">{{ detail.host_name || 'A player' }} <ExternalLink :size="11" /></a>
              <template v-else>{{ detail.host_name || 'A player' }}</template>
            </dd></div>
            <div v-if="detail.host_whatsapp"><dt><Phone :size="14"/>Contact</dt><dd>{{ detail.host_whatsapp }} <a :href="waLink(detail.host_whatsapp, hostMsg(detail))" target="_blank" rel="noopener" class="mod-wa inline"><WhatsappIcon :size="13" /> WhatsApp</a></dd></div>
            <div><dt><Clock3 :size="14"/>Created</dt><dd>{{ fmtDate(detail.created_at) }}</dd></div>
          </dl>

          <EventPaymentDetails :event="detail" :financials="financialsVisible" />

          <div v-if="detail.description" class="mod-modal-desc">
            <div class="mod-facts-h">Description</div>
            <p>{{ detail.description }}</p>
          </div>

          <div v-if="detail.moderation_status !== 'active' && detail.moderation_reason" class="mod-flagbox" :class="detail.moderation_status" style="margin-top:14px;">
            <AlertTriangle :size="14" />
            <div>
              <b>{{ detail.moderation_status === 'removed' ? 'Removed from the site' : 'Flagged for review' }}</b>
              <span>{{ detail.moderation_reason }}</span>
              <small v-if="detail.moderated_at">{{ timeAgo(detail.moderated_at) }} · by a Bookboll admin</small>
            </div>
          </div>

          <div class="mod-modal-actions">
            <button v-if="canModerate && detail.moderation_status === 'active'" class="mod-btn warn" @click="flagEvent(detail)"><Flag :size="14" /> Flag for review</button>
            <button v-if="canModerate && detail.moderation_status !== 'removed'" class="mod-btn danger" @click="removeEvent(detail)"><Trash2 :size="14" /> {{ canCancel(detail) ? 'Cancel event' : 'Remove & notify host' }}</button>
            <button v-if="canModerate && canRestore(detail)" class="mod-btn ok" @click="restoreEvent(detail)"><RotateCcw :size="14" /> {{ detail.moderation_status === 'flagged' ? 'Clear flag' : 'Restore' }}</button>
            <button class="mod-btn ghost" @click="closeDetail">Close</button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- fullscreen image lightbox -->
    <Teleport to="body">
      <div v-if="lbOpen" class="mod-lb" role="dialog" aria-modal="true" aria-label="Photo viewer" v-dialog="closeLb" @click.self="closeLb">
        <button class="mod-lb-x" @click="closeLb" aria-label="Close"><X :size="22" /></button>
        <button v-if="lbList.length > 1" class="mod-lb-nav left" aria-label="Previous photo" @click.stop="lbPrev"><ChevronLeft :size="28" /></button>
        <img :src="lbList[lbIdx]" class="mod-lb-img" :alt="`Photo ${lbIdx + 1}`" />
        <button v-if="lbList.length > 1" class="mod-lb-nav right" aria-label="Next photo" @click.stop="lbNext"><ChevronRight :size="28" /></button>
        <div v-if="lbList.length > 1" class="mod-lb-count">{{ lbIdx + 1 }} / {{ lbList.length }}</div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
/* Both queues use the same controls and align each action with its item. */
.mod-inbox {
  container: inbox / inline-size;
  border: 1px solid var(--border);
  background: var(--surface);
  border-radius: 16px;
  box-shadow: var(--shadow-sm);
}
.mod-inbox :deep(.lf-shell) { padding: 18px 20px 0; margin: 0; }
.mod-inbox :deep(.lf-bar) { margin-top: 0; display: grid; grid-template-columns: minmax(0, 1fr) auto auto; }
.mod-inbox :deep(.lf-search-wrap), .mod-inbox :deep(.lf-search) { min-width: 0; width: 100%; max-width: none; }
.mod-inbox :deep(.lf-search input) { min-height: 42px; font-size: 14px; border-color: var(--border); background: var(--surface); }
.mod-inbox :deep(.lf-toggle), .mod-btn.mod-refresh { min-height: 42px; color: var(--text-secondary); font-size: 13px; border-color: var(--border); }
.mod-refresh svg { color: var(--primary-ink); }
.mod-inbox :deep(.lf-spacer) { display: none; }
.mod-inbox :deep(.lf-panel) { margin-block: 14px; }
.mod-payment-filter { display: grid; gap: 5px; font-size: 13px; color: var(--text-secondary); font-weight: 600; }
.mod-inbox :deep(.lf-panel-body) { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(210px, 100%), 1fr)); gap: 14px; align-items: end; }
.mod-inbox :deep(.lf-panel-body .lf-selects) { display: contents; }
.mod-inbox :deep(.lf-panel-head strong), .mod-inbox :deep(.lf-field > label) { text-transform: none; letter-spacing: 0; font-size: 13px; color: var(--text-secondary); font-weight: 600; }
.mod-inbox :deep(.lf-field button.ms-trigger) { min-height: 42px; }
.mod-payment-filter select {
  font: inherit; font-weight: 400; color: var(--text); background: var(--surface); padding-inline: 10px;
  border: 1px solid var(--border-strong); border-radius: 9px; min-height: 42px; width: 100%;
}
.mod-stats {
  display: flex; align-items: stretch; padding: 0 20px; gap: 22px; margin-top: 8px;
  border-bottom: 1px solid var(--border);
}
.mod-stat {
  display: flex; align-items: center; justify-content: center; gap: 7px; min-height: 54px;
  padding: 0 3px; background: transparent; border: 0; color: var(--text-secondary);
  font: inherit; font-size: 13px; font-weight: 600; cursor: pointer;
  --tone: var(--primary-ink); --tint: var(--primary-soft);
}
.active { --tone: var(--positive-ink); --tint: var(--positive-bg); }
.flagged { --tone: var(--warning-ink); --tint: var(--warning-bg); }
.removed { --tone: var(--danger-ink); --tint: var(--danger-bg); }
.mod-stat svg, .mod-stat:hover, .mod-stat[aria-pressed="true"] { color: var(--tone); }
.mod-stat[aria-pressed="true"] { box-shadow: inset 0 -3px var(--tone); }
.mod-stat-n {
  border-radius: 7px; padding: 2px 6px; min-width: 22px; font-size: 12px; font-weight: 700;
  font-variant-numeric: tabular-nums; color: var(--tone); background: var(--tint);
}
.mod-count { align-self: center; margin-inline-start: auto; font-size: 12px; color: var(--text-muted); }
.mod-empty {
  min-height: 260px; padding: 34px 18px; display: flex; flex-direction: column;
  justify-content: center; align-items: center; gap: 15px; text-align: center; color: var(--text-secondary);
}
.mod-empty > span { width: 62px; height: 62px; border-radius: 50%; background: var(--positive-bg); color: var(--positive-ink); display: grid; place-items: center; }
.mod-empty[role="alert"] svg { color: var(--danger-ink); }
.mod-empty strong { font-size: 17px; font-weight: 650; color: var(--text); }
@media (prefers-reduced-motion: no-preference) {
  .spin { animation: modspin 1s linear infinite; }
  @keyframes modspin { to { transform: rotate(360deg); } }
}
.mod-card {
  display: grid;
  grid-template-columns: 64px minmax(0,1fr) 184px;
  grid-template-areas: "image status actions" "image title actions" "image body actions";
  gap: 6px 18px; align-items: center;
  padding: 20px 22px;
  font-size: 13px; line-height: 1.45; overflow-wrap: anywhere;
}
.mod-card:last-child { border-radius: 0 0 16px 16px; }
.mod-card + .mod-card { border-top: 1px solid var(--border); }
.mod-card:focus-within, .mod-card:hover { background: color-mix(in srgb, var(--primary-soft) 32%, var(--surface)); }
.mod-cover {
  grid-area: image; align-self: start;
  display: grid; place-items: center; width: 64px; height: 68px; padding: 0;
  border-radius: 12px; overflow: hidden; background: var(--primary-soft);
  color: var(--primary-ink); border: 1px solid var(--primary-border);
}
.mod-cover.photo { border-color: var(--border); position: relative; cursor: zoom-in; }
.mod-cover img { object-fit: cover; width: 100%; height: 100%; min-height: 0; }
.mod-cover-n { position: absolute; inset-inline-end: 3px; bottom: 3px; background: #122348cc; font-size: 11px; border-radius: 5px; color: white; padding: 1px 5px; }
.mod-symbol { background: var(--purple-bg); color: var(--purple-ink); border-color: var(--purple-border); }
.event-date { grid-template-rows: 24px 1fr; background: var(--surface); }
.event-date span { background: var(--primary-soft); width: 100%; color: var(--primary-ink); font-weight: 700; text-align: center; line-height: 24px; }
.event-date b { font-size: 24px; font-weight: 700; color: var(--text); letter-spacing: -.04em; line-height: 1; }
.mod-row1 { grid-area: status; display: flex; flex-wrap: wrap; align-items: center; gap: 5px 12px; }
.mod-status, .mod-type, .mod-sport { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 550; color: var(--text-muted); line-height: 1.35; }
.mod-status { padding: 4px 9px; border-radius: 20px; color: var(--tone); background: var(--tint); font-weight: 650; }
.mod-title { grid-area: title; font-size: 16px; letter-spacing: -.02em; font-weight: 680; line-height: 1.4; margin: 0; }
.mod-body { grid-area: body; display: grid; gap: 6px; min-width: 0; }
.mod-meta, .mod-meta > span, .mod-host-link, .mod-wa { display: inline-flex; align-items: center; gap: 6px; min-width: 0; }
.mod-meta { flex-wrap: wrap; gap: 6px 17px; font-size: 12.5px; color: var(--text-secondary); }
.mod-meta svg, .mod-flagbox svg, .mod-btn svg { flex-shrink: 0; }
.mod-meta > span > svg { color: var(--text-muted); }
.mod-warn { color: var(--warning-ink); }
.mod-host-link { color: var(--primary-ink); text-decoration: none; font-weight: 550; }
.mod-host-link:hover { text-decoration: underline; }
.mod-wa { color: var(--positive-ink); justify-content: center; border-radius: 7px; background: var(--positive-bg); padding: 5px; }
.mod-wa.inline { padding-inline: 8px; }
.mod-payment-badge { font-size: 12px; color: var(--text-muted); }
.mod-payment-badge.deposit { color: var(--warning-ink); }
.mod-payment-badge.full_online { color: var(--positive-ink); }
.mod-desc { margin: 0; line-height: 1.55; color: var(--text-secondary); white-space: pre-line; }
.mod-flagbox {
  display: flex; gap: 7px; align-items: flex-start; width: fit-content;
  background: var(--tint); color: var(--tone); line-height: 1.5; font-size: 12.5px;
  padding: 7px 10px; border-radius: 8px; margin-top: 3px;
}
.mod-flagbox svg { margin-top: 2px; }
.mod-flagbox small, .mod-flagbox b { display: block; }
.mod-actions { grid-area: actions; display: flex; flex-direction: column; justify-self: end; align-items: end; gap: 8px; }
.mod-decisions { display: flex; flex-wrap: wrap; gap: 6px; justify-content: end; }
.mod-btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  min-height: 39px; border: 1px solid var(--border); border-radius: 9px; padding: 8px 14px;
  color: var(--text); background: var(--surface); font: inherit; font-weight: 600; font-size: 13px;
  text-decoration: none; cursor: pointer; line-height: 1.25;
}
.mod-btn.ghost { color: var(--primary-ink); background: var(--primary-soft); border-color: transparent; }
.mod-btn.warn { color: var(--warning-ink); --highlight: var(--warning-bg); }
.mod-btn.danger { color: var(--danger-ink); --highlight: var(--danger-bg); }
.mod-btn.ok { color: var(--positive-ink); --highlight: var(--positive-bg); }
.mod-decisions .mod-btn { padding: 6px 7px; font-size: 12px; min-height: 34px; background: transparent; border-color: transparent; }
.mod-btn:hover:not(:disabled) { background: var(--highlight, var(--bg-subtle)); border-color: currentColor; }
.mod-btn.ghost:hover { background: #225deb; color: white; border-color: #225deb; }
@container inbox (max-width: 850px) {
  .mod-card { grid-template-columns: 58px minmax(0,1fr) 160px; gap: 6px 14px; padding: 18px; }
  .mod-cover { width: 58px; height: 64px; }
  .mod-stats { gap: 17px; }
}
@container inbox (max-width: 700px) {
  .mod-inbox :deep(.lf-shell) { padding: 14px 14px 0; }
  .mod-refresh span, .mod-count { display: none; }
  .mod-card {
    grid-template-columns: 55px minmax(0,1fr); padding: 16px; gap: 8px 14px;
    grid-template-areas: "image status" "image title" "body body" "actions actions";
  }
  .mod-cover { width: 55px; height: 62px; }
  .mod-title { align-self: start; font-size: 15px; }
  .mod-row1 { gap: 6px 10px; align-self: end; }
  .mod-actions { flex-direction: row; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; justify-self: stretch; margin-top: 4px; }
  .mod-stats { padding-inline: 12px; justify-content: space-between; gap: 5px; }
  .mod-btn, .mod-decisions .mod-btn { min-height: 42px; }
  .mod-decisions .mod-btn { background: var(--highlight); }
  .mod-wa { min-width: 34px; min-height: 34px; }
  .mod-meta { column-gap: 12px; }
}
@container inbox (max-width: 500px) {
  .mod-inbox :deep(.lf-bar) { grid-template-columns: minmax(0,1fr) auto; }
  .mod-inbox :deep(.lf-search-wrap) { grid-column: 1 / -1; }
  .mod-inbox :deep(.lf-toggle) { justify-content: center; }
  .mod-inbox :deep(.lf-search input), .mod-payment-filter select { font-size: 16px; }
  .mod-btn.mod-refresh span { display: inline; }
  .mod-stats { padding-inline: 4px; gap: 0; }
  .mod-stat { display: grid; grid-template-columns: auto auto; align-content: center; flex: auto; gap: 4px; min-height: 64px; }
  .mod-stat svg { justify-self: end; }
  .mod-stat-n { justify-self: start; }
  .mod-stat-l { grid-row: 2; grid-column: 1 / -1; font-size: 12px; }
  .mod-payment-line { margin-top: -2px; gap: 3px 12px; }
  .mod-card { padding-inline: 14px; }
  .mod-inbox :deep(.lf-panel-body) { grid-template-columns: minmax(0,1fr); }
  .mod-meta > .mod-host { flex-basis: 100%; }
  .mod-actions > .mod-btn { font-size: 12px; padding-inline: 10px; }
}
@container inbox (max-width: 335px) {
  .mod-actions > .mod-btn { flex: 1 1 100%; }
  .mod-decisions { flex: auto; }
  .mod-decisions .mod-btn { flex: auto; }
}

/* detail modal */
.mod-overlay { position: fixed; inset: 0; background: rgba(15,23,42,.55); display: flex; align-items: flex-start; justify-content: center; padding: 40px 16px; z-index: 1000; overflow-y: auto; }
.mod-modal { position: relative; width: 100%; max-width: 640px; background: var(--surface, #ffffff); border-radius: 16px; padding: 24px; box-shadow: 0 24px 60px rgba(0,0,0,.25); }
.mod-modal-x { position: absolute; top: 14px; right: 14px; width: 34px; height: 34px; border-radius: 8px; border: none; background: var(--bg, #f1f5f9); color: var(--text-secondary, #475569); cursor: pointer; display: flex; align-items: center; justify-content: center; }
.mod-modal-x:hover { background: var(--border, #e2e8f0); }
.mod-modal-head { display: flex; align-items: center; gap: 9px; }
.mod-modal-title { font-size: 21px; font-weight: 800; color: var(--text); margin: 10px 0 16px; padding-right: 40px; }

.mod-gallery { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 8px; margin-bottom: 18px; }
.mod-thumb { padding: 0; border: none; border-radius: 10px; overflow: hidden; cursor: zoom-in; aspect-ratio: 4/3; background: var(--bg, #f1f5f9); }
.mod-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }

.mod-facts {
  display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 16px;
  padding: 16px; background: var(--bg-subtle); border-radius: 13px; margin: 0;
}
.mod-facts > div { min-width: 0; }
.mod-facts dt { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--text-secondary); margin-bottom: 5px; }
.mod-facts svg { color: var(--primary-ink); flex-shrink: 0; }
.mod-facts .mod-wa svg { color: inherit; }
.mod-facts dd { margin: 0; font-size: 13.5px; color: var(--text); line-height: 1.5; }
.mod-facts-h { font-size: 12px; font-weight: 650; color: var(--text-muted); margin-bottom: 5px; }
.mod-modal-desc { margin-top: 16px; }
.mod-modal-desc p { font-size: 13.5px; color: var(--text); line-height: 1.55; margin: 0; white-space: pre-wrap; }

.mod-modal-actions { display: flex; flex-wrap: wrap; gap: 9px; margin-top: 20px; padding-top: 18px; border-top: 1px solid var(--border); }

/* lightbox */
.mod-lb { position: fixed; inset: 0; background: rgba(0,0,0,.92); display: flex; align-items: center; justify-content: center; z-index: 1100; }
.mod-lb-img { max-width: 90vw; max-height: 88vh; object-fit: contain; border-radius: 6px; }
.mod-lb-x { position: absolute; top: 18px; right: 20px; width: 44px; height: 44px; border-radius: 50%; border: none; background: rgba(255,255,255,.12); color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.mod-lb-x:hover { background: rgba(255,255,255,.22); }
.mod-lb-nav { position: absolute; top: 50%; transform: translateY(-50%); width: 50px; height: 50px; border-radius: 50%; border: none; background: rgba(255,255,255,.12); color: #fff; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.mod-lb-nav:hover { background: rgba(255,255,255,.22); }
.mod-lb-nav.left { left: 20px; }
.mod-lb-nav.right { right: 20px; }
.mod-lb-count { position: absolute; bottom: 22px; left: 50%; transform: translateX(-50%); color: #fff; font-size: 13px; font-weight: 600; background: rgba(255,255,255,.14); padding: 5px 14px; border-radius: 999px; }

@media (max-width: 640px) {
  .mod-facts { grid-template-columns: 1fr; }
}

/* narrow phones (360px-class) */
@media (max-width: 600px) {
  /* detail modal → bottom sheet */
  .mod-overlay { padding: 0; align-items: flex-end; }
  .mod-modal { max-width: none; border-radius: 16px 16px 0 0; padding: 18px 16px calc(16px + env(safe-area-inset-bottom)); max-height: 92dvh; overflow-y: auto; }

  /* 44px tap targets; sheet footer buttons stack full-width */
  .mod-btn { min-height: 44px; padding: 10px 14px; }
  .mod-modal-actions .mod-btn { flex: 1 1 100%; justify-content: center; }
  .mod-facts { padding: 14px; gap: 13px; }
  .mod-modal-head { flex-wrap: wrap; }
  .mod-modal-title { font-size: 19px; padding-right: 0; }

  /* lightbox controls off the photo edges */
  .mod-lb-nav { width: 40px; height: 40px; }
  .mod-lb-nav.left { left: 8px; }
  .mod-lb-nav.right { right: 8px; }
  .mod-lb-x { top: 10px; right: 10px; }
  .mod-lb-img { max-width: 100vw; max-height: 82vh; }

  /* long unbroken strings (URLs, numbers, reasons) must wrap */
  .mod-flagbox span, .mod-desc, .mod-modal-desc p, .mod-facts dd { overflow-wrap: anywhere; }

}
.mod-modal { color: var(--text); overflow-wrap: anywhere; }
.mod-modal button:focus-visible, .mod-lb button:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 2px; }
.mod-modal-actions .mod-btn.danger, .mod-modal-actions .mod-btn.warn { background: var(--highlight); border-color: transparent; }
.mod-modal-head { padding-inline-end: 44px; flex-wrap: wrap; }
.mod-modal-x { width: 40px; height: 40px; }
.mod-modal-actions .mod-btn:last-child { margin-inline-start: auto; }
</style>
