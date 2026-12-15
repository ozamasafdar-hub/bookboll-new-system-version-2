<script setup>
import {ref,computed,onMounted,watch} from 'vue'
import {X,ArrowRight,Building2,CalendarDays,ShieldCheck,TriangleAlert} from 'lucide-vue-next'
import {apiFetch} from '../lib/api.js'
import {dialogFocus as vDialogFocus} from '../lib/dialogFocus.js'
import FinancialHandoverReview from './FinancialHandoverReview.vue'
const props=defineProps({venueId:[String,Number],venueName:String,currentOwner:String}),emit=defineEmits(['close','transferred'])
const options=ref(null),business=ref(''),when=ref('now'),effective=ref(''),programIds=ref([]),review=ref(null),error=ref(''),busy=ref(false)
const destinationName = id => id ? options.value?.businesses.find(b=>String(b.id)===String(id))?.name || 'New business' : 'Bookboll'
const scheduleError = 'Choose a future date and time.'
const dateIssue = computed(() => {
  if (when.value !== 'scheduled' || !effective.value) return ''
  const time = Date.parse(effective.value)
  return !Number.isFinite(time) || time <= Date.now() ? scheduleError : ''
})
const counts = computed(() => [
  ['bookings', 'Existing bookings'], ['memberships', 'Memberships'],
  ['arrival_balances', 'Arrival balances'], ['pending_checkouts', 'Pending checkouts'],
].map(([key, label]) => ({ label, value: review.value?.impact?.[key] ?? '—' })))
const canConfirm = computed(() => !busy.value && review.value?.transfer?.status === 'review'
  && !!review.value.preview_token && review.value.impact?.blockers?.length === 0)
let revision = 0
watch([business, when, effective, programIds], () => {
  revision++
  review.value = null
  error.value = ''
}, {deep:true, flush:'sync'})
async function call(path,body){const r=await apiFetch(`/admin/venues/${props.venueId}/${path}`,body?{method:'POST',body}:{});if(!r.success)throw Error(Object.values(r.errors||{}).flat()[0]||r.message);return r.data}
onMounted(async()=>{busy.value=true;try{options.value=await call('transfer-options')}catch(e){error.value=e.message}finally{busy.value=false}})
async function preview() {
  if (busy.value || !options.value || review.value) return
  const scheduled = when.value === 'scheduled'
  const time = scheduled ? Date.parse(effective.value) : Date.now()
  if (scheduled && (!Number.isFinite(time) || time <= Date.now())) {
    error.value = scheduleError
    return
  }
  const version = revision
  busy.value = true
  error.value = ''
  try {
    const result = await call('transfer-preview', {
      business_id: business.value ? Number(business.value) : null,
      effective_at: new Date(time).toISOString(),
      program_ids: programIds.value.map(Number),
      arrival_collection: 'original_business',
    })
    if (version === revision) review.value = result
  } catch(e) { error.value = e.message }
  finally { busy.value = false }
}
async function confirm() {
  if (!canConfirm.value) return
  const current = review.value
  if (Date.parse(current.transfer.updated_at) < Date.now() - 20 * 60 * 1000) {
    error.value = 'Review expired. Go back and review the change again.'
    return
  }
  busy.value = true
  error.value = ''
  try {
    // The server issues a unique review token. Retries must reuse the same key.
    const result = await call('transfers', {preview_token:current.preview_token, idempotency_key:current.preview_token})
    review.value = {...current, ...result}
  } catch(e) { error.value = e.message }
  finally { busy.value = false }
}
async function openTransfer(t){busy.value=true;try{review.value=await call('transfers/'+t.id)}catch(e){error.value=e.message}finally{busy.value=false}}
async function cancelTransfer(){busy.value=true;try{await call('transfers/'+review.value.transfer.id+'/cancel',{});options.value=await call('transfer-options');review.value=null}catch(e){error.value=e.message}finally{busy.value=false}}
function done(){emit('transferred',review.value.venue,review.value.transfer.status)}
</script>
<template><Teleport to="body"><div class="transfer-backdrop" @click.self="!busy&&emit('close')"><section v-dialog-focus role="dialog" aria-modal="true" aria-labelledby="transfer-heading" class="transfer-dialog"><header><div><small>{{venueName}}</small><h2 id="transfer-heading">Change operating business</h2></div><button class="btn btn-icon" :disabled="busy" aria-label="Close business change" @click="emit('close')"><X :size="18"/></button></header><div class="transfer-body">
 <p v-if="error" class="transfer-error" role="alert">{{error}}</p><p v-if="!options&&!error">Loading businesses…</p>
 <template v-else-if="options&&!review"><div class="transfer-from"><Building2 :size="18"/><span>Current business<strong>{{currentOwner}}</strong></span></div><label>New business<select v-model="business"><option value="">Bookboll</option><option v-for="b in options.businesses" :key="b.id" :value="String(b.id)">{{b.name}}</option></select></label><label>When<select v-model="when"><option value="now">After confirmation</option><option value="scheduled">Schedule a date and time</option></select></label><label v-if="when==='scheduled'">Date and time<input v-model="effective" type="datetime-local"/><small>Entered in your device timezone. Venue timezone: {{options.timezone}}.</small><small v-if="dateIssue" role="alert" class="transfer-error">{{dateIssue}}</small></label><fieldset v-if="options.programs.length"><legend>Membership listings to move</legend><label v-for="p in options.programs" :key="p.id" class="transfer-check"><input v-model="programIds" type="checkbox" :value="String(p.id)"/>{{p.name}} · {{p.business_name}}</label><small>Unselected memberships keep their current operating business.</small></fieldset><section v-if="options.transfers.length" class="transfer-history"><strong>Previous business changes</strong><button v-for="t in options.transfers.filter(t=>t.status!=='review')" :key="t.id" class="btn" @click="openTransfer(t)">{{new Date(t.effective_at).toLocaleDateString()}} · {{t.status}} <ArrowRight :size="14"/></button></section><p class="transfer-note"><ShieldCheck :size="17"/>Existing financial records stay with their saved owner. Unpaid arrival balances remain collectible by the original business.</p></template>
 <template v-else-if="review"><div class="transfer-destination"><strong>{{review.transfer.from_business_id?options.businesses.find(b=>Number(b.id)===Number(review.transfer.from_business_id))?.name||'Previous business':'Bookboll'}}</strong><ArrowRight :size="18"/><strong>{{destinationName(review.transfer.to_business_id)}}</strong></div><p class="transfer-note">Status: {{review.transfer.status}}</p><p v-if="review.transfer.error" class="transfer-warning">{{review.transfer.error}}</p><div class="transfer-impact"><div v-for="item in counts" :key="item.label"><strong>{{item.value}}</strong>{{item.label}}</div></div><p v-if="review.transfer.status==='review'" class="transfer-note"><ShieldCheck :size="17"/>This change moves no money and creates no payout. Financial handovers require separate approval.</p><p class="transfer-note">{{review.impact.financial_effect}}</p><p v-for="block in review.impact.blockers" :key="block" class="transfer-warning"><TriangleAlert :size="16"/>{{block}}</p><p class="transfer-note"><CalendarDays :size="16"/>{{new Date(review.transfer.effective_at).toLocaleString()}}</p></template>
 <FinancialHandoverReview v-if="review?.transfer.status==='active'" :key="review.transfer.id" :venue-id="venueId" :review="review"/>
 </div><footer><button class="btn" :disabled="busy" @click="review?review=null:emit('close')">{{review?'Back':'Cancel'}}</button><button v-if="!review" class="btn btn-primary" :disabled="busy||!options||!!dateIssue||(when==='scheduled'&&!effective)" @click="preview">Review impact <ArrowRight :size="15"/></button><button v-else-if="review.transfer.status==='review'" class="btn btn-primary" :disabled="!canConfirm" @click="confirm">Confirm business change</button><template v-else><button v-if="['scheduled','blocked'].includes(review.transfer.status)" class="btn" :disabled="busy" @click="cancelTransfer">Cancel this change</button><button class="btn btn-primary" :disabled="busy" @click="done">Done</button></template></footer></section></div></Teleport></template>
