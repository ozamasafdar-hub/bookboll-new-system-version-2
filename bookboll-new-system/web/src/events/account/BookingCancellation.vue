<script setup>
import { ref } from 'vue'
import { Clock, X } from 'lucide-vue-next'
import RefundMethodChoice from '../../customer/components/RefundMethodChoice.vue'
import { previewCustomerCancellation, cancelCustomerBooking, requestCustomerCreditReview } from '../../customer/apiBooking.js'
const emit = defineEmits(['updated'])
defineExpose({reviewCancellation})
const cancelling = ref('')
const creditMoney = (minor, currency) => {
  const format = new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' })
  return format.format(Number(minor || 0) / 10 ** format.resolvedOptions().maximumFractionDigits)
}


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
  if (!dialog.value) return
  if (result.error) {
    await reviewCancellation(b)
    cancelError.value = result.error
    return
  }
  dialog.value?.close()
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
  emit("updated")
}


</script>
<template>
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

</template>
<style scoped>
.cancel-dialog { width:min(92vw,29rem); padding:24px; border:1px solid var(--border); border-radius:14px; background:var(--surface); color:var(--text); }
.cancel-dialog::backdrop { background:rgb(15 23 42 / 55%); }.cancel-dialog h2 { margin:0; }.cancel-dialog p { line-height:1.5; }
.cancel-header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;padding-bottom:18px;border-bottom:1px solid var(--border)}.cancel-header h2{font-size:22px;line-height:1.25}.cancel-header p{margin:8px 0 3px;font-weight:600;font-size:14px}.cancel-header small{font-size:12px;color:var(--text-muted)}.cancel-close{display:grid;place-items:center;flex-shrink:0;width:40px;height:40px;border:1px solid var(--border);border-radius:10px;background:var(--canvas);color:var(--text);cursor:pointer}.cancel-deadline{display:flex;align-items:flex-start;gap:8px;font-size:12px;color:var(--text-muted);margin:16px 0}.cancel-deadline svg{flex-shrink:0;margin-top:2px}.cancel-deadline strong{display:block;color:var(--text);font-weight:600}.cancel-deadline small{display:block;margin-top:2px}.cancel-dialog .cancel-warning{background:#fff7e5;color:#874a06;border-radius:8px;font-size:13px;margin:14px 0}.cancel-dialog>footer{border-top:1px solid var(--border);padding-top:16px}.cancel-dialog>a{display:inline-block;font-size:12px;color:var(--brand,#245cf6);margin-top:8px}.cancel-dialog textarea{box-sizing:border-box;resize:vertical}.cancel-dialog>label{font-size:13px}.cancel-dialog>p[role=alert]{padding:12px;border-radius:8px;background:#fff0f0;color:#a51d2d;font-size:13px}
.cancel-dialog dl { padding:12px; background:var(--canvas); border-radius:8px; }.cancel-dialog dl div,.cancel-dialog footer { display:flex; justify-content:space-between; gap:12px; margin:8px 0; }.cancel-dialog dd { margin:0; font-weight:700; white-space:nowrap; }
.cancel-dialog label { display:grid; gap:6px; margin:16px 0; }.cancel-dialog textarea { width:100%; padding:8px; border:1px solid var(--border); border-radius:6px; }.cancel-dialog footer { justify-content:flex-end; margin-top:18px; }.cancel-confirm { background:#b42332; color:white; }
.cancel-warning,.booking-notice { padding:12px; border-inline-start:3px solid #a16207; background:var(--canvas); }


.cancel-dialog .credit-confirm{background:#0f766e;border-color:#0f766e;color:#fff}.cancel-dialog .cancel-confirm:not(.credit-confirm){background:#245cf6;border-color:#245cf6;color:#fff}.cancel-dialog{width:min(660px,calc(100vw - 24px))}
.cancel-dialog{box-sizing:border-box;margin:auto;max-height:calc(100dvh - 24px);overflow:auto;overscroll-behavior:contain}.cancel-dialog footer{flex-wrap:wrap}.cancel-dialog footer button{min-height:44px}.cancel-dialog .refund-consent{display:flex;margin:12px 0}.cancel-dialog .refund-consent input{min-width:18px}
@media(max-width:540px){.cancel-dialog{padding:18px}.cancel-dialog footer button{flex:1 1 100%}.cancel-dialog footer .cancel-confirm{order:-1}}
</style>
