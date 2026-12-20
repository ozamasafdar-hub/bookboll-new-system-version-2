<script setup>
import { useBookingPolicies } from '../../lib/bookingPolicies.js'
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { membershipMessages, availablePackageOptions, billingDate, billingMoney, billingTime, completeTermQuote, datedTermPricing, paymentSchedule, prepaidAccess, safeInvoiceUrl, trialDisclosure } from '../../lib/membershipBilling.js'
import TermPaymentDates from './TermPaymentDates.vue'
import CheckoutTax from './CheckoutTax.vue'
import BookingCredit from './BookingCredit.vue'
import ProviderPoints from './ProviderPoints.vue'
import { CreditCard, Wallet } from 'lucide-vue-next'
import { loadMembershipBillingQuote, purchaseMembership, startMembershipTrial } from '../data.js'

const { policies, failed: policyFailed, reload: reloadPolicies } = useBookingPolicies(() => props.rules)

const props = defineProps({
  rules: Object,
  programId: { type: String, required: true },
  planId: { type: [String, Number], default: null },
  packageTerms: { type: Object, default: null }, standardMonthlyPrice: Number, currency: { type: String, default: '' },
  hasTrial: Boolean, checkingMemberships: Boolean, previousTrial: Boolean,
})
const router = useRouter()
const mode = ref('paid'), quote = ref(null), checked = ref(false), quoting = ref(false)
const busy = ref(false), error = ref(''), quoteError = ref('')
const paymentOption = ref(null)
const useCredit=ref(false),creditQuote=ref(null),creditAmount=ref(0),futureCredit=ref(false)
const updatedOptions = ref(null)
const promoInput = ref(''), appliedPromo = ref('')
async function applyPromo() {
  if (busy.value || quoting.value || !promoInput.value.trim()) return
  if (!await ensureSignedIn()) return
  appliedPromo.value = promoInput.value.trim().toUpperCase()
}
const dated = computed(() => datedTermPricing(props.packageTerms))
watch(() => props.packageTerms, () => { updatedOptions.value = null })
const options = computed(() => {
  const terms = props.packageTerms
  if (!terms) return []
  const choices = []
  const available = updatedOptions.value ?? availablePackageOptions(terms)
  if (available.includes('monthly')) choices.push({ key:'monthly', label:'Monthly instalments', price:dated.value
    ? terms.package_months+' payments of '+billingMoney(terms.package_monthly_price, props.currency)
    : billingMoney(terms.package_monthly_price, props.currency) + ' / month' })
  if (available.includes('upfront')) choices.push({ key:'upfront', label:'Pay in full', price:billingMoney(terms.package_upfront_price, props.currency) + ' once' })
  return choices
})
watch([() => props.programId, options], () => { paymentOption.value = options.value.length === 1 ? options.value[0].key : null }, { immediate: true })
const packageQuote = computed(() => dated.value || Number(quote.value?.package_months) > 0)
const packageMonthly = computed(() => packageQuote.value && quote.value?.payment_option === 'monthly')
const startTrial = computed(() => mode.value === 'trial' && props.hasTrial)
const prepaid = computed(() => !startTrial.value && prepaidAccess(quote.value))
const expires = computed(() => startTrial.value && quote.value?.trial_policy === 'expires')
const cardTrial = computed(() => startTrial.value && quote.value?.trial_policy === 'auto_charge')
const trialTerms = computed(() => trialDisclosure(quote.value))
const automatic = computed(() => quote.value?.automatic && !expires.value)
const providerSelection = ref(null)
// Preview only. The API independently validates the reward proof and reprices the order.
const firstTax = computed(() => {
  const first = quote.value?.tax?.first
  if (!first || !providerSelection.value) return first
  const price = Math.max(0, first.price_minor - Math.round(providerSelection.value.amount * quote.value.tax.factor))
  const included = first.pricing === 'inclusive'
  const base = first.discount_basis === 'before' ? first.price_minor : price
  const amount = Math.round(base * first.rate_bps / (10000 + (included ? first.rate_bps : 0)))
  return { discount_basis:first.discount_basis, basis_minor:base, price_minor:price, included_minor: included ? amount : 0, added_minor: included ? 0 : amount, total_minor: price + (included ? 0 : amount) }
})
const netDue = computed(() => firstTax.value && Number(quote.value.amount_due_today) > 0
  ? firstTax.value.total_minor / quote.value.tax.factor
  : Math.max(0, Number(quote.value?.amount_due_today || 0) - (providerSelection.value?.amount || 0)))
