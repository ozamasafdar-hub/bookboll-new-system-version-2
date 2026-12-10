<script setup>
import { computed, ref } from 'vue'
import { Search, SlidersHorizontal, X } from 'lucide-vue-next'
import MultiSelect from './MultiSelect.vue'
import { advancedFields, appliedCriteria, quickView } from '../lib/paymentFilterControls.js'

const props = defineProps({
  filters:{ type:Object, required:true }, choices:{ type:Object, required:true },
  platform:Boolean, feeRegister:Boolean, ready:Boolean, canReset:Boolean,
})
const emit = defineEmits(['change', 'remove', 'quick', 'reset'])
const expanded = ref(false)
const chips = computed(() => appliedCriteria(props.filters, props.choices))
const advancedCount = computed(() => new Set(chips.value.filter(c => advancedFields.includes(c.key)).map(c => c.key)).size)
const offlineFees = computed(() => props.choices.allocation_type.map(o=>o.value)
  .filter(value => ['offline_fee','offline_membership_fee'].includes(value)))
const showingOfflineFees = computed(() => offlineFees.value.length > 0 && props.filters.allocation_type.length === offlineFees.value.length &&
  offlineFees.value.every(type => props.filters.allocation_type.includes(type)))
const quick = computed(() => props.feeRegister && props.filters.allocation_type.length && !props.filters.status.length ? '' : quickView(props.filters))
function selectQuick(key) {
  if (key === 'offline') {
    const types = showingOfflineFees.value ? [] : [...offlineFees.value]
    emit('quick','all')
    emit('change','allocation_type',types)
    return
  }
  if (props.feeRegister && (key === 'all' || showingOfflineFees.value)) emit('change','allocation_type',[])
  emit('quick',key)
}
const quickOptions = computed(() => [
  ['all',props.feeRegister?'All fees':'All payments'],...(!props.feeRegister ? [['paid','Paid']] : []),['pending','Pending'],['refunded','Refunded'],['review','Needs review'],
].filter(([key]) => key === 'all' || (key === 'review' ? !props.feeRegister : props.choices.status.some(s => s.value === key))))
const showRefundSource = computed(() => props.filters.refund_for.length || props.filters.status.some(s => ['refunded','partially_refunded','disputed'].includes(s)))
const paymentFields = computed(() => props.feeRegister ? [
  ['fee_kind','Fee type','All fee types'], ['fee_rate','Fee rate','All fee rates'],
  ['method','Fee method','All fee methods'], ['status','Fee status','All fee statuses'],
] : [
  ['status','Payment status','All payment statuses'], ['fee_kind','Fee type','All fee types'], ['method','Payment method','All payment methods'],
  ...(props.ready ? [['collection_kind','Collection type','All collection types']] : []),
  ...(props.ready && showRefundSource.value ? [['refund_for','Refund requested by','All refund origins']] : []),
])
const salesFields = computed(() => [
  ['sales_origin','Payment origin','All payment origins'],
  ...(props.platform ? [['business_id','Business','All businesses']] : []),
  ['location_id','Venue','All venues'],
  ...(!props.filters.source.length || props.filters.source.some(v => ['venue','event'].includes(v)) ? [['listing_id','Booking listing','All booking listings']] : []),
  ...(!props.filters.source.length || props.filters.source.includes('subscription') ? [['program_id','Membership listing','All membership listings']] : []),
])
</script>

