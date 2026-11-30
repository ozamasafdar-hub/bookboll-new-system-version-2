<script setup>
import { computed, ref, watch, onMounted, onUnmounted } from 'vue'
import { apiFetch } from '../lib/api.js'
const props = defineProps({ payout: Object, transfer: Object, canSend: Boolean })
const emit = defineEmits(['updated'])
const current = ref(props.transfer), busy = ref(false), error = ref(''), confirmed = ref(false)
const cancelReason = ref('')
watch(() => props.transfer, value => { current.value = value })
const money = value => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'AUD' }).format((value || 0) / 100)
const expired = computed(() => !current.value?.expires_at || new Date(current.value.expires_at) <= new Date())
const state = computed(() => props.payout.status === 'cancelled' ? 'Request cancelled' : ({ quoted: 'Ready for approval', awaiting_funding: 'Complete funding in Wise', processing: 'Processing with Wise', sent: 'Sent by Wise', needs_review: 'Needs attention in Wise' })[current.value?.status] || 'Review the transfer')
async function action(name) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    const r = await apiFetch(`/admin/business-payouts/${props.payout.id}/${name==='cancel'?'cancel':'wise/'+name}`, { method: 'POST', body: { confirmed: confirmed.value, fingerprint: current.value?.fingerprint, notes: cancelReason.value } })
    if (!r.success) throw Error(r.message || 'Wise could not complete this request.')
    if (name !== 'cancel') current.value = r.data.wise
    confirmed.value = false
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
  if (!document.hidden && !busy.value && current.value?.external_id && current.value?.status !== 'sent' && props.canSend) action('refresh')
}, 30000) })
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <section class="wise-payout" aria-label="Wise sandbox payout">
    <header><div><span class="sandbox-label">WISE SANDBOX · TEST FUNDS</span><h3>{{ state }}</h3></div></header>
    <p v-if="!current">Send this payout to its saved test bank account. Review Wise’s fee before approval. Real transfers are disabled.</p>
    <template v-else>
      <dl class="wise-amounts"><div><dt>Wallet debit</dt><dd>{{ money(current.debit_minor) }}</dd></div><div><dt>Wise transfer fee</dt><dd>{{ money(current.fee_minor) }}</dd></div><div class="recipient-amount"><dt>Provider receives</dt><dd>{{ money(current.target_minor) }}</dd></div></dl>
      <p v-if="!current.submitted_at">The transfer fee is included in the wallet debit and deducted from the provider’s payout. This AUD transfer has no currency conversion.</p>
      <p v-else-if="!current.sent_at">The payout remains reserved. Wise may require funding or account verification in its sandbox. Do not make a separate transfer or mark this request paid manually.</p>
      <p v-else>Wise reports that the transfer was sent. The wallet debit is recorded once and the Wise receipt is available in payout history. Sent does not confirm the bank has credited the recipient.</p>
      <p v-if="current.external_id" class="transfer-ref">Wise transfer #{{ current.external_id }} <span v-if="current.synced_at">· Checked {{ new Date(current.synced_at).toLocaleString() }}</span></p>
      <p v-if="current.last_error" role="status" class="wise-attention">{{ current.last_error }}</p>
    </template>
    <p v-if="error" role="alert" class="wise-attention">{{ error }}</p>
    <label v-if="canSend && payout.status==='pending' && current && !current.submitted_at && !expired" class="wise-confirm"><input v-model="confirmed" type="checkbox"/> I approve this sandbox payout, its saved bank account and the {{ money(current.fee_minor) }} Wise fee.</label>
    <div class="wise-actions">
      <button v-if="canSend && !current?.submitted_at && payout.status==='pending'" type="button" class="btn" :disabled="busy" @click="action('quote')">{{ current ? 'Refresh quote' : 'Get Wise quote' }}</button>
      <button v-if="canSend && payout.status==='pending' && current && !current.submitted_at" type="button" class="btn btn-primary" :disabled="busy || !confirmed || expired" @click="action('submit')">Approve sandbox payout</button>
      <button v-if="canSend && current?.submitted_at && !current.external_id" type="button" class="btn" :disabled="busy" @click="action('submit')">Recover same transfer</button>
      <button v-if="canSend && current?.external_id" type="button" class="btn" :disabled="busy" @click="action('refresh')">Refresh Wise status</button>
      <a v-if="canSend && current?.url" class="btn" :href="current.url" target="_blank" rel="noopener noreferrer">Open in Wise ↗</a>
    </div>
    <small v-if="current && !current.submitted_at">{{ expired ? 'Quote expired — get a fresh quote before approval.' : 'Quote expires ' + new Date(current.expires_at).toLocaleTimeString() }}</small>
    <details v-if="canSend && !current?.submitted_at && payout.status==='pending'"><summary>Cancel this payout request</summary><p>Use this if refunds reduced the balance or the saved bank details need correcting. A submitted Wise transfer cannot be cancelled here.</p><label>Reason<textarea v-model="cancelReason" maxlength="2000"/></label><button type="button" class="btn" :disabled="busy||cancelReason.trim().length<5" @click="action('cancel')">Cancel request</button></details>
  </section>
</template>

<style scoped>
.wise-payout{border:1px solid var(--border);border-radius:10px;padding:20px;background:var(--surface)}.sandbox-label{font-size:10px;letter-spacing:.08em;font-weight:700;color:var(--warning-ink)}h3{margin:7px 0 14px;font-size:18px}.wise-payout p,.wise-payout small{font-size:12px;line-height:1.7;color:var(--text-secondary)}.wise-amounts{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:16px 0}.wise-amounts>div{padding:12px;background:var(--bg);border-radius:7px}.wise-amounts dt{font-size:11px;color:var(--text-muted)}.wise-amounts dd{font-size:19px;font-weight:650;margin:7px 0 0;font-variant-numeric:tabular-nums}.recipient-amount{border:1px solid var(--primary)}.wise-actions{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 8px}.wise-confirm{display:flex!important;flex-direction:row!important;gap:10px;align-items:flex-start;font-size:12px;line-height:1.6}.wise-confirm input{width:17px;flex-shrink:0;margin-top:3px}.wise-attention{background:var(--warning-bg);padding:12px;border-radius:6px;color:var(--warning-ink)!important}.transfer-ref{overflow-wrap:anywhere}@media(max-width:560px){.wise-amounts{grid-template-columns:1fr}.wise-amounts>div{display:flex;justify-content:space-between;align-items:center}.wise-amounts dd{margin:0}}
</style>
