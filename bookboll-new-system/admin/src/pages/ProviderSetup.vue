<script setup>
import { computed, defineAsyncComponent, nextTick, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowRight, CalendarDays, ChevronLeft, ChevronRight, CircleCheck, Clock3, IdCard, MapPin, Pencil, Plus, Search, Store, X } from 'lucide-vue-next'
import PickerSelect from '../components/PickerSelect.vue'
import { apiFetch } from '../lib/api.js'
import { firstError } from '../lib/venues.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { setupState, rememberSetup, completeSetup, setupAvailability, setupListings, venueForSetup } from '../lib/providerSetup.js'
import SetupThemeToggle from '../components/SetupThemeToggle.vue'
import SetupCourt from '../components/SetupCourt.vue'
import LocationModal from '../components/LocationModal.vue'
import '../styles/providerSetup.css'

const Listings = defineAsyncComponent(() => import('./Listings.vue'))
const MembershipListingEditor = defineAsyncComponent(() => import('../components/MembershipListingEditor.vue'))
const Brand = defineAsyncComponent(() => import('./Brand.vue'))
const { currentUser } = useCurrentUser()
const router = useRouter()
const account = currentUser.value
const catalogue = ref({venues:[],listings:[],countries:[],cities:[]})
const listings = ref([]), venueId = ref(''), openVenue = ref(false), program = ref(null)
const editor = ref(''), saved = ref(''), error = ref(''), loading = ref(true), heading = ref(null)
const localListings = computed(() => listings.value.filter(row => row.venue === venueId.value))
const hasListing = computed(() => listings.value.some(row=>!row.draft))
const venues = computed(() => catalogue.value.venues)
const available = computed(() => setupAvailability(venues.value.find(v=>String(v.id)===venueId.value),catalogue.value.cities))
const bookingId = ref(null), recent = ref(''), query = ref(''), page = ref(0)
const pageSize = 4
const matches = computed(() => {
  const term = query.value.trim().toLowerCase()
  return localListings.value.filter(row => (row.name + ' ' + row.kind).toLowerCase().includes(term))
    .sort((a,b) => Number(b.kind+b.id === recent.value) - Number(a.kind+a.id === recent.value))
})
const pages = computed(() => Math.ceil(matches.value.length / pageSize))
const visibleRows = computed(() => matches.value.slice(page.value*pageSize, (page.value+1)*pageSize))
function clearListingFilter() {
  query.value = ''
  page.value = 0
}
const venueChoices = computed(() => venues.value.map(venue => {
  const city = catalogue.value.cities?.find(item => String(item.id) === String(venue.city_id))
  const country = catalogue.value.countries?.find(item => String(item.id) === String(venue.country_id))
  return { value:String(venue.id), label:venue.name, sub:[city?.name,country?.name].filter(Boolean).join(', ') }
}))
let firstVisit = true

async function refresh() {
  loading.value = true
  error.value = ''
  const resume = setupState(account)
  try {
    const [reference, members] = await Promise.all([
      apiFetch('/admin/reference-data'),apiFetch('/admin/membership-listings'),
    ])
    if (!reference.success || !Array.isArray(reference.data?.venues) || !Array.isArray(reference.data?.listings))
      throw new Error(firstError(reference,'Unable to load your venues.'))
    if (!members.success || !Array.isArray(members.data?.programs))
      throw new Error(firstError(members,'Unable to load your memberships.'))
    catalogue.value = reference.data
    listings.value = setupListings(reference.data,members.data.programs)
    if (page.value >= pages.value) page.value = 0
    venueId.value = venueForSetup(venues.value,venueId.value || resume?.venue)
    if (firstVisit) {
      if (!venues.value.length) openVenue.value = true
      else if (resume?.website && hasListing.value) editor.value = 'website'
      firstVisit = false
    }
    rememberSetup(account,venueId.value,editor.value==='website')
  } catch (e) {
    error.value = e.message || 'Could not load your venues.'
  } finally {
    loading.value = false
    await nextTick()
    if (!editor.value && !openVenue.value) heading.value?.focus()
  }
}
onMounted(refresh)

