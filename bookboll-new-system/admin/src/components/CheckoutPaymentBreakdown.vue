<script setup>
import RecordLinks from './RecordLinks.vue'
import { paymentCategories, statusOptions, labelFor, money } from '../lib/paymentReport.js'
defineProps({ payment:Object })
defineEmits(['booking','navigate'])
const feeCategories = ['provider_booking_fee','owned_platform_fee','provider_membership_fee','event_fee']
const allocationLabel = row => ({provider_booking_fee:'Bookboll fee',owned_platform_fee:'Bookboll fee',provider_online:'Provider share',owned_online:'Venue share',provider_arrival:'Pay on arrival',provider_manual:'Direct collection',owned_onsite:'Direct collection'}[row.category] || labelFor(paymentCategories,row.category))
const sharedStatus = booking => [...new Set(booking.allocations.map(row=>row.status))].length===1 ? booking.allocations[0]?.status : null
</script>

<template>
  <div class="pay-booking-breakdowns">
    <section v-for="booking in payment.bookings" :key="booking.id" class="pay-booking-breakdown">
      <header class="pay-booking-heading"><div><strong>{{ booking.listing_name || booking.venue_name }}</strong><small>{{booking.reference}}</small></div><span v-if="sharedStatus(booking)" class="pay-status" :class="'pay-status-'+sharedStatus(booking)">{{labelFor(statusOptions,sharedStatus(booking))}}</span></header>
      <div v-for="row in booking.allocations" :key="row.id" class="pay-group-allocation">
        <div><b>{{allocationLabel(row)}}</b><small v-if="feeCategories.includes(row.category)&&row.fee_type==='fixed_deposit'">Fixed {{row.channel==='site'?'website':'marketplace'}} deposit</small><small v-else-if="row.fee_rate!=null&&feeCategories.includes(row.category)">{{row.fee_rate}}% {{row.allocation_basis==='owner_confirmed_legacy_20pct'?'owner-confirmed historical rate':'agreed fee'}}</small><small v-else>{{row.recipient_label}}</small></div>
        <div><b>{{ money(row.amount,row.currency) }}</b><span v-if="!sharedStatus(booking)" class="pay-status" :class="'pay-status-' + row.status">{{ labelFor(statusOptions,row.status) }}</span></div>
      </div>
      <div class="pay-booking-actions"><button v-if="booking.allocations[0].can_view_booking!==false" class="btn" @click="$emit('booking',booking.allocations[0])">View booking</button><RecordLinks :booking-id="booking.id" :booking-ref="booking.reference" :payment-id="booking.allocations[0]?.source_payment_id" :hide-wallet="payment.method!=='online'" current="payment" hide-booking @navigate="$emit('navigate')"/></div>
      <details class="pay-allocation-records"><summary>Original records</summary><p v-for="row in booking.allocations" :key="row.id"><span>{{row.payment_id||'#'+row.id}}</span><b>{{money(row.amount,row.currency)}}</b></p></details>
    </section>
  </div>
</template>
