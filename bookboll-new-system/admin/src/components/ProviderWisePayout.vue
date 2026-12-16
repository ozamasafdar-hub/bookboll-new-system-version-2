<script setup>
import { computed, ref, watch, onMounted, onUnmounted } from 'vue'
import { walletMoney } from '../lib/walletDirectory.js'
import { apiFetch } from '../lib/api.js'
const props = defineProps({ payout: Object, transfer: Object, canSend: Boolean, blocked: Boolean })
const emit = defineEmits(['updated'])
const current = ref(props.transfer), busy = ref(false), error = ref(''), confirmed = ref(false)
const cancelReason = ref('')
const cancelConfirmed = ref(false)
watch(() => props.transfer, value => {
  if (value?.fingerprint !== current.value?.fingerprint) confirmed.value = false
  current.value = value
})
watch(() => props.blocked, () => { confirmed.value = false })
const money = walletMoney
const expired = computed(() => !current.value?.expires_at || new Date(current.value.expires_at) <= new Date())
const state = computed(() => props.payout.status === 'cancelled' ? 'Request cancelled' : ({ quoted: 'Ready for approval', awaiting_funding: 'Waiting for funding', processing: 'Processing with Wise', sent: 'Sent by Wise', needs_review: 'Needs attention in Wise', cancellation_pending:'Cancellation requested', return_pending:'Waiting for returned funds', returned:'Returned to wallet', cancelled:'Cancelled before funding' })[current.value?.status] || 'Review the transfer')
const resolved = computed(() => ['cancelled','returned'].includes(props.payout.status) || !!current.value?.resolved_at)
async function action(name) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    const r = await apiFetch(`/admin/business-payouts/${props.payout.id}/${name==='cancel-request'?'cancel':'wise/'+name}`, { method: 'POST', body: { confirmed: name==='cancel'?cancelConfirmed.value:confirmed.value, fingerprint: current.value?.fingerprint, notes: cancelReason.value } })
    if (!r.success) throw Error(r.message || 'Wise could not complete this request.')
    if (name !== 'cancel-request') current.value = r.data.wise
    confirmed.value = false; cancelConfirmed.value = false
    emit('updated')
  } catch (e) {
    error.value = e.message
    // Submission may have succeeded before a funding error. Read its persisted state.
    const r = await apiFetch(`/admin/business-payouts/${props.payout.id}/wise`).catch(() => null)
    if (r?.success) { current.value = r.data.wise; emit('updated') }
  } finally { busy.value = false }
}
let timer
onMounted(() => { timer = setInterval(() => {
  if (!document.hidden && !busy.value && current.value?.external_id && !['sent','returned','cancelled'].includes(current.value?.status) && props.canSend) action('refresh')
}, 30000) })
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <section class="wise-payout" aria-label="Bank transfer">
    <header><h3>{{ state }}</h3></header>
    <p v-if="payout.sandbox_only && !current?.submitted_at && !resolved" class="transfer-mode">Test transfer · no money will be sent.</p>
    <p v-if="!current && !resolved">Review the saved bank account, payout amount and Wise transfer fee before approving.</p>
    <template v-if="current">
      <dl v-if="current.status==='returned'" class="wise-amounts"><div><dt>Original payout</dt><dd>{{money(current.debit_minor)}}</dd></div><div class="recipient-amount"><dt>Credited to wallet</dt><dd>{{money(current.returned_minor)}}</dd></div><div><dt>Not returned by Wise</dt><dd>{{money(current.unreturned_minor)}}</dd></div></dl>
      <dl v-else-if="!resolved" class="wise-amounts"><div><dt>Wallet amount</dt><dd>{{ money(current.debit_minor) }}</dd></div><div><dt>Quoted Wise fee</dt><dd>{{ money(current.fee_minor) }}</dd></div><div class="recipient-amount"><dt>Bank amount</dt><dd>{{ money(current.target_minor) }}</dd></div></dl>
      <p v-if="current.status==='returned'">The confirmed return has been credited to this wallet. The original payout stays in its history. No replacement is sent automatically.</p>
      <p v-else-if="resolved">The reservation is released. No money was sent from this request. This period will not be retried automatically.</p>
      <p v-else-if="current.status==='return_pending'">This payout was stopped or returned. Its funds remain reserved or deducted until Wise confirms the return. Refresh checks the transfer and its balance statement.</p>
      <p v-else-if="current.status==='cancellation_pending'">Wise has not confirmed cancellation yet. The money remains reserved.</p>
      <p v-else-if="!current.submitted_at">The transfer fee is included in the wallet amount and deducted from the provider’s payout. This AUD transfer has no currency conversion.</p>
      <p v-else-if="!current.sent_at">The payout is reserved while Wise processes the transfer. Its status will update here automatically.</p>
      <p v-else>Wise has sent the transfer. The receipt is available in payout history. Your bank may take additional time to credit the account.</p>
      <p v-if="current.external_id" class="transfer-ref">Wise transfer #{{ current.external_id }} <span v-if="current.synced_at">· Checked {{ new Date(current.synced_at).toLocaleString() }}</span></p>
      <p v-if="current.last_error" role="status" class="wise-attention">{{ current.last_error }}</p>
      <p v-if="current.cancel_reason"><strong>Cancellation reason:</strong> {{current.cancel_reason}}</p>
      <small v-if="current.return_checked_at">Return checked against Wise records: {{new Date(current.return_checked_at).toLocaleString()}}</small>
    </template>
    <p v-if="error" role="alert" class="wise-attention">{{ error }}</p>
    <label v-if="canSend && payout.status==='pending' && current && !current.submitted_at && !expired" class="wise-confirm"><input :disabled="blocked" v-model="confirmed" type="checkbox"/> I approve this payout to the saved bank account, including the {{ money(current.fee_minor) }} transfer fee.</label>
    <div class="wise-actions">
      <button v-if="canSend && !current?.submitted_at && payout.status==='pending'" type="button" class="btn" :disabled="busy" @click="action('quote')">{{ current ? 'Refresh quote' : 'Get Wise quote' }}</button>
      <button v-if="canSend && payout.status==='pending' && current && !current.submitted_at" type="button" class="btn btn-primary" :disabled="busy || blocked || !confirmed || expired" @click="action('submit')">Approve payout</button>
      <button v-if="canSend && current?.submitted_at && !current.external_id && !resolved && !current.cancel_requested_at" type="button" class="btn" :disabled="busy" @click="action('submit')">Recover same transfer</button>
      <button v-if="canSend && current?.external_id" type="button" class="btn" :disabled="busy" @click="action('refresh')">Refresh Wise status</button>
      <a v-if="canSend && current?.url" class="btn" :href="current.url" target="_blank" rel="noopener noreferrer">Open in Wise ↗</a>
    </div>
    <small v-if="current && !current.submitted_at && !resolved">{{ expired ? 'Quote expired — get a fresh quote before approval.' : 'Quote expires ' + new Date(current.expires_at).toLocaleTimeString() }}</small>
    <details v-if="canSend && !current?.submitted_at && payout.status==='pending'"><summary>Cancel this payout request</summary><p>The reserved amount returns to the wallet. This period will not be retried automatically. You can review a replacement request later. Future scheduled requests continue.</p><label>Reason<textarea v-model="cancelReason" maxlength="2000"/></label><button type="button" class="btn" :disabled="busy||cancelReason.trim().length<5" @click="action('cancel-request')">Cancel request</button></details>
    <details v-else-if="canSend && current?.can_request_cancel && !resolved"><summary>Request cancellation from Wise</summary><p>Wise can stop transfers that are still waiting for funding. If processing has already started, cancellation may be refused. Funds remain reserved until the result is confirmed.</p><label>Reason<textarea v-model="cancelReason" maxlength="2000"/></label><label class="wise-confirm"><input type="checkbox" v-model="cancelConfirmed"/> Request cancellation of this Wise transfer.</label><button type="button" class="btn" :disabled="busy||!cancelConfirmed||cancelReason.trim().length<5" @click="action('cancel')">Request cancellation</button></details>
    <p v-else-if="current?.submitted_at && !resolved && !current?.cancel_requested_at" class="wise-attention">{{canSend?'To stop a transfer already processing, open it in Wise and contact Wise support.':'Contact Bookboll if you need help with this transfer.'}} The dashboard will track any confirmed return.</p>
    <details v-if="current?.history?.length" class="wise-history"><summary>Transfer activity</summary><ul><li v-for="(event,i) in current.history" :key="i"><strong>{{({submitted:'Submitted to Wise',sent:'Sent by Wise',returned:'Returned to wallet',return_pending:'Return pending',cancelled:'Cancelled',processing:'Processing',needs_review:'Needs attention',awaiting_funding:'Waiting for funding',cancellation_requested:'Cancellation requested',cancellation_pending:'Cancellation pending'})[event.status]||event.status}}</strong><small>{{new Date(event.at).toLocaleString()}}</small><p v-if="event.reason">{{event.reason}}</p></li></ul></details>
  </section>
