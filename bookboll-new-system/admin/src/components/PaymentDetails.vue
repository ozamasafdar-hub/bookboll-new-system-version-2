<script setup>
import PaymentTax from './PaymentTax.vue'
import SaleContributions from '../components/SaleContributions.vue'
const currencyFactor=c=>10**new Intl.NumberFormat(undefined,{style:"currency",currency:c||"AUD"}).resolvedOptions().maximumFractionDigits
import RefundMethodChoice from './RefundMethodChoice.vue'
import RefundTimeline from './RefundTimeline.vue'
import RefundAttribution from './RefundAttribution.vue'
import PaymentCostBreakdown from './PaymentCostBreakdown.vue'
import PromotionBreakdown from './PromotionBreakdown.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { X, ArrowLeft, ArrowUpRight, Link2, ReceiptText, RotateCcw, RefreshCw, ChevronRight } from 'lucide-vue-next'
import { fetchPaymentDetails, previewPaymentRefund, requestPaymentRefund, requestRefundReview, refreshPaymentRefund, previewCheckoutCollection, collectCheckoutPayment } from '../lib/payments.js'
import TransactionCustomer from './TransactionCustomer.vue'
import ReceiptDocumentActions from './ReceiptDocumentActions.vue'
import RecordLinks from './RecordLinks.vue'
import ProviderPaymentSummary from './ProviderPaymentSummary.vue'
import StripeProcessingCost from './StripeProcessingCost.vue'
import CheckoutPaymentBreakdown from './CheckoutPaymentBreakdown.vue'
import RefundBreakdown from './RefundBreakdown.vue'
import EventReceiptBreakdown from './EventReceiptBreakdown.vue'
import PaymentReviewPanel from './PaymentReviewPanel.vue'
import { paymentCreationTime, money, shortPaymentRef, salesOrigins, paymentTitle, paymentPurpose, memberLocation, channelOptions, methodOptions, statusOptions, labelFor } from '../lib/paymentReport.js'
import { safeStripeUrl, stripeInvoiceUrl, isStripeOnlinePayment } from '../lib/stripeInvoice.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import '../pages/payment-details.css'

const props = defineProps({canViewMembers:Boolean, payment:{type:Object,required:true}, startRefund:Boolean, canRefund:Boolean, canCollectPayment:{type:Function, default:()=>false} })
const emit = defineEmits(['close','booking','changed'])
const active = ref(props.payment), data = ref(null), loading = ref(false), error = ref('')
const refundOpen = ref(false), refundPreview = ref(null), refundBusy = ref(false), refundError = ref(''), reason = ref('requested_by_customer')
const requestedFor = ref('provider'), refundMethod=ref('bookboll_credit'), customerAgreed=ref(true)
const feePayer = ref('')
const customAmount = ref('')
const amountMinor = computed(() => {
  const { factor, remaining_minor } = refundPreview.value || {}
  const value = customAmount.value.trim().replace(',', '.')
  if (!factor || !/^\d+(?:\.\d+)?$/.test(value)) return null
  const [units, decimals = ''] = value.split('.')
  const places = Math.log10(factor)
  if (decimals.length > places) return null
  const minor = Number(units) * factor + Number(decimals.padEnd(places, '0'))
  return minor > 0 && minor <= remaining_minor ? minor : null
})
const amountChanged = computed(() => refundPreview.value?.custom_allowed && amountMinor.value !== refundPreview.value.amount_minor)
const chooseFees = computed(() => !!refundPreview.value?.fee_options?.provider)
const funding = computed(() => refundPreview.value?.fee_options?.[feePayer.value] || refundPreview.value?.credit_refund)
const refundReviewReason=ref(''), refundReviewSent=ref(false)
const refundBookingId=ref(''), cancelRefundBookings=ref([])
const refundableBookings=computed(()=>(refundPreview.value?.bookings||[]).filter(b=>refundPreview.value?.selected_booking_ids?.includes(b.id)))
const history = ref([])
const reviewBusy = ref(false)
const collection = ref(null), collectionBusy = ref(false), collectionError = ref(''), collectionMethod = ref('cash')
let request = 0
const current = computed(() => data.value?.payment || active.value)
const providerPayment = computed(()=>data.value?.provider_payment)
const eventPayment = computed(() => data.value?.event_payment)
const checkout = computed(() => providerPayment.value || eventPayment.value ? null : data.value?.checkout_payment)
const display = computed(() => eventPayment.value ? {...current.value,amount:eventPayment.value.online_amount,title:'Event spot payment'} : providerPayment.value || checkout.value || current.value)
const collectingDirect = computed(() => providerPayment.value && providerPayment.value.method !== 'online' && !providerPayment.value.is_adjustment && providerPayment.value.pending_amount > 0)
const checkoutConnections = computed(() => data.value?.checkout_payments || [])
const mayCollectCheckout = computed(() => !data.value?.collection_restriction && data.value?.checkout_payment?.kind === 'remaining' && data.value.checkout_payment.bookings.flatMap(b => b.allocations).some(props.canCollectPayment))
const collectionPanel=ref(null)
const canRecord=computed(()=>!loading.value&&!error.value&&!data.value?.collection_restriction&&(mayCollectCheckout.value||(!checkout.value&&props.canCollectPayment(current.value))))
async function recordPayment(){if(mayCollectCheckout.value){await reviewCollection();await nextTick();collectionPanel.value?.scrollIntoView({behavior:'smooth',block:'start'})}else emit('booking',current.value,true)}
const status = row => row.status === 'partially_paid' ? 'Partly collected' : row.status === 'partially_refunded' ? 'Partly refunded' : row.status === 'mixed' ? 'Mixed statuses' : labelFor(statusOptions,row.status)
const connected = computed(() => providerPayment.value ? [] : data.value?.connected_transactions || [])
const refund = computed(() => data.value?.refund)
const sourceId = computed(() => data.value?.refund_source_payment_id || active.value.source_payment_id || active.value.id)
const mayRefund = computed(() => props.canRefund && data.value?.can_request_refund)
const refundText = computed(() => refund.value?.decision_state==='awaiting_decision' ? 'Awaiting customer choice'
  : refund.value?.decision_state==='card_requested' ? 'Card refund requested'
  : refund.value?.decision_state==='card_processing' ? 'Returning to card'
  : refund.value?.decision_state==='card_returned' ? 'Returned to card'
  : refund.value?.decision_state==='card_and_credit' ? 'Card and Bookboll credit'
  : refund.value?.decision_state==='card_failed' ? 'Card refund failed'
  : refund.value?.decision_state==='needs_review' ? 'Check card refund'
  : refund.value?.delivery_method==='bookboll_credit' ? 'Refunded as Bookboll credit' : ({succeeded:'Refunded',pending:'Refund pending',requires_action:'Refund needs attention',failed:'Refund failed',canceled:'Refund canceled',submitting:'Submitting refund',unknown:'Check refund status'}[refund.value?.status] || 'Refund'))
