<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { Plus, X, Globe, Phone, Store, RefreshCw } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { loadReferenceData } from '../lib/referenceData.js'
import { createProgram, updateProgram, firstError, setProgramState } from '../lib/subscriptions.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { uploadImage } from '../lib/imageUpload.js'
import BusinessPhoneInput from '../components/BusinessPhoneInput.vue'
import { memberCountry } from '../lib/memberSuite.js'
import { businessPhoneError, normalizeBusinessPhone } from '../lib/businessPhone.js'
import { effectiveGenderPolicy } from '../lib/membershipCategories.js'
const props = defineProps({ embedded: Boolean }), emit = defineEmits(['saved'])
const { can } = useCurrentUser(), manage = computed(() => can(CAP.MANAGE_LISTINGS))
const countries = ref([])
const rows = ref([]), venues = ref([]), loading = ref(true), busy = ref(false), error = ref(''), message = ref('')
const route = useRoute()
const query = ref(''), placement = ref('all'), editor = ref(false), editTab = ref('details'), form = ref({}), original = ref(''), discard = ref(false)
const filtered = computed(() => rows.value.filter(p => `${p.name} ${p.venue_name} ${p.business_name}`.toLowerCase().includes(query.value.toLowerCase()) && (placement.value === 'all' || placement.value === 'marketplace' && p.marketplace_live || placement.value === 'website' && p.website_live || placement.value === 'hidden' && !p.marketplace_live && !p.website_live)))
const safeLink = url => /^https?:\/\//i.test(url || '') ? url : null
const current = computed(() => rows.value.find(p => p.id === form.value.id))
const venue = computed(() => venues.value.find(v => String(v.id) === String(form.value.location_id)))
const phoneIso = computed(() => memberCountry(countries.value.find(c => String(c.id) === String(venue.value?.country_id))?.iso_code))
function status(p) { return p.is_draft ? 'Draft' : ['paused','ineligible'].includes(p.eligibility_status) ? 'Paused by Bookboll' : p.approval_status === 'rejected' ? 'Changes required' : p.status !== 'active' ? 'Hidden' : p.approval_status === 'pending' || p.pending_content ? 'Awaiting review' : p.marketplace_live ? 'Live' : 'Not visible' }
async function load() {
  loading.value = true; error.value = ''
  try { const [res, refs] = await Promise.all([apiFetch('/admin/membership-listings'), loadReferenceData()]); if (!res.success) throw new Error(firstError(res)); rows.value = res.data.programs || []; venues.value = refs.venues; countries.value = refs.countries }
  catch(e) { error.value = e.message } finally { loading.value = false }
}
onMounted(async () => { await load(); if (route.query.new === '1' && manage.value) openNewProgram() })
function openEditProgram(p) {
  form.value = { name: '', location_id: '', description: '', contact_phone: '', schedule_description: '', sport_category: '', coach_name: '', monthly_price: '', currency: 'QAR', billing_interval: 'monthly', photo_url: '', images: [], status: 'active', category: 'academy', audience: 'all', gender_policy: 'mixed', is_draft: false, show_on_marketplace: true, show_on_provider_site: true, ...p, listing_details: { type: 'ongoing', promotion:'none', cancel_mode:'immediate', pause_mode:'disabled', ...(p.listing_details || {}) } }
  form.value.gender_policy = effectiveGenderPolicy(p)
  original.value = JSON.stringify(form.value); editor.value = true; editTab.value = 'details'; error.value = ''; discard.value = false
}
function openNewProgram(locationId) { openEditProgram({ location_id: locationId || '' }) }
function openDuplicateProgram(p) { openEditProgram({ ...p, id: null, uuid: null, name: `${p.name} (copy)`, is_draft: true, show_on_provider_site: true, listing_subscription: null, listing_invoices: [] }) }
defineExpose({ openNewProgram, openEditProgram, openDuplicateProgram })
function close() { if (busy.value) return; if (original.value !== JSON.stringify(form.value)) discard.value = true; else editor.value = false }
function chooseVenue() { if (venue.value?.phone && !form.value.contact_phone) form.value.contact_phone = venue.value.phone }
async function save(draft = false) {
  if (busy.value || !manage.value) return
  error.value = ''
  if (!draft && (!form.value.name.trim() || !venue.value || businessPhoneError(form.value.contact_phone) || !(Number(form.value.monthly_price)>0) || !/^[a-z]{3}$/i.test(form.value.currency))) {
    editTab.value='details'
    error.value='Enter a listing name, venue, international contact number, positive price and three-letter currency.'
    return
  }
  busy.value = true
  try {
    const payload = { ...form.value, contact_phone:normalizeBusinessPhone(form.value.contact_phone), is_draft: draft, status: draft ? 'inactive' : 'active', monthly_price: Number(form.value.monthly_price || 0), location_id: form.value.location_id || null }
    const res = form.value.id ? await updateProgram(form.value.id, payload) : await createProgram(payload)
    if (!res.success) throw new Error(firstError(res))
    message.value = draft ? 'Draft saved.' : 'Listing saved. Check its placement status before sharing.'; editor.value = false; await load(); emit('saved')
  } catch(e) { error.value = e.message } finally { busy.value = false }
}
async function upload(event) {
  const file = event.target.files?.[0]; if (!file) return
  busy.value = true; const res = await uploadImage(file, 'memberships'); busy.value = false
  if (res.error) error.value = res.error; else { form.value.photo_url = res.url; form.value.images = [res.url, ...(form.value.images || []).filter(x => x !== res.url)].slice(0,12) }
}
async function toggle(p) {
  busy.value = true
  try { const res = await setProgramState(p.id, { status: p.status === 'active' ? 'inactive' : 'active' }); if (!res.success) throw new Error(firstError(res)); await load(); emit('saved') } catch(e) { error.value = e.message } finally { busy.value = false }
}
</script>
<template>
  <div v-if="!embedded" class="page ml-page">
    <header class="ml-header"><div><h1>Membership listings</h1><p>Sell memberships online and manage your members and collections.</p></div><button v-if="manage" class="btn btn-primary" @click="openNewProgram()"><Plus :size="16"/> Add membership listing</button></header>
    <p class="ml-notice">Online payments carry a 10% Bookboll fee plus gateway fees. Recorded offline payments carry a 4% fee. <router-link to="/subscriptions">Open member register</router-link></p>
    <div class="ml-toolbar"><input v-model="query" type="search" aria-label="Search membership listings" placeholder="Search listing, venue or business…"/><select v-model="placement" aria-label="Listing placement"><option value="all">All placements</option><option value="marketplace">Live on marketplace</option><option value="website">Live on own website</option><option value="hidden">Not visible</option></select><button class="btn btn-secondary" :disabled="loading" @click="load"><RefreshCw :size="15"/> Refresh</button></div>
    <p v-if="message" class="ml-notice" role="status">{{ message }}</p><p v-if="error && !editor" class="ml-error" role="alert">{{ error }}</p>
    <p v-if="loading" class="ml-empty">Loading membership listings…</p>
    <template v-else>
      <div v-if="!filtered.length" class="ml-empty"><h2>{{ rows.length ? 'No matching listings' : 'Let customers find your academy' }}</h2><p>Add your programme, contact phone and photos. Then choose where it appears.</p><button v-if="manage && !rows.length" class="btn btn-primary" @click="openNewProgram()">Create your first listing</button></div>
      <article v-for="p in filtered" :key="p.id" class="ml-listing">
        <div class="ml-identity"><img v-if="safeLink(p.photo_url)" :src="p.photo_url" alt=""/><div v-else class="ml-placeholder"><Store :size="24"/></div><div><h2>{{ p.name }}</h2><p>{{ p.business_name }} · {{ p.venue_name || 'Choose a venue' }}</p><small><Phone :size="12"/> {{ p.contact_phone || 'Add a contact phone' }}</small></div></div>
        <div class="ml-placement"><span>Marketplace</span><strong :class="{live:p.marketplace_live}">{{ !p.show_on_marketplace ? 'Not selected' : status(p) }}</strong><small>Free listing</small></div>
        <div class="ml-placement"><span>Own website</span><strong :class="{live:p.website_live}">{{ p.website_live ? 'Live' : 'Not visible' }}</strong><small>Free on every plan</small></div>
        <div class="ml-actions"><router-link class="btn btn-secondary btn-sm" :to="`/subscriptions?program=${p.id}`">Members</router-link><button v-if="manage" class="btn btn-primary btn-sm" @click="openEditProgram(p)">Edit listing</button></div>
      </article>
    </template>

  </div>
  <Teleport to="body">
    <div v-if="editor" class="ml-overlay" @click.self="close"><section class="ml-dialog" v-dialog="close" role="dialog" aria-modal="true" aria-labelledby="ml-editor-title"><header><div><h2 id="ml-editor-title">{{ form.id ? 'Edit membership listing' : 'New membership listing' }}</h2><p>Set a price to accept online payments. You can also collect payments in your member register.</p></div><button class="btn btn-secondary btn-icon" aria-label="Close editor" @click="close"><X :size="18"/></button></header>
      <nav class="ml-tabs"><button :class="{active:editTab==='details'}" @click="editTab='details'">1. Listing details</button><button :class="{active:editTab==='information'}" @click="editTab='information'">2. Membership information</button><button :class="{active:editTab==='offers'}" @click="editTab='offers'">3. Offers &amp; policies</button><button :class="{active:editTab==='placement'}" @click="editTab='placement'">4. Visibility</button></nav>
      <form novalidate @submit.prevent="save(false)"><div class="ml-body">
        <div v-show="editTab==='details'" class="ml-fields"><label>Listing name *<input v-model="form.name" required maxlength="150" placeholder="e.g. Monthly gym access or Junior badminton coaching"/></label><label>Venue *<select v-model="form.location_id" @change="chooseVenue"><option value="">Choose a venue</option><option v-for="v in venues" :value="String(v.id)" :key="v.id">{{ v.name }}</option></select></label><div class="ml-wide ml-phone"><label for="membership-phone">Business contact number *</label><BusinessPhoneInput v-model="form.contact_phone" :default-iso="phoneIso" input-id="membership-phone"/><small>For your team’s listing record.</small></div><label class="ml-wide">About this membership<textarea v-model="form.description" rows="4" placeholder="Who it’s for, what’s included and what customers should know."/></label><label>Sport<input v-model="form.sport_category" placeholder="e.g. Football"/></label><label>Category<select v-model="form.category"><option value="academy">Academy</option><option value="gym">Gym</option><option value="class">Classes</option><option value="club">Club / sports association</option><option value="camp">Camp / holiday programme</option><option value="coaching">Personal coaching</option><option value="other">Other membership</option></select></label><label class="ml-wide">Schedule information<textarea v-model="form.schedule_description" rows="2" placeholder="e.g. Ages 8–12 · Sunday and Tuesday, 5–6pm"/><small>Information only. This does not reserve courts or create sessions.</small></label><label>Membership price *<input v-model="form.monthly_price" type="number" min="0.01" step="0.01" required/><small>Amount charged at checkout for one billing period.</small></label><div class="ml-fields"><label>Currency<input v-model="form.currency" maxlength="3"/></label><label>Per<select v-model="form.billing_interval"><option value="monthly">Month</option><option value="weekly">Week</option><option value="yearly">Year</option><option value="session">Session</option><option value="term">Term</option><option value="package">Package</option><option value="day">Day</option></select></label></div><label class="ml-wide">Cover image<input type="file" accept="image/*" :disabled="busy" @change="upload"/><img v-if="safeLink(form.photo_url)" :src="form.photo_url" class="ml-cover" alt="Listing cover preview"/></label></div>
        <div v-show="editTab==='information'" class="ml-fields">
          <label>Membership format<select v-model="form.listing_details.type"><option value="ongoing">Ongoing membership / facility access</option><option value="course">Course / academy term</option><option value="pack">Class or lesson pack</option><option value="camp">Camp / seasonal programme</option><option value="drop_in">Drop-in / single session</option></select></label>
          <label>Access duration<select v-model="form.listing_details.duration_unit"><option :value="undefined">Open-ended</option><option value="days">Days</option><option value="weeks">Weeks</option><option value="months">Months</option></select></label><label v-if="form.listing_details.duration_unit">Number of {{form.listing_details.duration_unit}}<input type="number" min="1" max="3650" step="1" v-model.number="form.listing_details.duration_count"/></label>
          <label>Included sessions (optional)<input type="number" min="1" max="10000" v-model.number="form.listing_details.session_count"/><small>Maximum check-ins across this membership.</small></label>
          <label class="ml-wide">What is included<textarea v-model="form.listing_details.inclusions" maxlength="2000" rows="3" placeholder="Coaching, gym access, equipment, group sessions…"/></label>
          <label>Age group<input v-model="form.listing_details.age_group" maxlength="2000" placeholder="e.g. Adults, ages 8–12 or all ages"/></label>
          <label>Skill level<input v-model="form.listing_details.level" maxlength="2000" placeholder="e.g. Beginners, intermediate or all levels"/></label>
          <label>Coach / instructor<input v-model="form.coach_name" maxlength="150"/></label>
          <label>Who can join<select v-model="form.gender_policy"><option value="mixed">Everyone</option><option value="women">Women only</option><option value="men">Men only</option></select></label>
          <label class="ml-wide">Access and availability<textarea v-model="form.listing_details.access" maxlength="2000" rows="2" placeholder="Access hours, session limits, booking requirements or available batches"/></label>
          <label class="ml-wide">What members need<textarea v-model="form.listing_details.requirements" maxlength="2000" rows="2" placeholder="Equipment to bring, experience required or documents to provide"/></label>
        </div>
        <div v-show="editTab==='offers'" class="ml-fields">
          <label>Standard plan promotion<select v-model="form.listing_details.promotion"><option value="none">Standard price</option><option value="offer">Offer price</option><option value="trial">Free trial</option></select></label>
          <label v-if="form.listing_details.promotion==='offer'">Offer price per period ({{form.currency}})<input type="number" min="0.01" step="0.01" v-model.number="form.listing_details.offer_price"/><small>Joining members keep this price for each period of their membership.</small></label>
          <label v-if="form.listing_details.promotion==='trial'">Free trial length in days<input type="number" min="1" max="90" step="1" v-model.number="form.listing_details.trial_days"/><small>One trial per customer. When it ends, the customer chooses whether to pay.</small></label>
          <label>When a member cancels<select v-model="form.listing_details.cancel_mode"><option value="immediate">End access immediately</option><option value="period_end">Keep access through the paid period</option></select></label>
          <label>Membership pauses<select v-model="form.listing_details.pause_mode"><option value="disabled">No member-initiated pauses</option><option value="allowed">Members can pause and resume</option></select></label>
        </div>
        <div v-show="editTab==='placement'" class="ml-options"><section><Globe :size="24"/><div><h3>Bookboll marketplace</h3><p>Free on every business plan. Approved listings can be discovered by Bookboll customers.</p><label><input type="checkbox" v-model="form.show_on_marketplace"/> Show on Bookboll marketplace</label></div></section><section><Store :size="24"/><div><h3>Your business website</h3><p>Free on every plan. Customers can join and pay on your website.</p><label><input type="checkbox" v-model="form.show_on_provider_site"/> Show on my website</label></div></section></div>
        <p v-if="error" class="ml-error" role="alert">{{ error }}</p><div v-if="discard" class="ml-notice">Discard unsaved changes? <button type="button" class="btn btn-secondary btn-sm" @click="discard=false">Keep editing</button> <button type="button" class="btn btn-secondary btn-sm" @click="editor=false">Discard</button></div>
      </div><footer><button type="button" class="btn btn-secondary" :disabled="busy" @click="close">Cancel</button><div><button type="button" class="btn btn-secondary" :disabled="busy || !manage" @click="save(true)">Save draft</button><button type="button" v-if="editTab!=='placement'" class="btn btn-primary" @click="editTab=editTab==='details'?'information':editTab==='information'?'offers':'placement'">Continue</button><button v-else class="btn btn-primary" :disabled="busy || !manage">{{ busy ? 'Saving…' : 'Save listing' }}</button></div></footer></form>
    </section></div>
  </Teleport>