<template>
  <div class="payment-controls">
    <div class="payment-toolbar">
      <label class="payment-search">
        <Search :size="17" aria-hidden="true" />
        <input type="search" :value="filters.search" @input="emit('change','search',$event.target.value)" maxlength="150"
          :aria-label="feeRegister?'Search fee transactions':'Search payments'" :placeholder="feeRegister?'Search fees by payment reference, customer or listing…':'Search payments by reference, customer or listing…'" />
      </label>
      <div v-if="ready" class="payment-purpose"><MultiSelect :model-value="filters.source" :options="choices.source"
        :placeholder="feeRegister ? 'All fee sources' : 'All payment purposes'" @update:model-value="emit('change','source',$event)" /></div>
      <button type="button" class="btn payment-filter-button" :aria-expanded="expanded" aria-controls="payment-filters" @click="expanded=!expanded">
        <SlidersHorizontal :size="15" aria-hidden="true" /> Filters <span v-if="advancedCount" class="payment-filter-count">{{ advancedCount }}</span>
      </button>
    </div>
    <fieldset v-if="expanded" id="payment-filters" class="payment-filter-panel">
      <legend class="pay-sr">{{feeRegister ? 'Fee transaction filters' : 'Customer payment filters'}}</legend>
      <section>
        <h3>{{ feeRegister ? 'Bookboll fee' : 'Customer payment' }}</h3>
        <div class="payment-filter-grid">
          <div v-for="[key,label,placeholder] in paymentFields" :key="key" class="pay-filter">
            <span>{{ label }}</span><MultiSelect :model-value="filters[key]" :options="choices[key]" :placeholder="placeholder" @update:model-value="emit('change',key,$event)" />
          </div>
          <div class="pay-amount-range">
            <label>{{feeRegister ? 'Minimum fee' : 'Minimum payment'}}<input :value="filters.amount_min" @input="emit('change','amount_min',$event.target.value)" type="number" step="any" min="0" placeholder="No minimum" /></label>
            <label>{{feeRegister ? 'Maximum fee' : 'Maximum payment'}}<input :value="filters.amount_max" @input="emit('change','amount_max',$event.target.value)" type="number" step="any" min="0" placeholder="No maximum" /></label>
          </div>
        </div>
      </section>
      <section v-if="ready">
        <h3>Origin and listing</h3><div class="payment-filter-grid">
          <div v-for="[key,label,placeholder] in salesFields" :key="key" class="pay-filter">
            <span>{{ label }}</span><MultiSelect :model-value="filters[key]" :options="choices[key]" :placeholder="placeholder" @update:model-value="emit('change',key,$event)" />
          </div>
        </div>
      </section>
    </fieldset>
    <div class="payment-filter-footer">
      <div v-if="ready" class="pay-scopes" role="group" :aria-label="feeRegister ? 'Quick fee filters' : 'Quick payment filters'">
        <button v-for="[key,label] in quickOptions" :key="key" type="button" :class="{active:quick===key}"
          :aria-pressed="quick===key" @click="selectQuick(key)">{{label}}</button>
        <button v-if="feeRegister && offlineFees.length" type="button" :class="{active:showingOfflineFees}" :aria-pressed="showingOfflineFees"
          @click="selectQuick('offline')">Offline system fees</button>
      </div>
      <button v-if="canReset" type="button" class="pay-link" @click="emit('reset')">Clear all filters</button>
    </div>
    <div v-if="chips.length" class="payment-filter-chips" role="group" aria-label="Applied filters">
      <button v-for="chip in chips" :key="chip.key+'-'+chip.value" type="button"
        :aria-label="'Remove '+chip.label" @click="emit('remove',chip)">
        <span>{{ chip.label }}</span><X :size="13" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>

<style scoped>
.payment-controls {padding:18px 22px 16px;display:grid;gap:13px;min-width:0}
.payment-toolbar {display:grid;grid-template-columns:minmax(170px,1fr) minmax(165px,215px) auto;gap:10px;align-items:center}
.payment-search {min-width:0;display:flex;align-items:center;gap:9px;border:1px solid var(--border);border-radius:8px;color:var(--text-muted);padding-inline:12px}
.payment-search:focus-within {outline:2px solid var(--primary);outline-offset:2px}
.payment-controls .payment-search input {min-width:0;width:100%;font:inherit;font-size:14px;border:0;outline:0;box-shadow:none;background:transparent;color:var(--text);height:40px;padding:0}
.payment-filter-button {justify-content:center;min-height:40px}
.payment-filter-count {font-size:11px;border-radius:4px;background:var(--primary-soft,var(--bg));color:var(--primary-ink,var(--primary));padding:1px 5px}
.payment-filter-panel {min-width:0;margin:0;border:1px solid var(--border);border-radius:9px;padding:0 16px;background:var(--surface)}
.payment-filter-panel section {padding:14px 0}
.payment-filter-panel section+section {border-top:1px solid var(--border)}
.payment-filter-panel h3 {margin:0 0 9px;font-size:13px}
.payment-filter-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(170px,100%),1fr));gap:12px}
.payment-filter-grid .pay-filter,.payment-filter-grid label {min-width:0;display:grid;gap:5px;font-size:12px;font-weight:550}
.payment-filter-grid .pay-amount-range {min-width:0;grid-column:span 2;display:grid;grid-template-columns:1fr 1fr;gap:10px}
.payment-filter-grid input,.payment-filter-grid select {min-width:0;width:100%;min-height:40px;border:1px solid var(--border);border-radius:8px;padding:8px 12px;color:var(--text);background:var(--surface);font:inherit}
.payment-filter-panel small {display:block;margin-top:8px;color:var(--text-muted);font-size:11px}
.payment-filter-footer,.payment-filter-chips {display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.payment-filter-footer {justify-content:space-between}
.payment-controls .pay-scopes {padding:0}
.payment-filter-footer>.pay-link {font-size:12px}
.payment-filter-chips button {display:inline-flex;align-items:center;gap:5px;max-width:100%;border:1px solid var(--border);border-radius:5px;background:var(--bg-subtle,var(--bg));color:var(--text);font:inherit;font-size:12px;padding:5px 8px;cursor:pointer}
.payment-filter-chips span {overflow-wrap:anywhere}
.payment-filter-chips svg {flex:none}
@media(max-width:700px){
  .payment-controls{padding:14px 16px}.payment-toolbar{grid-template-columns:minmax(0,1fr) auto}.payment-search{grid-column:1/-1}
  .payment-filter-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:470px){
  .payment-filter-grid{grid-template-columns:1fr}.payment-filter-grid .pay-amount-range{grid-column:1}
  .payment-controls .payment-search input{font-size:16px}.payment-filter-footer{align-items:flex-start}
}
</style>
