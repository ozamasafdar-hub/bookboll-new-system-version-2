<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft, BadgeCheck, CircleAlert, CirclePause, Clock, EyeOff, FilePenLine, Globe,
  MapPin, Pencil, RefreshCw, Search, Store, Ticket, Users, X,
} from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { loadReferenceData } from '../lib/referenceData.js'
import { firstError } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { membershipMarketplaceStatus, pendingListingContent } from '../lib/approvalState.js'
import { CAP } from '../lib/permissions.js'
import MembershipListingEditor from '../components/MembershipListingEditor.vue'
import PaginationBar from '../components/PaginationBar.vue'
import { usePagination } from '../lib/usePagination.js'
import { isDatedCourse, planIntervals } from '../lib/membershipPlanEditor.js'
const emit = defineEmits(['count'])
const { can, isSuperAdmin } = useCurrentUser(), manage = computed(() => can(CAP.MANAGE_LISTINGS))
const canViewMembers = computed(() => can(CAP.VIEW_SUBSCRIPTIONS) || can(CAP.MANAGE_SUBSCRIPTIONS))
const countries = ref([]), cities = ref([])
const rows = ref([]), venues = ref([]), loading = ref(true), error = ref(''), message = ref('')
const route = useRoute()
const router = useRouter()
const query = ref(''), placement = ref('all'), editor = ref(false), form = ref({})
const actionError = ref('')
const linkedListing = computed(() => route.query.listing)
const filtered = computed(() => {
  if (linkedListing.value) return rows.value.filter(p => String(p.id) === linkedListing.value)
  const term = query.value.trim().toLowerCase()
  return rows.value.filter(p => {
    if (term && ![p.name, p.venue_name, p.business_name].join(' ').toLowerCase().includes(term)) return false
    if (placement.value === 'marketplace') return p.marketplace_live
    if (placement.value === 'website') return p.website_live
    if (placement.value === 'hidden') return !p.marketplace_live && !p.website_live
    return true
  })
})
const { page, perPage, totalPages, paginated, visiblePages, goTo } =
  usePagination(filtered, [query, placement, linkedListing], 10)
const list = ref(null)
function changePage(n) {
  goTo(n)
  list.value?.focus({ preventScroll: true })
  list.value?.scrollIntoView({ block: 'start' })
}
function clearFilters() {
  query.value = ''
  placement.value = 'all'
}

