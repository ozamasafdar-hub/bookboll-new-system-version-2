<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { Plus, Store, RefreshCw } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { loadReferenceData } from '../lib/referenceData.js'
import { firstError } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import MembershipListingEditor from '../components/MembershipListingEditor.vue'
import { isDatedCourse, planIntervals } from '../lib/membershipPlanEditor.js'
const props = defineProps({ embedded: Boolean }), emit = defineEmits(['saved'])
const { can, isSuperAdmin } = useCurrentUser(), manage = computed(() => can(CAP.MANAGE_LISTINGS))
const countries = ref([]), cities = ref([])
const rows = ref([]), venues = ref([]), loading = ref(true), error = ref(''), message = ref('')
const route = useRoute()
const query = ref(''), placement = ref('all'), editor = ref(false), form = ref({})
const linkedListing = computed(() => !props.embedded && route.query.listing)
const filtered = computed(() => rows.value.filter(p => (!linkedListing.value || String(p.id) === linkedListing.value) && `${p.name} ${p.venue_name} ${p.business_name}`.toLowerCase().includes(query.value.toLowerCase()) && (placement.value === 'all' || placement.value === 'marketplace' && p.marketplace_live || placement.value === 'website' && p.website_live || placement.value === 'hidden' && !p.marketplace_live && !p.website_live)))
const safeLink = url => /^https?:\/\//i.test(url || '') ? url : null
function status(p) { return p.is_draft ? 'Draft' : ['paused','ineligible'].includes(p.eligibility_status) ? 'Paused by Bookboll' : p.approval_status === 'rejected' ? 'Changes required' : p.status !== 'active' ? 'Hidden' : p.approval_status === 'pending' || p.pending_content ? 'Awaiting review' : p.marketplace_live ? 'Live' : 'Not visible' }
async function load() {
  loading.value = true; error.value = ''
  try { const [res, refs] = await Promise.all([apiFetch('/admin/membership-listings'), loadReferenceData()]); if (!res.success) throw new Error(firstError(res)); rows.value = res.data.programs || []; venues.value = refs.venues; countries.value = refs.countries; cities.value=refs.cities }
  catch(e) { error.value = e.message } finally { loading.value = false }
}
onMounted(async () => { await load(); if (route.query.new === '1' && manage.value) openNewProgram() })
function openEditProgram(program) {form.value=program; editor.value=true; error.value=''}
function openNewProgram(locationId) {openEditProgram({location_id:locationId || ''})}
function openDuplicateProgram(p) {openEditProgram({...p,id:null,uuid:null,marketplace_commission_rate:null,website_commission_rate:null,offline_commission_rate:null,name:p.name+' (copy)',is_draft:true,show_on_provider_site:true,listing_subscription:null,listing_invoices:[]})}
defineExpose({openNewProgram,openEditProgram,openDuplicateProgram})
async function saved(draft) {
  editor.value=false
  message.value=draft?'Draft saved.':'Membership listing saved.'
  await load()
  emit('saved')
}
</script>
<template>
  <div v-if="!embedded" class="page ml-page">
    <header class="ml-header"><div><h1>Membership listings</h1><p>Sell memberships online and manage your members and collections.</p></div><button v-if="manage" class="btn btn-primary" @click="openNewProgram()"><Plus :size="16"/> Add membership listing</button></header>
    <p class="ml-notice">Open a listing to see its online and offline rates. Use the member register to record a collection or share a payment link. <router-link to="/subscriptions">Open member register</router-link></p>
    <div v-if="linkedListing" class="ml-toolbar"><strong>Membership listing #{{linkedListing}}</strong><router-link to="/memberships">All membership listings</router-link></div>
    <div v-else class="ml-toolbar"><input v-model="query" type="search" aria-label="Search membership listings" placeholder="Search listing, venue or business…"/><select v-model="placement" aria-label="Listing placement"><option value="all">All placements</option><option value="marketplace">Live on marketplace</option><option value="website">Live on own website</option><option value="hidden">Not visible</option></select><button class="btn btn-secondary" :disabled="loading" @click="load"><RefreshCw :size="15"/> Refresh</button></div>
    <p v-if="message" class="ml-notice" role="status">{{ message }}</p><p v-if="error && !editor" class="ml-error" role="alert">{{ error }}</p>
    <p v-if="loading" class="ml-empty">Loading membership listings…</p>
    <template v-else>
      <div v-if="!filtered.length" class="ml-empty"><h2>{{ rows.length ? 'No matching listings' : 'Let customers find your academy' }}</h2><p>Set up a membership, its billing terms and where customers can join.</p><button v-if="manage && !rows.length" class="btn btn-primary" @click="openNewProgram()">Create your first listing</button></div>
      <article v-for="p in filtered" :key="p.id" class="ml-listing">
        <div class="ml-identity"><img v-if="safeLink(p.photo_url)" :src="p.photo_url" alt=""/><div v-else class="ml-placeholder"><Store :size="24"/></div><div><h2>{{ p.name }}</h2><p>{{ p.business_name }} · {{ p.venue_name || 'Choose a venue' }}</p><small v-if="p.listing_details?.promotion==='package'"><template v-if="isDatedCourse(p.listing_details)">Fixed programme dates<template v-if="p.listing_details.package_payments!=='upfront' && p.listing_details.package_months>0"> · {{p.listing_details.package_months}} instalments</template></template><template v-else>{{p.listing_details.package_months}}-month package</template><span v-if="p.listing_details.package_payments!=='upfront' && p.listing_details.package_monthly_price>0"> · {{p.currency}} {{Number(p.listing_details.package_monthly_price).toLocaleString()}} monthly</span><span v-if="p.listing_details.package_payments!=='monthly' && p.listing_details.package_upfront_price>0"> · {{p.currency}} {{Number(p.listing_details.package_upfront_price).toLocaleString()}} upfront</span></small><small v-else-if="Number(p.monthly_price)>0">{{ p.currency }} {{ Number(p.monthly_price).toLocaleString() }} {{ p.billing_interval==='session' ? 'for the pack' : 'per '+(planIntervals[p.billing_interval]?.toLowerCase() || p.billing_interval) }}</small></div></div>
        <div class="ml-placement"><span>Marketplace</span><strong :class="{live:p.marketplace_live}">{{ !p.show_on_marketplace ? 'Not selected' : status(p) }}</strong><small>Free listing</small></div>
        <div class="ml-placement"><span>Own website</span><strong :class="{live:p.website_live}">{{ p.website_live ? 'Live' : 'Not visible' }}</strong><small>Free on every plan</small></div>
        <div class="ml-actions"><router-link class="btn btn-secondary btn-sm" :to="`/subscriptions?program=${p.id}`">Members</router-link><button v-if="manage" class="btn btn-primary btn-sm" @click="openEditProgram(p)">Edit listing</button></div>
      </article>
    </template>

  </div>
  <MembershipListingEditor v-if="editor" :program="form" :can-manage-fees="isSuperAdmin" :venues="venues" :cities="cities" :countries="countries" @saved="saved" @close="editor=false"/>