const receiptUrl = computed(() => refund.value?.delivery_method==='bookboll_credit' ? null : safeStripeUrl(refund.value?.receipt_url) || stripeInvoiceUrl(current.value))
const category = p => p.row_kind === 'receipt' ? paymentPurpose(p) + ' · Original payment' : paymentTitle(p)
const member = computed(() => memberLocation(current.value))
const bookingCount = computed(() => display.value.booking_count || (current.value.booking_id ? 1 : 0))
const bookingRows = computed(() => {
  const items = display.value.bookings
  if (items?.length) return items.map(item => item.allocations.find(row => row.can_view_booking) || item.allocations[0]).filter(Boolean)
  return current.value.booking_id ? [current.value] : []
})
const contacts = computed(() => data.value?.booking_contacts?.length ? data.value.booking_contacts : [data.value?.records].filter(Boolean))
const paymentDate = computed(() => {
  const value = display.value.payment_date
  if (!value) return 'Date not recorded'
  const date = new Date(value.length === 10 ? value + 'T12:00:00' : value)
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString('en', { day:'numeric', month:'short', year:'numeric' })
})
const facts = computed(() => [
  ...(display.value.status === 'partially_refunded' ? [
    ['Paid after refund', money(display.value.collected_amount ?? display.value.paid_amount, display.value.currency)],
    ['Refunded to customer', money(display.value.refunded_amount, display.value.currency)],
  ] : []),
  ...(!contacts.value.some(contact => contact.name) ? [['Customer', display.value.customer_name || current.value.customer_name || 'Not recorded']] : []),
  ['Payment method', display.value.method === 'mixed' ? 'Multiple methods' : labelFor(methodOptions, display.value.method || current.value.method)],
  ['Venue', display.value.venue_name || current.value.venue_name || 'Not recorded'],
  ['Payment for', paymentPurpose(display.value.source ? display.value : current.value)],
  ['Payment origin', display.value.sales_origin && display.value.sales_origin!=='mixed' ? labelFor(salesOrigins,display.value.sales_origin) : display.value.channel === 'mixed' ? 'Multiple sources' : labelFor(channelOptions, display.value.channel || current.value.channel)],
])
async function load(row = active.value, original = false, keepHistory = false) {
  const id = ++request
  active.value = row; if (!keepHistory) data.value = null; error.value = ''; loading.value = true
  refundOpen.value = false; refundPreview.value = null; refundError.value = ''
  collection.value = null; collectionError.value = ''
  try {
    const paymentId = row.providerSharePaymentId || row.source_payment_id || row.id
    const response = await fetchPaymentDetails(paymentId, original || row.original ? undefined : row.id, row.providerShare)
    if (id !== request) return
    if (!response.success) throw new Error(response.message || 'Payment details could not be loaded.')
    data.value = response.data
    active.value = {...response.data.payment, providerShare:response.data.provider_share_view, providerSharePaymentId:response.data.provider_share_view ? paymentId : undefined}
  } catch(e) { if (id === request) error.value = e.message }
  finally { if (id === request) loading.value = false }
}
async function inspect(row) { history.value.push(active.value); await load(row) }
async function back() { await load(history.value.pop()) }
async function openRefund() {
  if (!mayRefund.value) return
  feePayer.value = ''
  refundOpen.value = true; refundError.value = ''; refundPreview.value = null; requestedFor.value = ''; refundMethod.value='bookboll_credit'; customerAgreed.value=true
  refundBookingId.value=''; cancelRefundBookings.value=[]
  if (data.value.refund_disabled_reason) return
  await loadRefundSelection()
}
async function loadRefundSelection(custom = false) {
  const amount = custom === true ? amountMinor.value : null
  if (custom === true && (!amount || refundBusy.value)) return
  cancelRefundBookings.value=[]; customerAgreed.value=true; refundError.value=''
  refundBusy.value = true
  try {
    const response = await previewPaymentRefund(sourceId.value,refundBookingId.value,amount)
    if (!response.success) throw new Error(response.message)
    feePayer.value = ''
    refundPreview.value = response.data
    customAmount.value = response.data.custom_allowed
      ? (response.data.amount_minor / response.data.factor).toFixed(Math.log10(response.data.factor)) : ''
    if(response.data.provider_authority)requestedFor.value='provider'
  } catch(e) { refundError.value = e.message; refundPreview.value = null }
  finally { refundBusy.value = false }
}
async function confirmRefund() {
  if (amountChanged.value || !mayRefund.value || !refundPreview.value?.eligible || refundBusy.value || !requestedFor.value || (chooseFees.value && !feePayer.value) || (refundMethod.value==='bookboll_credit'&&(!customerAgreed.value||!funding.value?.available))) return
  refundBusy.value = true; refundError.value = ''
  try {
    const response = await requestPaymentRefund(sourceId.value, {...(refundPreview.value.partial_minor ? {partial_minor:refundPreview.value.partial_minor} : {}),fingerprint:refundPreview.value.fingerprint, reason:reason.value,requested_for:requestedFor.value,fee_payer:chooseFees.value?feePayer.value:null,delivery_method:refundMethod.value,customer_agreed:customerAgreed.value,booking_id:refundBookingId.value||null,cancel_booking_ids:cancelRefundBookings.value})
    if (!response.success) throw new Error(response.message)
    await load(); emit('changed')
  } catch(e) { refundError.value = e.message; refundPreview.value = null }
  finally { refundBusy.value = false }
}
async function refreshRefund() {
  refundBusy.value = true; refundError.value = ''
  try {
    const response = await refreshPaymentRefund(sourceId.value)
    if (!response.success) throw new Error(response.message)
    await load(); emit('changed')
  } catch(e) { refundError.value = e.message }
  finally { refundBusy.value = false }
}
async function sendRefundReview(){
  if(refundBusy.value||refundReviewReason.value.trim().length<10)return
  refundBusy.value=true
  try{const r=await requestRefundReview(sourceId.value,{reason:refundReviewReason.value.trim()});if(!r.success)throw Error(r.message);refundReviewSent.value=true}
  catch(e){refundError.value=e.message}finally{refundBusy.value=false}
}
async function reviewCollection() {
  collectionBusy.value = true; collectionError.value = ''
  try {
    const response = await previewCheckoutCollection(current.value.source_payment_id || current.value.id,current.value.id)
    if (!response.success) throw new Error(response.message)
    collection.value = response.data
  } catch(e) { collectionError.value = e.message }
  finally { collectionBusy.value = false }
}
async function confirmCollection() {
  if (!collection.value || collectionBusy.value) return
  collectionBusy.value = true; collectionError.value = ''
  try {
    const response = await collectCheckoutPayment(current.value.source_payment_id || current.value.id, {row_id:current.value.id, fingerprint:collection.value.fingerprint, method:collectionMethod.value})
    if (!response.success) throw new Error(response.message)
    await load(); emit('changed')
  } catch(e) { collectionError.value = e.message; collection.value = null }
  finally { collectionBusy.value = false }
}
async function reviewSaved() { await load(current.value,true); emit('changed') }
function close() { if(refundOpen.value){if(!refundBusy.value)refundOpen.value=false;return} if (!refundBusy.value && !collectionBusy.value && !reviewBusy.value) emit('close') }
onMounted(async () => { await load(); if (props.startRefund) await openRefund() })
onBeforeUnmount(() => { request++ })
</script>