<style scoped>
.transfer-history{display:grid;gap:8px;font-size:12px}.transfer-history .btn{justify-content:space-between}.transfer-backdrop{position:fixed;inset:0;background:#10203388;z-index:1400;display:grid;place-items:center;padding:20px}.transfer-dialog{width:min(620px,100%);max-height:90dvh;border-radius:16px;background:var(--surface);display:flex;flex-direction:column;box-shadow:0 20px 90px #0003}.transfer-dialog header{padding:24px;display:flex;justify-content:space-between;align-items:start;border-bottom:1px solid var(--border)}.transfer-dialog h2{font-size:20px;margin:5px 0 0}.transfer-dialog small{font-size:12px;color:var(--text-muted);line-height:1.6}.transfer-body{padding:24px;overflow:auto;display:grid;gap:18px}.transfer-body>label{display:grid;gap:8px;font-size:13px;font-weight:600}.transfer-from{display:flex;gap:10px;align-items:center;color:var(--text-muted);font-size:12px}.transfer-from strong{display:block;color:var(--text);font-size:14px;margin-top:4px}.transfer-dialog fieldset{border:1px solid var(--border);border-radius:9px;padding:16px}.transfer-dialog legend{font-size:13px;padding:0 5px;font-weight:600}.transfer-check{display:flex;gap:9px;align-items:center;font-size:13px;margin-bottom:12px}.transfer-check input{width:16px;height:16px}.transfer-note{display:flex;gap:9px;align-items:start;font-size:12px;line-height:1.7;color:var(--text-muted);margin:0}.transfer-note svg,.transfer-warning svg{flex-shrink:0;margin-top:2px}.transfer-destination{display:flex;align-items:center;gap:16px;font-size:16px}.transfer-impact{display:grid;grid-template-columns:1fr 1fr;gap:12px}.transfer-impact div{background:var(--bg);padding:16px;border-radius:8px;font-size:12px;color:var(--text-muted)}.transfer-impact strong{display:block;font-size:24px;color:var(--text);margin-bottom:5px}.transfer-error,.transfer-warning{margin:0;padding:12px;background:var(--danger-bg);color:var(--danger-ink);font-size:13px;line-height:1.6;border-radius:7px}.transfer-warning{background:var(--warning-bg);color:var(--warning-ink);display:flex;gap:8px}.transfer-dialog footer{padding:18px 24px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:10px}
</style>
