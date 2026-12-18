<script setup>
import { computed } from 'vue'
import { CreditCard, Wallet } from 'lucide-vue-next'
import { walletMoney } from '../lib/walletDirectory.js'

const props = defineProps({
  summary: { type:Object, required:true },
  embedded: Boolean,
  pending: Boolean,
})
const money = minor => minor == null ? 'Unverified' : walletMoney(minor, props.summary.currency, props.summary.factor)
const adjustments = computed(() => [
  ['Reserved for refund', props.summary.decision_minor],
  ['Card return pending', props.summary.pending_card_minor],
  ['Credit spent', props.summary.spent_minor],
  ['Held at checkout', props.summary.reserved_minor],
  ['Credit being restored', props.summary.restoring_minor],
  ['Credit reversed', props.summary.reversed_minor],
].filter(([,amount]) => amount > 0))
</script>

<template>
  <div class="refund-split" :class="{ embedded }" role="group" aria-label="Customer refund">
    <h3 v-if="!embedded">Customer refund</h3>
    <dl>
      <template v-if="summary.original_minor != null">
        <dt>Original payment</dt><dd>{{ money(summary.original_minor) }}</dd>
      </template>
      <template v-if="!pending">
        <dt class="destination"><CreditCard :size="16" aria-hidden="true"/>Returned to card</dt>
        <dd>{{ money(summary.card_minor) }}</dd>
        <dt class="destination"><Wallet :size="16" aria-hidden="true"/>Remaining credit</dt>
        <dd>{{ money(summary.remaining_minor) }}<small v-if="summary.on_hold && summary.remaining_minor>0">On hold</small></dd>
        <template v-for="[label,amount] in adjustments" :key="label">
          <dt>{{label}}</dt><dd>{{money(amount)}}</dd>
        </template>
        <dt class="total">{{ summary.decision_minor || (summary.pending_card_minor > 0 && summary.pending_card_minor === summary.total_minor) ? 'Total approved' : 'Total refunded' }}</dt><dd class="total">{{ money(summary.total_minor) }}</dd>
      </template>
    </dl>
    <small v-if="!pending && summary.remaining_minor==null">Check payment history to confirm the refund breakdown.</small>
  </div>
</template>

<style scoped>
.refund-split{min-width:0;font-size:14px;line-height:1.45;color:var(--text);margin:12px 0}
.refund-split:not(.embedded){border:1px solid var(--border);border-radius:12px;padding:clamp(12px,3vw,18px);background:var(--bg)}
.refund-split h3{font-size:15px;margin:0 0 14px;color:var(--text)}
.refund-split dl{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(0,1fr);gap:12px 0;margin:0}
.refund-split dt{color:var(--text-secondary);padding-inline-end:8px}
.refund-split dd{margin:0;text-align:end;font-variant-numeric:tabular-nums;font-weight:600;overflow-wrap:anywhere}
.refund-split .destination{display:flex;align-items:center;gap:7px;color:var(--text)}
.destination svg{flex:none;color:var(--text-secondary)}
.refund-split .total{font-size:15px;font-weight:700;color:var(--text);border-top:1px solid var(--border);padding-top:12px}
.refund-split small{display:block;color:var(--text-secondary);font-size:12px;font-weight:450}
.refund-split>small{margin-top:8px}
</style>
