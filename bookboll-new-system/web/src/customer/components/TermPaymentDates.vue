<script setup>
import { billingDate, billingMoney } from '../../lib/membershipBilling.js'

defineProps({ terms: { type: Object, required: true }, agreement: Boolean })
</script>

<template>
  <details v-if="terms.payment_option === 'monthly' && terms.installment_dates?.length" class="term-payments" :open="!agreement && terms.installment_dates.length <= 4">
    <summary>{{ agreement ? 'Agreed payment dates' : 'Payment dates' }} ({{terms.installment_dates.length}})</summary>
    <ol>
      <li v-for="day in terms.installment_dates" :key="day">
        <time :datetime="day">{{ billingDate(day) }}</time>
        <span>{{ billingMoney(terms.first_amount, terms.currency) }}</span>
      </li>
    </ol>
  </details>
</template>

<style scoped>
.term-payments {margin:12px 0;font-size:14px}
.term-payments summary{cursor:pointer;font-weight:650}
.term-payments ol{padding:0;margin:6px 0;list-style:none}
.term-payments li{display:flex;align-items:baseline;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px solid var(--border);font-variant-numeric:tabular-nums}
</style>
