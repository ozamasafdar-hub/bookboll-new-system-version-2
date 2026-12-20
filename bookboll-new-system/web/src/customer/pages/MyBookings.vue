<script setup>
import { useBookingRewards } from '../providerRewards.js'
const rewardLabel = useBookingRewards()
import ServiceTerms from '../components/ServiceTerms.vue'
import { formatServiceMoney } from '../../lib/customerTerms.js'
import RefundMethodChoice from '../components/RefundMethodChoice.vue'
import { ref, onMounted, watch, computed } from 'vue'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { getCustomerToken } from '../../lib/api.js'
import { loadCustomerBookings, previewCustomerCancellation, cancelCustomerBooking, requestCustomerCreditReview } from '../../customer/apiBooking.js'
import { CalendarCheck, Search, Clock, MapPin, CheckCircle2, XCircle, CircleDashed, X } from 'lucide-vue-next'
import { useSeo } from '../../lib/seo.js'
import { fmt12 } from '../../lib/slots.js'
import PersonalPage from '../components/PersonalPage.vue'
import { bookingBucket, selectPersonalBookings } from '../../lib/personalBookings.js'
useSeo({ title: 'My bookings', noindex: true, path: '/my-bookings' })

const bookings = ref([])
const loading = ref(true)
const loadError = ref('')
const cancelling = ref('')
const view = ref('upcoming')
const search = ref('')
const creditMoney = (minor, currency) => {
  const format = new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' })
  return format.format(Number(minor || 0) / 10 ** format.resolvedOptions().maximumFractionDigits)
}
const signedIn = computed(() => isCustomer.value && !!getCustomerToken())

function canCancel(b) {
  return !!b?.canCancel
}

const dialog = ref(null)
const selected = ref(null)
const estimate = ref(null)
const reason = ref('')
const cancelError = ref('')
const notice = ref('')
const walletNotice = ref(false)
const refundMethod=ref('bookboll_credit'), refundAgreed=ref(true)
const creditReviewSent=ref(false), creditReviewBusy=ref(false)
async function requestCreditReview() {
  creditReviewBusy.value=true
  try { const result=await requestCustomerCreditReview(selected.value.id); if(result.error) cancelError.value=result.error; else creditReviewSent.value=true }
  finally { creditReviewBusy.value=false }
}

async function reviewCancellation(b) {
  selected.value = b
  reason.value = ''
  refundMethod.value='bookboll_credit'; refundAgreed.value=true
  creditReviewSent.value=false
  estimate.value = null
  cancelError.value = ''
  if (!dialog.value.open) dialog.value.showModal()
  const result = await previewCustomerCancellation(b.id)
  if (selected.value?.id !== b.id) return
  if (result.error) cancelError.value = result.error
  else estimate.value = result
}

function refundMoney(amount) {
  const currency = estimate.value.currency
  if (!/^[A-Z]{3}$/.test(currency)) return amount === 0 ? '0' : 'Amount unavailable'
  return new Intl.NumberFormat(undefined, { style:'currency', currency, currencyDisplay:'code' }).format(amount)
}

async function confirmCancellation() {
  if (!estimate.value || cancelling.value || (refundMethod.value==='bookboll_credit'&&!refundAgreed.value)) return
  const b = selected.value
  cancelling.value = b.id
  const result = await cancelCustomerBooking(b.id, reason.value.trim(), estimate.value.fingerprint, refundMethod.value, refundAgreed.value)
  cancelling.value = ''
  if (result.error) {
    await reviewCancellation(b)
    cancelError.value = result.error
    return
  }
  dialog.value.close()
  walletNotice.value = result.cancellation.state === 'credited' && !!result.cancellation.credit_refund?.customer_choice
  notice.value = result.cancellation.early === false ? 'Booking cancelled. The refund deadline had passed, so no refund is due.'
    : walletNotice.value ? 'Booking cancelled. Choose where to receive your refund in My wallet.'
    : result.cancellation.state === 'credited' ? `Booking cancelled. ${creditMoney(result.cancellation.credit_issued.amount_minor, result.cancellation.credit_issued.currency)} was credited to My Wallet.`
    : result.cancellation.state === 'refunded' ? 'Booking cancelled. Your refund has been issued to the original payment method.'
    : result.cancellation.state === 'review' ? 'Booking cancelled. Your payment needs review. Contact Bookboll with your booking reference.'
    : result.cancellation.state === 'none' ? 'Booking cancelled. No online refund is due.'
    : 'Booking cancelled. Your online refund is being processed.'
  if (Number(result.cancellation.booking_credit_refund_amount) > 0) {
    const creditNotice = result.cancellation.booking_credit_refund_state === 'returned'
      ? 'The exact credit has been returned to your wallet.'
      : 'Your credit refund is pending in your wallet. It becomes spendable once its backing funds are recovered.'
    notice.value = Number(result.cancellation.refund_amount) > 0
      ? `${notice.value} ${creditNotice}`
      : `Booking cancelled. ${creditNotice}`
  }
  await load()
}