function chooseVenue(id = venueId.value) {
  clearListingFilter()
  venueId.value = String(id)
  saved.value = ''
  rememberSetup(account,venueId.value)
}
function venueAdded(venue) {
  if (!venue?.id) return
  venueId.value = String(venue.id)
  if (!venues.value.some(v=>String(v.id)===venueId.value)) catalogue.value.venues.push(venue)
  chooseVenue()
  // A nested venue response has no membership rates. Load those before
  // pricing without unmounting the membership the owner is working on.
  if (editor.value === 'membership') refresh()
}
async function venueSaved(venue) {
  openVenue.value = false
  venueAdded(venue)
  saved.value = 'Venue saved'
  await refresh()
}
function startBooking(id = null) {
  bookingId.value = id
  editor.value = 'booking'
}
function startMembership(listing) {
  program.value = listing || {location_id:venueId.value}
  editor.value = 'membership'
}
function returnToListings() {
  editor.value = ''
  program.value = null
  bookingId.value = null
  saved.value = ''
  rememberSetup(account,venueId.value)
  return refresh()
}
function listingSaved(row,draft = false) {
  recent.value = (editor.value === 'booking' ? 'Booking' : 'Membership') + row?.id
  clearListingFilter()
  if (row?.location_id) venueId.value = String(row.location_id)
  returnToListings()
  saved.value = draft ? 'Membership draft saved' : 'Listing saved'
}
function openSite() {
  if (!hasListing.value) return
  rememberSetup(account,venueId.value,true)
  editor.value = 'website'
  window.scrollTo(0,0)
}
function finish() {
  completeSetup(account)
  router.replace('/admin')
}
</script>