const failedImages = ref(new Set())
const hasPhoto = url => /^https?:\/\//i.test(url || '') && !failedImages.value.has(url)
const statusIcons = {
  'Live': BadgeCheck, 'Paused by Bookboll': CirclePause, 'Changes required': CircleAlert,
  'Awaiting review': Clock, 'Draft': FilePenLine,
}
function pricePeriod(program) {
  const terms = program.listing_details
  if (program.billing_interval === 'session') {
    if (terms?.type === 'drop_in' || Number(terms?.session_count) === 1) return 'Single visit'
    return terms?.session_count > 1 ? `${terms.session_count} visits` : 'Per pack'
  }
  if (terms?.type === 'time_pass' && terms.duration_count && terms.duration_unit) {
    const unit = Number(terms.duration_count) === 1 ? terms.duration_unit.replace(/s$/, '') : terms.duration_unit
    return `${terms.duration_count} ${unit}`
  }
  const interval = planIntervals[program.billing_interval]?.toLowerCase() || program.billing_interval
  return interval ? `Per ${interval}` : ''
}
async function load() {
  loading.value = true; error.value = ''
  try {
    const [res, refs] = await Promise.all([apiFetch('/admin/membership-listings'), loadReferenceData()])
    if (!res.success) throw new Error(firstError(res))
    rows.value = res.data.programs || []
    failedImages.value.clear()
    venues.value = refs.venues
    countries.value = refs.countries
    cities.value = refs.cities
    emit('count', rows.value.length)
  }
  catch(e) { error.value = e.message } finally { loading.value = false }
}
onMounted(load)
function openEditProgram(program) {
  actionError.value = ''
  form.value = program
  editor.value = true
  error.value = ''
}
function openNewProgram(locationId) {
  openEditProgram({ location_id: locationId || '' })
}
watch([loading, () => route.query.new, () => route.query.edit], () => {
  const {new: create, edit, venue, ...query} = route.query
  if (loading.value || error.value || (!create && !edit)) return
  if (manage.value) {
    if (create === '1') {
      if (venue && !venues.value.some(v => String(v.id) === venue)) actionError.value = 'This venue is unavailable. Choose another venue to create the listing.'
      else openNewProgram(venue)
    } else if (edit) {
      const program = rows.value.find(p => String(p.id) === edit)
      if (program) openEditProgram(program)
      else actionError.value = 'This membership listing is unavailable.'
    }
  }
  router.replace({ path: '/listings', query, hash: route.hash })
})
async function saved(draft) {
  editor.value=false
  message.value=draft?'Draft saved.':'Membership listing saved.'
  await load()
}
</script>
<template>
  <section ref="list" class="ml-page" :class="{ 'ml-readonly': !manage && !canViewMembers }" aria-label="Membership listings" tabindex="-1">
    <div v-if="linkedListing" class="ml-toolbar ml-linked">
      <router-link to="/listings?type=membership"><ArrowLeft :size="16"/>All membership listings</router-link>
      <strong>Membership listing #{{ linkedListing }}</strong>
      <slot name="actions"/>
    </div>
    <div v-else class="ml-toolbar">
      <label class="ml-search">
        <Search :size="17" aria-hidden="true"/>
        <input v-model="query" type="search" aria-label="Search membership listings" placeholder="Search listing, venue or business…"/>
      </label>
      <select v-model="placement" aria-label="Listing placement">
        <option value="all">All placements</option>
        <option value="marketplace">Live on marketplace</option>
        <option value="website">Live on own website</option>
        <option value="hidden">Not visible</option>
      </select>
      <button class="btn btn-secondary" :disabled="loading" aria-label="Refresh" title="Refresh" @click="load">
        <RefreshCw :size="16"/><span>Refresh</span>
      </button>
      <slot name="actions"/>
    </div>

    <p v-if="message" class="ml-notice" role="status">
      <BadgeCheck :size="17"/>{{ message }}<button aria-label="Dismiss" @click="message=''"><X :size="16"/></button>
    </p>
    <p v-if="(error || actionError) && !editor" class="ml-error" role="alert">
      <CircleAlert :size="17"/>{{ error || actionError }}
      <button v-if="error" class="btn btn-secondary btn-sm" @click="load">Retry</button>
    </p>
    <p v-if="loading" class="ml-empty" role="status">Loading membership listings…</p>
    <template v-else-if="!error">
      <div v-if="!filtered.length" class="ml-empty">
        <Ticket :size="32" aria-hidden="true"/>
        <h2 role="status">{{ linkedListing ? 'Membership listing unavailable' : rows.length ? 'No matching membership listings' : 'No membership listings yet' }}</h2>
        <template v-if="!linkedListing">
          <button v-if="rows.length" class="btn btn-secondary" @click="clearFilters">Clear filters</button>
          <template v-else-if="manage">
            <p>Create a membership listing to set its price, schedule and enrolment options.</p>
            <button class="btn btn-primary" @click="openNewProgram()">Create your first listing</button>
          </template>
        </template>
      </div>
      <template v-else>
        <div class="ml-grid ml-head">
          <span role="status">{{ filtered.length }} {{ filtered.length === 1 ? 'membership' : 'memberships' }}</span>
          <span>Price</span>
          <span title="Free listing"><Store :size="15"/>Marketplace</span>
          <span title="Free on every plan"><Globe :size="15"/>Own website</span>
          <span v-if="manage || canViewMembers" class="ml-action-heading">Actions</span>
        </div>
        <article v-for="p in paginated" :key="p.id" class="ml-grid ml-listing">
          <div class="ml-identity">
            <img v-if="hasPhoto(p.photo_url)" :src="p.photo_url" alt="" loading="lazy" @error="failedImages.add(p.photo_url)"/>
            <svg v-else class="ml-placeholder" viewBox="0 0 56 56" aria-hidden="true">
              <rect x="14" y="13" width="32" height="23" rx="4.5" fill="#25b8a5" transform="rotate(12 30 24)"/>
              <g transform="rotate(-11 27 30)">
                <rect x="9" y="18" width="36" height="25" rx="5" fill="#7951db" stroke="var(--purple-bg)" stroke-width="1.5"/>
                <path d="M10 36Q24 29 44 26V38Q44 42 40 42H14Q10 42 10 38Z" fill="#6035bd"/>
                <path d="m19 24 1.9 4.1 4.4.5-3.3 3 .9 4.2-3.9-2.1-3.8 2.1.9-4.2-3.2-3 4.3-.5Z" fill="#ffdc70"/>
                <path d="M29 27h10m-10 5h6" stroke="white" stroke-width="2" stroke-linecap="round"/>
              </g>
            </svg>
            <div>
              <h2>{{ p.name }}</h2>
              <p>{{ p.business_name }}</p>
              <p class="ml-location"><MapPin :size="13"/>{{ p.venue_name || 'Choose a venue' }}</p>
            </div>
          </div>
          <div class="ml-price">
            <template v-if="p.listing_details?.promotion === 'package'">
              <small v-if="isDatedCourse(p.listing_details)">
                Fixed dates<template v-if="p.listing_details.package_payments !== 'upfront' && p.listing_details.package_months > 0"> · {{ p.listing_details.package_months }} instalments</template>
              </small>
              <small v-else>{{ p.listing_details.package_months }}-month package</small>
              <span v-if="p.listing_details.package_payments !== 'upfront' && p.listing_details.package_monthly_price > 0">
                <bdi>{{ p.currency }} {{ Number(p.listing_details.package_monthly_price).toLocaleString() }}</bdi> monthly
              </span>
              <span v-if="p.listing_details.package_payments !== 'monthly' && p.listing_details.package_upfront_price > 0">
                <bdi>{{ p.currency }} {{ Number(p.listing_details.package_upfront_price).toLocaleString() }}</bdi> upfront
              </span>
            </template>
            <template v-else-if="Number(p.monthly_price) > 0">
              <bdi>{{ p.currency }} {{ Number(p.monthly_price).toLocaleString() }}</bdi>
              <small>{{ pricePeriod(p) }}</small>
            </template>
            <small v-else>Price not set</small>
          </div>
          <div class="ml-placement">
            <span>Marketplace</span>
            <strong :data-state="membershipMarketplaceStatus(p)">
              <component :is="statusIcons[membershipMarketplaceStatus(p)] || EyeOff" :size="14"/>
              {{ membershipMarketplaceStatus(p) }}
            </strong>
            <small v-if="p.marketplace_live && pendingListingContent(p)" class="ml-review">Update in review</small>
          </div>
          <div class="ml-placement">
            <span>Own website</span>
            <strong :data-state="p.website_live ? 'Live' : 'Not visible'">
              <BadgeCheck v-if="p.website_live" :size="14"/><EyeOff v-else :size="14"/>
              {{ p.website_live ? 'Live' : 'Not visible' }}
            </strong>
          </div>
          <div v-if="manage || canViewMembers" class="ml-actions">
            <router-link v-if="canViewMembers" :to="`/subscriptions?program=${p.id}`" :aria-label="'Members of ' + p.name"><Users :size="15"/>Members</router-link>
            <button v-if="manage" :aria-label="'Edit listing ' + p.name" @click="openEditProgram(p)"><Pencil :size="15"/>Edit listing</button>
          </div>
        </article>
        <PaginationBar v-if="!linkedListing" :page="page" :per-page="perPage" :total-pages="totalPages"
          :total="filtered.length" :visible-pages="visiblePages" @update:per-page="perPage=$event" @go-to="changePage"/>
      </template>
    </template>
  </section>
  <MembershipListingEditor v-if="editor" :program="form" :can-manage-fees="isSuperAdmin" :venues="venues" :cities="cities" :countries="countries"
    @saved="saved" @close="editor=false" @venue-created="venue => { if (!venues.some(v => String(v.id) === String(venue.id))) venues.push(venue) }"/>
