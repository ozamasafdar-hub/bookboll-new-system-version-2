<script setup>
import VenueDirections from './VenueDirections.vue'
import ServiceTerms from './ServiceTerms.vue'
import { membershipCancellation } from '../../lib/customerTerms.js'
import { computed, ref } from 'vue'
import { billingDate as date, billingMoney as money, billingTime, datedTermPricing, intervalNoun, membershipFormat, programmeDates, prepaidAccess, safeInvoiceUrl } from '../../lib/membershipBilling.js'
import TermPaymentDates from './TermPaymentDates.vue'

const props = defineProps({ membership: { type: Object, required: true }, busy: Boolean, opening: Boolean })
defineEmits(['pay', 'manage', 'change-card','credit-preference'])

const member = computed(() => props.membership)
const action = computed(() => member.value.payment_action)
const automatic = computed(() => member.value.billing_mode === 'automatic')
const changingCard = ref(false)
const cardConsent = ref(false)
const cardLabel = computed(() => member.value.payment_option === 'monthly' ? 'Change card for future instalments' : 'Change card for renewals')
function toggleCardSetup() {
  changingCard.value = !changingCard.value
  cardConsent.value = false
}
const dated = computed(() => datedTermPricing(member.value))
const paidTerm = computed(() => dated.value && member.value.billing_complete === true)
const renewal = computed(() => !automatic.value && action.value?.kind === 'renew')
const failed = computed(() => !paidTerm.value && automatic.value && (['past_due', 'unpaid', 'incomplete'].includes(member.value.auto_status) || action.value?.kind === 'resolve_invoice'))
const invoice = computed(() => action.value?.kind === 'resolve_invoice' ? safeInvoiceUrl(action.value.url) : '')
const trialDeadline = computed(() => billingTime(member.value.trial_ends_at, member.value.timezone))
const trialCadence = computed(() => ['monthly', 'weekly', 'yearly'].includes(member.value.billing_interval) ? ' per ' + intervalNoun(member.value.billing_interval) : '')
const trialing = computed(() => automatic.value && member.value.auto_status === 'trialing')
const canConvert = computed(() => action.value?.kind === 'convert_trial')
const fixedPackage = computed(() => Number(member.value.package_months) > 0)
const prepaid = computed(() => !dated.value && !member.value.trial && prepaidAccess(member.value))
const firstInvoice = computed(() => fixedPackage.value && member.value.auto_status === 'incomplete' && invoice.value)
const canManage = computed(() => automatic.value
  ? !member.value.cancel_scheduled_for && ['trialing','active','past_due','unpaid','paused'].includes(member.value.auto_status)
  : ['active', 'paused'].includes(member.value.status) || (member.value.status === 'upcoming' && member.value.can_cancel === true))
const listing = computed(() => ({
  path: '/programs/' + member.value.program,
  query: member.value.plan_id ? { plan: member.value.plan_id } : {},
}))

const status = computed(() => {
  if (firstInvoice.value) return 'First payment due'
  if (failed.value) return 'Payment needs attention'
  if (member.value.cancel_scheduled_for && member.value.status !== 'cancelled') return 'Cancellation scheduled'
  if (automatic.value && !paidTerm.value && ['canceled','incomplete_expired'].includes(member.value.auto_status)) return 'Ended'
  if (trialing.value) return 'Free trial'
  if (renewal.value) return 'Payment due'
  if (member.value.trial) {
    if (member.value.status === 'expired') return 'Trial ended'
    if (member.value.status === 'converted') return 'Converted to paid'
    if (member.value.status === 'active') return 'Free trial'
  }
  return { active: 'Active', upcoming: 'Upcoming', expired: 'Expired', exhausted: 'All visits used', cancelled: 'Cancelled', paused: 'Paused' }[member.value.status] || member.value.status
})

</script>

