<script setup>
import { computed } from 'vue'
import { CreditCard, Info } from 'lucide-vue-next'
import { eventSpotAmounts } from '../../lib/eventPayments.js'
const props = defineProps({currency:String, price:Number, mode:{type:String,default:'full_online'}, deposit:{type:Number,default:null}, feeRate:{type:Number,default:10}, minorFactor:Number, unit:{type:String,default:'spot'}, ownSpot:Boolean})
const split = computed(() => eventSpotAmounts(props.price,props.mode,props.minorFactor,props.deposit,props.feeRate))
const amount = value => Number(value || 0).toLocaleString(undefined, {maximumFractionDigits:2})
</script>
<template>
  <section class="event-fee" aria-label="Spot payment breakdown">
    <div class="event-fee-heading"><h3><CreditCard :size="18" /> For each {{ unit }}</h3><span>No spot fees upfront</span></div>
    <dl class="event-fee-amounts">
      <div><dt>Guest pays online</dt><dd>{{ currency }} {{ amount(split.onlineDue) }}</dd><p>{{ mode === 'deposit' ? 'Your chosen deposit' : 'The full spot price' }}</p></div>
      <div><dt>Bookboll fee</dt><dd>{{ currency }} {{ amount(split.platformFee) }}</dd><p>{{ split.rate }}% · includes processing costs</p></div>
<div v-if="mode === 'deposit'" class="event-fee-cash"><dt>You collect on arrival</dt><dd>{{ currency }} {{ amount(split.arrivalDue) }}</dd><p>Paid directly to you by the guest</p></div>
      <div v-if="split.hostCredit > 0 || mode === 'full_online'" class="event-fee-total"><dt>Your booking credit</dt><dd>{{ currency }} {{ amount(split.hostCredit) }}</dd><p>Available after the event and funds clear</p></div>
    </dl>
    <div class="event-fee-note"><Info :size="16" /><p>Your credit pays for future Bookboll bookings. It cannot be withdrawn or exchanged for cash.</p></div>
    <p class="event-fee-venue">{{ ownSpot ? 'No venue booking is needed for your own spot.' : 'Your venue booking is paid separately.' }}</p>
  </section>
</template>
<style scoped>
.event-fee{margin:16px 0 24px;border:1px solid var(--border);border-radius:12px;overflow:hidden;background:var(--surface);color:var(--text)}.event-fee-heading{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 16px;padding:16px 18px;border-bottom:1px solid var(--border)}.event-fee-heading h3{display:flex;align-items:center;gap:8px;margin:0;font-size:15px;font-weight:700}.event-fee-heading h3 svg{color:var(--brand-ink,var(--brand));flex-shrink:0}.event-fee-heading>span{color:var(--text-muted);font-size:12px}.event-fee-amounts{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin:0}.event-fee-amounts>div{padding:18px;min-width:0}.event-fee-amounts>div+div{border-inline-start:1px solid var(--border)}.event-fee-amounts dt{color:var(--text-muted);font-size:12px;line-height:1.5}.event-fee-amounts dd{margin:7px 0;font-size:22px;line-height:1.25;font-weight:750;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}.event-fee-amounts p,.event-fee-venue{margin:0;color:var(--text-muted);font-size:12px;line-height:1.5}.event-fee-cash{background:var(--warning-bg,#fffbeb)}.event-fee-total{background:var(--success-bg,#ecfdf5)}.event-fee-total dd{color:var(--success-ink,#047857)}.event-fee-note{display:flex;align-items:flex-start;gap:8px;padding:14px 18px 0;border-top:1px solid var(--border);font-size:13px;line-height:1.55}.event-fee-note svg{flex-shrink:0;margin-top:2px;color:var(--text-muted)}.event-fee-note p{margin:0}.event-fee-venue{padding:8px 18px 16px 42px}
@media(max-width:600px){.event-fee-heading{padding:14px}.event-fee-amounts{grid-template-columns:1fr}.event-fee-amounts>div{display:grid;grid-template-columns:minmax(0,1fr) auto;column-gap:12px;padding:14px}.event-fee-amounts>div+div{border-inline-start:0;border-top:1px solid var(--border)}.event-fee-amounts dd{font-size:20px;margin:0;grid-column:2;grid-row:1/3}.event-fee-amounts p{margin-top:4px}.event-fee-note{padding:14px 14px 0}.event-fee-venue{padding:8px 14px 14px 38px}}
</style>
