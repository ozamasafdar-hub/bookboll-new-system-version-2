<script setup>
import { CalendarDays, ArrowUpRight, WalletCards, ShieldCheck } from 'lucide-vue-next'
import { money } from '../lib/paymentReport.js'
defineProps({ payment:{ type:Object, required:true } })
defineEmits(['navigate'])
const creditLabel = status => ({ reversed:'Reversed', held:'On hold for refund', awaiting_payment:'Awaiting confirmed payment', after_event:'Unlocks after the event', released:'Released for future bookings', awaiting_funds:'Awaiting cleared funds in Wise' }[status] || 'Recorded')
</script>

<template>
  <section class="event-receipt" aria-label="Event payment breakdown">
    <header><span class="event-receipt-icon"><CalendarDays :size="20"/></span><div><h3>{{payment.title}}</h3><small>{{payment.payment_mode==='deposit'?'Deposit + on arrival · 30% Bookboll fee':'Full online payment · 20% Bookboll fee'}}</small></div></header>
    <p v-if="payment.refunded || payment.refund_pending" class="event-receipt-notice">{{payment.refunded?'Online payment refunded. The original split is shown below; host credit has been reversed.':'Refund in progress. This payment and its host credit are held until the refund is resolved.'}}</p>
    <p v-else-if="payment.processor_reversal_amount>0" class="event-receipt-notice">Processor {{payment.processor_reversal_state==='disputed'?'dispute':'reversal'}}: {{money(payment.processor_reversal_amount,payment.currency)}}. The original payment split is shown below; affected host credit is unavailable.</p>
    <dl>
      <div><dt>Price per spot</dt><dd>{{money(payment.spot_price,payment.currency)}}</dd></div>
      <div class="event-receipt-total"><dt>{{payment.status==='pending'?'Online payment due':'Original online payment'}}</dt><dd>{{money(payment.online_amount,payment.currency)}}</dd></div>
      <div><dt>Bookboll fee<small>Stripe processing costs are paid by Bookboll</small></dt><dd>{{money(payment.platform_fee,payment.currency)}}</dd></div>
      <div v-if="payment.host_credit>0" class="event-receipt-credit"><dt><WalletCards :size="16"/> Host booking credit<small>{{payment.host_name || 'Event host'}} · {{creditLabel(payment.credit_status)}}</small></dt><dd>{{money(payment.host_credit,payment.currency)}}</dd></div>
      <div v-if="payment.arrival_due>0" class="event-receipt-arrival"><dt>Pay directly to host at arrival<small>Not collected by Bookboll; payment is unverified</small></dt><dd>{{money(payment.arrival_due,payment.currency)}}</dd></div>
    </dl>
    <p v-if="payment.credit_aud_minor" class="event-receipt-note">AUD backing recorded: {{ money(payment.credit_aud_minor / 100,'AUD') }}</p><p v-if="payment.host_credit>0" class="event-receipt-note">Host credit keeps the event currency and becomes spendable after the event ends and its funds clear into Wise. It cannot be withdrawn.</p>
    <p class="event-receipt-note"><ShieldCheck :size="15"/> Joiner cancellation and no-show are non-refundable. Host or platform cancellation refunds the online payment.</p>
    <router-link v-if="payment.can_view_event" class="event-receipt-link" :to="{path:'/moderation',query:{event:String(payment.event_id)}}" @click="$emit('navigate')">View event <ArrowUpRight :size="15"/></router-link>
  </section>
</template>

<style scoped>
.event-receipt { padding:20px; background:var(--surface); border:1px solid var(--border); border-radius:12px; }
.event-receipt header { display:flex; gap:12px; align-items:center; }
.event-receipt-icon { display:grid; place-items:center; width:40px; height:40px; flex:none; background:var(--info-bg); color:var(--info-ink); border-radius:10px; }
.event-receipt h3 { margin:0 0 4px; font-size:16px; overflow-wrap:anywhere; }
.event-receipt small { color:var(--text-secondary); font-size:12px; line-height:1.5; }
.event-receipt dl { margin:18px 0 12px; display:grid; gap:0; }
.event-receipt dl>div { display:flex; align-items:start; justify-content:space-between; gap:16px; padding:12px 0; border-top:1px solid var(--border); }
.event-receipt dt { font-size:13px; font-weight:600; }.event-receipt dt svg { vertical-align:middle; margin-right:4px; }.event-receipt dt small { display:block; font-weight:400; margin-top:4px; }
.event-receipt dd { margin:0; font-size:14px; font-weight:650; white-space:nowrap; font-variant-numeric:tabular-nums; }
.event-receipt-total { color:var(--info-ink); }.event-receipt-credit { color:var(--positive-ink); }.event-receipt-arrival { color:var(--warning-ink); }
.event-receipt-note { display:flex; gap:6px; align-items:start; color:var(--text-secondary); font-size:12px; line-height:1.6; margin:10px 0 0; }.event-receipt-note svg { flex:none; margin-top:2px; }
.event-receipt-notice { background:var(--warning-bg); color:var(--warning-ink); padding:12px; border-radius:8px; font-size:13px; line-height:1.5; }
.event-receipt-link { display:inline-flex; gap:6px; align-items:center; min-height:44px; color:var(--info-ink); font-weight:600; font-size:13px; margin-top:8px; }
@media(max-width:420px) { .event-receipt { padding:14px; }.event-receipt dl>div { flex-wrap:wrap; gap:6px; }.event-receipt dd { margin-left:auto; }.event-receipt h3 { font-size:15px; } }
</style>