<template>
  <article :id="'membership-' + member.id" class="online-plan" :class="{ 'needs-payment': renewal || failed }">
    <header>
      <div><h3>{{ member.title }}</h3><p v-if="member.plan && !member.trial && !member.title.endsWith(member.plan)">{{ member.plan }}</p></div>
      <strong class="plan-state" :class="{ due: renewal || failed }">{{ status }}</strong>
    </header>
    <div v-if="failed" class="plan-billing">
      <strong v-if="firstInvoice">Pay {{ money(action.amount, action.currency) }} to {{dated ? 'confirm your enrolment' : 'start your package'}}.</strong>
      <strong v-else-if="action?.amount != null && action.currency">{{ money(action.amount, action.currency) }} is due.</strong>
      <strong v-else>Your automatic payment is outstanding.</strong>
      <p v-if="invoice && !firstInvoice && member.status === 'paused'">Pay this invoice in Stripe to restore membership access. You can enter a different card for this payment.</p>
      <p v-else-if="invoice">Review your invoice in Stripe to complete the payment.</p>
      <p v-else>Refresh My memberships for the latest invoice status.</p>
    </div>
    <div v-else-if="trialing" class="plan-billing">
      <p>Your first automatic payment<span v-if="member.next_amount != null && member.currency"> of <b>{{ money(member.next_amount, member.currency) }}</b>{{ trialCadence }}</span> is scheduled<span v-if="trialDeadline || member.next_due_on || member.trial_ends_on"> for <time :datetime="member.trial_ends_at || member.next_due_on || member.trial_ends_on">{{ trialDeadline || date(member.next_due_on || member.trial_ends_on) }}</time></span>. Cancel before your trial ends and you will pay nothing.</p>
    </div>
    <div v-else-if="renewal" class="plan-billing">
      <strong>{{ money(action.amount, action.currency) }} due <time v-if="action.due_on" :datetime="action.due_on">{{ date(action.due_on) }}</time></strong>
      <p v-if="action.period_start && action.period_end">Billing period {{ date(action.period_start) }} – {{ date(action.period_end) }}</p>
    </div>
    <div v-else-if="!automatic && member.trial && member.status === 'expired'" class="plan-billing">
      <p>Your free trial ended<template v-if="trialDeadline"> on <time :datetime="member.trial_ends_at">{{ trialDeadline }}</time></template><template v-else-if="member.ends_on"> after <time :datetime="member.ends_on">{{ date(member.ends_on) }}</time></template>. No payment was taken.</p>
    </div>
    <div v-else-if="member.trial && member.status === 'active'" class="plan-billing">
      <p><template v-if="trialDeadline">Your free access ends on <time :datetime="member.trial_ends_at">{{ trialDeadline }}</time>.</template><template v-else>Trial access through <time :datetime="member.ends_on">{{ date(member.ends_on) }}</time>.</template> You can cancel this trial in My memberships without charge. Choose a paid plan to continue afterwards.</p>
    </div>
    <div v-else-if="member.next_due_on && !paidTerm && (!dated || !member.cancel_scheduled_for && member.installment_dates?.includes(member.next_due_on))" class="plan-billing">
      <p>{{ automatic ? 'Next automatic payment' : 'Next payment' }}<span v-if="member.next_amount != null && member.currency"> of <b>{{ money(member.next_amount, member.currency) }}</b></span> due <time :datetime="member.next_due_on">{{ date(member.next_due_on) }}</time>.</p>
    </div>
    <div v-if="prepaid" class="plan-billing">
      <strong>{{ membershipFormat(member) }} · Paid once</strong>
      <p v-if="programmeDates(member)">Programme dates · {{programmeDates(member)}}</p>
      <p v-if="member.session_count > 0 && member.sessions_remaining != null">{{ member.sessions_remaining }} of {{ member.session_count }} {{ Number(member.session_count)===1?'visit':'visits' }} remaining.</p>
    </div>
    <p v-if="prepaid && member.status==='active'" class="access-end">Give the venue team the name on your membership when you check in.</p>
    <div v-if="dated" class="plan-billing">
      <strong>{{membershipFormat(member) || 'Programme'}} · {{member.payment_option==='monthly' ? 'Monthly instalments' : 'Paid upfront'}}</strong>
      <p>Programme dates · {{programmeDates(member)}}</p>
      <p v-if="member.package_total != null">Agreed total <b>{{money(member.package_total, member.currency)}}</b>.</p>
      <TermPaymentDates :terms="member" agreement/>
      <p v-if="member.payment_option==='monthly' && paidTerm">All instalments have been paid.</p>
      <p v-else-if="member.payment_option==='monthly' && !member.cancel_scheduled_for && ['active','upcoming'].includes(member.status)">{{member.package_cancel==='term_end' ? 'All agreed instalments are payable.' : 'You can stop future instalments at the end of your paid month.'}}</p>
      <p>{{ member.status==='expired' ? 'This term ended on ' : 'This term ends on ' }}{{date(member.term_ends_on)}} and does not renew.</p>
    </div>
    <div v-else-if="fixedPackage" class="plan-billing">
      <strong>{{ member.package_months }}-month package · {{ member.payment_option === 'upfront' ? 'Paid upfront' : 'Monthly instalments' }}</strong>
      <p v-if="member.package_ends_on && !member.cancel_scheduled_for">Package {{ ['cancelled','expired'].includes(member.status) ? 'ended' : 'ends automatically' }} on <time :datetime="member.package_ends_on">{{ date(member.package_ends_on) }}</time>.</p>
      <p v-if="member.payment_option === 'monthly' && member.package_cancel === 'term_end' && member.status === 'active'">Your instalments run through the full package term.</p>
    </div>
    <p v-if="member.cancel_scheduled_for && member.status !== 'cancelled'" class="access-end">Cancellation takes effect on <time :datetime="member.cancel_scheduled_for">{{ date(member.cancel_scheduled_for) }}</time>.</p>
    <p v-else-if="!dated && !fixedPackage && automatic && member.commitment_ends_on && canManage && !trialing" class="access-end">Minimum paid term ends <time :datetime="member.commitment_ends_on">{{ date(member.commitment_ends_on) }}</time>.</p>
    <p v-if="dated && !member.cancel_scheduled_for && member.ends_on && member.ends_on < member.term_ends_on" class="access-end">Your access ends on <time :datetime="member.ends_on">{{date(member.ends_on)}}</time>.</p>
    <p v-if="!programmeDates(member) && !fixedPackage && member.ends_on && !member.cancel_scheduled_for && !member.trial && ['active','paused','upcoming','expired'].includes(member.status)" class="access-end">
      {{ member.status === 'expired' ? 'Access ended' : 'Access through' }} <time :datetime="member.ends_on">{{ date(member.ends_on) }}</time>
    </p>
    <ServiceTerms v-if="canManage && member.can_cancel !== false && !fixedPackage && !dated && !member.trial && !trialing && !member.commitment_ends_on" :text="membershipCancellation(member)" />
    <footer>
      <a v-if="invoice" :href="invoice" class="personal-button primary">{{ firstInvoice ? 'Pay first instalment in Stripe' : 'Pay overdue invoice' }}</a>
      <button v-if="member.can_change_payment_card" type="button" class="plan-link" :aria-controls="'card-setup-'+member.id" :aria-expanded="changingCard" :disabled="busy" @click="toggleCardSetup">{{cardLabel}}</button>
      <button v-if="renewal" type="button" class="personal-button primary" :disabled="busy" @click="$emit('pay', member)">{{ opening ? 'Opening checkout…' : 'Pay ' + money(action.amount, action.currency) }}</button>
      <router-link v-if="canConvert" :to="listing" class="personal-button primary">Choose a paid plan</router-link>
      <router-link v-else-if="prepaid && member.can_repurchase && member.listing_visible !== false" :to="listing" class="personal-button primary">{{programmeDates(member)?'View programme':member.access_type==='session_pack'?'Buy another pack':member.access_type==='drop_in'?'Buy another visit':['course_pass','camp_pass'].includes(member.access_type)?'Enrol again':'Buy another pass'}}</router-link>
      <router-link v-else-if="member.listing_visible !== false" :to="listing" class="plan-link">View plan</router-link>
      <button v-if="!automatic && member.can_pause && canManage" type="button" class="plan-link" :disabled="busy" @click="$emit('manage', member, member.status === 'active' ? 'pause' : 'resume')">{{ member.status === 'active' ? 'Pause' : 'Resume' }}</button>
      <VenueDirections v-if="member.listing_visible !== false && ['active','upcoming','paused'].includes(member.status)" :url="member.directions_url" />
      <button v-if="canManage && member.can_cancel !== false && (!dated || member.payment_option==='monthly' && member.package_cancel==='period_end' && !paidTerm)" type="button" class="plan-link" :disabled="busy" @click="$emit('manage', member, 'cancel')">{{ trialing || (member.trial && !automatic) ? 'Cancel free trial' : dated ? 'Stop future instalments' : prepaid ? 'End pass early' : 'Cancel membership' }}</button>
    </footer>
    <label v-if="member.can_change_payment_card" class="credit-preference"><input type="checkbox" :checked="member.use_credit_for_renewals" :disabled="busy" @change="$emit('credit-preference',member,$event.target.checked)"/><span>Use my available credit for future payments<small>Your saved card pays the remainder. Changes apply to future invoices.</small></span></label>
    <form v-if="member.can_change_payment_card && changingCard" :id="'card-setup-'+member.id" class="card-setup" @submit.prevent="cardConsent && !busy && $emit('change-card', member, cardConsent)">
      <strong>Card for {{member.title}}</strong>
      <p>Stripe will save the card for this membership’s future payments. There is no charge today.<template v-if="failed"> Pay your overdue invoice separately to restore access.</template></p>
      <label><input v-model="cardConsent" required type="checkbox" :disabled="busy"> Use the card I save in Stripe for future automatic payments on this membership.</label>
      <div><button type="submit" class="personal-button primary" :disabled="!cardConsent || busy">Continue to Stripe</button><button type="button" class="plan-link" :disabled="busy" @click="toggleCardSetup">Cancel</button></div>
    </form>
  </article>
