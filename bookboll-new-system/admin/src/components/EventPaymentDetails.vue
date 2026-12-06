<script setup>
import { computed } from 'vue'
import { CreditCard, ShieldCheck, AlertTriangle, Wallet } from 'lucide-vue-next'
import { eventMoney, eventPaymentTerms } from '../lib/eventPayments.js'
const props = defineProps({event:{type:Object,required:true},financials:{type:Boolean,default:false}})
const terms = computed(() => eventPaymentTerms(props.event))
const money = value => eventMoney(value,terms.value.currency)
</script>

<template>
  <section class="event-payment-details" aria-label="Event payment terms">
    <div class="ep-heading" :class="terms.mode"><CreditCard :size="19"/><div><h3>{{ terms.label }}</h3><p v-if="terms.mode!=='legacy'">{{ terms.rate }}% Bookboll fee · no upfront seat fee</p><p v-else>This event keeps the payment terms it was created with.</p></div></div>
    <template v-if="terms.mode!=='legacy'">
      <dl class="ep-split">
        <div><dt>Price per spot</dt><dd>{{ money(terms.price) }}</dd></div>
        <div><dt>Joiner pays online</dt><dd>{{ money(terms.online) }}</dd></div>
        <div v-if="terms.mode==='deposit'"><dt>To host on arrival</dt><dd>{{ money(terms.arrival) }}</dd></div>
        <div v-else><dt>Host booking credit</dt><dd>{{ money(terms.credit) }}</dd></div>
        <div><dt>Bookboll fee</dt><dd>{{ money(terms.platform) }}</dd></div>
      </dl>
      <p v-if="terms.mode==='deposit'" class="ep-note risk"><AlertTriangle :size="16"/>Arrival payments are collected by the host. Bookboll cannot verify collection.</p>
      <p v-else class="ep-note"><Wallet :size="16"/>Host credit unlocks after the event ends. It can be used for bookings and cannot be withdrawn.</p>
      <p class="ep-note"><ShieldCheck :size="16"/>Joiner cancellations and no-shows are non-refundable. Host or platform cancellation refunds the online payment.</p>
      <p v-if="terms.minimum" class="ep-minimum">Minimum spot price: {{ money(terms.minimum) }}</p>
      <div v-if="financials && event.payment_totals?.length" class="ep-receipts">
        <h4>Recorded online payments</h4>
        <dl v-for="row in event.payment_totals" :key="row.currency">
          <div><dt>Collected</dt><dd>{{ eventMoney(row.online_collected_minor,row.currency,true) }}</dd></div>
          <div><dt>Refunded</dt><dd>{{ eventMoney(row.online_refunded_minor,row.currency,true) }}</dd></div>
          <div v-if="row.online_disputed_minor"><dt>Disputed payment</dt><dd>{{ eventMoney(row.online_disputed_minor,row.currency,true) }}</dd></div>
          <div v-if="row.refund_pending_minor"><dt>Awaiting refund confirmation</dt><dd>{{ eventMoney(row.refund_pending_minor,row.currency,true) }}</dd></div>
          <div><dt>Bookboll fee retained</dt><dd>{{ eventMoney(row.platform_fee_minor,row.currency,true) }}</dd></div>
          <div><dt>Host credit allocated</dt><dd>{{ eventMoney(row.host_credit_minor,row.currency,true) }}</dd></div>
        </dl>
        <small>Bookboll pays processing costs from its fee. Allocated credit includes credit still waiting for the event to finish.</small>
      </div>
    </template>
  </section>
</template>

<style scoped>
.event-payment-details{margin:20px 0;border:1px solid var(--border);border-radius:12px;overflow:hidden}.ep-heading{display:flex;gap:10px;align-items:center;padding:14px 16px;background:var(--info-bg,#eff5ff);color:var(--info-ink,#245ac8)}.ep-heading.full_online{background:var(--success-bg,#edf9f4);color:var(--success-ink,#087f69)}.ep-heading.deposit{background:var(--warning-bg,#fff7e6);color:var(--warning-ink,#a15c12)}.ep-heading svg{flex-shrink:0}.ep-heading h3{margin:0;font-size:15px}.ep-heading p{margin:3px 0 0;font-size:12px;line-height:1.5}.ep-split{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin:0;padding:16px}.ep-split dt{font-size:12px;color:var(--muted)}.ep-split dd{font-size:19px;font-weight:750;margin:5px 0 0;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.ep-note{display:flex;gap:8px;align-items:flex-start;margin:0;padding:0 16px 12px;font-size:12px;line-height:1.6;color:var(--muted)}.ep-note svg{flex-shrink:0;margin-top:2px;color:var(--primary)}.ep-note.risk svg{color:var(--warning-ink,#a15c12)}.ep-minimum{padding:0 16px 14px;margin:0;font-size:12px;color:var(--muted)}.ep-receipts{border-top:1px solid var(--border);padding:16px}.ep-receipts h4{font-size:13px;margin:0 0 12px}.ep-receipts dl{display:grid;gap:9px;margin:0}.ep-receipts dl+dl{margin-top:15px;padding-top:15px;border-top:1px solid var(--border)}.ep-receipts dl>div{display:flex;justify-content:space-between;gap:12px;font-size:12px}.ep-receipts dd{margin:0;font-weight:650;white-space:nowrap}.ep-receipts small{display:block;color:var(--muted);font-size:11px;line-height:1.6;margin-top:12px}@media(max-width:380px){.ep-split{grid-template-columns:1fr}.ep-receipts dl>div{flex-wrap:wrap;gap:4px}}
.ep-heading.full_online { background:var(--positive-bg,#edf9f4); color:var(--positive-ink,#087f69); }
.ep-heading h3,.ep-heading p { color:inherit; }
</style>
