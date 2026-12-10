<script setup>
import { computed } from 'vue'
import RecordLinks from './RecordLinks.vue'
import PaymentCostBreakdown from './PaymentCostBreakdown.vue'
import PromotionBreakdown from './PromotionBreakdown.vue'
import { paymentCategories, statusOptions, labelFor, money } from '../lib/paymentReport.js'
const props = defineProps({ payment:Object })
const sections = computed(() => props.payment.bookings?.length ? props.payment.bookings : [{
  id:null, listing_name:props.payment.membership_name || props.payment.title,
  reference:props.payment.display_reference, allocations:props.payment.allocations || [],
}])
defineEmits(['booking','navigate'])
const feeCategories = ['provider_booking_fee','owned_platform_fee','provider_membership_fee','event_fee']
const allocationLabel = row => row.fee_kind_label || ({provider_booking_fee:'Bookboll fee',owned_platform_fee:'Bookboll fee',provider_online:'Provider share',owned_online:'Venue share',provider_arrival:'Pay on arrival',provider_manual:'Direct collection',owned_onsite:'Direct collection'}[row.category] || labelFor(paymentCategories,row.category))
const visibleBookingRow = booking => booking.allocations.find(row => row.can_view_booking !== false)
const sharedStatus = booking => [...new Set(booking.allocations.map(row=>row.status))].length===1 ? booking.allocations[0]?.status : null
const refundTotal = booking => {
  const receipts = [...new Map(booking.allocations.filter(row=>row.refund_evidence).map(row=>[row.refund_evidence.payment_id,row.refund_evidence])).values()]
  return receipts.length && new Set(receipts.map(row=>row.currency)).size===1 ? {amount:receipts.reduce((sum,row)=>sum+Number(row.amount),0),currency:receipts[0].currency} : null
}
</script>

<template>
  <div class="pay-booking-breakdowns">
    <section v-for="booking in sections" :key="booking.id" class="pay-booking-breakdown">
      <header class="pay-booking-heading"><div><strong>{{ booking.listing_name || booking.venue_name }}</strong><small>{{booking.reference}}</small></div><span v-if="sharedStatus(booking)" class="pay-status" :class="'pay-status-'+sharedStatus(booking)">{{labelFor(statusOptions,sharedStatus(booking))}}</span></header>
      <div v-if="refundTotal(booking)" class="pay-refunded-total"><span>Refunded to customer</span><strong>{{money(refundTotal(booking).amount,refundTotal(booking).currency)}}</strong></div>
      <PromotionBreakdown :promotion="booking.allocations.find(row=>row.promotion)?.promotion" :currency="booking.allocations[0]?.currency"/>
      <template v-for="row in booking.allocations" :key="row.id">
      <div class="pay-group-allocation">
        <div><b>{{row.category==='provider_online' && row.gateway_fee?.payer==='provider'?'Provider share before gateway fees':allocationLabel(row)}}</b><small v-if="feeCategories.includes(row.category)&&row.fee_type==='fixed_deposit'">Fixed {{row.channel==='site'?'website':'marketplace'}} deposit</small><small v-else-if="row.fee_rate!=null&&feeCategories.includes(row.category)">{{row.fee_rate}}% {{row.allocation_basis==='owner_confirmed_legacy_20pct'?'owner-confirmed historical rate':'agreed fee'}}</small><small v-else>{{row.recipient_label}}</small></div>
        <div><b>{{ money(row.amount,row.currency) }}</b><span v-if="!sharedStatus(booking)" class="pay-status" :class="'pay-status-' + row.status">{{ labelFor(statusOptions,row.status) }}</span></div>
      </div>
      <PaymentCostBreakdown v-if="row.cost_components?.length" :costs="row.cost_components"/>
      <div v-else-if="row.gateway_fee" class="pay-group-allocation pay-gateway-fee">
        <div><b>Payment gateway fee</b><small>{{ row.gateway_fee.payer==='provider' ? 'Deducted from the provider share' : 'Paid by Bookboll' }}</small></div>
        <div v-if="row.gateway_fee.confirmed"><b>{{ row.gateway_fee.converted ? '≈ ' : '' }}{{ money(row.gateway_fee.amount, row.gateway_fee.currency) }}</b>
          <small v-if="row.gateway_fee.converted && row.gateway_fee.settlement_amount!=null">{{ money(row.gateway_fee.settlement_amount, row.gateway_fee.settlement_currency) }} at settlement</small>
        </div>
        <div v-else><small>Awaiting Stripe confirmation</small></div>
      </div>
      <div v-if="row.gateway_fee?.net_share!=null" class="pay-group-allocation pay-provider-net">
        <div><b>Provider net earnings</b></div>
        <div><b>{{ row.gateway_fee.converted ? '≈ ' : '' }}{{ money(row.gateway_fee.net_share, row.currency) }}</b></div>
      </div>
      </template>
      <div class="pay-booking-actions"><button v-if="booking.id && visibleBookingRow(booking)" class="btn primary" @click="$emit('booking',visibleBookingRow(booking))">View booking</button><RecordLinks :booking-id="booking.id" :member-id="booking.allocations.find(row=>row.member_id)?.member_id" :booking-ref="booking.reference" :payment-id="booking.allocations[0]?.source_payment_id" :treasury-label="booking.allocations.some(row=>row.category==='owned_online')?'Bookboll wallet record':'Bookboll earnings'" current="payment" hide-booking @navigate="$emit('navigate')"/></div>
      <details class="pay-allocation-records"><summary>Original records</summary><p v-for="row in booking.allocations" :key="row.id"><span>{{row.payment_id||'#'+row.id}}</span><b>{{money(row.amount,row.currency)}}</b></p></details>
    </section>
  </div>
</template>

<style scoped>
.pay-provider-net { border-top: 1px solid var(--border); }
.pay-refunded-total{display:flex;justify-content:space-between;gap:16px;padding:12px;margin:12px 0;background:var(--primary-soft,#eef4ff);border-radius:8px;font-size:13px}.pay-refunded-total strong{font-variant-numeric:tabular-nums}
.pay-gateway-fee > div:last-child, .pay-provider-net > div:last-child { text-align: end; }
</style>