const rows = computed(() => {
  if (!quote.value) return []
  const schedule = { ...quote.value }
  if (providerSelection.value) {
    schedule.first_amount = netDue.value
    schedule.offer_cycles = 1
    if (schedule.minimum_total != null) schedule.minimum_total = Math.max(0, schedule.minimum_total - (Number(quote.value.amount_due_today) - netDue.value))
  }
  return paymentSchedule(schedule, startTrial.value)
})
const due = computed(() => quote.value && billingMoney(netDue.value, quote.value.currency))
watch(providerSelection, () => {
  checked.value = false
  attempt = crypto.randomUUID()
})
let attempt = '', sequence = 0

watch(() => props.hasTrial, value => { mode.value = value ? 'trial' : 'paid' }, { immediate: true })
async function refreshQuote() {
  if ((startTrial.value || props.packageTerms) && appliedPromo.value) { appliedPromo.value = ''; return }
  const version = ++sequence
  checked.value = false
  error.value = ''
  quoteError.value = ''
  quote.value = null
  attempt = crypto.randomUUID()
  if (props.packageTerms && !paymentOption.value) { quoting.value = false; return }
  quoting.value = true
  try {
    const result = await loadMembershipBillingQuote(props.programId, props.planId, startTrial.value, paymentOption.value, appliedPromo.value)
    if (version !== sequence) return
    if (!result.success && result.status === 409 && dated.value && paymentOption.value) {
      const current = await loadMembershipBillingQuote(props.programId, props.planId, false)
      if (version !== sequence) return
      const available = current.data?.available_payment_options
      if (current.success && Array.isArray(available) && !available.includes(paymentOption.value)) {
        updatedOptions.value = available
        return
      }
    }
    if (!result.success || !result.data?.fingerprint) throw Error(result.message || 'Could not load the membership terms.')
    if (dated.value && (!datedTermPricing(result.data) || !completeTermQuote(result.data, paymentOption.value))) {
      throw Error('The payment dates and price for this term are unavailable. Please refresh before paying.')
    }
    if (startTrial.value && !trialDisclosure(result.data)) throw Error('The trial deadline and payment terms are unavailable. Please try again.')
    quote.value = result.data
  } catch (e) {
    if (version === sequence) quoteError.value = e.message
  } finally {
    if (version === sequence) quoting.value = false
  }
}
watch([() => props.programId, () => props.planId, startTrial, paymentOption, appliedPromo], refreshQuote, { immediate: true })

onBeforeUnmount(() => { sequence++; checked.value = false })
async function submit() {
  if (!checked.value || !quote.value || quote.value.sales_closed || props.checkingMemberships || busy.value) return
  const fingerprint = quote.value.fingerprint
  busy.value = true
  error.value = ''
  try {
    if (!await ensureSignedIn()) return
    if (!checked.value || quote.value?.fingerprint !== fingerprint) return
    const result = expires.value
      ? await startMembershipTrial(props.programId, fingerprint, checked.value)
      : await purchaseMembership(props.programId, attempt, props.planId, startTrial.value, fingerprint, paymentOption.value, checked.value, appliedPromo.value, useCredit.value?creditQuote.value:null, futureCredit.value, providerSelection.value?.proof)
    if (!checked.value || quote.value?.fingerprint !== fingerprint) return
    if (!result.success) {
      const message = result.message || 'Could not start the membership. Please try again.'
      if ([409, 422].includes(result.status)) await refreshQuote()
      throw Error(message)
    }
    if (expires.value) {
      await router.push('/my-memberships')
      return
    }
    if (result.data?.url === '/my-memberships') { await router.push('/my-memberships'); return }
    const url = new URL(result.data?.url)
    if (packageMonthly.value && safeInvoiceUrl(url.href)) {
      await router.push('/my-memberships')
    } else if (url.origin !== 'https://checkout.stripe.com') {
      throw Error('Could not open Stripe checkout. Please try again.')
    }
    window.location.assign(url.href)
  } catch (e) { error.value = e.message }
  finally { busy.value = false }
}
</script>