</template>
<style scoped>
.ml-phone{display:grid;gap:7px}
.ml-page{max-width:1500px}.ml-header{display:flex;justify-content:space-between;align-items:center;gap:24px;margin-bottom:26px}.ml-eyebrow{font-size:10px!important;letter-spacing:.12em;font-weight:700;color:var(--primary-ink)!important}.ml-page h1{font-size:28px}.ml-page p,.ml-dialog p{font-size:13px;color:var(--text-muted);line-height:1.6;margin:6px 0}.ml-model{display:grid;grid-template-columns:1fr 1fr;border:1px solid var(--border);background:var(--surface);border-radius:12px;margin-bottom:24px}.ml-model section{display:flex;gap:16px;padding:22px}.ml-model section+section{border-left:1px solid var(--border)}.ml-model svg,.ml-options>section>svg{color:var(--primary-ink);flex-shrink:0}.ml-model strong{font-size:14px}.ml-tabs{display:flex;gap:20px;border-bottom:1px solid var(--border);margin-bottom:20px}.ml-tabs button{border:0;border-bottom:2px solid transparent;background:transparent;padding:14px 4px;color:var(--text-muted);font:inherit;font-size:13px;cursor:pointer}.ml-tabs button.active{color:var(--primary-ink);border-color:var(--primary);font-weight:700}.ml-toolbar{display:flex;gap:12px;margin:20px 0}.ml-toolbar input{max-width:460px;flex:1}.ml-toolbar select{max-width:220px}.ml-listing{display:grid;grid-template-columns:minmax(260px,1.6fr) 1fr 1fr auto;gap:20px;padding:22px 20px;border:1px solid var(--border);border-radius:10px;margin-bottom:12px;background:var(--surface);align-items:center}.ml-identity{display:flex;gap:14px;align-items:center}.ml-identity img,.ml-placeholder{width:64px;height:64px;object-fit:cover;border-radius:8px;flex-shrink:0;background:var(--bg);display:grid;place-items:center}.ml-listing h2{font-size:15px;margin:0}.ml-listing small{display:flex;gap:5px;align-items:center;color:var(--text-muted);font-size:11px;line-height:1.6}.ml-placement{display:flex;flex-direction:column;gap:5px;font-size:12px}.ml-placement>span{color:var(--text-muted)}.ml-placement strong{font-size:13px}.live{color:var(--success-ink,#0c9980)}.ml-actions{display:flex;gap:8px;flex-wrap:wrap}.ml-dialog>.ml-tabs{overflow-x:auto;flex-shrink:0}.ml-dialog>.ml-tabs button{white-space:nowrap}.ml-empty{padding:50px 24px;text-align:center;border:1px dashed var(--border);border-radius:10px}.ml-empty h2{font-size:20px}.ml-empty button{margin-top:14px}.ml-billing{border:1px solid var(--border);border-radius:10px;background:var(--surface);overflow:hidden}.ml-billing-head{display:flex;justify-content:space-between;align-items:center;padding:24px;gap:24px}.ml-billing h2{font-size:17px}.ml-billing-head strong{display:block;font-size:24px;margin-top:6px}.ml-billing-head small{color:var(--text-muted)}td small{display:block;margin-top:4px;color:var(--text-muted)}.ml-overlay{position:fixed;inset:0;background:#080f1bb8;z-index:1200;display:flex;justify-content:center;align-items:center;padding:24px}.ml-dialog{width:780px;max-width:100%;max-height:calc(100dvh - 48px);display:flex;flex-direction:column;background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:14px;overflow:hidden;box-shadow:0 24px 80px #0005}.ml-dialog header{display:flex;justify-content:space-between;gap:20px;align-items:start;padding:24px;border-bottom:1px solid var(--border)}.ml-dialog h2{font-size:21px;margin:0}.ml-dialog>.ml-tabs{padding:0 24px;margin:0}.ml-dialog form{display:flex;flex-direction:column;min-height:0}.ml-body{padding:24px;overflow-y:auto;min-height:0}.ml-fields{display:grid;grid-template-columns:1fr 1fr;gap:20px}.ml-fields label{display:flex;flex-direction:column;gap:7px;font-size:12px;font-weight:600}.ml-fields small,.ml-options small{color:var(--text-muted);font-weight:400;font-size:11px;line-height:1.6}.ml-wide{grid-column:1/-1}.ml-cover{width:180px;height:110px;object-fit:cover;border-radius:8px}.ml-dialog footer{padding:18px 24px;border-top:1px solid var(--border);display:flex;justify-content:space-between;gap:12px}.ml-dialog footer>div{display:flex;gap:10px}.ml-options>section{display:flex;gap:16px;padding:20px;border:1px solid var(--border);border-radius:10px;margin-bottom:16px}.ml-options h3{font-size:16px;margin:0 0 10px}.ml-options label{display:flex;align-items:center;gap:10px;font-size:13px;margin:16px 0 10px}.ml-options input{width:auto}.ml-options small{display:block}.ml-notice{padding:15px!important;border:1px solid var(--border);background:var(--bg);border-radius:8px;margin:16px 0!important;font-size:12px}.ml-error{color:var(--danger-ink,#df6060)!important;padding:12px 0}.ml-small{width:580px}.ml-price{font-size:30px!important;font-weight:700;color:var(--text)!important}.ml-price small{font-size:12px;font-weight:400}.ml-summary>div{display:flex;justify-content:space-between;gap:20px;border-bottom:1px solid var(--border);padding:12px 0;font-size:13px}.ml-summary dt{color:var(--text-muted)}.ml-summary dd{margin:0;font-weight:600}.ml-billing-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}
@media(max-width:1150px){.ml-listing{grid-template-columns:1.5fr 1fr}.ml-actions{grid-column:2}.ml-identity{grid-row:span 2}}@media(max-width:650px){.ml-header,.ml-toolbar,.ml-billing-head{flex-direction:column;align-items:stretch}.ml-toolbar input,.ml-toolbar select{max-width:none}.ml-model{grid-template-columns:1fr}.ml-model section+section{border-left:0;border-top:1px solid var(--border)}.ml-listing{grid-template-columns:1fr 1fr}.ml-identity{grid-row:auto;grid-column:1/-1}.ml-actions{grid-column:1/-1}.ml-fields{grid-template-columns:1fr}.ml-overlay{padding:0}.ml-dialog{height:100dvh;max-height:100dvh;border-radius:0}.ml-dialog form{flex:1}.ml-body{flex:1}.ml-small{height:auto}.ml-fields input,.ml-fields select,.ml-fields textarea{font-size:16px}.ml-dialog footer{padding:16px}}
</style>
