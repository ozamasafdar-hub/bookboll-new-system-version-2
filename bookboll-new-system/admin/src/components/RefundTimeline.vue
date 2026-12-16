<script setup>
import { ref } from 'vue'
import { History, RefreshCw, ChevronDown, CircleCheck, AlertTriangle } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'

const props = defineProps({ paymentId: {type: Number, required: true} })
const emit = defineEmits(['checked'])
const data = ref(null), busy = ref(false), error = ref('')
const money = (amount, currency='AUD') => {
  const fmt = new Intl.NumberFormat(undefined, {style:'currency', currency, currencyDisplay:'code'})
  return fmt.format(amount / 10 ** fmt.resolvedOptions().maximumFractionDigits)
}
const date = at => new Date(at).toLocaleString(undefined, {dateStyle:'medium',timeStyle:'short'})
async function read(check=false) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const r = await apiFetch('/admin/customer-wallets/payments/'+props.paymentId+'/reconciliation', {method:check?'POST':'GET'})
    if (!r.success) throw new Error(r.message || 'Could not verify the payment.')
    data.value = r.data
    if (check) emit('checked')
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <details class="refund-track" @toggle="!data && $event.target.open && read()">
    <summary><History :size="17"/> Payment &amp; refund history <ChevronDown :size="16"/></summary>
    <div class="track-body" :aria-busy="busy">
      <div v-if="error" role="alert" class="track-alert">{{error}} <button type="button" @click="read()">Reload</button></div>
      <span v-if="busy" role="status">{{data?'Checking Stripe…':'Loading history…'}}</span>
      <template v-if="data">
        <div class="track-state">
          <strong>{{data.card_status}}</strong>
          <b v-if="data.verified && !error" class="ok"><CircleCheck :size="14"/> Reconciled</b>
          <b v-else-if="data.issues.length || error"><AlertTriangle :size="14"/> Review needed</b>
          <b v-else-if="data.missing_update"><AlertTriangle :size="14"/> Refund update missing</b>
          <small v-else>{{data.pending ? 'Waiting for Stripe' : 'Not checked'}}</small>
        </div>
        <div v-for="issue in data.issues" :key="issue" class="track-alert">{{issue}}</div>
        <small v-if="data.missing_update && !data.issues.length">{{data.can_check ? 'Check Stripe to confirm the refund status.' : 'Ask a platform admin to check Stripe.'}} A missing update does not mean the refund failed.</small>
        <small v-if="data.verified && data.missing_deliveries">Verified directly with Stripe. Some webhook records are unavailable.</small>
        <ol>
          <li v-for="(row,i) in data.timeline" :key="i">
            <div>{{row.title}}<small v-if="row.note">{{row.note}}</small><small v-if="row.time">{{date(row.time)}}</small></div>
            <div class="track-money">
              <strong v-if="row.minor != null">{{money(row.minor,data.currency)}}</strong>
              <small v-if="row.aud != null && (data.currency!=='AUD'||row.minor!==row.aud)">{{row.title==='Settlement difference' && row.aud>0?'+':''}}{{money(row.aud)}}</small>
            </div>
          </li>
        </ol>
        <div v-if="data.provider_owed_minor" class="track-alert">Provider owes Bookboll <strong>{{money(data.provider_owed_minor)}}</strong></div>
        <div class="track-foot">
          <div><small>{{data.last_checked_at ? 'Last checked '+date(data.last_checked_at) : 'Not checked yet'}}</small>
          <small v-if="data.can_check">Updates records only. No new refund.</small></div>
          <button v-if="data.can_check" class="btn" type="button" :disabled="busy" @click="read(true)"><RefreshCw :size="14"/> Check Stripe</button>
        </div>
      </template>
    </div>
  </details>
</template>

<style scoped>
.refund-track {color:var(--text);border-block:1px solid var(--border);font-size:14px;line-height:1.45;margin-block:12px}
.refund-track summary,.track-state,.track-foot,.track-state b,.track-foot button {display:flex;align-items:center;gap:8px}
.refund-track summary {list-style:none;cursor:pointer;min-height:46px;color:var(--primary-ink);font-weight:650}
summary::-webkit-details-marker {display:none}
summary svg:last-child {margin-inline-start:auto}
details[open] summary svg:last-child {transform:rotate(180deg)}
.track-body {display:grid;gap:12px;padding-block:4px 16px}
.track-state,.track-foot {flex-wrap:wrap;justify-content:space-between}
.track-state b,.track-alert {color:var(--warning-ink);background:var(--warning-bg);padding:6px 9px;border-radius:7px;font-size:13px}
.track-state b.ok {background:var(--positive-bg);color:var(--positive-ink)}
.refund-track ol {margin:0;padding:0;list-style:none}
.refund-track li {display:flex;justify-content:space-between;gap:10px;position:relative;padding-inline-start:19px;overflow-wrap:anywhere}
.refund-track li:not(:last-child) {padding-bottom:16px}
.refund-track li:not(:last-child)::before {content:"";position:absolute;inset-inline-start:4px;top:10px;height:100%;border-inline-start:1px solid var(--border)}
.refund-track li::after {content:"";position:absolute;inset-inline-start:0;top:6px;width:9px;height:9px;border-radius:50%;background:var(--primary-ink)}
.refund-track small {display:block;color:var(--muted);font-size:12px;margin-top:2px}
.track-money {text-align:end;font-variant-numeric:tabular-nums}
.track-foot {border-top:1px solid var(--border);padding-top:12px}
.track-foot button {color:var(--primary-ink);background:var(--primary-soft);min-height:42px}
</style>