<template>
  <section class="membership-checkout" aria-label="Membership checkout" :aria-busy="quoting || busy">
    <div v-if="!startTrial && !packageTerms" class="membership-promo">
      <label for="membership-promo-code">Promo code</label>
      <div><input id="membership-promo-code" v-model="promoInput" :disabled="busy || quoting" placeholder="Enter code" maxlength="100" @keydown.enter.prevent="applyPromo"/><button type="button" :disabled="busy || quoting || !promoInput.trim()" @click="applyPromo">Apply</button><button v-if="appliedPromo" type="button" :disabled="busy" @click="appliedPromo='';promoInput=''">Remove</button></div>
      <p v-if="quote?.promotion_snapshot">{{quote.promotion_snapshot.code}} · −{{billingMoney(quote.promotion_snapshot.discount,quote.currency)}} on your first payment. Funded by {{quote.promotion_snapshot.funding_name}}.</p>
    </div>
    <p v-if="previousTrial" class="trial-ended">Your free trial has ended. Choose a paid membership to continue.</p>
    <fieldset v-if="hasTrial" class="start-mode" :disabled="busy">
      <legend>How would you like to start?</legend>
      <label><input type="radio" value="trial" v-model="mode"> Free trial</label>
      <label><input type="radio" value="paid" v-model="mode"> Start paid access today</label>
    </fieldset>
    <p v-if="packageTerms && standardMonthlyPrice" class="package-standard"><template v-if="dated">Regular full-term price {{ billingMoney(standardMonthlyPrice, currency) }}</template><template v-else>{{ packageTerms.package_months }}-month package · Standard rate {{ billingMoney(standardMonthlyPrice, currency) }} / month</template></p>
    <p v-if="dated && !options.length" role="status">Enrolment has closed for this programme.</p>
    <p v-else-if="dated && packageTerms.package_payments==='both' && !options.some(o => o.key==='monthly')">Only upfront payment is available. There is no longer time for all monthly instalments before the term ends.</p>
    <p v-else-if="dated && packageTerms.monthly_sales_close_at && packageTerms.timezone && options.some(o => o.key==='monthly')">Monthly enrolment closes {{billingTime(packageTerms.monthly_sales_close_at, packageTerms.timezone)}}.</p>
    <fieldset v-if="options.length > 1" class="package-options" :disabled="busy">
      <legend>How would you like to pay?</legend>
      <label v-for="option in options" :key="option.key" :class="{ chosen: paymentOption === option.key }">
        <input v-model="paymentOption" type="radio" name="package-payment" :value="option.key">
        <span><strong>{{ option.label }}</strong><small>{{ option.price }}</small></span>
      </label>
    </fieldset>
    <p v-if="quoting" role="status">Loading your payment schedule…</p>
    <div v-else-if="quoteError" class="checkout-error" role="alert">{{ quoteError }} <button type="button" @click="refreshQuote">Try again</button></div>
    <p v-else-if="quote?.sales_closed" role="status">Enrolment has closed for this programme.</p>
    <template v-else-if="quote">
      <ProviderPoints v-if="!startTrial && !packageQuote && !appliedPromo && !Number(quote.offer_cycles) && Number(quote.first_amount) === Number(quote.regular_amount) && Number(quote.amount_due_today) === Number(quote.first_amount)" v-model="providerSelection" :key="quote.fingerprint" kind="memberships" :subject="programId" :currency="quote.currency" :total="quote.tax ? quote.tax.first.price_minor / quote.tax.factor : Number(quote.amount_due_today)" :busy="busy" />
      <div v-if="providerSelection">Points discount today · −{{ billingMoney(providerSelection.amount, quote.currency) }}</div>
      <div class="due-today"><span>Due today</span><strong>{{ due }}</strong></div>
      <section v-if="trialTerms" class="trial-summary" aria-label="Free trial terms">
        <h3>{{ trialTerms.length }} free</h3>
        <p><strong>Your trial ends {{ trialTerms.relative ? '' : 'on ' }}{{ trialTerms.end }}.</strong><template v-if="trialTerms.estimated"> If you confirm today, the expected end date is {{ trialTerms.estimated }}.</template></p>
        <p>{{ trialTerms.outcome }}</p>
        <p>{{ trialTerms.cancellation }}</p>
        <p v-if="policies?.trial_cancel_policy" class="trial-notice" lang="en" dir="ltr" translate="no" data-no-translate>{{ policies.trial_cancel_policy }}</p>
        <RouterLink to="/terms#memberships">Membership terms</RouterLink>
      </section>
      <p v-if="!startTrial && policies?.membership_checkout_notice" class="trial-notice" lang="en" dir="ltr" translate="no" data-no-translate>{{ policies.membership_checkout_notice }}</p>
      <p v-if="policyFailed" role="status">Membership notices could not be loaded. <button type="button" @click="reloadPolicies">Retry</button></p>
      <CheckoutTax v-if="netDue > 0" :tax="firstTax" :currency="quote.currency" />
      <dl v-if="rows.length" class="payment-schedule">
        <div v-for="row in rows" :key="row.label"><dt>{{ row.label }}</dt><dd>{{ row.value }}</dd></div>
      </dl>
      <template v-if="dated">
        <TermPaymentDates :terms="quote"/>
        <p v-if="packageMonthly">Pay the first instalment today in Stripe. Your saved card pays the remaining instalments on the dates shown. Payments stop after the final instalment.</p>
        <p v-else>Pay once today for access through {{billingDate(quote.term_ends_on)}}.</p>
        <p>Access begins on the programme start date or when your first payment is confirmed, whichever is later. Joining late keeps the same end date. This term does not renew.</p>
      </template>
      <p v-else-if="packageQuote">This {{ quote.package_months }}-month package ends automatically.<template v-if="packageMonthly"> Pay the first invoice in Stripe. Your saved card pays the remaining instalments.</template></p>
      <p v-else-if="prepaid && quote.access_window==='fixed'">Pay once for access during the programme dates shown above. Joining after the first day gives access for the rest of the term.</p>
      <p v-else-if="prepaid">{{ membershipMessages.prepaid }}</p>
      <p v-else-if="!startTrial && automatic">{{ membershipMessages.recurring }}</p>
      <p v-else-if="!startTrial && ['weekly','monthly','yearly'].includes(quote.interval)">{{ membershipMessages.manual }}</p>
      <details v-if="quote.dated_sessions?.length || quote.schedule?.length" class="checkout-policies"><summary>Class schedule</summary>
        <ul><li v-for="s in quote.schedule" :key="'w'+s.weekday+s.start_time">{{['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'][s.weekday-1]}} · {{s.start_time}} – {{s.end_time}}</li><li v-for="s in quote.dated_sessions" :key="s.date+s.start_time">{{billingDate(s.date)}} · {{s.start_time}} – {{s.end_time}}</li></ul><p>{{quote.timezone || 'Venue local time'}}</p>
      </details>
      <details v-if="!expires" class="checkout-policies" open lang="en" dir="ltr" translate="no" data-no-translate>
        <summary>{{ cardTrial ? 'Once paid access starts' : 'Cancellation and pauses' }}</summary>
        <p v-if="dated && !packageMonthly">Your upfront payment covers access through {{billingDate(quote.term_ends_on)}}.</p>
        <p v-else-if="dated && quote.package_cancel==='term_end'">You commit to all {{quote.package_months}} payments. Ending attendance early does not cancel the agreed instalments.</p>
        <p v-else-if="dated">You can cancel future instalments in My memberships. Access ends at the end of your paid month or on {{billingDate(quote.term_ends_on)}}, whichever comes first.</p>
        <p v-else-if="packageQuote && !packageMonthly">Your payment covers access through the full package term.</p>
        <p v-else-if="packageMonthly && quote.package_cancel === 'term_end'">You commit to all {{ quote.package_months }} instalments. Payments stop at the end of the package.</p>
        <p v-else-if="packageMonthly">You can cancel in My memberships before the next instalment. Access ends after the month you have paid for.</p>
        <p v-else-if="prepaid && quote.cancel_mode === 'period_end'">Your payment covers the full access shown above. There are no future payments to cancel.</p>
        <p v-else-if="prepaid">You can end your pass early from My memberships. Any remaining access ends immediately.</p>
        <p v-else-if="automatic && Number(quote.commitment_months) > 0">Once paid access starts, your minimum term runs<span v-if="quote.commitment_ends_on"> until {{ billingDate(quote.commitment_ends_on) }}</span>. You can schedule a cancellation in My memberships.</p>
        <p v-else-if="quote.cancel_mode === 'period_end'">{{ membershipMessages.periodEnd }}</p>
        <p v-else>{{ membershipMessages.immediate }}</p>
        <p v-if="quote.pause_mode === 'allowed' && !automatic">You can pause and resume in My memberships.<template v-if="prepaid"> The original expiry date still applies while access is paused.</template></p>
        <p v-else>This plan does not allow pauses.</p>
        <p>Membership refunds are handled separately by Bookboll.</p>
      </details>
      <BookingCredit v-if="!startTrial && Number(quote.amount_due_today)>0" checkout purpose="membership" :currency="quote.currency" :due-now="netDue" v-model="useCredit" @quote="creditQuote=$event" @amount="creditAmount=$event" />
      <section v-if="automatic || packageMonthly" class="membership-credit-card">
        <div><CreditCard :size="20"/><strong>A card for future payments</strong></div>
        <p>Securely save a card with Stripe, even if credit covers today. Your card pays any amount left after credit. A later payment may need your approval.</p>
        <label class="accept-terms"><input type="checkbox" v-model="futureCredit" :disabled="busy"/><span>Use my available credit for future membership payments</span></label>
      </section>
      <label v-if="isCustomer" class="accept-terms">
        <input v-model="checked" type="checkbox" :disabled="busy">
        <span v-if="trialTerms">{{ trialTerms.consent }}</span>
        <span v-else-if="dated && packageMonthly">I agree to the programme dates and cancellation policy, and authorise {{quote.package_months}} charges totalling {{billingMoney(quote.package_total, quote.currency)}} on the payment dates shown.</span>
        <span v-else-if="dated">I agree to pay {{due}} once for the programme dates and cancellation terms shown.</span>
        <span v-else-if="packageMonthly">I agree to the package terms and authorise the monthly card charges shown above.</span>
        <span v-else-if="packageQuote">I agree to the package terms and the one-time price shown above.</span>
        <span v-else-if="prepaid && quote.access_window==='fixed'">I agree to pay {{due}} once for the programme dates, class schedule and cancellation terms shown here.</span>
        <span v-else-if="prepaid">I agree to pay {{ due }} once for the access and terms shown above.</span>
        <span v-else-if="automatic">I agree to the payment schedule and cancellation terms and authorise recurring card charges.</span>
        <span v-else>I agree to the price, payment schedule and cancellation terms.</span>
      </label>
      <button v-if="!isCustomer" type="button" class="pay-action" @click="ensureSignedIn">Sign in to continue</button>
      <button v-else type="button" class="pay-action" :disabled="!checked || busy || checkingMemberships" @click="submit">
        {{ busy ? 'Please wait…' : expires ? 'Start free trial' : useCredit && !automatic && !packageMonthly && creditAmount >= netDue ? 'Pay with Bookboll credit' : cardTrial ? 'Save card and start free trial' : packageMonthly ? 'Start monthly instalments' : dated ? 'Pay '+due+' upfront' : packageQuote ? 'Pay for package' : prepaid ? 'Pay '+due+' once' : automatic ? 'Subscribe with Stripe' : 'Pay online' }}
      </button>
      <p v-if="error" class="checkout-error" role="alert">{{ error }}</p>
    </template>
  </section>
