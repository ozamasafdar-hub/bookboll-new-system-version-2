<script setup>
import { computed } from 'vue'
import { Check, Globe, Store } from 'lucide-vue-next'

const props = defineProps({
  form: Object,
  payment: Object,
  example: Object,
  currency: String,
  bookbollOwned: Boolean,
  canManageFees: Boolean,
})
const emit = defineEmits(['placement', 'method', 'commission', 'website-commission', 'offline-commission', 'fixed-deposit', 'site-fixed-deposit'])
const channels = computed(() => [
  {
    id: 'marketplace', label: 'Bookboll marketplace', icon: Store,
    visible: props.form.show_on_marketplace, cashKey: 'cash_on_arrival',
    rate: props.example.feePct, source: props.example.marketplaceSource,
    percentage: props.form.commission_rate, percentageEvent: 'commission',
    fixed: props.payment.deposit_amount, fixedEvent: 'fixed-deposit',
    deposit: props.example.marketplaceDeposit, arrival: props.example.marketplaceArrival,
    fee: props.example.fee, share: props.example.share,
  },
  {
    id: 'site', label: 'Your website', icon: Globe,
    visible: props.form.show_on_provider_site, cashKey: 'site_cash_enabled',
    rate: props.example.sitePct, source: props.example.websiteSource,
    percentage: props.form.website_commission_rate, percentageEvent: 'website-commission',
    fixed: props.payment.site_deposit_amount, fixedEvent: 'site-fixed-deposit',
    deposit: props.example.siteDep, arrival: props.example.siteRest,
    fee: props.example.siteFee, share: props.example.siteShare,
  },
])
const grantedCash = computed(() => channels.value.filter(channel => props.payment[channel.cashKey]))
function amount(value) {
  const number = Number(value).toLocaleString(undefined, { maximumFractionDigits: 3 })
  return props.currency ? props.currency + ' ' + number : number
}
</script>

<template>
  <div class="listing-payments">
    <section class="lp-section" aria-labelledby="lp-visibility">
      <h3 id="lp-visibility">Where can customers book?</h3>
      <div class="lp-channels">
        <label v-for="channel in channels" :key="channel.id" class="lp-placement">
          <component :is="channel.icon" :size="18" aria-hidden="true" />
          <span>{{ channel.label }}</span>
          <input type="checkbox" :checked="channel.visible" @change="emit('placement', channel.id, $event.target.checked)" />
        </label>
      </div>
    </section>

    <section class="lp-section" aria-labelledby="lp-methods">
      <h3 id="lp-methods">How can customers pay?</h3>
      <p class="lp-help">Full online payment and your deposit setting apply wherever customers can book this listing.</p>
      <div class="lp-method">
        <div class="lp-method-title"><Check :size="18" aria-hidden="true" /><strong>Full payment online</strong><span class="lp-tag lp-always">Always on</span></div>
        <p>{{ bookbollOwned ? 'Bookboll collects the full booking price. Reports show venue revenue and the platform fee separately.' : 'The customer pays in full at checkout. Your share goes to your online wallet after Bookboll’s fee and the actual Stripe processing fee.' }}</p>
        <span class="lp-tag lp-cost">Stripe online payment gateway fees + platform fee</span>
      </div>
      <div class="lp-method">
        <label class="lp-method-title">
          <input type="checkbox" :checked="payment.deposit_enabled" @change="emit('method', 'deposit_enabled', $event.target.checked)" />
          <strong>Deposit + on arrival</strong><span class="lp-tag lp-recommended">Recommended — customers love this</span>
        </label>
        <p>Bookboll keeps the online deposit as its fee and covers Stripe’s processing cost. The venue collects the balance on arrival.</p>
        <span class="lp-tag lp-cost">Platform fees only</span>
      </div>
      <div v-if="canManageFees || grantedCash.length" class="lp-method">
        <strong>Full payment on arrival</strong>
        <p>The customer pays the venue directly. These customer bookings are fee-exempt.</p>
        <fieldset v-if="canManageFees" class="lp-cash"><legend>Allow full payment on arrival on</legend>
          <label v-for="channel in channels" :key="channel.id">
            <input type="checkbox" :checked="payment[channel.cashKey]" @change="emit('method', channel.cashKey, $event.target.checked)" />
            {{ channel.label }}
          </label>
        </fieldset>
        <div v-else class="lp-grants"><span>Enabled by Bookboll</span><span v-for="channel in grantedCash" :key="channel.id" class="lp-tag lp-always">{{ channel.label }}</span></div>
      </div>
    </section>

    <section class="lp-section" aria-labelledby="lp-fees">
      <h3 id="lp-fees">Booking fees by channel</h3>
      <p class="lp-help">Examples use {{ example.isReal ? 'your base price of' : 'a sample price of' }} {{ amount(example.total) }} for one slot.</p>
      <div class="lp-examples">
        <article v-for="channel in channels" :key="channel.id" class="lp-example">
          <h4><component :is="channel.icon" :size="16" aria-hidden="true" />{{ channel.label }}</h4>
          <p class="lp-rate"><strong>{{ channel.rate }}% platform fee</strong><span v-if="channel.source">{{ channel.source }} rate</span></p>
          <strong class="lp-subhead">Full payment online</strong>
          <dl><div><dt>Bookboll fee</dt><dd>{{ amount(channel.fee) }}</dd></div><div><dt>{{ bookbollOwned ? 'Venue share' : 'Your share' }} before Stripe fees</dt><dd>{{ amount(channel.share) }}</dd></div></dl>
          <template v-if="payment.deposit_enabled">
            <strong class="lp-subhead">Deposit + on arrival</strong>
            <small v-if="Number(channel.fixed) > 0">Fixed deposit of {{ amount(channel.fixed) }} per slot, capped at the slot price.</small>
            <dl><div><dt>Online deposit to Bookboll</dt><dd>{{ amount(channel.deposit) }}</dd></div><div><dt>Collected by the venue</dt><dd>{{ amount(channel.arrival) }}</dd></div></dl>
          </template>
          <details v-if="canManageFees" class="lp-overrides">
            <summary>{{ channel.id === 'site' ? 'Website fee overrides' : 'Marketplace fee overrides' }}</summary>
            <label>Percentage fee (%)<input type="number" min="0" max="100" step="0.01" :value="channel.percentage" placeholder="Inherit rate" @input="emit(channel.percentageEvent, $event.target.value)" /></label>
            <small>Leave blank to inherit the rate. Enter 0 for no fee.</small>
            <label>Fixed deposit per booked slot<span v-if="currency"> ({{ currency }})</span><input type="number" min="0" max="99999999.99" step="0.01" :value="channel.fixed" @input="emit(channel.fixedEvent, $event.target.value)" /></label>
            <small>Enter 0 to use the percentage for deposits.</small>
          </details>
        </article>
      </div>
      <div v-if="!bookbollOwned" class="lp-offline">
        <strong>Staff-created offline bookings · {{ example.offlinePct }}%</strong>
        <p v-if="Number(example.offlinePct) > 0">Your online wallet is charged once when your team creates the booking. The fee stays on the wallet if the booking is cancelled.</p>
        <p v-else>Staff-created offline bookings for this listing are exempt from the booking fee.</p>
        <details v-if="canManageFees" class="lp-overrides"><summary>Offline booking fee override</summary>
          <label>Percentage fee (%)<input type="number" min="0" max="100" step="0.01" :value="form.offline_commission_rate" placeholder="Inherit rate" @input="emit('offline-commission', $event.target.value)" /></label>
          <small>The global default is 4%. Leave blank to inherit the rate or enter 0 for an exemption.</small>
        </details>
      </div>
    </section>
  </div>
