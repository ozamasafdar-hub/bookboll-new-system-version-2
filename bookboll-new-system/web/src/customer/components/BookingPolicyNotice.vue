<script setup>
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { bookingNotices } from '../../../../shared/serviceRules.js'

const props = defineProps({ online: Boolean, rules: Object })
const { policies, failed, reload } = useBookingPolicies(() => props.rules)
</script>

<template>
  <details class="booking-policy-notice">
    <summary>Cancellation and booking policy</summary>
    <p v-for="(line, index) in bookingNotices(policies, online)" :key="index" lang="en" dir="ltr" translate="no" data-no-translate>{{ line }}</p>
    <p v-if="failed" role="status">Current notices could not be loaded. <button type="button" @click="reload">Retry</button></p>
    <RouterLink to="/terms#refunds">Booking terms</RouterLink>
  </details>
</template>

<style scoped>
.booking-policy-notice { margin:12px 0; padding:10px 0; border-block:1px solid var(--border); font-size:13px; line-height:1.5; text-align:start; }
.booking-policy-notice summary { cursor:pointer; font-weight:650; }
.booking-policy-notice p { margin:8px 0; white-space:pre-line; overflow-wrap:anywhere; }
.booking-policy-notice a,.booking-policy-notice button { color:var(--brand-ink, var(--text)); text-decoration:underline; text-underline-offset:3px; }
</style>
