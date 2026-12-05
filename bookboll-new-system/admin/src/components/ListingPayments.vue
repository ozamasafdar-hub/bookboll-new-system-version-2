<script setup>
import { computed } from 'vue'
import { CreditCard, Receipt, Check, ChevronDown, Globe, Store } from 'lucide-vue-next'
import { fixedDepositBounds, depositError } from '../lib/listingPayments.js'

const props = defineProps({
  form: Object,
  payment: Object,
  example: Object,
  currency: String,
  bookbollOwned: Boolean,
  canManageFees: Boolean,
  canChooseOnline: Boolean,
})
const emit = defineEmits(['placement', 'method', 'deposit-change', 'commission', 'website-commission', 'offline-commission'])
const channels = computed(() => [
  {
    id: 'marketplace', label: 'Bookboll marketplace', icon: Store,
    visible: props.form.show_on_marketplace, cashKey: 'cash_on_arrival',
    rate: props.example.feePct, source: props.example.marketplaceSource,
    percentage: props.form.commission_rate, percentageEvent: 'commission',
    prefix: '',
    deposit: props.example.marketplaceDeposit, arrival: props.example.marketplaceArrival,
    fee: props.example.fee, share: props.example.share,
  },
  {
    id: 'site', label: 'Your website', icon: Globe,
    visible: props.form.show_on_provider_site, cashKey: 'site_cash_enabled',
    rate: props.example.sitePct, source: props.example.websiteSource,
    percentage: props.form.website_commission_rate, percentageEvent: 'website-commission',
    prefix: 'site_',
    deposit: props.example.siteDep, arrival: props.example.siteRest,
    fee: props.example.siteFee, share: props.example.siteShare,
  },
])
const grantedCash = computed(() => channels.value.filter(channel => props.payment[channel.cashKey]))
const bounds = channel => fixedDepositBounds(props.form.base_price, channel.rate, props.currency)
const mode = channel => props.payment[channel.prefix + 'deposit_mode']
function setMode(channel, next) {
  if (next === mode(channel)) return
  const prefix = channel.prefix
  emit('deposit-change', {
    [prefix + 'deposit_mode']: next,
    [prefix + 'online_deposit_pct']: null,
    [prefix + 'deposit_amount']: next === 'fixed' ? bounds(channel).min : 0,
  })
}
function setValue(channel, key, value) {
  emit('deposit-change', { [channel.prefix + key]: value })
}
function amount(value) {
  const number = Number(value).toLocaleString(undefined, { maximumFractionDigits: 3 })
  return props.currency ? props.currency + ' ' + number : number
}
</script>

