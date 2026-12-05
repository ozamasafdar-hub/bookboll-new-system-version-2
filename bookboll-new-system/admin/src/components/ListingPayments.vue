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
const minimumRate = computed(() => Math.max(props.example.feePct,props.example.sitePct))
const bounds = computed(() => fixedDepositBounds(props.form.base_price, minimumRate.value, props.currency))
const mode = computed(() => props.payment.deposit_mode)
const validation = computed(() => minimumRate.value > 70 ? 'Deposits are unavailable while the platform fee exceeds 70%.' : depositError(props.payment, '', props.form.base_price, minimumRate.value, props.currency))
function sharedChange(changes) {
  const values = {...changes, shared_deposit:true}
  for (const [key,value] of Object.entries(changes)) values['site_'+key] = value
  emit('deposit-change', values)
}
function setMode(next) {
  if (next === mode.value) return
  sharedChange({deposit_mode:next,online_deposit_pct:null,deposit_amount:next === 'fixed' ? bounds.value.min : 0})
}
function setValue(key,value) { sharedChange({[key]:value}) }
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
        <div v-if="payment.deposit_enabled" class="lp-shared-deposit">
          <div class="lp-deposit-header"><span>Customer deposit</span><small>Same on marketplace &amp; your website</small></div>
          <div class="lp-deposit-fields">
            <fieldset class="lp-shared-mode">
              <legend>Deposit type</legend>
              <label v-for="option in ['percentage','fixed']" :key="option" :class="{selected:mode===option}">
                <input type="radio" name="shared-deposit-mode" :checked="mode===option" @change="setMode(option)"/>
                <span>{{option==='percentage' ? 'Percentage' : 'Fixed amount'}}</span>
              </label>
            </fieldset>
            <label class="lp-shared-value" for="customer-deposit-value">{{mode==='fixed' ? 'Amount per slot' : 'Percentage'}}
              <span class="lp-amount-field" :class="{invalid:validation}">
                <input id="customer-deposit-value" type="number" :aria-invalid="!!validation" :aria-describedby="validation ? 'deposit-error' : undefined"
                  :step="mode==='fixed' ? bounds.step : 0.01" :min="mode==='fixed' ? bounds.min : minimumRate" :max="mode==='fixed' ? bounds.max : 70"
                  :placeholder="mode==='fixed' ? String(bounds.min) : String(minimumRate)"
                  :value="mode==='fixed' ? payment.deposit_amount : payment.online_deposit_pct"
                  @input="setValue(mode==='fixed' ? 'deposit_amount' : 'online_deposit_pct',$event.target.value)"/>
                <span>{{mode==='fixed' ? currency : '%'}}</span>
              </span>
            </label>
          </div>
          <p v-if="validation" id="deposit-error" class="lp-error" role="alert">{{validation}}</p>
          <div v-if="example.isReal && !validation" class="lp-split lp-shared-preview"><span>Pay online <b>{{amount(example.marketplaceDeposit)}}</b></span><span>Pay on arrival <b>{{amount(example.marketplaceArrival)}}</b></span></div>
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
        <p v-if="Number(example.offlinePct) > 0">Charged to your wallet when booked.</p>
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
.lp-deposit-title{flex:1;min-width:0;display:flex;align-items:center;flex-wrap:wrap;gap:8px}.lp-recommended{color:var(--success-text,#08704a);background:var(--success-bg,#e2f5ea);padding:3px 7px;border-radius:5px;font-size:11px}
.lp-deposit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px}.lp-deposit-editor{border:1px solid var(--border);border-radius:9px;padding:12px;background:var(--bg)}
.lp-deposit-editor h4,.lp-split{display:flex;align-items:center;gap:6px;margin:0 0 8px}.lp-deposit-editor small{display:block}.lp-split{justify-content:space-between;gap:8px;margin:12px 0 0;border-top:1px solid var(--border);padding-top:8px;font-size:11px}.lp-split b{display:block;font-size:14px}.lp-example summary,.lp-offline{background:var(--surface)}
</style>

<style scoped>
.lp-shared-deposit{margin-top:16px;border:1px solid var(--border);border-radius:10px;background:var(--bg);padding:16px}
.lp-deposit-header{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:16px;font-size:13px;font-weight:600}.lp-deposit-header small{font-size:11px;font-weight:400}
.lp-deposit-fields{display:grid;grid-template-columns:minmax(0,1fr) minmax(120px,180px);gap:20px;align-items:end}
.lp-shared-mode{border:0;padding:0;margin:0;display:flex;gap:4px;min-width:0}.lp-shared-mode legend,.lp-shared-value{font-size:12px;font-weight:600;margin-bottom:7px;color:var(--text)}
.lp-shared-mode label{position:relative;flex:1;display:grid;place-items:center;min-height:40px;padding:8px 10px;background:var(--surface);border:1px solid var(--border);border-radius:7px;cursor:pointer;font-size:12px;color:var(--text-muted)}
.lp-shared-mode label.selected{background:var(--primary-soft);border-color:var(--primary);color:var(--primary-ink);font-weight:600}
.lp-shared-mode input{position:absolute;opacity:0;width:1px;height:1px}.lp-shared-mode label:focus-within{outline:2px solid var(--primary);outline-offset:2px}
.lp-shared-value{display:flex;flex-direction:column;gap:7px;margin:0}.lp-amount-field{display:flex;align-items:center;border:1px solid var(--border);border-radius:7px;background:var(--surface);overflow:hidden;min-height:40px}.lp-amount-field input{border:0!important;border-radius:0;width:100%;min-width:0;background:transparent;padding:10px;box-shadow:none!important;outline:none!important}.lp-amount-field>span{padding-right:12px;color:var(--text-muted);font-weight:400}.lp-amount-field:focus-within{border-color:var(--primary);box-shadow:0 0 0 2px var(--primary-soft)}.lp-amount-field.invalid{border-color:var(--danger-ink,#b42318);box-shadow:0 0 0 1px var(--danger-ink,#b42318)}
.lp-method .lp-error{color:var(--danger-ink,#b42318);font-size:12px;margin:10px 0 0}.lp-shared-preview{margin-top:16px;padding-top:14px}.lp-shared-preview b{font-size:16px;margin-top:4px}
@media(max-width:650px){.lp-deposit-header{align-items:start;flex-direction:column}.lp-deposit-fields{grid-template-columns:1fr;gap:14px}}
</style>

<style scoped>
.lp-method-title:has(.lp-deposit-title){flex-wrap:nowrap;align-items:flex-start}.lp-method-title:has(.lp-deposit-title)>input{margin-top:3px}
</style>
