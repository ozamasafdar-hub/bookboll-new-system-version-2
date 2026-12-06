<script setup>
defineProps({summary:Object})
const money = n => Number(n || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})
</script>
<template>
  <section v-if="summary" class="event-payment-notice" :class="{deposit:summary.mode==='deposit'}" aria-label="Event payment">
    <div class="epn-heading">{{ summary.mode === 'deposit' ? 'Deposit + pay on arrival' : 'Full online payment' }}</div>
    <dl><div><dt>Pay online</dt><dd>{{ summary.currency }} {{ money(summary.onlineDue) }}</dd></div><div v-if="summary.arrivalDue > 0"><dt>Pay the host on arrival</dt><dd>{{ summary.currency }} {{ money(summary.arrivalDue) }}</dd></div></dl>
    <p v-if="summary.nonRefundable">Non-refundable if you cancel or do not attend. If the host or Bookboll cancels the event, your online payment is refunded.</p>
    <p v-if="summary.arrivalDue > 0" class="epn-risk">The remaining payment is arranged directly with the host.</p>
  </section>
</template>
<style scoped>
.event-payment-notice{padding:16px;border-radius:12px;border:1px solid var(--brand-border,#bfdbfe);background:var(--brand-tint,#eff6ff);color:var(--text);margin:16px 0}.epn-heading{font-weight:750;font-size:14px}.event-payment-notice dl{margin:12px 0}.event-payment-notice dl>div{display:flex;justify-content:space-between;gap:16px;align-items:baseline;margin:8px 0;font-size:13px}.event-payment-notice dt{color:var(--text-secondary)}.event-payment-notice dd{font-size:16px;font-weight:750;margin:0;white-space:nowrap;font-variant-numeric:tabular-nums}.event-payment-notice p{font-size:12px;line-height:1.55;margin:8px 0 0;color:var(--text-secondary)}.event-payment-notice.deposit{border-color:var(--warning-border,#fde68a);background:var(--warning-bg,#fffbeb)}.epn-risk{color:var(--warning-ink,#92400e)!important}@media(max-width:360px){.event-payment-notice{padding:12px}.event-payment-notice dl>div{gap:8px}.event-payment-notice dd{font-size:15px}}
</style>
