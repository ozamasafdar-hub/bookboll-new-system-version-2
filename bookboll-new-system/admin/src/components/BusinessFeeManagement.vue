<script setup>
import { ref, computed, onMounted } from 'vue'
import { X, ArrowLeft, Search, Check } from 'lucide-vue-next'
import { managementRequest } from '../lib/managementApi.js'
import { pushToast } from '../lib/toast.js'
const props = defineProps({ business: Object, venue: Object })
const emit = defineEmits(['close', 'saved'])
const state = ref(null), error = ref(''), busy = ref(false), reason = ref(''), review = ref(null), confirmed = ref(false)
const rates = ref({ marketplace: null, website: null, offline: null, collection: null }), enabled = ref([]), scope = ref('default')
const venueIds = ref([]), listingIds = ref([]), membershipIds = ref([]), search = ref(''), reviewedPayload = ref(null)
const isVenue = computed(() => !!props.venue)
const targetName = computed(() => props.venue?.name || props.business?.business_name || props.business?.full_name)
const endpoint = computed(() => isVenue.value ? `/admin/venues/${props.venue.id}/booking-fees` : `/admin/businesses/${props.business.business_id}/booking-fees`)
const channels = [
  { key: 'marketplace', label: 'Bookboll marketplace', detail: 'Bookings and memberships sold on Bookboll.' },
  { key: 'website', label: 'Provider website', detail: 'Bookings and memberships purchased through the provider website.' },
  { key: 'membership_collection', label: 'Membership online collections', detail: 'Dashboard membership payments. Applied only to the amount paid online, plus gateway processing fees.' },
  { key: 'collection', label: 'Online arrival collections', detail: 'Booking balance collected by payment link or QR. Gateway processing fees are additional; memberships are excluded.' },
  { key: 'offline', label: 'Offline system fee', detail: 'Applies when provider staff create a booking or collect a membership payment. Set 0 for an exemption.' },
]
const activeChannels = computed(() => channels.filter(c => enabled.value.includes(c.key)))
const visibleVenues = computed(() => {
  const query = search.value.trim().toLowerCase()
  const matches = item => item.name.toLowerCase().includes(query)
  return (state.value?.venues || []).map(venue => {
    const children = [
      ...(enabled.value.length === 1 && enabled.value[0] === 'membership_collection' ? [] : venue.listings).map(row => ({ ...row, kind: 'listing' })),
      ...(enabled.value.length === 1 && enabled.value[0] === 'collection' ? [] : venue.memberships || []).map(row => ({ ...row, kind: 'membership' })),
    ]
    return { ...venue, total: children.length, children: matches(venue) ? children : children.filter(matches) }
  }).filter(venue => venue.children.length || matches(venue))
})
function individualIds(ids, collection) {
  return ids.filter(id => !state.value.venues.some(v => venueSelected(v.id) && (v[collection] || []).some(child => child.id === id)))
}
const canReview = computed(() => !!(state.value && enabled.value.length && reason.value.trim().length >= 5 && (scope.value !== 'selected' || venueIds.value.length || listingIds.value.length || membershipIds.value.length)))
const scopeText = computed(() => scope.value === 'selected' ? 'Only selected items. The parent default stays unchanged.' : scope.value === 'all' ? 'Replace percentage overrides for the selected channels across all children. Deposits must cover the resulting platform fee.' : 'Change the default. Existing venue and listing overrides stay in place.')
const depositText = (value, currency) => value?.available ? `${currency} ${Number(value.amount).toFixed(2)}` : 'Unavailable (fee exceeds deposit limit)'
async function load() {
  busy.value = true; error.value = ''
  try {
    const r = await managementRequest(endpoint.value)
    if (!r.ok) throw new Error(r.message)
    state.value = r.data; rates.value = { ...r.data.overrides }; review.value = null; confirmed.value = false
  } catch (e) { error.value = e.message || 'Could not load transaction fees.' } finally { busy.value = false }
}
onMounted(load)
function close() { if (!busy.value) emit('close') }
function setMode(key, custom) {
  const venue = isVenue.value ? state.value.venues[0] : null
  rates.value[key] = custom ? (state.value.overrides[key] ?? venue?.business_rates?.[key] ?? venue?.geography?.[key]?.rate ?? (key === 'offline' ? 4 : ['collection', 'membership_collection'].includes(key) ? 5 : 10)) : null
}
function venueSelected(id) { return venueIds.value.includes(id) }
function listingCounts(bookings = 0, memberships = 0) {
  const counts = []
  if (bookings > 0) counts.push(`${bookings} booking listing${Number(bookings) === 1 ? '' : 's'}`)
  if (memberships > 0) counts.push(`${memberships} membership${Number(memberships) === 1 ? '' : 's'}`)
  return counts.join(' and ') || '0 listings'
}
function fixedText(listing) { return channels.filter(c => listing.fixed?.[c.key] > 0).map(c => `${c.label}: ${listing.currency} ${listing.fixed[c.key]} fixed deposit`).join(' · ') }
function payload() {
  return { ...rates.value, channels: [...enabled.value], scope: scope.value,
    venue_ids: scope.value === 'selected' ? [...venueIds.value] : [],
    listing_ids: scope.value === 'selected' ? individualIds(listingIds.value, 'listings') : [],
    membership_ids: scope.value === 'selected' && enabled.value.some(c => c !== 'collection') ? individualIds(membershipIds.value, 'memberships') : [],
    revision: state.value.revision, reason: reason.value.trim() }
}
async function preview() {
  if (!canReview.value || busy.value) return
  busy.value = true; error.value = ''
  try {
    const data = payload(), r = await managementRequest(endpoint.value + '/preview', { method: 'POST', body: data })
    if (!r.ok) throw new Error(r.message)
    reviewedPayload.value = data; review.value = r.data; confirmed.value = false
  } catch (e) { error.value = e.message || 'Could not review fee changes.' } finally { busy.value = false }
}
async function save() {
  if (!review.value || !confirmed.value || busy.value) return
  busy.value = true; error.value = ''
  try {
    const r = await managementRequest(endpoint.value, { method: 'PUT', body: { ...reviewedPayload.value, confirmed: true, review_token: review.value.review_token } })
    if (!r.ok) throw new Error(r.message)
    pushToast(r.message, 'success'); emit('saved'); emit('close')
  } catch (e) { error.value = e.message || 'Could not save transaction fees.' } finally { busy.value = false }
}
function history(item) { try { const d = JSON.parse(item.details); return `${d.scope === 'selected' ? 'Selected items' : d.scope === 'all' ? 'All children' : 'Default'} · ${d.reason}` } catch { return '' } }
</script>
<template>
  <div class="modal-backdrop" style="z-index:3400" @click.self="close"><form class="modal management-dialog fee-dialog" v-dialog="close" @submit.prevent="review ? save() : preview()">
    <header class="modal-header"><div><h2>{{ review ? 'Confirm fee changes' : 'Booking & membership fees' }}</h2><p>{{ targetName }}</p></div><button type="button" class="btn-icon" aria-label="Close transaction fees" @click="close"><X :size="19" /></button></header>
    <div :key="review ? 'review' : 'settings'" class="modal-body">
      <template v-if="state && !review">
        <p class="fee-intro">Select the rates to change. These apply to booking and membership listings. Providers also pay actual Stripe fees on full online payments. Bookboll covers Stripe fees on booking deposits.</p>
        <fieldset v-for="channel in channels" :key="channel.key" class="fee-channel">
          <legend><label class="fee-check"><input v-model="enabled" type="checkbox" :value="channel.key" :aria-label="'Change ' + channel.label + ' fee'"/>{{ channel.label }}</label></legend>
          <small v-if="channel.detail">{{ channel.detail }}</small>
          <div class="fee-controls"><label><span class="sr-only">{{ channel.label }} setting</span><select :aria-label="channel.label + ' setting'" :disabled="!enabled.includes(channel.key)" :value="rates[channel.key] === null ? 'inherit' : 'custom'" @change="setMode(channel.key, $event.target.value === 'custom')"><option value="inherit">Inherit from parent settings</option><option value="custom">Custom percentage</option></select></label>
          <label v-if="rates[channel.key] !== null" class="fee-number"><input v-model.number="rates[channel.key]" :disabled="!enabled.includes(channel.key)" :aria-label="channel.label + ' fee percentage'" type="number" min="0" max="100" step="0.01" required /><span>%</span></label></div>
        </fieldset>
        <fieldset class="fee-scope"><legend>Where should this change apply?</legend>
          <label><input v-model="scope" type="radio" value="default" name="fee-scope"/><span><strong>Update {{ isVenue ? 'venue' : 'business' }} default</strong><small>Applies to children that inherit it. Keep custom overrides.</small></span></label>
          <label><input v-model="scope" type="radio" value="all" name="fee-scope"/><span><strong>{{ isVenue ? 'Apply to every listing' : 'Apply to all venues and listings' }}</strong><small>Update the default and replace child percentage overrides for the fees selected above.</small></span></label>
          <label><input v-model="scope" type="radio" value="selected" name="fee-scope"/><span><strong>Selected {{ isVenue ? 'listings' : 'venues or listings' }} only</strong><small>Keep the {{ isVenue ? 'venue' : 'business' }} default and unselected items unchanged.</small></span></label>
        </fieldset>
        <section v-if="scope === 'selected'" class="fee-selection" aria-label="Choose affected items">
          <label class="fee-search"><Search :size="16"/><input v-model="search" type="search" aria-label="Find venues or listings" placeholder="Find a venue or listing…" /></label>
          <p v-if="!isVenue" class="management-note">Selecting a venue includes all its listings and replaces their percentage overrides. Select individual listings to keep the venue default.</p>
          <div class="fee-tree">
            <section v-for="v in visibleVenues" :key="v.id"><label v-if="!isVenue" class="fee-tree-venue"><input v-model="venueIds" type="checkbox" :value="v.id" :aria-label="'Select venue ' + v.name"/><span><strong>{{ v.name }}</strong><small>All {{ v.total }} listings</small></span></label><h3 v-else>{{ v.name }}</h3>
              <label v-for="child in v.children" :key="child.kind + child.id" class="fee-tree-listing">
                <input v-if="child.kind === 'membership'" v-model="membershipIds" type="checkbox" :value="child.id" :disabled="venueSelected(v.id)" :aria-label="'Select membership ' + child.name"/>
                <input v-else v-model="listingIds" type="checkbox" :value="child.id" :disabled="venueSelected(v.id)" :aria-label="'Select booking listing ' + child.name"/>
                <Check v-if="venueSelected(v.id)" :size="14"/><span>{{ child.name }}<small>{{ child.kind === 'membership' ? 'Membership' : 'Booking listing' }}</small><small v-if="fixedText(child)">{{ fixedText(child) }} · retained</small></span>
              </label>
              <p v-if="!v.children.length" class="management-note">No listings yet.</p>
            </section>
            <p v-if="!visibleVenues.length">No matching items.</p>
          </div>
          <p class="management-note">{{ venueIds.length }} venues and {{ individualIds(listingIds, 'listings').length + individualIds(membershipIds, 'memberships').length }} individual listings selected.</p>
        </section>
        <label class="management-field">Reason for the change<textarea v-model="reason" rows="2" minlength="5" maxlength="500" required placeholder="For example: agreed rate for this venue" /></label>
        <p class="management-note">Rates are taken from the listing, venue, business, city, country or global default, in that order. Existing payments keep their recorded fees.</p>
        <details class="management-history"><summary>Recent fee changes</summary><p v-if="!state.history.length">No custom fee changes yet.</p><article v-for="item in state.history" :key="item.id"><strong>{{ history(item) }}</strong><small>{{ item.actor_email }} · {{ new Date(item.timestamp).toLocaleString() }}</small></article></details>
      </template>
      <template v-else-if="review">
        <div class="fee-review-summary"><strong>{{ listingCounts(review.listing_count, review.membership_count) }} included</strong><span>{{ listingCounts(review.unchanged_listings, review.unchanged_memberships) }} unchanged</span><p>{{ scopeText }}</p></div>
        <dl class="fee-defaults"><template v-for="channel in activeChannels" :key="channel.key"><dt>{{ channel.label }} {{ isVenue ? 'venue' : 'business' }} default</dt><dd>{{ review.before[channel.key] === null ? 'Inherited' : review.before[channel.key] + '%' }} → <strong>{{ review.after[channel.key] === null ? 'Inherited' : review.after[channel.key] + '%' }}</strong></dd></template></dl>
        <div class="fee-table-wrap"><table><caption>Effective percentage fees before and after</caption><thead><tr><th>Venue / listing</th><th v-for="channel in activeChannels" :key="channel.key">{{ channel.label }}</th></tr></thead><tbody><tr v-for="row in review.rows" :key="row.type + row.id"><td><strong>{{ row.name }}</strong><small>{{ row.type === 'venue' ? 'Venue default' : (row.type === 'membership' ? 'Membership' : 'Booking listing') + ' · ' + row.venue_name }}</small></td><td v-for="channel in activeChannels" :key="channel.key"><span>{{ row.before[channel.key].rate }}% → <strong>{{ row.after[channel.key].rate }}%</strong></span><small>{{ row.after[channel.key].source }} rate</small><template v-if="row.deposits?.[channel.key]"><small class="fee-fixed">Deposit: {{depositText(row.deposits[channel.key].before,row.currency)}} → <strong>{{depositText(row.deposits[channel.key].after,row.currency)}}</strong></small><small>At base price {{row.currency}} {{row.deposits[channel.key].basis}}. Final deposit follows the selected slot price.</small></template></td></tr></tbody></table></div>
        <p v-if="!review.rows.length" class="management-note">No existing listing changes its effective rate.</p>
        <p class="management-note">Deposits must cover the platform fee and cannot exceed 70% of the booking price. Existing payments keep their recorded fee.</p>
        <p class="management-note"><strong>Reason:</strong> {{ reason }}</p>
        <label class="fee-confirm"><input v-model="confirmed" type="checkbox"/>I reviewed the selection and confirm these fee changes.</label>
      </template>
      <p v-else-if="!error">Loading transaction fees…</p><div v-if="error" class="form-error" role="alert">{{ error }} <button type="button" class="btn btn-secondary btn-sm" :disabled="busy" @click="load">Reload settings</button></div>
    </div>
    <footer class="modal-footer"><button type="button" class="btn btn-secondary" :disabled="busy" @click="close">Cancel</button><button v-if="review" type="button" class="btn btn-secondary" :disabled="busy" @click="review=null; confirmed=false"><ArrowLeft :size="14"/> Back to settings</button><button class="btn btn-primary" :disabled="busy || (review ? !confirmed : !canReview)">{{ busy ? 'Please wait…' : review ? 'Confirm and apply fees' : 'Review changes' }}</button></footer>
  </form></div>
