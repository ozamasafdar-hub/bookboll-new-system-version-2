<script setup>
import { CreditCard, HandCoins, ShieldCheck } from 'lucide-vue-next'

import { computed } from 'vue'
import { formatServiceMoney } from '../../lib/customerTerms.js'
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { eventNotices } from '../../../../shared/serviceRules.js'

const props = defineProps({ summary: Object, detailed: Boolean, cancelled: Boolean })
const { policies, failed, reload } = useBookingPolicies(() => props.summary?.serviceRules)
const money = n => formatServiceMoney(n, props.summary.currency)
const notice = computed(() => {
  if (props.cancelled) return 'This event was cancelled. Players who still had a spot can check My Wallet for their online refund, including any deposit. No payment is due on arrival.'
  const lines = eventNotices(policies.value, props.summary.mode)
  if (props.summary.leavingTerms) lines[0] = props.summary.leavingTerms
  return lines.join(' ')
})
</script>
<template>
  <section v-if="summary && detailed" class="event-cost" aria-label="Event payment">
    <h2>{{ cancelled ? 'Event refund' : 'Payment per person' }}</h2>
    <dl v-if="!cancelled">
      <div>
        <dt><CreditCard :size="17" /> {{ summary.mode === 'deposit' ? 'Online deposit' : 'Pay online' }}</dt>
        <dd>{{ money(summary.onlineDue) }}</dd>
      </div>
      <div v-if="summary.arrivalDue > 0">
        <dt><HandCoins :size="17" /> Pay host on arrival</dt>
        <dd>{{ money(summary.arrivalDue) }}</dd>
      </div>
    </dl>
    <template v-if="summary.nonRefundable">
      <p class="event-terms" lang="en" dir="ltr" translate="no" data-no-translate><ShieldCheck :size="17" />{{ notice }}</p>
      <p v-if="failed" role="status">Additional notices unavailable. <button type="button" @click="reload">Retry</button></p>
    </template>
  </section>
  <section v-else-if="summary" class="event-payment-notice" :class="{deposit:summary.mode==='deposit'}" aria-label="Event payment">
    <div class="epn-heading">{{ summary.mode === 'deposit' ? 'Deposit + pay on arrival' : 'Full online payment' }}</div>
    <dl><div><dt>Pay online</dt><dd>{{ money(summary.onlineDue) }}</dd></div><div v-if="summary.arrivalDue > 0"><dt>Pay the host on arrival</dt><dd>{{ money(summary.arrivalDue) }}</dd></div></dl>
    <template v-if="summary.nonRefundable">
      <p class="event-terms" lang="en" dir="ltr" translate="no" data-no-translate><ShieldCheck :size="17" />{{ notice }}</p>
      <p v-if="failed" role="status">Additional notices unavailable. <button type="button" @click="reload">Retry</button></p>
    </template>
    <p v-if="summary.arrivalDue > 0" class="epn-risk">The remaining payment is arranged directly with the host.</p>
  </section>
</template>
<style scoped>
.event-terms { white-space:pre-line;overflow-wrap:anywhere; }
.event-terms svg { flex-shrink:0; }
[role=status] button { text-decoration:underline; }
.event-cost { container-type: inline-size; padding: 20px; border: 1px solid var(--border); border-radius: 16px; background: var(--surface); }
.event-cost h2 { font-size: 17px; font-weight: 700; letter-spacing: -.02em; }
.event-cost dl { display: flex; margin: 16px 0 0; gap: 18px; }
.event-cost dl > div { flex: 1; min-width: 0; }
.event-cost dl > div + div { border-inline-start: 1px solid var(--border); padding-inline-start: 20px; }
.event-cost dt, .event-cost p { display: flex; gap: 8px; align-items: center; font-size: 14px; color: var(--text-secondary); }
.event-cost svg { flex-shrink: 0; color: var(--info-ink); }
.event-cost dd { margin: 4px 0 0; font-weight: 700; font-size: 21px; color: var(--text); overflow-wrap: anywhere; }
.event-cost p { align-items: flex-start; padding-top: 14px; margin: 16px 0 0; border-top: 1px solid var(--border); font-size: 13px; line-height: 1.5; }
.event-cost p svg { color: var(--warning-ink); margin-top: 1px; }
@container (max-width: 430px) {
  .event-cost dl { flex-direction: column; gap: 12px; }
  .event-cost dl > div { display: flex; align-items: center; gap: 8px; justify-content: space-between; }
  .event-cost dl > div + div { padding: 0; border: 0; }
  .event-cost dd { font-size: 16px; text-align: end; margin: 0; }
  .event-cost dt { font-size: 13px; }
}
.event-payment-notice{padding:16px;border-radius:12px;border:1px solid var(--brand-border,#bfdbfe);background:var(--brand-tint,#eff6ff);color:var(--text);margin:16px 0}.epn-heading{font-weight:750;font-size:14px}.event-payment-notice dl{margin:12px 0}.event-payment-notice dl>div{display:flex;justify-content:space-between;gap:16px;align-items:baseline;margin:8px 0;font-size:13px}.event-payment-notice dt{color:var(--text-secondary)}.event-payment-notice dd{font-size:16px;font-weight:750;margin:0;white-space:nowrap;font-variant-numeric:tabular-nums}.event-payment-notice p{font-size:12px;line-height:1.55;margin:8px 0 0;color:var(--text-secondary)}.event-payment-notice.deposit{border-color:var(--warning-border,#fde68a);background:var(--warning-bg,#fffbeb)}.epn-risk{color:var(--warning-ink,#92400e)!important}@media(max-width:360px){.event-payment-notice{padding:12px}.event-payment-notice dl>div{gap:8px}.event-payment-notice dd{font-size:15px}}
</style>
