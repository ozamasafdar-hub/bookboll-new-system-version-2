<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Wallet, ArrowRight, RefreshCw, ChevronDown } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { customer } from '../../lib/customerSession.js'

const balances = ref([]), currency = ref(''), loading = ref(true), error = ref(false)
const balance = computed(() => balances.value.find(item => item.currency === currency.value))
const hasPending = computed(() => balances.value.some(item => ['pending_minor', 'reserved_minor', 'refund_pending_minor', 'decision_minor', 'debt_minor'].some(key => Number(item[key]) > 0)))
let request = 0
function money(minor, code) {
  const formatter = new Intl.NumberFormat(undefined, { style: 'currency', currency: code, currencyDisplay: 'code' })
  return formatter.format(Number(minor || 0) / 10 ** formatter.resolvedOptions().maximumFractionDigits)
}
async function load() {
  const current = ++request
  loading.value = true
  error.value = false
  try {
    const result = await apiFetch('/customer/booking-credits')
    if (current !== request) return
    if (!result.success) throw new Error('Unavailable')
    balances.value = result.data?.balances || []
    if (!balances.value.some(item => item.currency === currency.value)) currency.value = balances.value[0]?.currency || ''
  } catch { if (current === request) error.value = true }
  finally { if (current === request) loading.value = false }
}
watch(() => customer.value?.id, () => { balances.value = []; currency.value = ''; load() }, { immediate: true })
onBeforeUnmount(() => { request++ })
</script>

<template>
  <section class="credit-summary" aria-labelledby="account-credit-title" :aria-busy="loading">
    <header><span class="cs-icon"><Wallet :size="20" /></span><h2 id="account-credit-title">Bookboll credit</h2></header>
    <p v-if="loading" class="cs-message" role="status">Loading your balance…</p>
    <div v-else-if="error" class="cs-message" role="status"><p>Balance unavailable</p><button type="button" @click="load"><RefreshCw :size="15" />Try again</button></div>
    <template v-else>
      <label v-if="balances.length > 1" class="cs-currency"><span>Currency</span><span class="cs-select"><select v-model="currency" aria-label="Credit currency"><option v-for="item in balances" :key="item.currency" :value="item.currency">{{ item.currency }}</option></select><ChevronDown :size="15" /></span></label>
      <div class="cs-balance"><strong>{{ balance ? money(balance.available_minor, balance.currency) : 'No credit yet' }}</strong><span>{{ balance ? 'Available to spend' : 'Refunds and eligible event earnings appear here.' }}</span></div>
      <p v-if="balance" class="cs-use">For bookings, events and memberships in {{ currency }}.</p>
      <p v-if="hasPending" class="cs-pending">Pending balances and activity are in your wallet.</p>
    </template>
    <router-link class="cs-open" to="/my-credit-wallet">Open my wallet<ArrowRight :size="17" /></router-link>
  </section>
</template>

<style scoped>
.credit-summary{padding:20px;border:1px solid var(--border);border-radius:16px;background:var(--surface);color:var(--text);min-width:0}
.credit-summary header{display:flex;align-items:center;gap:10px}.credit-summary h2{font-size:15px;line-height:1.4;margin:0;font-weight:700}
.cs-icon{display:grid;place-items:center;width:36px;height:36px;border-radius:10px;background:var(--success-bg);color:var(--success-ink);flex-shrink:0}
.cs-balance{display:grid;gap:6px;margin-top:18px}.cs-balance strong{font-size:28px;line-height:1.25;letter-spacing:-.6px;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.cs-balance span,.cs-use,.cs-pending,.cs-message{font-size:12px;line-height:1.6;color:var(--text-muted)}
.cs-use{margin:14px 0 0}.cs-pending{margin:10px 0 0;padding-top:10px;border-top:1px solid var(--border)}
.cs-currency{display:flex;justify-content:space-between;align-items:center;margin-top:14px;font-size:12px;color:var(--text-muted)}.cs-select{position:relative}.cs-select select{appearance:none;min-height:44px;border:1px solid var(--border-strong);border-radius:8px;padding:8px 32px 8px 12px;background:var(--surface);color:var(--text);font:inherit;cursor:pointer}.cs-select svg{position:absolute;right:10px;top:15px;pointer-events:none}
.cs-open{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:44px;padding:10px 12px;margin-top:18px;border-radius:9px;background:var(--brand);color:#fff;text-decoration:none;font-size:13px;font-weight:650;box-sizing:border-box}.cs-open svg{flex-shrink:0}
.cs-message{margin:18px 0 0}.cs-message p{margin:0}.cs-message button{display:inline-flex;align-items:center;gap:6px;min-height:44px;color:var(--brand-ink);background:transparent;border:0;padding:6px 0;font:inherit;cursor:pointer}
.credit-summary :is(a,button,select):focus-visible{outline:3px solid var(--brand-ink);outline-offset:3px}
</style>