<template>
  <Teleport to="body"><div class="pay-overlay" @click.self="close">
    <section v-dialog-focus="close" class="pay-detail pay-detail-expanded" role="dialog" aria-modal="true" aria-labelledby="payment-detail-title" :aria-busy="loading">
      <header class="pay-detail-header"><div><button v-if="history.length" class="pay-link pay-back" :disabled="refundBusy || collectionBusy || reviewBusy" @click="back"><ArrowLeft :size="14" /> Back to payment</button><h2 id="payment-detail-title"><ReceiptText :size="22" aria-hidden="true"/> Payment details <span v-if="bookingCount&&!loading" class="pay-booking-count">{{bookingCount}} {{bookingCount===1?'booking':'bookings'}}</span></h2><small v-if="display.display_reference&&!loading" class="pay-short-reference">{{display.display_reference}}</small></div><button class="pay-icon" :disabled="refundBusy || collectionBusy || reviewBusy" aria-label="Close payment details" @click="close"><X :size="20" /></button></header>
      <div class="pay-detail-body">
        <section v-if="data?.booking_credit" class="pay-detail-section">
          <h3>Paid with booking credit</h3>
          <p><strong>{{ money(data.booking_credit.amount_minor / currencyFactor(data.booking_credit.currency), data.booking_credit.currency) }}</strong> of this booking paid with customer credit.</p>
          <p>This transfers existing funded credit. No new Stripe payment or gateway fee is created for this portion.</p>
          <p v-for="use in data.booking_credit.uses" :key="use.id">{{ money(use.amount_minor / currencyFactor(use.currency),use.currency) }} · {{ use.state==='refund_pending'?'Refund awaiting recovered funds':use.state.replaceAll('_',' ') }}</p>
          <RouterLink v-if="data.booking_credit.customer_wallet_id" :to="{path:'/customer-wallets',query:{customer:data.booking_credit.customer_wallet_id}}" @click="emit('close')">Open customer wallet ↗</RouterLink>
        </section>
        <section v-if="!loading && !error" class="pay-overview" aria-label="Payment overview"><div class="pay-detail-hero"><div><span>{{collectingDirect?'Amount to collect':providerPayment?(data.perspective==='platform'?'Provider net earnings':'Your net earnings'):checkout?checkout.title:category(current)}}</span><strong>{{providerPayment&&display.net_amount==null?'Needs review':money(collectingDirect?display.pending_amount:providerPayment?display.net_amount:display.amount,display.currency)}}</strong><p v-if="providerPayment">{{paymentTitle(data.provider_share_view ? current : display)}}</p><small v-if="checkout?.status === 'partially_paid'">{{ money(checkout.paid_amount,checkout.currency) }} collected · {{ money(checkout.pending_amount,checkout.currency) }} pending</small></div><div class="pay-detail-state"><span class="pay-status" :class="'pay-status-' + display.status">{{ status(display) }}</span><small v-if="paymentCreationTime(display.created_at)">Created <time :datetime="display.created_at">{{paymentCreationTime(display.created_at)}}</time></small><small v-else>Creation time unavailable</small><small v-if="display.payment_date && display.payment_date !== display.created_at?.slice(0,10)">Payment date · {{paymentDate}}</small></div></div><dl class="pay-overview-facts"><div v-for="[label,value] in facts" :key="label"><dt>{{label}}</dt><dd>{{value}}</dd></div>
          <div v-if="bookingRows.length" class="pay-booking-references"><dt>{{bookingRows.length === 1 ? 'Booking reference' : 'Booking references'}}</dt>
            <dd v-for="row in bookingRows" :key="row.booking_id">
              <button v-if="row.can_view_booking" type="button" class="btn primary" :disabled="collectionBusy || refundBusy || reviewBusy" @click="emit('booking',row,false)">View {{row.booking_ref || 'booking #' + row.booking_id}} <ArrowUpRight :size="14"/></button>
              <span v-else>{{row.booking_ref || '#' + row.booking_id}}</span>
            </dd>
          </div></dl></section>
        <p v-if="loading" class="pay-detail-note" role="status">Loading payment…</p>
        <p v-if="error" class="pay-notice pay-error" role="alert">{{ error }} <button class="pay-link" @click="load()">Try again</button></p>
        <PaymentTax v-if="!loading && !error && !refundOpen" :tax="data?.tax"/>
        <SaleContributions :sale="!loading && !error && !refundOpen && data?.records?.reward_sale || undefined"/>
        <strong v-if="!loading && !error && data?.refund_breakdown && data.checkout_payment?.bookings?.length>1 && !refundOpen">Refunds across this checkout</strong>
        <details v-if="!loading && !error && data?.partial_receipts?.length && !refundOpen" class="refund-choice-breakdown">
          <summary>Refund receipts · {{ data.partial_receipts.length }}</summary>
          <div v-for="part in data.partial_receipts" :key="part.refund_id" class="portion-receipt">
            <div>
              <strong>{{money(part.amount,part.currency)}} · {{ part.decision_state?.replaceAll('_',' ') }}</strong>
              <small v-if="part.tax_minor != null">Includes {{ money(part.tax_minor / part.factor,part.currency) }} tax</small>
            </div>
            <ReceiptDocumentActions :path="'/admin/payments/'+part.payment_id+'/refund'" :refund-id="part.refund_id" title="Refund receipt"/>
          </div>
        </details>
        <RefundBreakdown v-if="!loading && !error && data?.refund_breakdown && !refundOpen" :summary="data.refund_breakdown"/>
        <RefundTimeline v-if="data?.reconciliation_payment_id && !refundOpen" :key="data.reconciliation_payment_id" :payment-id="data.reconciliation_payment_id" @checked="load(active,false,true); emit('changed')"/>
        <section v-if="refund" class="pay-refund-summary" aria-label="Refund details">
          <template v-if="!data.refund_breakdown || refund.status!=='succeeded'">
            <div class="pay-refund-heading"><h3><RotateCcw :size="17"/> {{refundText}}</h3><strong>{{money(refund.amount,refund.currency)}}</strong></div>
            <p v-if="refund.decision_state==='awaiting_decision'">Reserved until the customer chooses credit or their original card.</p>
            <p v-else-if="refund.decision_state==='card_requested'">Reserved for the original card. The refund has not been sent yet.</p>
            <p v-else-if="refund.decision_state==='card_processing'">Waiting for Stripe to confirm all card returns.</p>
            <p v-else-if="refund.decision_state==='card_returned'">Stripe confirmed the refund to the original card.</p>
            <p v-else-if="refund.decision_state==='card_and_credit'">The customer accepted credit for the part that could not go back to their card.</p>
            <p v-else-if="refund.decision_state==='card_failed'">The failed amount remains reserved. Check the refund history before taking action.</p>
            <p v-else-if="refund.decision_state==='needs_review'">Verify the card return in Stripe. Do not issue a second refund.</p>
            <p v-else-if="refund.delivery_method==='bookboll_credit'">{{money(refund.credit_amount_minor/currencyFactor(refund.credit_currency),refund.credit_currency)}} credited instantly to the customer’s Bookboll wallet.</p><p v-else-if="refund.status==='succeeded'">Returned to the customer’s original payment method.</p><p v-else-if="['unknown','submitting'].includes(refund.status)">Waiting for Stripe confirmation. Check the status before taking further action.</p><p v-else-if="['pending','requires_action'].includes(refund.status)">Stripe has not completed the refund yet.</p><p v-else>The refund did not complete. Review the payment in Stripe.</p>
          </template>
          <ReceiptDocumentActions v-if="refund.status==='succeeded' && sourceId" :path="'/admin/payments/'+sourceId+'/refund'" title="Refund receipt"/>
          <details class="pay-refund-context"><summary>Refund details</summary><RefundAttribution :refund="refund" :fee-payer="data?.processing_cost?.payer"/></details>
          <div v-if="refund.delivery_method!=='bookboll_credit'" class="pay-refund-links"><a v-if="receiptUrl" class="btn pay-stripe-receipt" :href="receiptUrl" target="_blank" rel="noopener noreferrer"><ReceiptText :size="16"/> Stripe refund receipt <ArrowUpRight :size="14"/></a><span v-else class="pay-muted-action">{{refund.status==='succeeded'?'Stripe receipt is not available for this record.':'Receipt available after Stripe confirmation.'}}</span><button v-if="canRefund&&data.can_refresh_refund" class="btn" :disabled="refundBusy||reviewBusy" @click="refreshRefund"><RefreshCw :size="14"/> Check status</button></div>
        </section>
        <section v-if="data?.wallet_adjustments?.length" class="pay-detail-section" aria-label="Wallet charges">
          <h3>Wallet charges</h3><dl class="pay-detail-facts">
            <div v-for="(fee,index) in data.wallet_adjustments" :key="index"><dt>{{fee.label}}<small>{{fee.status}} · Paid by {{fee.payer_label||'provider'}}</small></dt><dd>{{money(fee.amount,fee.currency)}}<router-link v-if="fee.entry_id" :to="{path:'/payment-setup',query:{business:String(fee.business_id),wallet:String(fee.wallet_id),entry:String(fee.entry_id)}}" @click="emit('close',{navigating:true})">View wallet charge ↗</router-link></dd></div>
          </dl>
        </section>
        <TransactionCustomer v-for="(contact,index) in contacts" :key="contact.booking_customer_id || contact.member_id || index" :record="contact" @navigate="emit('close',{navigating:true})"/>
        <section v-if="data?.document && bookingCount<=1" class="pay-detail-section">
          <h3>Customer receipt</h3><p>{{data.document.reference}} · {{money(data.document.amount,data.document.currency)}}</p>
          <ReceiptDocumentActions :path="data.document.member_id ? '/admin/provider-members/'+data.document.member_id+'/payments/'+data.document.receipt_id+'/receipt' : '/admin/payments/'+data.document.payment_id+'/invoice'" :filename="'receipt-'+data.document.reference+'.pdf'" title="Payment receipt" :description="[data.document.reference,data.records?.name,money(data.document.amount,data.document.currency),paymentDate].filter(Boolean).join(' · ')"/>
        </section>
        <p v-if="current.review_reason && !providerPayment" class="pay-notice">{{ current.review_reason }}</p>
        <PaymentReviewPanel v-if="!loading && !error && data?.review" :key="current.id" :payment="current" :review="data.review" @busy="reviewBusy=$event" @saved="reviewSaved"/>
        <p v-if="data?.provider_offline_refunds_only && !refund && current?.status==='paid'" class="pay-notice">Provider refunds are handled offline. Check for prior refunds, then contact the customer to arrange repayment.</p>
        <div v-if="canRecord||(!refund&&(receiptUrl||isStripeOnlinePayment(current)))||(mayRefund&&!refundOpen)" class="pay-detail-actions">
          <button v-if="canRecord" class="btn primary" :disabled="collectionBusy" @click="recordPayment">Record payment received</button>
          <a v-if="!refund&&receiptUrl" class="btn pay-stripe-receipt" :href="receiptUrl" target="_blank" rel="noopener noreferrer"><ReceiptText :size="16" /> {{ current.status === 'refunded' ? 'Stripe refund receipt' : 'Stripe receipt' }} <ArrowUpRight :size="14" /></a>
          <span v-else-if="!refund&&isStripeOnlinePayment(current)" class="pay-muted-action"><ReceiptText :size="16" /> Stripe receipt not available</span>
          <button v-if="mayRefund && !refundOpen" class="btn pay-refund-button" :disabled="reviewBusy" @click="openRefund"><RotateCcw :size="15" /> Refund payment</button>
        </div>

        <p v-if="data?.collection_restriction&&(providerPayment?.pending_amount||current.status==='pending')" class="pay-notice">{{data.collection_restriction}}</p>
        <section v-if="data?.collections?.length" class="pay-detail-section"><h3>Payment collection record</h3><p v-for="(record,index) in data.collections" :key="record.payment_id" class="pay-detail-note"><span v-if="data.collections.length>1">Booking payment {{index+1}} of {{data.collections.length}} · </span>Recorded by <strong>{{record.recorded_by}}</strong> · {{record.recorded_at?new Date(record.recorded_at).toLocaleString():'Time not recorded'}} · {{labelFor(methodOptions,record.method)}}</p></section>
        <p v-if="!data?.records?.member_id && current.subscription_id" class="pay-detail-note">Subscription #{{current.subscription_id}}</p>
        <section v-if="data?.offline_breakdown && !providerPayment" class="pay-detail-section">
          <h3>Offline payment breakdown</h3><dl class="pay-detail-facts">
            <div><dt>Collected from customer</dt><dd>{{money(data.offline_breakdown.amount,data.offline_breakdown.currency)}}</dd></div>
            <div><dt>Offline membership system fee</dt><dd>{{money(data.offline_breakdown.fee_amount,data.offline_breakdown.currency)}}</dd></div>
            <div><dt>Provider net earnings</dt><dd>{{money(data.offline_breakdown.net_amount,data.offline_breakdown.currency)}}</dd></div>
          </dl>
        </section>
        <ProviderPaymentSummary v-if="providerPayment && !loading && !error" :payment="providerPayment" :platform="data.perspective==='platform'" :share="data.provider_share_view ? current : null" :costs="data.cost_components" :refund="refund" @booking="row=>emit('booking',row,false)" @navigate="emit('close',{navigating:true})"/>
        <RecordLinks @navigate="emit('close',{navigating:true})" v-if="(!providerPayment && !checkout || data?.records?.member_id) && !loading && !error" :booking-id="current.booking_id" :member-id="data?.records?.member_id" :booking-ref="current.booking_ref" :payment-id="sourceId" :hide-booking="current.can_view_booking === false" current="payment"/>
        <Teleport to="body"><div v-if="refundOpen" class="refund-choice-overlay" @click.self="!refundBusy&&(refundOpen=false)">
          <section v-dialog-focus class="refund-choice-dialog" role="dialog" aria-modal="true" aria-labelledby="refund-title" @keydown.esc.stop="!refundBusy&&(refundOpen=false)">
            <header><div><h3 id="refund-title"><RotateCcw :size="19"/> {{ refundPreview?.customer_choice ? 'Approve refund' : 'Refund payment' }}</h3><small>{{shortPaymentRef({id:sourceId})}}</small></div><button class="btn" aria-label="Close refund choices" :disabled="refundBusy" @click="refundOpen=false"><X :size="18"/></button></header>
            <div class="refund-choice-body">
              <p v-if="data.refund_review?.status==='pending'" class="pay-notice">Refund review requested: {{data.refund_review.reason}}</p>
              <p v-if="data.refund_disabled_reason" class="pay-notice">{{data.refund_disabled_reason}}</p>
              <p v-else-if="refundBusy&&!refundPreview" role="status">Checking the payment and refund options…</p>
              <template v-if="refundPreview">
                <label v-if="refundPreview.bookings?.length>1" class="refund-selection">Refund for<select v-model="refundBookingId" :disabled="refundBusy" @change="loadRefundSelection"><option value="">Entire checkout · {{refundPreview.bookings.length}} bookings</option><option v-for="b in refundPreview.bookings" :key="b.id" :value="b.id" :disabled="!b.refundable">{{b.reference}} · {{money(b.amount,refundPreview.currency)}}{{b.refundable?'':' · already refunded'}}</option></select></label>
                <div v-if="refundPreview.custom_allowed" class="refund-amount">
                  <label for="portion">Refund amount · {{ refundPreview.currency }}</label>
                  <div>
                    <input id="portion" v-model="customAmount" type="text" inputmode="decimal" autocomplete="off"
                      :disabled="refundBusy" :aria-invalid="!amountMinor" aria-describedby="portion-limit"
                      @keydown.enter.prevent="amountChanged && loadRefundSelection(true)" />
                    <button v-if="amountChanged" type="button" class="btn btn-primary" :disabled="!amountMinor || refundBusy" @click="loadRefundSelection(true)">Review amount</button>
                  </div>
                  <small id="portion-limit" role="status">{{amountMinor ? 'Refundable' : 'Enter an amount above zero, up to'}} {{money(refundPreview.remaining_minor / refundPreview.factor,refundPreview.currency)}}</small>
                  <small v-if="refundPreview.partial_minor || amountChanged">The {{refundableBookings.length ? 'booking' : 'membership'}} stays active.</small>
                </div>
                <template v-if="!amountChanged">
                <PaymentTax :tax="refundPreview.tax" refund/>
                <p v-if="refundPreview.selection_reason" class="pay-notice">{{refundPreview.selection_reason}}</p>
                <p v-if="refundPreview.customer_choice" class="pay-notice">{{ funding?.available ? 'The customer will choose Bookboll credit or their original card in My wallet.' : funding?.reason || 'Review refund funding before approving.' }}</p>
                <RefundMethodChoice v-else v-model="refundMethod" v-model:agreed="customerAgreed" :credit="funding" :amount="money(refundPreview.amount,refundPreview.currency)" :busy="refundBusy" staff/>
                <fieldset v-if="refundableBookings.length && !refundPreview.partial_minor" class="refund-cancellation"><legend>Also cancel bookings?</legend><small>Leave unchecked to keep the reservation.</small><label v-for="b in refundableBookings" :key="b.id"><input v-model="cancelRefundBookings" type="checkbox" :value="b.id" :disabled="refundBusy||b.status==='cancelled'"/> {{b.reference}} <span>{{b.status==='cancelled'?'Already cancelled':'Release this slot'}}</span></label></fieldset>
                <div class="refund-choice-fields"><label v-if="!refundPreview.provider_authority">Initiated by<select v-model="requestedFor" :disabled="refundBusy"><option disabled value="">Choose requester</option><option value="customer">Customer</option><option value="provider">Provider</option><option v-if="!refundPreview.provider_authority" value="bookboll">Bookboll</option></select></label><label>Reason<select v-model="reason" :disabled="refundBusy"><option value="requested_by_customer">Requested by customer</option><option value="duplicate">Duplicate payment</option><option value="fraudulent">Fraudulent payment</option></select></label></div>
                <fieldset v-if="chooseFees" class="refund-cancellation">
                  <legend>Who covers the fees?</legend>
                  <label v-for="payer in ['provider','bookboll']" :key="payer">
                    <input type="radio" v-model="feePayer" :value="payer" :disabled="refundBusy"/>
                    {{ payer==='bookboll'?'Bookboll':'Provider' }}
                  </label>
                  <small>The sale is reversed from the provider. This choice covers the platform fee and payment processing only.</small>
                  <dl v-if="feePayer && funding.available">
                    <div><dt>Platform fee</dt><dd>{{money(refundPreview.platform_fee_aud_minor/100,'AUD')}}</dd></div>
                    <div><dt>Processing fee</dt><dd>{{money(funding.original_processing_minor/100,'AUD')}}</dd></div>
                    <div><dt>Provider wallet deduction</dt><dd>{{money(funding.provider_debit_minor/100,'AUD')}}</dd></div>
                  </dl>
                  <small v-if="feePayer && funding.provider_advance_minor">Owed from future payouts · {{money(funding.provider_advance_minor/100,'AUD')}}</small>
                </fieldset>
                <details class="refund-choice-breakdown"><summary>Refund breakdown &amp; affected bookings</summary>
                  <dl v-if="funding?.provider_minor != null && (!chooseFees || feePayer)"><div><dt>From provider</dt><dd>{{money(funding.provider_minor/100,'AUD')}}</dd></div><div><dt>From Bookboll</dt><dd>{{money(funding.bookboll_minor/100,'AUD')}}</dd></div></dl>
                  <p>Eligible unused credit can be returned to the original card by a Platform Admin or Super Admin. This won’t reverse the sale twice.</p>
                  <p>Only the bookings checked above will be cancelled after the refund succeeds.</p>
                  <ul><li v-for="p in refundPreview.payments" :key="p.id">{{p.booking_ref||p.payment_id||'#'+p.id}}</li></ul>
                </details>
              </template>
              <p v-if="refundError" class="pay-notice pay-error" role="alert">{{refundError}}</p>
              </template>
              <details v-if="data.provider_refund_review_allowed" :open="refundPreview?.credit_refund?.review_required || !!refundError" class="refund-choice-breakdown"><summary>Need Bookboll to review an exception?</summary><p v-if="refundReviewSent||data.refund_review?.status==='pending'" role="status">Sent to Bookboll for review. No money has moved.</p><template v-else><label>Reason<textarea v-model="refundReviewReason" rows="2" maxlength="1000" placeholder="Explain the refund exception"/></label><button class="btn" :disabled="refundBusy||refundReviewReason.trim().length<10" @click="sendRefundReview">Request Bookboll review</button></template></details>
            </div>
            <footer><button class="btn" :disabled="refundBusy" @click="refundOpen=false">Keep payment</button><button v-if="refundPreview && !amountChanged" class="btn refund-choice-confirm" :class="refundMethod" :disabled="refundBusy||!refundPreview.eligible||!requestedFor||(chooseFees&&!feePayer)||(refundMethod==='bookboll_credit'&&(!customerAgreed||!funding?.available))" @click="confirmRefund">{{refundBusy?'Processing…':refundPreview.customer_choice?'Approve '+money(refundPreview.amount,refundPreview.currency)+' refund':refundMethod==='bookboll_credit'?'Issue '+money(refundPreview.amount,refundPreview.currency)+' credit':'Refund '+money(refundPreview.amount,refundPreview.currency)+' online'}}</button><button v-else-if="refundError" class="btn" :disabled="refundBusy" @click="openRefund">Review again</button></footer>
          </section>
        </div></Teleport><p v-if="!refundOpen&&refundError" class="pay-notice pay-error" role="alert">{{ refundError }}</p>

        <EventReceiptBreakdown v-if="eventPayment" :payment="eventPayment" @navigate="emit('close',{navigating:true})"/>
        <section v-if="checkout" class="pay-detail-section pay-bookings-section"><div class="pay-section-heading"><h3>{{checkout.booking_count ? "Bookings & fee breakdown" : "Payment breakdown"}}</h3><span v-if="checkout.booking_count">{{checkout.booking_count}} {{checkout.booking_count===1?'booking':'bookings'}}</span></div><p class="pay-section-caption">{{checkout.status==='refunded'?'Original payment split before the refund. Refund adjustments are recorded in wallet activity.':'How the customer payment was allocated.'}}</p><CheckoutPaymentBreakdown :payment="checkout" @booking="row => !collectionBusy && !refundBusy && !reviewBusy && emit('booking',row,false)" @navigate="emit('close',{navigating:true})" /></section>
        <section v-if="mayCollectCheckout" ref="collectionPanel" class="pay-detail-section">
          <h3>Record this booking’s payment</h3><p class="pay-detail-note">Record money already received on site. This does not charge a card.</p>
          <button v-if="!collection" class="btn primary" :disabled="collectionBusy" @click="reviewCollection">{{ collectionBusy ? 'Checking balance…' : 'Record payment received' }}</button>
          <template v-else><p><strong>{{ money(collection.amount,collection.currency) }}</strong> to collect for this booking</p><label class="pay-collection-method">Received by<select v-model="collectionMethod" :disabled="collectionBusy"><option value="cash">Cash</option><option value="card">Card terminal</option><option value="wire_transfer">Bank transfer</option><option value="cheque">Cheque</option></select></label><div class="pay-actions"><button class="btn" :disabled="collectionBusy" @click="collection = null">Cancel</button><button class="btn primary" :disabled="collectionBusy" @click="confirmCollection">{{ collectionBusy ? 'Recording…' : `Record ${money(collection.amount,collection.currency)} received` }}</button></div></template>
        </section>
        <p v-if="collectionError" class="pay-notice pay-error" role="alert">{{ collectionError }}</p>
        <section v-if="providerPayment && data.provider_payments?.length" class="pay-detail-section"><h3>Other payments for these bookings</h3><div class="pay-connections"><button v-for="p in data.provider_payments" :key="p.id" class="pay-connection" :disabled="collectionBusy || refundBusy" @click="inspect({id:p.source_payment_id,original:true})"><div><b>{{p.title}}</b><small>{{p.payment_date}} · {{status(p)}}</small></div><div class="pay-connection-value"><b>{{p.net_amount==null?'Needs review':money(p.net_amount,p.currency)}}</b><small>Your net earnings</small></div><ChevronRight :size="16"/></button></div></section>
        <section v-if="checkout && checkoutConnections.length" class="pay-detail-section"><div class="pay-connected-heading"><h3><Link2 :size="17" /> Other payment in this checkout</h3></div><div class="pay-connections"><button v-for="p in checkoutConnections" :key="p.id" class="pay-connection" :disabled="refundBusy || collectionBusy || reviewBusy" @click="inspect(p.anchor)"><div><b>{{ p.title }}</b><small>{{ shortPaymentRef(p) }}</small><small>{{ p.booking_count }} bookings · {{ p.recipient_label }}</small></div><div class="pay-connection-value"><b>{{ money(p.amount,p.currency) }}</b><span class="pay-status" :class="'pay-status-' + p.status">{{ status(p) }}</span></div><ChevronRight :size="16" /></button></div></section>

        <section v-if="!eventPayment && !providerPayment && !checkout && !loading && !error && current.source!=='subscription'" class="pay-detail-section"><h3>Booking &amp; collection</h3><dl class="pay-detail-facts">
          <div><dt>Listing</dt><dd>{{ current.listing_name || current.venue_name }}</dd></div><div><dt>Booking</dt><dd><button v-if="current.booking_id && current.can_view_booking !== false" class="pay-link" :disabled="refundBusy || reviewBusy" @click="emit('booking',current,false)">{{ current.booking_ref || '#' + current.booking_id }}</button><span v-else>{{ current.booking_ref || '—' }}</span></dd></div>
          <div><dt>Booking created by</dt><dd>{{ current.created_by_name || 'Not recorded' }}<small v-if="current.created_by_kind === 'staff'">Staff-created booking</small></dd></div>
          <div v-if="current.fee_type === 'fixed_deposit'"><dt>Saved fee rule</dt><dd>Fixed {{ current.channel === 'site' ? 'website' : 'marketplace' }} deposit<small>Amount agreed when the booking was made</small></dd></div><div v-else-if="current.fee_rate != null"><dt>{{ current.allocation_basis === 'owner_confirmed_legacy_20pct' ? 'Historical fee policy' : 'Saved platform fee rate' }}</dt><dd>{{ current.fee_rate }}%</dd></div><div v-if="current.fee_source"><dt>Fee set by</dt><dd>{{ current.fee_source }} setting</dd></div><div v-if="current.receipt_amount != null"><dt>Original receipt amount</dt><dd>{{ money(current.receipt_amount,current.currency) }}</dd></div>
        </dl></section>

        <details v-if="!providerPayment && !checkout && !loading && !error" class="pay-detail-section pay-disclosure"><summary>Related payment records ({{ connected.length }})</summary><p class="pay-detail-note">Original receipts and fee splits linked to this payment.</p>
          <div v-if="connected.length" class="pay-connections"><button v-for="p in connected" :key="p.id" class="pay-connection" :disabled="refundBusy || reviewBusy" @click="inspect(p)"><div><span class="pay-connection-relation">{{ p.row_kind === 'receipt' ? 'Original receipt · split below' : p.relationship }}</span><b>{{ category(p) }}</b><small>{{ p.payment_id || '#' + p.id }} · {{ p.recipient_label }}<template v-if="p.booking_ref"> · {{ p.booking_ref }}</template></small></div><div class="pay-connection-value"><b>{{ money(p.amount,p.currency) }}</b><span class="pay-status" :class="'pay-status-' + p.status">{{ labelFor(statusOptions,p.status) }}</span></div><ChevronRight :size="16" /></button></div>
          <p v-else class="pay-connections-empty">No connected transactions recorded.</p>
        </details>
        <section v-if="!checkout && !providerPayment && data?.cost_components?.length" class="pay-detail-section"><h3>Costs and who paid them</h3><PaymentCostBreakdown :costs="data.cost_components"/></section>
        <PromotionBreakdown v-if="!checkout && !providerPayment" :promotion="current.promotion" :currency="current.currency"/>
        <details v-if="data?.processing_cost && current.method==='online' && (data.perspective==='platform'||data.processing_cost.payer==='provider')" class="pay-detail-section pay-disclosure"><summary>Payment gateway (Stripe) fee for this online payment</summary><StripeProcessingCost :key="data.processing_cost_payment_id" :payment-id="data.processing_cost_payment_id" :scope="data.provider_share_view?'booking':'checkout'" :membership="current.source==='subscription'"/></details>
        <details v-if="data?.bulk_history?.length" class="pay-review-history"><summary>Superadmin change history ({{ data.bulk_history.length }})</summary><ol><li v-for="entry in data.bulk_history" :key="entry.id + ':' + entry.row_id"><b>{{ entry.action === 'mark_paid' ? 'Marked paid' : 'Allocation changed' }} · audit #{{ entry.id }}</b><small>{{ entry.actor_name }} · {{ entry.created_at }}</small><p>{{ entry.reason }}</p><p>{{ category(entry.before) }} · {{ entry.before.recipient_label }} · {{ entry.before.status }} → {{ category(entry.after) }} · {{ entry.after.recipient_label }} · {{ entry.after.status }}<br/>{{ money(entry.after.amount,entry.after.currency) }}</p></li></ol></details>
        <details v-if="current.notes" class="pay-detail-note"><summary>Original payment note</summary><p>{{ current.notes }}</p></details>
        <details v-if="!loading&&!error" class="pay-detail-section pay-disclosure pay-references"><summary>Payment references</summary><dl class="pay-detail-facts"><div v-if="display.display_reference"><dt>Payment reference</dt><dd>{{display.display_reference}}</dd></div><div><dt>Internal payment reference</dt><dd>{{display.checkout_payment_reference||display.payment_id||current.payment_id||'#'+sourceId}}</dd></div><div v-if="checkout?.checkout_reference"><dt>Checkout reference</dt><dd>{{checkout.checkout_reference}}</dd></div><div v-if="refund?.id"><dt>Stripe refund reference</dt><dd>{{refund.id}}</dd></div></dl></details>
        <p v-if="current.booking_id && current.can_view_booking === false" class="pay-detail-note">Booking details are outside your current access.</p>
      </div>
      <footer class="pay-detail-footer"><span>{{providerPayment?(data.perspective==='platform'?'Provider payment record':'Your business payment record'):'Payment and booking records'}}</span><button class="btn" :disabled="refundBusy || collectionBusy || reviewBusy" @click="close">Done</button></footer>
    </section>
  </div></Teleport>
</template>
<style scoped>
.portion-receipt { display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; padding:8px 0 }
.portion-receipt small { display:block; margin-top:4px }
.refund-amount { display:grid; gap:6px; padding:14px; border:1px solid var(--border,#879dbc66); border-radius:12px }
.refund-amount label { font-weight:650 }
.refund-amount > div { display:flex; flex-wrap:wrap; gap:8px }
.refund-amount input { min-width:0; flex:1 1 8rem; height:44px; padding:0 12px; border:1px solid #8494ad; border-radius:8px; font:inherit; font-size:16px; color:inherit; background:transparent; font-variant-numeric:tabular-nums }
.refund-amount .btn { background:#1957cd; color:white; min-height:44px }
.refund-amount small { line-height:1.45 }
</style>