</template>

<style scoped>
.credit-preference{display:flex;gap:12px;padding:16px;border-top:1px solid var(--border);font-size:14px;line-height:1.5;cursor:pointer}.credit-preference input{width:20px;height:20px;flex-shrink:0;accent-color:var(--brand)}.credit-preference small{display:block;font-size:12px;color:var(--text-muted);margin-top:4px}
.online-plan { padding: 18px 20px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); scroll-margin-top: 100px; }
.online-plan.needs-payment { border-inline-start: 3px solid var(--brand); }
.online-plan header, .online-plan footer { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.online-plan h3 { margin: 0; font-size: 17px; line-height: 1.4; overflow-wrap: anywhere; }
.online-plan p { margin: 0; line-height: 1.55; color: var(--text-muted); font-size: 14px; }
.plan-state { flex-shrink: 0; font-size: 12px; padding: 4px 9px; border-radius: 16px; background: var(--canvas); color: var(--text); }
.plan-state.due { background: var(--warning-bg); color: var(--warning-ink); }
.plan-billing, .online-plan .access-end { margin-top: 10px; }
.plan-billing strong { font-size: 15px; }
.online-plan footer { margin-top: 14px; justify-content: flex-start; align-items: center; flex-wrap: wrap; gap: 4px 16px; }
.plan-link { display: inline-flex; align-items: center; min-height: 40px; color: var(--brand-ink, var(--brand)); background: none; border: 0; padding: 0; font: inherit; font-size: 14px; text-decoration: underline; cursor: pointer; }
.online-plan button:disabled { opacity: .6; cursor: wait; }
.card-setup { display:grid; gap:12px; margin-top:12px; border-top:1px solid var(--border); padding-top:16px; }
.card-setup label { display:flex; align-items:flex-start; gap:8px; font-size:14px; line-height:1.5; }
.card-setup label input { margin-top:4px; accent-color:var(--brand); }
.card-setup > div { display:flex; flex-wrap:wrap; align-items:center; gap:16px; }
.card-setup button:disabled { cursor:default; }
</style>