<template>
  <Brand v-if="editor==='website'" guided @setup-back="returnToListings" @setup-finished="finish" />
  <Listings v-else-if="editor==='booking'" guided :setup-listing-id="bookingId" :setup-venue-id="venueId" @setup-close="returnToListings" @setup-saved="listingSaved" />
  <MembershipListingEditor v-else-if="editor==='membership'" guided :program="program" :venues="venues"
    :countries="catalogue.countries" :cities="catalogue.cities" @venue-created="venueAdded" @close="returnToListings"
    @saved="(draft,row)=>listingSaved(row,draft)" />
  <div v-else class="ps-page" :inert="openVenue">
    <header class="ps-top">
        <div class="ps-owner"><Store :size="19"/>{{ account.business_name }}</div>
        <SetupThemeToggle />
        <router-link class="ps-link" to="/admin" aria-label="Finish later">Finish later <X :size="16"/></router-link>
    </header>
    <section class="ps-sheet" :aria-busy="loading">
      <p v-if="loading" class="ps-wait" role="status">Loading your venues…</p>
      <div v-else-if="error" class="ps-wait"><p class="ps-error" role="alert">{{ error }}</p><button type="button" class="ps-link" @click="refresh">Try again</button></div>
      <template v-else>
        <div class="ps-heading"><h1 ref="heading" tabindex="-1">{{ !venues.length ? 'Add a venue' : hasListing ? 'Your listings' : 'Add a listing' }}</h1><SetupCourt /></div>
        <div v-if="saved" class="ps-ok ps-saved" role="status"><CircleCheck :size="16"/>{{ saved }}</div>
        <button v-if="!venues.length" type="button" class="ps-primary" @click="openVenue=true"><MapPin :size="18"/> Add venue/location</button>
        <div v-else class="ps-form">
          <div class="ps-field">
            <div class="ps-venue-row">
              <label for="setup-venue">Venue / location</label>
              <button type="button" class="ps-add" @click="openVenue=true"><Plus :size="16" aria-hidden="true" /> Add venue/location</button>
            </div>
            <PickerSelect input-id="setup-venue" :model-value="venueId" :options="venueChoices"
              placeholder="Choose a venue" create-label="Add venue/location" @update:model-value="chooseVenue" @create="openVenue=true">
              <template #icon><MapPin :size="19" aria-hidden="true" /></template>
            </PickerSelect>
          </div>
          <section v-if="localListings.length" class="ps-catalogue" aria-labelledby="saved-title">
            <h2 id="saved-title">Saved listings <span>{{ localListings.length }}</span></h2>
            <label v-if="localListings.length > pageSize" class="ps-find">
              <Search :size="16" aria-hidden="true" />
              <input v-model="query" type="search" aria-label="Search saved listings" placeholder="Search by name or listing type" @input="page=0" />
            </label>
            <p v-if="!matches.length" class="ps-empty" role="status">No matching listings</p>
            <ul v-else class="ps-saved-list">
              <li v-for="row in visibleRows" :key="row.kind+row.id">
                <span class="ps-kind" :class="{ 'ps-pass': row.kind==='Membership' }">
                  <component :is="row.kind==='Booking' ? CalendarDays : IdCard" :size="20" aria-hidden="true" />
                </span>
                <div class="ps-title">
                  <strong>{{ row.name || row.kind }}</strong>
                  <div class="ps-meta">
                    <span>{{ row.kind }}</span>
                    <span v-if="row.draft" class="ps-status">Draft</span>
                    <span v-else-if="row.pending" class="ps-status ps-pending"><Clock3 :size="13" aria-hidden="true" />Awaiting approval</span>
                    <span v-else-if="row.source.approval_status==='rejected'" class="ps-status ps-rejected">Needs changes</span>
                    <span v-else-if="row.source.approval_status==='approved'" class="ps-status ps-approved"><CircleCheck :size="13" aria-hidden="true" />Approved</span>
                  </div>
                </div>
                <button type="button" class="ps-edit" :disabled="!available[row.kind.toLowerCase()]"
                  :aria-label="(row.draft ? 'Resume ' : 'Edit ') + (row.name || row.kind)"
                  @click="row.kind==='Booking' ? startBooking(row.id) : startMembership(row.source)">
                  <Pencil :size="15" aria-hidden="true"/>{{ row.draft ? 'Resume' : 'Edit' }}
                </button>
              </li>
            </ul>
            <div v-if="pages>1" class="ps-pager">
              <span aria-live="polite">{{ page*pageSize+1 }}–{{ page*pageSize+visibleRows.length }} of {{ matches.length }}</span>
              <button type="button" aria-label="Previous listings" :disabled="!page" @click="page--"><ChevronLeft :size="17" /></button>
              <button type="button" aria-label="Next listings" :disabled="page+1>=pages" @click="page++"><ChevronRight :size="17" /></button>
            </div>
          </section>
          <section class="ps-options-list" aria-label="Add a listing">
            <h2 v-if="localListings.length">Add another listing</h2>
            <button type="button" :disabled="!available.booking" @click="startBooking()">
              <span class="ps-kind"><CalendarDays :size="21" aria-hidden="true" /></span>
              <span>Venue booking<small>{{ available.booking ? 'Courts, rooms and time slots' : 'Unavailable in this city' }}</small></span>
              <ChevronRight :size="18" aria-hidden="true"/>
            </button>
            <button type="button" :disabled="!available.membership" @click="startMembership()">
              <span class="ps-kind ps-pass"><IdCard :size="21" aria-hidden="true" /></span>
              <span>Membership<small>{{ available.membership ? 'Classes, passes and recurring plans' : 'Unavailable in this city' }}</small></span>
              <ChevronRight :size="18" aria-hidden="true"/>
            </button>
          </section>
          <footer v-if="hasListing" class="ps-actions"><button class="ps-primary" type="button" @click="openSite">Edit website <ArrowRight :size="17"/></button></footer>
        </div>
      </template>
    </section>
  </div>
  <LocationModal guided :venue-countries="catalogue.countries" :open="openVenue" @saved="venueSaved" @close="openVenue=false" />
</template>