<template>
  <div class="listing-payments">
    <section class="lp-section" aria-labelledby="lp-visibility">
      <h3 id="lp-visibility"><Globe :size="18"/>Booking channels</h3>
      <div class="lp-channels">
        <label v-for="channel in channels" :key="channel.id" class="lp-placement">
          <component :is="channel.icon" :size="18" aria-hidden="true" />
          <span>{{ channel.label }}</span>
          <input type="checkbox" :checked="channel.visible" @change="emit('placement', channel.id, $event.target.checked)" />
        </label>
      </div>
    </section>

    <section class="lp-section" aria-labelledby="lp-methods">
      <h3 id="lp-methods"><CreditCard :size="18"/>Payment methods</h3>
      <div class="lp-method">
        <label v-if="canChooseOnline" class="lp-method-title"><strong>Pay in full online</strong>
          <input type="checkbox" :checked="!payment.full_online_disabled" @change="emit('method', 'full_online_disabled', !$event.target.checked)" />
        </label>
        <div v-else class="lp-method-title"><strong>Pay in full online</strong><span class="lp-tag lp-always"><Check v-if="!payment.full_online_disabled" :size="13"/> {{ payment.full_online_disabled ? 'Disabled by Bookboll' : 'Always on' }}</span></div>
        <p v-if="!payment.full_online_disabled">Platform fee and Stripe processing fees apply.</p>
        <p v-else-if="!payment.deposit_enabled && channels.some(channel => channel.visible && !payment[channel.cashKey])">Customers can book only on channels with a deposit or payment on arrival enabled.</p>
      </div>
      <div class="lp-method">
        <label class="lp-method-title">
          <span class="lp-deposit-title"><strong>Online deposit</strong><span class="lp-recommended">Recommended · Customers love this</span></span>
          <input type="checkbox" :checked="payment.deposit_enabled" @change="emit('method', 'deposit_enabled', $event.target.checked)" />
        </label>
        <p>The deposit covers the platform fee on the booking. The rest goes to your wallet. Bookboll pays the gateway charge on the deposit.</p>
        <div v-if="payment.deposit_enabled" class="lp-deposit-grid">
          <section v-for="channel in channels" :key="channel.id" class="lp-deposit-editor">
            <h4><component :is="channel.icon" :size="15"/>{{ channel.label }}</h4>
            <fieldset class="lp-deposit-mode">
              <legend>Deposit type</legend>
              <label v-for="option in ['percentage', 'fixed']" :key="option" :class="{ selected: mode(channel) === option }">
                <input type="radio" :name="'deposit-mode-' + channel.id" :checked="mode(channel) === option" @change="setMode(channel, option)" />
                {{ option === 'fixed' ? 'Fixed amount' : 'Percentage (%)' }}
              </label>
            </fieldset>
            <template v-if="mode(channel) === 'fixed'">
              <label class="lp-deposit-rate">Deposit per slot ({{ currency }})
                <input type="number" :step="bounds(channel).step" :min="bounds(channel).min" :max="bounds(channel).max" :value="payment[channel.prefix + 'deposit_amount']" @input="setValue(channel, 'deposit_amount', $event.target.value)" />
              </label>
              <small v-if="example.isReal && bounds(channel).min <= bounds(channel).max">Choose {{ amount(bounds(channel).min) }} to {{ amount(bounds(channel).max) }} for this base price. If a slot’s price changes, its deposit stays between the platform fee and 70% of its price.</small>
            </template>
            <template v-else>
              <label class="lp-deposit-rate">Customer deposit (%)
                <input type="number" step="0.01" :min="channel.rate" max="70" :placeholder="String(channel.rate)" :value="payment[channel.prefix + 'online_deposit_pct']" @input="setValue(channel, 'online_deposit_pct', $event.target.value)" />
              </label>
              <small v-if="channel.rate <= 70">Choose {{ channel.rate }}% to 70%. Leave blank to follow the platform fee.</small>
              <small v-else>Deposits are unavailable while the platform fee exceeds 70%.</small>
            </template>
            <p v-if="depositError(payment, channel.prefix, form.base_price, channel.rate, currency)" class="lp-error" aria-live="polite">{{ depositError(payment, channel.prefix, form.base_price, channel.rate, currency) }}</p>
            <div v-if="example.isReal && channel.rate <= 70 && !depositError(payment, channel.prefix, form.base_price, channel.rate, currency)" class="lp-split"><span>Online <b>{{ amount(channel.deposit) }}</b></span><span>On arrival <b>{{ amount(channel.arrival) }}</b></span></div>
          </section>
        </div>
      </div>
      <div v-if="canManageFees || grantedCash.length" class="lp-method">
        <strong>Pay in full on arrival</strong>
        <p>Customer pays the venue directly, fee-free.</p>
        <fieldset v-if="canManageFees" class="lp-cash"><legend class="sr-only">Channels accepting payment on arrival</legend>
          <label v-for="channel in channels" :key="channel.id">
            <input type="checkbox" :checked="payment[channel.cashKey]" @change="emit('method', channel.cashKey, $event.target.checked)" />
            {{ channel.label }}
          </label>
        </fieldset>
        <div v-else class="lp-grants"><span>Enabled by Bookboll</span><span v-for="channel in grantedCash" :key="channel.id" class="lp-tag lp-always">{{ channel.label }}</span></div>
      </div>
    </section>

    <section class="lp-section" aria-labelledby="lp-fees">
      <h3 id="lp-fees"><Receipt :size="18"/>Fees by channel</h3>
      <p class="lp-help">{{ example.isReal ? 'Base price' : 'Sample price' }} · {{ amount(example.total) }} per slot</p>
      <div class="lp-examples">
        <details v-for="channel in channels" :key="channel.id" class="lp-example">
          <summary><component :is="channel.icon" :size="16" aria-hidden="true" /><strong>{{ channel.label }}</strong><b>{{ channel.rate }}%</b><ChevronDown :size="16" aria-hidden="true"/></summary>
          <p v-if="channel.source" class="lp-help">Platform fee · {{ channel.source }} rate</p>
          <template v-if="!payment.full_online_disabled"><strong class="lp-subhead">Full payment online</strong>
          <dl><div><dt>Bookboll fee</dt><dd>{{ amount(channel.fee) }}</dd></div><div><dt>{{ bookbollOwned ? 'Venue share' : 'Your share' }} before Stripe fees</dt><dd>{{ amount(channel.share) }}</dd></div></dl></template>
          <template v-if="payment.deposit_enabled">
            <strong class="lp-subhead">Deposit + on arrival</strong>
            <dl v-if="channel.rate <= 70 && !depositError(payment, channel.prefix, form.base_price, channel.rate, currency)"><div><dt>Customer pays online</dt><dd>{{ amount(channel.deposit) }}</dd></div><div><dt>Platform fee in deposit</dt><dd>{{ amount(channel.fee) }}</dd></div><div><dt>Venue share in deposit</dt><dd>{{ amount(Math.max(0, channel.deposit - channel.fee)) }}</dd></div><div><dt>Balance on arrival</dt><dd>{{ amount(channel.arrival) }}</dd></div></dl>
          </template>
          <details v-if="canManageFees" class="lp-overrides">
            <summary>{{ channel.id === 'site' ? 'Website fee overrides' : 'Marketplace fee overrides' }}</summary>
            <label>Percentage fee (%)<input type="number" min="0" max="100" step="0.01" :value="channel.percentage" placeholder="Inherit rate" @input="emit(channel.percentageEvent, $event.target.value)" /></label>
            <small>Leave blank to inherit the rate. Enter 0 for no fee.</small>
          </details>
        </details>
      </div>
      <div v-if="!bookbollOwned" class="lp-offline">
        <strong>Staff-created offline bookings · {{ example.offlinePct }}%</strong>
        <p v-if="Number(example.offlinePct) > 0">Charged to your wallet when booked, including bookings later cancelled.</p>
        <p v-else>No fee for staff bookings.</p>
        <details v-if="canManageFees" class="lp-overrides"><summary>Offline booking fee override</summary>
          <label>Percentage fee (%)<input type="number" min="0" max="100" step="0.01" :value="form.offline_commission_rate" placeholder="Inherit rate" @input="emit('offline-commission', $event.target.value)" /></label>
          <small>Leave blank to inherit the rate. Enter 0 for no fee.</small>
        </details>
      </div>
    </section>
  </div>
