<script setup>
import ServiceTerms from './ServiceTerms.vue'
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { bookingNotices } from '../../../../shared/serviceRules.js'

const props = defineProps({ online: Boolean, rules: Object, deadlines: Array, method: String })
const { policies, failed, reload } = useBookingPolicies(() => props.rules)
</script>

<template>
  <ServiceTerms v-if="method === 'deposit'" text="Your deposit is non-refundable if you cancel." />
  <ServiceTerms v-else-if="method === 'cash'" text="Pay at the venue. No payment is taken online." />
  <div v-else-if="deadlines?.length" class="booking-deadlines" lang="en" dir="ltr" translate="no" data-no-translate>
    <ServiceTerms v-if="deadlines.length === 1" :text="deadlines[0].eligible
      ? 'Cancel by ' + deadlines[0].deadline + ' for a refund. No refund after that.'
      : 'The refund deadline has passed. This booking is non-refundable if you cancel.'" />
    <details v-else>
      <summary>Refund deadlines · {{ deadlines.length }} bookings</summary>
      <div v-for="(row, i) in deadlines" :key="i">
        <strong>{{ row.slot }}</strong>
        <span>{{ row.eligible ? 'Cancel by ' + row.deadline : 'Refund deadline passed' }}</span>
      </div>
    </details>
  </div>
  <details class="booking-policy-notice" lang="en" dir="ltr" translate="no" data-no-translate>
    <summary>Cancellation and booking policy</summary>
    <p v-for="(line, index) in bookingNotices(policies, online, method)" :key="index" lang="en" dir="ltr" translate="no" data-no-translate>{{ line }}</p>
    <p v-if="failed" role="status">Current notices could not be loaded. <button type="button" @click="reload">Retry</button></p>
    <RouterLink to="/terms#refunds">Booking terms</RouterLink>
  </details>
</template>

<style scoped>
.booking-deadlines { font-size: 13px; line-height: 1.5; }
.booking-deadlines summary { cursor: pointer; padding: 12px 0; font-weight: 650; }
.booking-deadlines details > div { display: flex; flex-wrap: wrap; gap: 4px 16px; justify-content: space-between; padding-block: 6px; overflow-wrap: anywhere; }
.booking-policy-notice { margin:12px 0; padding:10px 0; border-block:1px solid var(--border); font-size:13px; line-height:1.5; text-align:start; }
.booking-policy-notice summary { cursor:pointer; font-weight:650; }
.booking-policy-notice p { margin:8px 0; white-space:pre-line; overflow-wrap:anywhere; }
.booking-policy-notice a,.booking-policy-notice button { color:var(--brand-ink, var(--text)); text-decoration:underline; text-underline-offset:3px; }
</style>