</template>

<style scoped>
.membership-credit-card{margin:18px 0;padding:18px;border:1px solid var(--border);border-radius:16px;background:var(--panel,#fff)}.membership-credit-card>div{display:flex;align-items:center;gap:10px;color:var(--brand-ink)}.membership-credit-card p{font-size:13px;line-height:1.5}.membership-credit-card .accept-terms{margin-bottom:0}
.trial-notice { white-space:pre-line; overflow-wrap:anywhere; }
.membership-checkout { min-width: 0; }
.membership-checkout p { margin: 10px 0; color: var(--text-muted); font-size: 14px; line-height: 1.5; }
.trial-summary { margin: 0 0 12px; padding: 14px 16px; border-inline-start: 3px solid var(--brand); background: var(--surface-soft, var(--surface)); }
.trial-summary h3 { margin: 0; font-size: 17px; color: var(--text); }
.trial-summary p { margin: 6px 0 0; }
.trial-summary strong { color: var(--text); font-weight: 600; }
.start-mode { display: grid; gap: 8px; margin: 16px 0; padding: 0; border: 0; }
.start-mode legend, .checkout-policies summary { margin-bottom: 7px; font-size: 14px; font-weight: 650; }
.start-mode label, .accept-terms { display: flex; align-items: flex-start; gap: 8px; font-size: 14px; line-height: 1.45; }
.membership-checkout input { margin: .2em 0 0; accent-color: var(--brand); flex-shrink: 0; }
.due-today { display: flex; align-items: baseline; flex-wrap: wrap; justify-content: space-between; gap: 8px; padding: 18px 0 12px; }
.due-today strong { color: var(--text); font-size: 24px; }
.due-today span { font-size: 14px; font-weight: 650; }
.payment-schedule { margin: 0; font-size: 13.5px; }
.payment-schedule div { display: grid; grid-template-columns: minmax(0,.85fr) minmax(0,1.2fr); gap: 10px; align-items: baseline; padding: 10px 0; border-top: 1px solid var(--border); }
.payment-schedule dt { color: var(--text-muted); }
.payment-schedule dd { margin: 0; text-align: end; line-height: 1.4; font-weight: 550; }
.checkout-policies { margin: 14px 0; padding: 12px 0; border-block: 1px solid var(--border); }
.checkout-policies summary { cursor: pointer; margin: 0; }
.checkout-policies p { font-size: 13px; }
.accept-terms { margin: 16px 0; }
.pay-action { width: 100%; min-height: 44px; background: var(--brand, #2563eb); color: white; border: 0; border-radius: 8px; padding: 10px; font: inherit; font-weight: 650; cursor: pointer; }
.pay-action:disabled { opacity: .55; cursor: default; }
.membership-checkout .checkout-error { color: var(--danger-ink, #9e2838); }
.membership-checkout :focus-visible { outline: 2px solid var(--brand); outline-offset: 3px; }
.package-options{border:0;padding:0;margin:14px 0;display:grid;gap:8px}.package-options legend{font-weight:650;margin-bottom:8px}.package-options label{display:flex;align-items:center;gap:12px;padding:12px;border:1px solid var(--border);border-radius:8px;cursor:pointer}.package-options label.chosen{border-color:var(--brand,#2563eb)}.package-options label small{display:block;margin-top:4px;color:var(--text-muted)}
.membership-promo{margin:0 0 18px;padding-bottom:16px;border-bottom:1px solid var(--border)}.membership-promo label{display:block;font-size:13px;font-weight:600;margin-bottom:8px}.membership-promo>div{display:flex;gap:8px}.membership-promo input{min-width:0;flex:1;margin:0;padding:10px;border:1px solid var(--border);border-radius:7px;background:var(--surface);color:var(--text)}.membership-promo button{border:1px solid var(--border);border-radius:7px;padding:8px 12px;background:var(--surface);color:var(--text);cursor:pointer}.membership-promo p{font-size:12px;line-height:1.6;color:var(--text-muted)}
</style>