</template>

<style scoped>
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
.lp-deposit-mode { padding:0; margin:.65rem 0; border:0; font-size:12px; }
.lp-deposit-mode legend { font-weight:600; margin-bottom:.35rem; }
.lp-deposit-mode label { display:inline-flex; gap:.35rem; align-items:center; padding:.4rem .6rem; cursor:pointer; border:1px solid var(--border); }
.lp-deposit-mode label.selected { color:var(--primary-ink); background:var(--primary-light,var(--bg)); border-color:var(--primary); }
.lp-deposit-mode input { accent-color:var(--primary); }
.lp-error { color:var(--danger,#ad2837); font-size:12px; }
.lp-deposit-rate { display:flex; align-items:center; justify-content:space-between; gap:1rem; font-weight:600; margin:.6rem 0 .25rem }
.lp-deposit-rate input { width:6rem; padding:.5rem; border:1px solid var(--border); border-radius:6px; color:inherit; background:var(--surface) }
.listing-payments { min-width: 0; color: var(--text); }
.lp-section { margin: 0 0 22px; }
.lp-section h3 { margin: 0 0 9px; font-size: 16px; }
.lp-channels,.lp-examples { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
.lp-placement,.lp-method,.lp-example,.lp-offline { border: 1px solid var(--border); background: var(--surface); border-radius: 10px; padding: 14px; }
.lp-placement,.lp-method-title,.lp-cash label,.lp-grants,.lp-example h4 { display: flex; align-items: center; gap: 8px; }
.lp-placement { cursor: pointer; font-weight: 600; font-size: 13px; }
.lp-placement input { margin-inline-start: auto; }
input[type=checkbox] { width: 17px; height: 17px; flex: 0 0 17px; accent-color: var(--primary); cursor: pointer; }
.lp-section:has(.lp-method) { border: 1px solid var(--border); border-radius: 10px; background: var(--surface); }
.lp-section:has(.lp-method) > h3 { padding: 14px 16px; margin: 0; }
.lp-method { border: 0; border-top: 1px solid var(--border); border-radius: 0; padding: 12px 16px; background: transparent; }
.lp-method p { margin: 3px 0 0; }
.lp-method-title { justify-content: space-between; }
.lp-cash { margin-top: 8px; }
.lp-placement:has(:checked) { border-color: var(--primary); background:var(--primary-soft); color:var(--primary-ink); }
.lp-always { display: inline-flex; align-items: center; gap: 4px; }
.lp-examples { align-items: start; }
.lp-example > summary { display:flex; align-items:center; gap:8px; font-size:13px; }
.lp-example > summary b { margin-inline-start:auto; color:var(--primary-ink); }
.lp-example[open] > summary svg:last-child { transform:rotate(180deg); }
.lp-example > summary::-webkit-details-marker { display:none; }
.lp-method-title,.lp-grants { flex-wrap: wrap; }
label.lp-method-title,.lp-cash label,summary { cursor: pointer; }
.lp-method p,.lp-offline p,.lp-help,small { margin: 5px 0 8px; color: var(--text-muted); font-size: 12px; line-height: 1.55; }
.lp-tag { display: inline-block; padding: 3px 8px; border-radius: 5px; font-size: 11px; font-weight: 650; line-height: 1.5; }
.lp-always { color: #123e85; background: #e3efff; }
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

.lp-section{padding:18px;background:var(--surface);border:1px solid var(--border);border-radius:12px;margin-bottom:14px}
.lp-section h3,.lp-section:has(.lp-method)>h3{display:flex;align-items:center;gap:9px;margin:0 0 14px;padding:0 0 13px;border-bottom:1px solid var(--border)}
.lp-section h3 svg,.lp-deposit-editor h4 svg{color:var(--primary)}
.lp-method{padding:12px 0;border:0}.lp-method+.lp-method{border-top:1px solid var(--border)}
.lp-method-title input,.lp-placement input{margin-inline-start:auto}
.lp-deposit-title{display:flex;align-items:center;flex-wrap:wrap;gap:8px}.lp-recommended{color:var(--success-text,#08704a);background:var(--success-bg,#e2f5ea);padding:3px 7px;border-radius:5px;font-size:11px}
.lp-deposit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px}.lp-deposit-editor{border:1px solid var(--border);border-radius:9px;padding:12px;background:var(--bg)}
.lp-deposit-editor h4,.lp-split{display:flex;align-items:center;gap:6px;margin:0 0 8px}.lp-deposit-editor small{display:block}.lp-split{justify-content:space-between;gap:8px;margin:12px 0 0;border-top:1px solid var(--border);padding-top:8px;font-size:11px}.lp-split b{display:block;font-size:14px}.lp-example summary,.lp-offline{background:var(--surface)}
</style>
