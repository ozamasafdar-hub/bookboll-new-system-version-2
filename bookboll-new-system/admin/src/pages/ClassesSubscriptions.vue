<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Store, RefreshCw } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { loadReferenceData } from '../lib/referenceData.js'
import { firstError } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import MembershipListingEditor from '../components/MembershipListingEditor.vue'
import { isDatedCourse, planIntervals } from '../lib/membershipPlanEditor.js'
const emit = defineEmits(['count'])
const { can, isSuperAdmin } = useCurrentUser(), manage = computed(() => can(CAP.MANAGE_LISTINGS))
const countries = ref([]), cities = ref([])
const rows = ref([]), venues = ref([]), loading = ref(true), error = ref(''), message = ref('')
const route = useRoute()
const router = useRouter()
const query = ref(''), placement = ref('all'), editor = ref(false), form = ref({})
const actionError = ref('')
const linkedListing = computed(() => route.query.listing)
const filtered = computed(() => rows.value.filter(p => (!linkedListing.value || String(p.id) === linkedListing.value) && `${p.name} ${p.venue_name} ${p.business_name}`.toLowerCase().includes(query.value.toLowerCase()) && (placement.value === 'all' || placement.value === 'marketplace' && p.marketplace_live || placement.value === 'website' && p.website_live || placement.value === 'hidden' && !p.marketplace_live && !p.website_live)))
const safeLink = url => /^https?:\/\//i.test(url || '') ? url : null
function status(p) { return p.is_draft ? 'Draft' : ['paused','ineligible'].includes(p.eligibility_status) ? 'Paused by Bookboll' : p.approval_status === 'rejected' ? 'Changes required' : p.status !== 'active' ? 'Hidden' : p.approval_status === 'pending' || p.pending_content ? 'Awaiting review' : p.marketplace_live ? 'Live' : 'Not visible' }
async function load() {
  loading.value = true; error.value = ''
  try {
    const [res, refs] = await Promise.all([apiFetch('/admin/membership-listings'), loadReferenceData()])
    if (!res.success) throw new Error(firstError(res))
    rows.value = res.data.programs || []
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
  <section class="ml-page" aria-label="Membership listings">
    <div v-if="linkedListing" class="ml-toolbar"><strong>Membership listing #{{linkedListing}}</strong><router-link to="/listings?type=membership">All membership listings</router-link></div>
    <div v-else class="ml-toolbar"><input v-model="query" type="search" aria-label="Search membership listings" placeholder="Search listing, venue or business…"/><select v-model="placement" aria-label="Listing placement"><option value="all">All placements</option><option value="marketplace">Live on marketplace</option><option value="website">Live on own website</option><option value="hidden">Not visible</option></select><button class="btn btn-secondary" :disabled="loading" @click="load"><RefreshCw :size="15"/> Refresh</button></div>
    <p v-if="message" class="ml-notice" role="status">{{ message }}</p><p v-if="(error || actionError) && !editor" class="ml-error" role="alert">{{ error || actionError }} <button v-if="error" class="btn btn-secondary btn-sm" @click="load">Retry</button></p>
    <p v-if="loading" class="ml-empty">Loading membership listings…</p>
    <template v-else-if="!error">
      <div v-if="!filtered.length" class="ml-empty"><h2>{{ rows.length ? 'No matching membership listings' : 'No membership listings yet' }}</h2><p v-if="!rows.length">Create a membership listing to set its price, schedule and enrolment options.</p><button v-if="manage && !rows.length" class="btn btn-primary" @click="openNewProgram()">Create your first listing</button></div>
      <article v-for="p in filtered" :key="p.id" class="ml-listing">
        <div class="ml-identity"><img v-if="safeLink(p.photo_url)" :src="p.photo_url" alt=""/><div v-else class="ml-placeholder"><Store :size="24"/></div><div><h2>{{ p.name }}</h2><p>{{ p.business_name }} · {{ p.venue_name || 'Choose a venue' }}</p><small v-if="p.listing_details?.promotion==='package'"><template v-if="isDatedCourse(p.listing_details)">Fixed programme dates<template v-if="p.listing_details.package_payments!=='upfront' && p.listing_details.package_months>0"> · {{p.listing_details.package_months}} instalments</template></template><template v-else>{{p.listing_details.package_months}}-month package</template><span v-if="p.listing_details.package_payments!=='upfront' && p.listing_details.package_monthly_price>0"> · {{p.currency}} {{Number(p.listing_details.package_monthly_price).toLocaleString()}} monthly</span><span v-if="p.listing_details.package_payments!=='monthly' && p.listing_details.package_upfront_price>0"> · {{p.currency}} {{Number(p.listing_details.package_upfront_price).toLocaleString()}} upfront</span></small><small v-else-if="Number(p.monthly_price)>0">{{ p.currency }} {{ Number(p.monthly_price).toLocaleString() }} {{ p.billing_interval==='session' ? 'for the pack' : 'per '+(planIntervals[p.billing_interval]?.toLowerCase() || p.billing_interval) }}</small></div></div>
        <div class="ml-placement"><span>Marketplace</span><strong :class="{live:p.marketplace_live}">{{ !p.show_on_marketplace ? 'Not selected' : status(p) }}</strong><small>Free listing</small></div>
        <div class="ml-placement"><span>Own website</span><strong :class="{live:p.website_live}">{{ p.website_live ? 'Live' : 'Not visible' }}</strong><small>Free on every plan</small></div>
        <div class="ml-actions"><router-link class="btn btn-secondary btn-sm" :to="`/subscriptions?program=${p.id}`">Members</router-link><button v-if="manage" class="btn btn-primary btn-sm" @click="openEditProgram(p)">Edit listing</button></div>
      </article>
    </template>

  </section>
  <MembershipListingEditor v-if="editor" :program="form" :can-manage-fees="isSuperAdmin" :venues="venues" :cities="cities" :countries="countries" @saved="saved" @close="editor=false" @venue-created="venue => { if (!venues.some(v => String(v.id) === String(venue.id))) venues.push(venue) }"/>
</template>
<style scoped>
.ml-toolbar,.ml-actions{display:flex;align-items:center;gap:12px}
.ml-page p{font-size:13px;color:var(--text-muted);line-height:1.6;margin:6px 0}
.ml-toolbar{margin:20px 0}.ml-toolbar input{max-width:460px;flex:1}.ml-toolbar select{max-width:220px}
.ml-listing{display:grid;grid-template-columns:minmax(260px,1.6fr) 1fr 1fr auto;gap:20px;padding:22px 20px;border:1px solid var(--border);border-radius:10px;margin-bottom:12px;background:var(--surface);align-items:center}
.ml-identity{display:flex;gap:14px;align-items:center}.ml-identity img,.ml-placeholder{width:64px;height:64px;object-fit:cover;border-radius:8px;flex-shrink:0;background:var(--bg);display:grid;place-items:center}
.ml-listing h2{font-size:15px;margin:0}.ml-listing small{display:block;color:var(--text-muted);font-size:11px;line-height:1.6}.ml-placement{display:flex;flex-direction:column;gap:5px;font-size:12px}.ml-placement>span{color:var(--text-muted)}.ml-placement strong{font-size:13px}.live{color:var(--success-ink,#0c9980)}.ml-actions{flex-wrap:wrap}
.ml-empty{padding:50px 24px;text-align:center;border:1px dashed var(--border);border-radius:10px}.ml-empty h2{font-size:20px}.ml-empty button{margin-top:14px}
.ml-notice{padding:15px;border:1px solid var(--border);background:var(--bg);border-radius:8px;margin:16px 0;font-size:12px}.ml-error{color:var(--danger-ink,#df6060);padding:12px 0}
@media(max-width:1150px){.ml-listing{grid-template-columns:1.5fr 1fr}.ml-actions{grid-column:2}.ml-identity{grid-row:span 2}}
@media(max-width:650px){.ml-toolbar{flex-direction:column;align-items:stretch}.ml-toolbar input,.ml-toolbar select{max-width:none}.ml-listing{grid-template-columns:1fr 1fr}.ml-identity{grid-row:auto;grid-column:1/-1}.ml-actions{grid-column:1/-1}}
</style>