</template>
<style scoped>
.fee-dialog .modal-body{display:block}
.fee-dialog .fee-table-wrap{max-height:none}.fee-dialog .management-note{margin:16px 0}
.fee-dialog{width:min(880px,calc(100vw - 32px));max-height:calc(100dvh - 48px)}.fee-dialog .modal-body{overflow:auto}.fee-intro{margin:0 0 22px;color:var(--text-secondary);font-size:13px;line-height:1.6;max-width:70ch}.fee-channel{border:0;border-bottom:1px solid var(--border);padding:0 0 18px;margin:0 0 18px;min-width:0}.fee-channel legend,.fee-scope legend{font-weight:650;font-size:14px;margin-bottom:10px}.fee-check{display:flex;gap:10px;align-items:center}.fee-dialog input[type=checkbox],.fee-dialog input[type=radio]{width:16px;height:16px;flex-shrink:0;accent-color:var(--primary);margin:2px 0}.fee-channel>small{display:block;color:var(--text-muted);margin-bottom:10px}.fee-controls{display:flex;align-items:center;gap:12px}.fee-controls>label:first-child{flex:1}.fee-number{display:flex;align-items:center;gap:8px;width:130px}.fee-number input{min-width:0}.fee-scope{border:0;padding:0;margin:24px 0}.fee-scope>label{display:flex;gap:12px;padding:12px 0;cursor:pointer;font-size:13px}.fee-scope small,.fee-tree small{display:block;color:var(--text-muted);font-size:12px;line-height:1.5;margin-top:4px}.fee-selection{border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:24px}.fee-search{display:flex;gap:10px;align-items:center}.fee-tree{max-height:280px;overflow:auto;margin-top:16px}.fee-tree section+section{border-top:1px solid var(--border);margin-top:12px}.fee-tree label{display:flex;align-items:flex-start;gap:10px;padding:10px 0;font-size:13px;cursor:pointer}.fee-tree h3{font-size:14px}.fee-tree .fee-tree-listing{padding-left:24px}.fee-review-summary{background:var(--primary-bg,var(--bg));padding:18px;border-radius:8px}.fee-review-summary>strong{font-size:18px}.fee-review-summary>span{display:block;font-size:12px;color:var(--text-muted);margin-top:5px}.fee-review-summary p{font-size:13px;line-height:1.6;margin:12px 0 0}.fee-defaults{display:grid;grid-template-columns:1fr auto;gap:12px;font-size:13px;margin:22px 0}.fee-defaults dd{margin:0}.fee-table-wrap{overflow:auto;max-height:340px}.fee-dialog table{width:100%;border-collapse:collapse;font-size:12px}.fee-dialog caption{text-align:left;padding:0 0 12px;font-weight:650}.fee-dialog th{text-align:left;color:var(--text-muted);font-weight:500;background:var(--surface);position:sticky;top:0}.fee-dialog th,.fee-dialog td{padding:12px 10px;border-bottom:1px solid var(--border);vertical-align:top}.fee-dialog td small{display:block;color:var(--text-muted);font-size:11px;margin-top:5px}.fee-dialog td .fee-fixed{color:var(--warning-ink,#946000);max-width:24ch;line-height:1.5}.fee-confirm{display:flex;gap:12px;align-items:flex-start;font-size:13px;font-weight:600;line-height:1.6;margin-top:24px}.management-note{line-height:1.6}.fee-dialog .modal-footer{flex-wrap:wrap}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}@media(max-width:500px){.fee-controls{flex-wrap:wrap}.fee-controls>label:first-child{flex-basis:100%}.fee-number{width:100%}.fee-defaults{grid-template-columns:1fr;gap:6px}.fee-defaults dd{margin-bottom:10px}.fee-dialog{width:100vw;max-height:100dvh}.fee-tree .fee-tree-listing{padding-left:12px}}
</style>