</template>

<style scoped>
.listing-payments { min-width: 0; color: var(--text); }
.lp-section { margin: 0 0 22px; }
.lp-section h3 { margin: 0 0 9px; font-size: 16px; }
.lp-channels,.lp-examples { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
.lp-placement,.lp-method,.lp-example,.lp-offline { border: 1px solid var(--border); background: var(--surface); border-radius: 10px; padding: 14px; }
.lp-placement,.lp-method-title,.lp-cash label,.lp-grants,.lp-example h4 { display: flex; align-items: center; gap: 8px; }
.lp-placement { cursor: pointer; font-weight: 600; font-size: 13px; }
.lp-placement input { margin-inline-start: auto; }
input[type=checkbox] { width: 17px; height: 17px; flex: 0 0 17px; accent-color: var(--primary); cursor: pointer; }
.lp-method { margin-top: 8px; }
.lp-method-title,.lp-grants { flex-wrap: wrap; }
label.lp-method-title,.lp-cash label,summary { cursor: pointer; }
.lp-method p,.lp-offline p,.lp-help,small { margin: 5px 0 8px; color: var(--text-muted); font-size: 12px; line-height: 1.55; }
.lp-tag { display: inline-block; padding: 3px 8px; border-radius: 5px; font-size: 11px; font-weight: 650; line-height: 1.5; }
.lp-always { color: #123e85; background: #e3efff; }
.lp-recommended { color: #14543e; background: #d8f4e5; }
.lp-cost { color: var(--text-secondary); background: var(--bg); border: 1px solid var(--border); }
.lp-cash { display: flex; gap: 10px 18px; flex-wrap: wrap; margin: 0; border: 0; padding: 0; min-width: 0; font-size: 13px; }
.lp-cash legend,.lp-grants { font-size: 12px; color: var(--text-secondary); margin: 3px 0; }
.lp-example { min-width: 0; }
.lp-example h4 { margin: 0 0 8px; font-size: 14px; }
.lp-rate { margin: 0 0 14px; display: flex; flex-wrap: wrap; align-items: baseline; gap: 7px; }
.lp-rate span { font-size: 11px; color: var(--text-muted); }
.lp-subhead { display: block; border-top: 1px solid var(--border); padding-top: 10px; margin-top: 8px; font-size: 12px; }
dl { margin: 3px 0 0; font-size: 12px; }
dl div { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; }
dt { color: var(--text-secondary); }
dd { margin: 0; white-space: nowrap; font-variant-numeric: tabular-nums; font-weight: 650; }
.lp-overrides { border-top: 1px solid var(--border); padding-top: 10px; margin-top: 10px; font-size: 12px; }
.lp-overrides summary { color: var(--primary-ink); font-weight: 650; }
.lp-overrides label { display: block; margin: 12px 0 4px; }
.lp-overrides input { display: block; width: 100%; margin-top: 4px; max-width: 200px; }
.lp-offline { margin-top: 10px; }
:where(input,summary):focus-visible { outline: 2px solid var(--primary); outline-offset: 3px; }
@media (max-width:720px) { .lp-examples,.lp-channels { grid-template-columns: 1fr; } }
</style>