</template>

<style scoped>
.wise-payout details{border-top:1px solid var(--border);margin-top:16px;padding-top:14px}.wise-payout summary{cursor:pointer;font-size:12px;font-weight:600}.wise-payout label:not(.wise-confirm){display:grid;gap:6px;margin:12px 0;font-size:12px}.wise-payout textarea{width:100%;min-height:72px}.wise-history ul{list-style:none;padding:0}.wise-history li{border-left:2px solid var(--border);padding:4px 0 14px 12px;font-size:12px}.wise-history small{display:block}

.wise-payout{border:1px solid var(--border);border-radius:10px;padding:20px;background:var(--surface)}.transfer-mode{font-size:10px;letter-spacing:.08em;font-weight:700;color:var(--warning-ink)}h3{margin:7px 0 14px;font-size:18px}.wise-payout p,.wise-payout small{font-size:12px;line-height:1.7;color:var(--text-secondary)}.wise-amounts{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:16px 0}.wise-amounts>div{padding:12px;background:var(--bg);border-radius:7px}.wise-amounts dt{font-size:11px;color:var(--text-muted)}.wise-amounts dd{font-size:19px;font-weight:650;margin:7px 0 0;font-variant-numeric:tabular-nums}.recipient-amount{border:1px solid var(--primary)}.wise-actions{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 8px}.wise-confirm{display:flex!important;flex-direction:row!important;gap:10px;align-items:flex-start;font-size:12px;line-height:1.6}.wise-confirm input{width:17px;flex-shrink:0;margin-top:3px}.wise-attention{background:var(--warning-bg);padding:12px;border-radius:6px;color:var(--warning-ink)!important}.transfer-ref{overflow-wrap:anywhere}@media(max-width:560px){.wise-amounts{grid-template-columns:1fr}.wise-amounts>div{display:flex;justify-content:space-between;align-items:center}.wise-amounts dd{margin:0}}
</style>