<style scoped>
.ps-owner,.ps-venue-row,.ps-options-list button,.ps-saved-list li,.ps-add,.ps-edit,.ps-status,.ps-meta,h2 {
  display:flex; align-items:center; gap:10px;
}
.ps-page .ps-top { justify-content:flex-end }
.ps-owner { min-width:0; overflow-wrap:anywhere; font-weight:600; margin-inline-end:auto }
.ps-top .ps-link,.ps-owner svg,.ps-saved-list svg { flex:none }
.ps-owner svg,.ps-field :deep(.psel-trigger > svg:first-child) { color:var(--primary-ink) }
.ps-heading h1 { margin:0 }
.ps-venue-row { justify-content:space-between; flex-wrap:wrap; font-size:14px; font-weight:600 }
.ps-add,.ps-edit {
  gap:6px; background:var(--primary-soft); border:1px solid color-mix(in srgb,var(--primary-ink) 18%,transparent);
  border-radius:10px; color:var(--primary-ink); font:inherit; font-size:13px; font-weight:600; min-height:39px;
  padding:0 12px; cursor:pointer; flex:none;
}
.ps-field :deep(.psel-trigger) {
  height:auto; min-height:52px; gap:11px; padding:10px 14px; border:1px solid var(--border-strong);
  font-size:15px; font-weight:500; text-align:start; border-radius:12px;
}
.ps-field :deep(.psel-value) { white-space:normal; overflow-wrap:anywhere }
.ps-field :deep(.psel-trigger.open) { border-color:var(--primary-ink) }
h2 { margin:0; font-size:14px; font-weight:600; letter-spacing:-.15px; gap:7px }
h2 span { border-radius:8px; padding:2px 7px; background:var(--bg); color:var(--text-secondary); font-size:12px; font-weight:600 }
.ps-options-list,.ps-catalogue,.ps-saved-list { display:grid; grid-template-columns:minmax(0,1fr); gap:10px }
.ps-options-list button,.ps-saved-list li {
  width:100%; padding:14px; background:var(--surface); color:var(--text); border:1px solid var(--border);
  border-radius:14px; text-align:start; font:inherit; font-size:15px; font-weight:600; gap:13px;
}
.ps-options-list button { cursor:pointer }
.ps-form button:disabled { cursor:not-allowed }
.ps-options-list button:enabled:hover,.ps-edit:enabled:hover,.ps-add:hover { background:var(--primary-soft); border-color:var(--primary-ink) }
.ps-kind { display:grid; place-items:center; background:var(--primary-soft); color:var(--primary-ink); width:42px; height:42px; border-radius:12px; flex:none }
.ps-pass { color:var(--purple-ink); background:var(--purple-bg) }
.ps-options-list button > svg { margin-inline-start:auto; color:var(--text-muted); flex:none }
.ps-options-list small { display:block; margin-top:3px; font-weight:400 }
.ps-find,.ps-pager { display:flex; align-items:center; gap:8px; color:var(--text-muted); font-size:13px }
.ps-find { background:var(--bg); border:1px solid var(--border); border-radius:10px; padding-inline:12px }
.ps-find:focus-within { border-color:var(--primary-ink); box-shadow:0 0 0 2px var(--primary-soft) }
.ps-find input[type=search] { flex:1; width:0; height:42px; border:0; background:none; font:inherit; font-size:14px; color:var(--text); padding:0; outline:none; box-shadow:none }
.ps-empty { margin:0; font-size:14px; color:var(--text-muted) }
.ps-pager { justify-content:flex-end }
.ps-pager button { display:grid; place-items:center; background:var(--surface); border:1px solid var(--border); border-radius:10px; width:40px; height:40px; color:var(--primary-ink); cursor:pointer }
.ps-pager button:disabled { color:var(--text-muted); opacity:.5 }
.ps-pager button:enabled:hover { background:var(--primary-soft) }
.ps-saved-list { padding:0; margin:0; list-style:none }
.ps-title { min-width:0; overflow-wrap:anywhere }
.ps-title strong { display:block; font-weight:600; line-height:1.35 }
.ps-meta { flex-wrap:wrap; margin-top:4px; font-size:12px; font-weight:450; color:var(--text-secondary); gap:4px 10px }
.ps-status { gap:4px; font-weight:550; padding:3px 7px; background:var(--bg); border-radius:7px }
.ps-pending { color:var(--warning-ink); background:var(--warning-bg) }
.ps-approved { color:var(--positive-ink); background:var(--positive-bg) }
.ps-rejected { color:var(--danger-ink); background:var(--danger-bg) }
.ps-edit { margin-inline-start:auto; background:var(--surface); border-color:var(--border) }
.ps-saved { margin:-8px 0 12px; font-size:13px }
.ps-page .ps-wait { padding-top:22px }
@media (max-width:540px) {
  .ps-venue-row { gap:5px }
  .ps-options-list button,.ps-saved-list li { padding:12px 10px; gap:10px; font-size:14px }
  .ps-kind { width:36px; height:36px; border-radius:10px }
  .ps-add,.ps-edit { padding:0 9px; min-height:44px }
  .ps-actions .ps-primary { width:100% }
  .ps-page .ps-owner { font-size:14px }
}
@media (max-width:370px) {
  .ps-venue-row { font-size:13px }
  .ps-add,.ps-edit { font-size:12px; padding:0 7px; gap:4px }
  .ps-saved-list .ps-kind { display:none }
}
</style>