</template>
<style scoped>
.ml-page {
  container:memberships / inline-size;
  margin-top:18px;
  scroll-margin-block-start:150px;
  border:1px solid var(--border);
  border-radius:14px;
  background:var(--surface);
  color:var(--text);
  box-shadow:var(--shadow-sm);
  font-size:13px;
}
.ml-page:focus { outline:none }
.ml-page svg { flex:none }
.ml-toolbar,.ml-actions,.ml-head span,.ml-identity,.ml-location,.ml-placement strong,.ml-linked a,.ml-notice,.ml-error {
  display:flex;align-items:center;gap:8px;
}
.ml-toolbar { padding:18px 20px;gap:10px }
.ml-linked { flex-wrap:wrap;justify-content:space-between;overflow-wrap:anywhere }
.ml-linked a { color:var(--primary-ink);font-weight:600 }
.ml-linked a:hover { text-decoration:underline }
[dir=rtl] .ml-linked svg { transform:scaleX(-1) }
.ml-search { min-width:0;flex:1;position:relative }
.ml-search svg { position:absolute;inset-inline-start:13px;top:50%;transform:translateY(-50%);color:var(--text-muted);pointer-events:none }
.ml-search input[type=search],.ml-toolbar select { height:42px;border-radius:9px;min-width:0 }
.ml-search input[type=search] { padding-inline-start:39px }
.ml-toolbar select { width:205px;cursor:pointer }
.ml-grid {
  display:grid;align-items:center;gap:14px;overflow-wrap:anywhere;
  grid-template-columns:minmax(0,1fr) minmax(110px,12%) minmax(163px,16%) minmax(113px,12%) 208px;
  padding:16px 20px;border-top:1px solid var(--border);
}
.ml-head { background:var(--bg-subtle);color:var(--text-secondary);font-size:12px;font-weight:600;padding-block:11px }
.ml-head .ml-action-heading { justify-self:end }
.ml-listing:hover { background:color-mix(in srgb,var(--primary-soft) 25%,var(--surface)) }
.ml-identity { gap:14px }
.ml-identity img,.ml-placeholder { width:52px;height:52px;object-fit:cover;border-radius:11px;flex:none;background:var(--purple-bg) }
.ml-identity h2 { font-size:15px;line-height:1.4;margin:0 0 4px;letter-spacing:-.15px }
.ml-identity p,.ml-price,.ml-placement span,.ml-listing small {
  font-size:12px;color:var(--text-muted);margin:0;line-height:1.5;
}
.ml-identity p:first-of-type { color:var(--text-secondary) }
.ml-location { gap:4px;align-items:baseline }
.ml-location svg { align-self:flex-start;margin-top:2px }
.ml-price,.ml-placement { display:flex;flex-direction:column;align-items:flex-start;gap:4px }
.ml-price bdi { font-weight:650;color:var(--text);font-size:13px;font-variant-numeric:tabular-nums }
.ml-placement span { display:none }
.ml-placement strong { max-width:100%;gap:5px;font-size:12px;font-weight:550;line-height:1.4;padding:5px 8px;border-radius:7px;background:var(--bg-subtle);color:var(--text-secondary) }
.ml-placement [data-state="Live"] { color:var(--positive-ink);background:var(--positive-bg) }
.ml-placement [data-state="Paused by Bookboll"] { color:var(--warning-ink);background:var(--warning-bg) }
.ml-placement [data-state="Changes required"] { color:var(--danger-ink);background:var(--danger-bg) }
.ml-placement [data-state="Awaiting review"] { color:var(--primary-ink);background:var(--primary-soft) }
.ml-placement [data-state="Draft"] { color:var(--purple-ink);background:var(--purple-bg) }
.ml-placement .ml-review { color:var(--primary-ink);font-weight:550 }
.ml-actions { justify-content:flex-end }
.ml-actions>* { display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:37px;padding:8px;font-size:13px;font-weight:600;line-height:1.4;border-radius:8px }
.ml-actions a { background:var(--surface);border:1px solid var(--border) }
.ml-actions a:hover { border-color:var(--border-strong);background:var(--surface-hover) }
.ml-actions button { color:var(--primary-ink);background:var(--primary-soft) }
.ml-actions button:hover { color:white;background:var(--primary) }
.ml-empty { border-top:1px solid var(--border);margin:0;text-align:center;padding:42px 18px;color:var(--text-muted) }
.ml-empty svg { color:var(--purple-ink) }
.ml-empty h2 { font-size:17px;margin:10px 0 }
.ml-empty button { margin-top:10px }
.ml-notice,.ml-error { margin:0 16px 16px;padding:12px;border-radius:9px;overflow-wrap:anywhere }
.ml-notice { background:var(--positive-bg);color:var(--positive-ink) }
.ml-error { background:var(--danger-bg);color:var(--danger-ink) }
.ml-notice button,.ml-error button { margin-inline-start:auto;padding:5px }
.ml-page :deep(.pagination-bar) { padding:15px 20px;border-top:1px solid var(--border) }
@container memberships (max-width: 1010px) {
  .ml-grid { grid-template-columns:minmax(0,1fr) 110px 158px 110px 108px;gap:10px;padding-inline:14px }
  .ml-actions { flex-direction:column;gap:6px;align-items:stretch }
  .ml-head .ml-action-heading { justify-self:center }
  .ml-identity { gap:10px }
  .ml-identity img,.ml-placeholder { width:44px;height:44px }
  .ml-toolbar button.btn { padding-inline:12px }
  .ml-toolbar button.btn span { display:none }
}
@container memberships (width > 815px) {
  .ml-readonly .ml-grid { grid-template-columns:minmax(0,1fr) 16% 21% 15% }
}
@container memberships (max-width: 815px) {
  .ml-toolbar { flex-wrap:wrap;padding:14px }
  .ml-toolbar :slotted(.cf-catalog-actions) { flex:1 0 100% }
  .ml-head { display:none }
  .ml-listing { grid-template-columns:minmax(0,1fr) minmax(0,.8fr) 210px;gap:12px;padding:16px }
  .ml-identity { grid-column:1/3 }
  .ml-price { align-items:flex-end;text-align:end }
  .ml-placement span { display:block }
  .ml-actions { flex-direction:row;gap:8px }
}
@container memberships (max-width: 590px) {
  .ml-toolbar { gap:8px;padding:12px }
  .ml-search { flex:1 0 100% }
  .ml-toolbar select { width:auto;flex:1 }
  .ml-listing { grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:12px 8px;padding:16px 14px }
  .ml-identity,.ml-price,.ml-actions { grid-column:1/-1 }
  .ml-price { flex-direction:row;gap:3px 8px;align-items:baseline;text-align:start;flex-wrap:wrap }
  .ml-placement { align-self:start }
  .ml-actions>* { flex:1;min-height:42px;padding:8px 4px }
  .ml-page :deep(.pagination-bar) { padding:12px 10px }
}
</style>
