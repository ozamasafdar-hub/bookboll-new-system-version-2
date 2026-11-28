<script setup>
import { ref, onMounted } from 'vue'
import { X } from 'lucide-vue-next'
import { managementRequest } from '../lib/managementApi.js'
import { pushToast } from '../lib/toast.js'
const props = defineProps({ business: { type: Object, required: true } })
const emit = defineEmits(['close', 'saved'])
const state = ref(null), error = ref(''), busy = ref(false), reason = ref('')
const rates = ref({ marketplace: null, website: null })
const channels = [{ key: 'marketplace', label: 'Bookboll marketplace' }, { key: 'website', label: 'Own website', detail: 'One rate for Free and Premium' }]
onMounted(async () => {
  const r = await managementRequest(`/admin/businesses/${props.business.business_id}/booking-fees`)
  if (r.ok) { state.value = r.data; rates.value = { ...r.data.overrides } }
  else error.value = r.message || 'Could not load booking fees.'
})
function close() { if (!busy.value) emit('close') }
function setMode(key, custom) { rates.value[key] = custom ? (state.value.venues[0]?.[key] ?? (key === 'marketplace' ? 15 : 10)) : null }
async function save() {
  if (!state.value) return
  busy.value = true; error.value = ''
  const r = await managementRequest(`/admin/businesses/${props.business.business_id}/booking-fees`, { method: 'PUT', body: { ...rates.value, revision: state.value.revision, reason: reason.value.trim() } })
  busy.value = false
  if (!r.ok) { error.value = r.message || 'Could not save booking fees.'; return }
  pushToast(r.message, 'success'); emit('saved'); emit('close')
}
function history(item) { try { const d = JSON.parse(item.details); return `${d.after.marketplace ?? 'Inherited'}${d.after.marketplace == null ? '' : '%'} marketplace · ${d.after.website ?? 'Inherited'}${d.after.website == null ? '' : '%'} website — ${d.reason}` } catch { return '' } }
</script>
<template>
  <div class="modal-backdrop" @click.self="close"><form class="modal management-dialog fee-dialog" v-dialog="close" @submit.prevent="save">
    <header class="modal-header"><div><h2>Booking fees</h2><p>{{ business.business_name || business.full_name }}</p></div><button type="button" class="btn-icon" aria-label="Close booking fees" @click="close"><X :size="19" /></button></header>
    <div class="modal-body">
      <template v-if="state">
        <p class="fee-intro">Use the local rates, or set a rate for this business. Listing overrides and fixed marketplace deposits take priority.</p>
        <fieldset v-for="channel in channels" :key="channel.key" class="fee-channel"><legend>{{ channel.label }}</legend><small v-if="channel.detail">{{ channel.detail }}</small>
          <div class="fee-controls"><label><span class="sr-only">{{ channel.label }} setting</span><select :aria-label="channel.label + ' setting'" :value="rates[channel.key] === null ? 'inherit' : 'custom'" @change="setMode(channel.key, $event.target.value === 'custom')"><option value="inherit">Use country / city rate</option><option value="custom">Custom business rate</option></select></label>
          <label v-if="rates[channel.key] !== null" class="fee-number"><span class="sr-only">{{ channel.label }} fee percentage</span><input v-model.number="rates[channel.key]" :aria-label="channel.label + ' fee percentage'" type="number" min="0" max="100" step="0.01" required /><span>%</span></label></div>
        </fieldset>
        <section class="fee-preview"><h3>Rates by venue</h3><p>For listings without their own override.</p><div class="fee-table-wrap"><table><thead><tr><th>Venue</th><th>Marketplace</th><th>Own website</th></tr></thead><tbody><tr v-for="venue in state.venues" :key="venue.id"><td>{{ venue.name }}<small v-if="venue.listing_overrides">{{ venue.listing_overrides }} listing(s) have custom rates</small></td><td v-for="channel in channels" :key="channel.key"><strong>{{ rates[channel.key] ?? venue[channel.key] }}%</strong><small>{{ rates[channel.key] === null ? venue[channel.key + '_source'] + ' rate' : 'Business override' }}</small></td></tr></tbody></table></div><p v-if="!state.venues.length">No venues yet. These settings apply when venues are added.</p></section>
        <label class="management-field">Reason for the change<textarea v-model="reason" rows="2" minlength="5" maxlength="500" required placeholder="For example: agreed rate for this business" /></label>
        <p class="management-note">Applies to new bookings. Confirmed bookings and recorded payment splits keep their original amounts.</p>
        <details class="management-history"><summary>Recent fee changes</summary><p v-if="!state.history.length">No custom fee changes yet.</p><article v-for="item in state.history" :key="item.id"><strong>{{ history(item) }}</strong><small>{{ item.actor_email }} · {{ new Date(item.timestamp).toLocaleString() }}</small></article></details>
      </template><p v-else-if="!error">Loading booking fees…</p><p v-if="error" class="form-error" role="alert">{{ error }}</p>
    </div>
    <footer class="modal-footer"><button type="button" class="btn btn-secondary" :disabled="busy" @click="close">Cancel</button><button class="btn btn-primary" :disabled="busy || !state || reason.trim().length < 5">{{ busy ? 'Saving…' : 'Save booking fees' }}</button></footer>
  </form></div>
</template>
<style scoped>
.fee-dialog{width:min(720px,calc(100vw - 32px))}.fee-intro{margin:0 0 20px;color:var(--text-secondary);font-size:13px;line-height:1.6;max-width:65ch}.fee-channel{border:0;border-bottom:1px solid var(--border);padding:0 0 18px;margin:0 0 18px;min-width:0}.fee-channel legend{font-weight:650;font-size:14px;margin-bottom:8px}.fee-channel>small{display:block;color:var(--text-muted);margin-bottom:10px}.fee-controls{display:flex;align-items:center;gap:12px}.fee-controls>label:first-child{flex:1}.fee-number{display:flex;align-items:center;gap:8px;width:130px}.fee-number input{min-width:0}.fee-preview{margin:24px 0}.fee-preview h3{font-size:14px;margin:0}.fee-preview p{font-size:12px;color:var(--text-muted)}.fee-table-wrap{overflow:auto;max-height:260px}.fee-preview table{width:100%;border-collapse:collapse;font-size:12px}.fee-preview th{text-align:left;color:var(--text-muted);font-weight:500;background:var(--surface);position:sticky;top:0}.fee-preview th,.fee-preview td{padding:12px 10px;border-bottom:1px solid var(--border)}.fee-preview th:first-child,.fee-preview td:first-child{padding-left:0}.fee-preview small{display:block;color:var(--text-muted);font-size:11px;margin-top:5px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}@media(max-width:500px){.fee-controls{flex-wrap:wrap}.fee-controls>label:first-child{flex-basis:100%}.fee-number{width:100%}}
</style>
