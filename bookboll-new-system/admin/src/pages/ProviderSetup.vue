<script setup>
import { computed, defineAsyncComponent, nextTick, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowRight, CalendarDays, ChevronRight, CircleCheck, IdCard, MapPin, Plus, Store, X } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { firstError } from '../lib/venues.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { notifySetupChanged } from '../lib/overview.js'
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
const drafts = computed(() => localListings.value.filter(row=>row.draft && row.kind==='Membership'))
const currentRows = computed(() => localListings.value.filter(row=>!row.draft))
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

function chooseVenue() {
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
  notifySetupChanged()
}
async function venueSaved(venue) {
  openVenue.value = false
  venueAdded(venue)
  saved.value = 'Venue saved'
  await refresh()
}
function startMembership(draft) {
  program.value = draft || {location_id:venueId.value}
  editor.value = 'membership'
}
function returnToListings() {
  editor.value = ''
  program.value = null
  saved.value = ''
  rememberSetup(account,venueId.value)
  return refresh()
}
function listingSaved(row,draft = false) {
  if (row?.location_id) venueId.value = String(row.location_id)
  notifySetupChanged()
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
  notifySetupChanged()
  router.replace('/admin')
}
</script>

<template>
  <Brand v-if="editor==='website'" guided @setup-back="returnToListings" @setup-finished="finish" />
  <Listings v-else-if="editor==='booking'" guided :setup-venue-id="venueId" @setup-close="returnToListings" @setup-saved="listingSaved" />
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
        <button v-if="!venues.length" type="button" class="ps-primary" @click="openVenue=true"><MapPin :size="18"/> Add venue</button>
        <div v-else class="ps-form">
          <div class="ps-field">
            <div class="ps-venue-row"><label for="setup-venue">Venue</label><button type="button" class="ps-link" @click="openVenue=true"><Plus :size="16"/> Add venue</button></div>
            <select id="setup-venue" v-model="venueId" @change="chooseVenue">
              <option v-for="venue in venues" :key="venue.id" :value="String(venue.id)">{{ venue.name }}</option>
            </select>
          </div>
          <ul v-if="localListings.length" class="ps-saved-list" aria-label="Listings at this venue">
            <li v-for="row in currentRows" :key="row.kind+row.id">
              <component :is="row.kind==='Booking'?CalendarDays:IdCard" :size="17" />
              <span>{{ row.name }}<small>{{ row.kind }}{{ row.pending ? ' · Awaiting approval' : '' }}</small></span>
            </li>
            <li v-for="row in drafts" :key="row.kind+row.id"><IdCard :size="17"/><span>{{ row.name || 'Membership' }}<small>Draft</small></span>
              <button type="button" class="ps-link" :disabled="!available.membership" @click="startMembership(row.source)">Resume</button></li>
          </ul>
          <div class="ps-options-list">
            <button type="button" :disabled="!available.booking" @click="editor='booking'">
              <CalendarDays :size="21"/><span>Venue booking<small>{{ available.booking ? 'Courts, rooms and time slots' : 'Unavailable in this city' }}</small></span><ChevronRight :size="18"/>
            </button>
            <button type="button" :disabled="!available.membership" @click="startMembership()">
              <IdCard :size="21"/><span>Membership<small>{{ available.membership ? 'Classes, passes and recurring plans' : 'Unavailable in this city' }}</small></span><ChevronRight :size="18"/>
            </button>
          </div>
          <footer v-if="hasListing" class="ps-actions"><button class="ps-primary" type="button" @click="openSite">Edit website <ArrowRight :size="17"/></button></footer>
        </div>
      </template>
    </section>
  </div>
  <LocationModal guided :venue-countries="catalogue.countries" :open="openVenue" @saved="venueSaved" @close="openVenue=false" />
</template>

<style scoped>
.ps-owner,.ps-venue-row,.ps-options-list button,.ps-saved-list li { display:flex; align-items:center; gap:10px }
.ps-venue-row { justify-content:space-between; font-size:14px; font-weight:550 }
.ps-owner { min-width:0; overflow-wrap:anywhere; font-weight:600 }
.ps-top .ps-link,.ps-owner svg,.ps-saved-list svg { flex:none }
.ps-owner svg,.ps-saved-list svg { color:var(--primary-ink) }
.ps-options-list { display:grid; gap:12px }
.ps-options-list button { width:100%; padding:16px; background:var(--surface); color:var(--text); border:1px solid var(--border); border-radius:14px; text-align:start; cursor:pointer; font:inherit; font-size:15px; font-weight:600; gap:14px }
.ps-form button:disabled { cursor:not-allowed }
.ps-options-list button:enabled:hover { background:var(--bg-subtle); border-color:var(--primary-ink) }
.ps-options-list svg:first-child { background:var(--primary-soft); color:var(--primary-ink); padding:11px; border-radius:12px; flex:none; box-sizing:content-box }
.ps-options-list button+button svg:first-child { color:var(--purple-ink); background:var(--purple-bg) }
.ps-options-list svg:last-child { margin-inline-start:auto; color:var(--text-muted); flex:none }
.ps-options-list small,.ps-saved-list small { display:block; margin-top:3px }
.ps-saved-list { padding:0; margin:0; max-height:200px; overflow:auto }
.ps-saved-list li { padding:9px 2px; font-size:14px; overflow-wrap:anywhere; border-bottom:1px solid var(--border) }
.ps-saved-list .ps-link { margin-inline-start:auto }
.ps-saved { margin:-8px 0 8px; font-size:13px }
.ps-page .ps-wait { padding-top:22px }
</style>
