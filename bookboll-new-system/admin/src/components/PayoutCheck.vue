<script setup>
import { computed } from 'vue'
import { ChevronDown, ShieldCheck, ShieldAlert, Landmark, RefreshCw } from 'lucide-vue-next'
import { walletMoney } from '../lib/walletDirectory.js'
import { payoutLines, payoutStatus } from '../lib/payoutCheck.js'

const props = defineProps({
  review: { type: Object, required: true },
  manual: Boolean, refreshable: Boolean, busy: Boolean, attempted: Boolean,
})
defineEmits(['refresh'])
const money = value => walletMoney(value, 'AUD', 100)
const checked = computed(() => props.review.bank_minor != null)
const blocked = computed(() => !!props.review.blocked_reason)
const status = computed(() => payoutStatus(props.review, props.manual, props.attempted))
const time = computed(() => new Date(props.review.checked_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }))
</script>

<template>
  <section class="payout-check" :class="{ blocked, checked }" aria-label="Pre-payout checks">
    <div class="check-top">
      <div class="check-title" role="status">
        <component :is="blocked ? ShieldAlert : checked ? ShieldCheck : Landmark" :size="19" aria-hidden="true" />
        <div>
          <b>{{ status }}</b>
          <small v-if="review.remaining_minor < 0">Short by {{ money(-review.remaining_minor) }}</small>
          <small v-else-if="review.max_debit_minor != null">Up to {{ money(review.max_debit_minor) }} including fees</small>
          <small v-else-if="checked">{{ money(review.remaining_minor) }} free after payout</small>
          <small v-else>{{ money(review.total_minor) }} set aside</small>
        </div>
      </div>
      <button v-if="refreshable" type="button" class="btn btn-sm" :disabled="busy" @click="$emit('refresh')">
        <RefreshCw :size="14"/>{{ busy ? 'Checking…' : checked || attempted ? 'Recheck' : 'Check bank' }}
      </button>
    </div>
    <p v-if="blocked">{{ review.blocked_reason }} <b v-if="review.unmatched_returns">Unmatched returns · {{ review.unmatched_returns }}</b> <router-link v-if="review.review_payment_id" :to="{path:'/payments',query:{payment:review.review_payment_id}}">Review payment</router-link></p>
    <details>
      <summary>Pre-payout breakdown <ChevronDown :size="15"/></summary>
      <dl>
        <div v-for="[label,value] in payoutLines(review)" :key="label">
          <dt>{{ label }}</dt><dd>{{ money(value) }}</dd>
        </div>
      </dl>
      <small v-if="manual">Keep the reserved amount in the bank after this transfer. No bank balance was checked.</small>
      <small v-else-if="checked"><template v-if="review.max_debit_minor != null">The payout limit is the lower of free bank cash and available Bookboll earnings. </template>Wise sandbox · {{ time }}. Funds are checked again before transfer.</small>
      <small v-else>The bank balance is unverified. Ledger figures alone do not confirm coverage.</small>
    </details>
  </section>
</template>

<style scoped>
.payout-check{--tone:var(--primary);margin:12px 0;padding:14px 16px;background:var(--surface);border:1px solid var(--border);border-radius:12px;font-size:13px;line-height:1.5;font-variant-numeric:tabular-nums}
.payout-check.checked{--tone:var(--positive-ink)}
.payout-check.blocked{--tone:var(--warning-ink);border-color:var(--warning-border);background:var(--warning-bg)}
.check-top,.check-title,summary,dl>div{display:flex;align-items:center;justify-content:space-between;gap:10px}
.check-top{flex-wrap:wrap}.check-title{color:var(--tone);min-width:0}.check-title svg{flex:none}
.payout-check small,.payout-check p{display:block;margin:2px 0 0;font-size:12px;color:var(--text-secondary);overflow-wrap:anywhere}
.payout-check p{margin-top:8px;color:var(--tone)}
.payout-check summary{padding-top:10px;font-weight:600;font-size:12px;cursor:pointer;color:var(--text-secondary);list-style:none}
summary::-webkit-details-marker{display:none}details[open] summary svg{transform:rotate(180deg)}
.payout-check dl{display:grid;gap:7px;margin:10px 0;padding:12px 0;border-block:1px solid var(--border)}
.payout-check dt,.payout-check dd{margin:0;font-size:13px}.payout-check dd{font-weight:600;text-align:end;overflow-wrap:anywhere;max-width:55%}
.checked dl>div:last-child{border-top:1px solid var(--border);padding-top:9px;font-weight:600}
.check-top button{min-height:36px;gap:6px}
@media(max-width:520px){.payout-check{padding:12px}.check-top button{min-height:42px}.payout-check summary{min-height:40px}}
</style>