</template>
<style scoped>
.ml-page{max-width:1500px}.ml-header,.ml-toolbar,.ml-actions{display:flex;align-items:center;gap:12px}
.ml-header{justify-content:space-between;gap:24px;margin-bottom:26px}.ml-page h1{font-size:28px}.ml-page p{font-size:13px;color:var(--text-muted);line-height:1.6;margin:6px 0}
.ml-toolbar{margin:20px 0}.ml-toolbar input{max-width:460px;flex:1}.ml-toolbar select{max-width:220px}
.ml-listing{display:grid;grid-template-columns:minmax(260px,1.6fr) 1fr 1fr auto;gap:20px;padding:22px 20px;border:1px solid var(--border);border-radius:10px;margin-bottom:12px;background:var(--surface);align-items:center}
.ml-identity{display:flex;gap:14px;align-items:center}.ml-identity img,.ml-placeholder{width:64px;height:64px;object-fit:cover;border-radius:8px;flex-shrink:0;background:var(--bg);display:grid;place-items:center}
.ml-listing h2{font-size:15px;margin:0}.ml-listing small{display:block;color:var(--text-muted);font-size:11px;line-height:1.6}.ml-placement{display:flex;flex-direction:column;gap:5px;font-size:12px}.ml-placement>span{color:var(--text-muted)}.ml-placement strong{font-size:13px}.live{color:var(--success-ink,#0c9980)}.ml-actions{flex-wrap:wrap}
.ml-empty{padding:50px 24px;text-align:center;border:1px dashed var(--border);border-radius:10px}.ml-empty h2{font-size:20px}.ml-empty button{margin-top:14px}
.ml-notice{padding:15px;border:1px solid var(--border);background:var(--bg);border-radius:8px;margin:16px 0;font-size:12px}.ml-error{color:var(--danger-ink,#df6060);padding:12px 0}
@media(max-width:1150px){.ml-listing{grid-template-columns:1.5fr 1fr}.ml-actions{grid-column:2}.ml-identity{grid-row:span 2}}
@media(max-width:650px){.ml-header,.ml-toolbar{flex-direction:column;align-items:stretch}.ml-toolbar input,.ml-toolbar select{max-width:none}.ml-listing{grid-template-columns:1fr 1fr}.ml-identity{grid-row:auto;grid-column:1/-1}.ml-actions{grid-column:1/-1}}
</style>
