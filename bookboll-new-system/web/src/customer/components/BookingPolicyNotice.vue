<script setup>
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { cancellationNotice, cancellationRule, paymentDeadline, refundFeeRule } from '../../../../shared/bookingPolicies.js'

defineProps({ online: Boolean })
const { policies, failed, reload } = useBookingPolicies()
</script>

<template>
  <details class="booking-policy-notice">
    <summary>Cancellation and booking policy</summary>
    <p>{{ cancellationRule }}</p>
    <p v-if="policies">{{ cancellationNotice(policies.cancellation_hours) }}</p>
    <p v-if="online">{{ refundFeeRule }}</p>
    <p v-if="online && policies?.deposit_payment_timeout_minutes > 0">{{ paymentDeadline(policies.deposit_payment_timeout_minutes) }}</p>
    <p v-if="policies?.noshow_policy">{{ policies.noshow_policy }}</p>
    <p v-if="failed" role="status">Current notices could not be loaded. <button type="button" @click="reload">Retry</button></p>
    <RouterLink to="/terms#refunds">Booking terms</RouterLink>
  </details>
</template>

<style scoped>
.booking-policy-notice { margin:12px 0; padding:10px 0; border-block:1px solid var(--border); font-size:13px; line-height:1.5; text-align:start; }
.booking-policy-notice summary { cursor:pointer; font-weight:650; }
.booking-policy-notice p { margin:8px 0; white-space:pre-line; overflow-wrap:anywhere; }
.booking-policy-notice a,.booking-policy-notice button { color:var(--brand); text-decoration:underline; }
</style>