async function load() {
  if (!signedIn.value) { loading.value = false; bookings.value = []; loadError.value = ''; return }
  loading.value = true
  loadError.value = ''
  const res = await loadCustomerBookings()
  bookings.value = res.bookings || []
  loadError.value = res.error || ''
  view.value = bookings.value.some(b => bookingBucket(b, today) === 'upcoming') ? 'upcoming' : bookings.value.some(b => bookingBucket(b, today) === 'past') ? 'past' : 'cancelled'
  loading.value = false
}
onMounted(load)
// Separate sources so the callback compares by value: replacing customer.value
// with an equivalent object must not trigger a refetch.
watch([() => customer.value?.id, signedIn], load)

function fmtDate(d) { return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) : '' }
function fmtTime(t) { return fmt12(t) }
const now = new Date()
const today = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}`
const groups = computed(() => ['upcoming','past','cancelled'].map(key => ({ key, label: {upcoming:'Upcoming',past:'Past',cancelled:'Cancelled'}[key], count: bookings.value.filter(b => bookingBucket(b,today) === key).length })))
const shown = computed(() => selectPersonalBookings(bookings.value, view.value, search.value, today))
function datePart(d, part) { return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-US', part === 'month' ? {month:'short'} : {day:'numeric'}) : '—' }
const payLabel = { paid: 'Paid in full', pending: 'Payment pending', partial: 'Deposit paid', skipped: 'Payment skipped', refunded: 'Refunded', cancelled: 'Cancelled' }
const statusLabel = { confirmed: 'Confirmed', pending: 'Pending confirmation', completed: 'Completed', cancelled: 'Cancelled', canceled: 'Cancelled' }
function statusIcon(b) { return ['cancelled','canceled'].includes(b.booking_status) ? XCircle : b.booking_status === 'pending' ? CircleDashed : CheckCircle2 }
</script>

<template>
  <PersonalPage title="My bookings" description="Your upcoming visits, booking details and past reservations.">
    <template #actions><router-link to="/facilities" class="personal-button primary">Find a venue</router-link></template>
    <p v-if="notice" class="booking-notice" role="status">{{ notice }} <RouterLink v-if="walletNotice" to="/my-credit-wallet">Open my wallet</RouterLink></p>
    <dialog ref="dialog" class="cancel-dialog" aria-labelledby="cancel-heading" @cancel="cancelling && $event.preventDefault()" @close="selected = null">
      <header class="cancel-header"><div><h2 id="cancel-heading">{{ estimate?.state && estimate.state !== 'preview' ? 'Cancellation details' : 'Cancel booking?' }}</h2><p v-if="selected">{{ selected.listingName }}</p><small v-if="selected" data-no-translate>{{ selected.bookingRef }}</small></div><button type="button" class="cancel-close" aria-label="Close cancellation" :disabled="!!cancelling" @click="dialog.close()"><X :size="20"/></button></header>
      <p v-if="!estimate && !cancelError" role="status">Checking the refund for this booking…</p>
      <template v-if="estimate">
        <p v-if="estimate.preview_fallback" class="booking-notice">Preview only · The 48-hour rule was added later because the original deadline was unavailable.</p>
        <p v-if="estimate.cutoff" class="cancel-deadline"><Clock :size="15"/><span>Refund deadline <strong>{{ new Date(estimate.cutoff).toLocaleString(undefined, {dateStyle:'medium', timeStyle:'short', timeZone:estimate.timezone}) }}</strong><small>{{ estimate.timezone }}</small></span></p>
        <p v-if="estimate.early === false" class="cancel-warning">{{ estimate.state === 'preview' ? 'The refund deadline has passed. You can still cancel without a refund.' : 'You cancelled after the refund deadline. No refund was due.' }}</p>
        <p v-if="estimate.deposit_paid" class="cancel-warning">Your online deposit<span v-if="Number(estimate.deposit_amount) > 0"> of {{ refundMoney(estimate.deposit_amount) }}</span> is non-refundable when you cancel.</p>
        <p v-if="estimate.review || estimate.state === 'review'">A payment needs review. Contact Bookboll with the booking reference above.</p>
        <p v-if="estimate.state==='preview' && estimate.credit_refund?.customer_choice && estimate.credit_refund.available"><strong>{{ refundMoney(estimate.refund_amount) }} online refund</strong> · After cancellation, choose Bookboll credit or your original card in My wallet.</p>
        <RefundMethodChoice v-else-if="estimate.state==='preview'&&Number(estimate.refund_amount)>0&&!estimate.review" v-model="refundMethod" v-model:agreed="refundAgreed" :credit="estimate.credit_refund" :amount="refundMoney(estimate.refund_amount)" :busy="!!cancelling"/>
        <dl v-else><div><dt>{{estimate.state==='credited' && !estimate.credit_refund?.customer_choice?'Refunded as Bookboll credit':'Online refund'}}</dt><dd>{{refundMoney(estimate.refund_amount)}}</dd></div></dl>
        <div v-if="estimate.state==='preview'&&estimate.credit_refund?.review_required" class="booking-notice"><p v-if="creditReviewSent" role="status">Sent to Bookboll for review. Your booking and payment are unchanged.</p><button v-else type="button" class="personal-button primary" :disabled="creditReviewBusy||!!cancelling" @click="requestCreditReview">{{creditReviewBusy?'Sending…':'Request credit refund review'}}</button></div>
        <p v-if="estimate.state==='credited' && estimate.credit_refund?.customer_choice"><RouterLink to="/my-credit-wallet" @click="dialog.close()">View refund in My wallet</RouterLink></p>
        <p v-else-if="estimate.state==='credited'">{{creditMoney(estimate.credit_issued.amount_minor, estimate.credit_issued.currency)}} was credited to your Bookboll wallet.</p>
        <p v-if="Number(estimate.booking_credit_refund_amount) > 0"><strong>{{creditMoney(estimate.booking_credit_refund_minor, estimate.booking_credit_currency)}} Bookboll credit</strong> · {{ estimate.state === 'preview' ? 'Returns to My Wallet after cancellation. It may be pending at first.' : estimate.booking_credit_refund_state === 'returned' ? 'Returned to My Wallet.' : 'Return to My Wallet pending.' }}</p>
        <p v-if="estimate.state === 'refunded' && Number(estimate.refund_amount) > 0">Your refund was issued to the original payment method.</p>
        <p v-if="['queued','processing'].includes(estimate.state)">Your refund is being processed.</p>
        <RouterLink :to="{ path: '/terms', query: $route.query, hash: '#refunds' }" target="_blank" rel="noopener">Read the cancellation terms</RouterLink>
        <label v-if="estimate.state === 'preview'">Reason (optional)<textarea v-model="reason" maxlength="255" rows="2" /></label>
      </template>
      <p v-if="cancelError" role="alert">{{ cancelError }}</p>
      <footer><button type="button" class="personal-button" :disabled="!!cancelling" @click="dialog.close()">{{ estimate?.state === 'preview' ? 'Keep booking' : 'Close' }}</button><button v-if="estimate?.state === 'preview'" class="personal-button cancel-confirm" :class="{'credit-confirm':refundMethod==='bookboll_credit'}" :disabled="!!cancelling||(refundMethod==='bookboll_credit'&&!refundAgreed)" @click="confirmCancellation">{{ cancelling ? 'Cancelling…' : estimate.credit_refund?.customer_choice?'Confirm cancellation':Number(estimate.refund_amount)>0?'Cancel & receive credit':'Confirm cancellation' }}</button></footer>
    </dialog>
    <div v-if="!signedIn" class="personal-empty"><CalendarCheck :size="32" /><h2>Your bookings belong here</h2><p>Sign in to view and manage your reservations.</p><router-link to="/account" class="personal-button primary">Sign in</router-link></div>
    <div v-else-if="loading" class="personal-empty" role="status">Loading your bookings…</div>
    <div v-else-if="loadError" class="personal-empty" role="alert"><h2>Couldn't load bookings</h2><p>{{ loadError }}</p><button class="personal-button" @click="load">Try again</button></div>
    <template v-else>
      <div class="personal-tools">
        <div class="personal-tabs" aria-label="Booking period"><button v-for="group in groups" :key="group.key" :aria-pressed="view === group.key" @click="view = group.key">{{ group.label }}<span>{{ group.count }}</span></button></div>
        <label class="personal-search"><Search :size="18" /><input v-model="search" aria-label="Search your bookings" placeholder="Search venue, listing or reference" /></label>
      </div>
      <div v-if="!shown.length" class="personal-empty"><CalendarCheck :size="36" /><h2>{{ search ? 'No matching bookings' : !bookings.length ? 'Plan your next visit' : `No ${view} bookings` }}</h2><p>{{ search ? 'Try a different name or booking reference.' : 'Choose a venue and a time that works for you. Your reservations will appear here.' }}</p><button v-if="search" class="personal-button" @click="search = ''">Clear search</button><router-link v-else to="/facilities" class="personal-button primary">Explore venues</router-link></div>
      <div v-else class="booking-list" aria-live="polite">
        <article v-for="b in shown" :key="b.id" class="booking-row">
          <div class="booking-date" aria-hidden="true"><span>{{ datePart(b.booking_date, 'month') }}</span><strong>{{ datePart(b.booking_date, 'day') }}</strong></div>
          <div class="booking-info"><div class="booking-heading"><h2>{{ b.listingName }}</h2><span class="booking-status" :class="b.booking_status"><component :is="statusIcon(b)" :size="14" />{{ statusLabel[b.booking_status] || b.booking_status }}</span></div><p v-if="b.locationName"><MapPin :size="14" /><span>{{ b.locationName }}</span></p><p><Clock :size="14" /><span>{{ fmtDate(b.booking_date) }}{{ b.booking_date ? `, ${b.booking_date.slice(0,4)}` : '' }} · {{ fmtTime(b.start_time) }}<template v-if="b.end_time">–{{ fmtTime(b.end_time) }}</template></span></p><small>Reference <span data-no-translate>{{ b.bookingRef }}</span></small>
            <ServiceTerms v-if="canCancel(b)" :text="b.cancellationTerms" />
            <p v-if="rewardLabel(b.id)"><router-link to="/my-wallet/rewards">{{ rewardLabel(b.id) }} →</router-link></p>
          </div>
          <div class="booking-payment"><strong>{{ formatServiceMoney(b.total, b.currency) }}</strong><span :class="'payment-' + b.payment_status">{{ payLabel[b.payment_status] || b.payment_status }}</span><small v-if="b.payment_status === 'partial' && !['cancelled', 'canceled', 'refunded'].includes(b.booking_status)">{{ b.due != null ? `${formatServiceMoney(b.due, b.currency)} due on arrival` : 'Balance due on arrival' }}</small><button v-if="canCancel(b)" :disabled="cancelling === b.id" @click="reviewCancellation(b)"><X :size="14" />{{ cancelling === b.id ? 'Cancelling…' : 'Cancel booking' }}</button><button v-else-if="b.customerCancellation" @click="reviewCancellation(b)">Cancellation details</button></div>
        </article>
      </div>
    </template>
  </PersonalPage>
</template>
<style scoped>
.cancel-dialog { width:min(92vw,29rem); padding:24px; border:1px solid var(--border); border-radius:14px; background:var(--surface); color:var(--text); }
.cancel-dialog::backdrop { background:rgb(15 23 42 / 55%); }.cancel-dialog h2 { margin:0; }.cancel-dialog p { line-height:1.5; }
.cancel-header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;padding-bottom:18px;border-bottom:1px solid var(--border)}.cancel-header h2{font-size:22px;line-height:1.25}.cancel-header p{margin:8px 0 3px;font-weight:600;font-size:14px}.cancel-header small{font-size:12px;color:var(--text-muted)}.cancel-close{display:grid;place-items:center;flex-shrink:0;width:40px;height:40px;border:1px solid var(--border);border-radius:10px;background:var(--canvas);color:var(--text);cursor:pointer}.cancel-deadline{display:flex;align-items:flex-start;gap:8px;font-size:12px;color:var(--text-muted);margin:16px 0}.cancel-deadline svg{flex-shrink:0;margin-top:2px}.cancel-deadline strong{display:block;color:var(--text);font-weight:600}.cancel-deadline small{display:block;margin-top:2px}.cancel-dialog .cancel-warning{background:#fff7e5;color:#874a06;border-radius:8px;font-size:13px;margin:14px 0}.cancel-dialog>footer{border-top:1px solid var(--border);padding-top:16px}.cancel-dialog>a{display:inline-block;font-size:12px;color:var(--brand,#245cf6);margin-top:8px}.cancel-dialog textarea{box-sizing:border-box;resize:vertical}.cancel-dialog>label{font-size:13px}.cancel-dialog>p[role=alert]{padding:12px;border-radius:8px;background:#fff0f0;color:#a51d2d;font-size:13px}
.cancel-dialog dl { padding:12px; background:var(--canvas); border-radius:8px; }.cancel-dialog dl div,.cancel-dialog footer { display:flex; justify-content:space-between; gap:12px; margin:8px 0; }.cancel-dialog dd { margin:0; font-weight:700; white-space:nowrap; }
.cancel-dialog label { display:grid; gap:6px; margin:16px 0; }.cancel-dialog textarea { width:100%; padding:8px; border:1px solid var(--border); border-radius:6px; }.cancel-dialog footer { justify-content:flex-end; margin-top:18px; }.cancel-confirm { background:#b42332; color:white; }
.cancel-warning,.booking-notice { padding:12px; border-inline-start:3px solid #a16207; background:var(--canvas); }

.booking-list { border: 1px solid var(--border); border-radius: 14px; overflow: hidden; background: var(--surface); }
.booking-row { display: grid; grid-template-columns: 64px minmax(0, 1fr) 180px; gap: 22px; padding: 24px; align-items: start; }
.booking-row + .booking-row { border-top: 1px solid var(--border); }.booking-date { text-align: center; border-radius: 10px; background: var(--canvas); padding: 10px 4px; color: var(--brand-ink, var(--brand)); }.booking-date span { display: block; font-size: 12px; font-weight: 600; }.booking-date strong { font-size: 27px; line-height: 1.2; }
.booking-heading { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; }.booking-heading h2 { margin: 0; font-size: 16px; line-height: 1.45; font-weight: 700; }.booking-status { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: var(--text-muted); }.booking-status.confirmed, .booking-status.completed { color: var(--success-ink, #16835a); }.booking-status.pending { color: var(--warning-ink, #986004); }.booking-status.cancelled, .booking-status.canceled { color: var(--danger-ink, #b91c1c); }
.booking-info p { display: flex; gap: 6px; align-items: flex-start; color: var(--text-muted); font-size: 13px; margin: 8px 0; }.booking-info p svg { flex: 0 0 14px; margin-top: 2px; }.booking-info p span { min-width: 0; }.booking-info small { font-size: 12px; color: var(--text-muted); }.booking-info small span { font-weight: 600; }.booking-payment { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; text-align: right; }.booking-payment strong { font-size: 18px; }.booking-payment > span, .booking-payment small { font-size: 12px; color: var(--text-muted); }.booking-payment .payment-paid, .booking-payment .payment-partial { color: var(--success-ink, #16835a); }.booking-payment button { min-height: 44px; display: inline-flex; align-items: center; gap: 5px; border: 0; background: transparent; color: var(--danger-ink, #b91c1c); padding: 8px 0; cursor: pointer; font-size: 13px; }
@media(max-width:760px) { .booking-row { grid-template-columns: 48px minmax(0, 1fr); gap: 12px; padding: 18px 14px; }.booking-date strong { font-size: 23px; }.booking-payment { grid-column: 2; align-items: flex-start; text-align: left; }.booking-heading { gap: 6px; }.booking-heading h2 { font-size: 15px; } }
.cancel-dialog .credit-confirm{background:#0f766e;border-color:#0f766e;color:#fff}.cancel-dialog .cancel-confirm:not(.credit-confirm){background:#245cf6;border-color:#245cf6;color:#fff}.cancel-dialog{width:min(660px,calc(100vw - 24px))}
.cancel-dialog{box-sizing:border-box;margin:auto;max-height:calc(100dvh - 24px);overflow:auto;overscroll-behavior:contain}.cancel-dialog footer{flex-wrap:wrap}.cancel-dialog footer button{min-height:44px}.cancel-dialog .refund-consent{display:flex;margin:12px 0}.cancel-dialog .refund-consent input{min-width:18px}
@media(max-width:540px){.cancel-dialog{padding:18px}.cancel-dialog footer button{flex:1 1 100%}.cancel-dialog footer .cancel-confirm{order:-1}}
</style>
