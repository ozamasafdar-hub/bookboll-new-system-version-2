<script setup>
import { Eye, ArrowUpRight, CircleAlert, Clock3 } from 'lucide-vue-next'
import { computed } from 'vue'
import { paymentCreationTime, paymentTitle, memberLocation, salesOrigins, shortPaymentRef, channelOptions, methodOptions, statusOptions, labelFor, money } from '../lib/paymentReport.js'
import { feeMethod, feeStatuses } from '../lib/paymentFilterControls.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
const { can } = useCurrentUser()
const props=defineProps({payment:Object,provider:Boolean,feeRegister:Boolean,canRefund:Boolean,canCollect:Function,selectable:Boolean,checked:Boolean,partial:Boolean})
const emit=defineEmits(['details','booking','select'])
const p=computed(()=>props.payment)
const showNet=computed(()=>props.provider || !props.feeRegister)
const net=computed(()=>props.provider?p.value.net_amount:p.value.bookboll_net_amount)
const netPending=computed(()=>props.provider?p.value.pending_amount:p.value.bookboll_pending_amount)
const walletEstimate=computed(()=>props.provider?p.value.wallet_net_estimate:p.value.bookboll_wallet_net_estimate)
const costsPending=computed(()=>props.provider?p.value.processing_pending:p.value.bookboll_processing_pending)
const grouped=computed(()=>['online_group','remaining_group','receipt_group'].includes(p.value.row_kind))
const reference=computed(()=>shortPaymentRef(p.value))
const title=computed(()=>paymentTitle(p.value))
const booking=computed(()=>p.value.booking_count===1 && p.value.bookings?.length ? p.value.bookings[0].allocations[0] : p.value)
const member=computed(()=>can(CAP.VIEW_SUBSCRIPTIONS) && memberLocation(p.value))
const status=computed(()=>props.feeRegister && p.value.fee_status ? labelFor([...statusOptions,...feeStatuses],p.value.fee_status) : p.value.status==='partially_paid'?'Partly collected':p.value.status==='partially_refunded'?'Partly refunded':p.value.status==='mixed'?'Mixed statuses':labelFor(statusOptions,p.value.status))
const statusColor = computed(() => {
  const value = (props.feeRegister && p.value.fee_status) || p.value.status
  return ({posted:'paid', assessed:'pending', awaiting_conversion:'pending', voided:'cancelled'})[value] || value
})
function details() {
  const row = p.value
  if (row.member_receipt_id) emit('details',row,false)
  else if (row.provider_payment || (grouped.value && !props.provider)) {
    emit('details', {id:row.source_payment_id, original:true}, false)
  } else {
    emit('details', grouped.value ? row.anchor : row, false)
  }
}
</script>
<template><tr class="pay-statement-row">
 <td v-if="selectable" class="pay-select-cell"><input type="checkbox" :checked="checked" :disabled="!!p.member_receipt_id" :indeterminate="partial" :aria-label="'Select payment '+reference" @change="emit('select',$event.target.checked)"/></td>
 <td class="ps-reference"><button class="pay-link ps-title" @click="details">{{title}}</button><small>{{reference}}</small><small v-if="p.membership_receipts">{{p.membership_receipts}}</small><small v-if="paymentCreationTime(p.created_at)">Created <time :datetime="p.created_at">{{paymentCreationTime(p.created_at)}}</time></small><small v-else>Creation time unavailable</small><small v-if="p.payment_date && p.payment_date !== p.created_at?.slice(0,10)">Payment date · {{p.payment_date}}</small></td>
 <td class="ps-customer"><b>{{p.customer_name||'Business charge'}}</b><small>{{p.membership_name||p.listing_name||p.venue_name}}</small><router-link v-if="member" class="pay-link ps-booking" :to="member">View member #{{p.member_id}}</router-link><small v-else-if="p.subscription_id">Subscription #{{p.subscription_id}}</small><button v-else-if="p.booking_count>1" class="pay-link ps-booking" @click="details">View {{p.booking_count}} bookings</button><button v-else-if="booking.booking_id&&booking.can_view_booking!==false" class="pay-link ps-booking" @click="emit('booking',booking,false)">{{booking.booking_ref||'View booking'}}</button></td>
 <td class="ps-method">{{feeRegister && p.fee_method===feeMethod.value ? feeMethod.label : p.method==='mixed' ? 'Multiple methods' : labelFor(methodOptions,p.method)}}<small>{{p.sales_origin==='mixed'?'Multiple origins':p.sales_origin?labelFor(salesOrigins,p.sales_origin):labelFor(channelOptions,p.channel)}}</small></td>
 <td class="pay-number ps-amount"><b>{{p.is_adjustment?'—':money(p.amount,p.currency)}}</b><small v-if="feeRegister && p.fee_rate!=null">{{Number(p.fee_rate)}}% {{p.fee_posting?'system fee':'agreed fee'}}</small><small v-if="p.partial">Filtered amount</small><small v-else-if="p.scoped">Business records</small><small v-if="p.status==='partially_paid'">{{money(p.pending_amount,p.currency)}} pending</small></td>
 <td v-if="showNet" class="pay-number ps-net" :data-net-label="provider?'Your net earnings':'Bookboll net earnings'"><template v-if="net==null">
   <button type="button" class="review-payment" @click="details">
    <Clock3 v-if="costsPending && !p.review_reason" :size="15"/><CircleAlert v-else :size="15"/>
    {{costsPending && !p.review_reason ? 'Awaiting processor' : 'Review'}}
   </button>
   <small class="review-reason">{{p.review_reason || (costsPending ? 'Processing fee pending' : 'Check payment allocation')}}</small>
 </template><template v-else><b>{{money(net,p.currency)}}</b><small v-if="walletEstimate && walletEstimate.currency!==p.currency">≈ {{money(walletEstimate.amount,walletEstimate.currency)}} wallet</small><small v-if="netPending">{{money(netPending,p.currency)}} pending</small><small v-else-if="costsPending">Processing fee pending</small><small v-else>After fees &amp; refunds</small></template></td>
 <td class="ps-status"><span class="pay-status" :class="'pay-status-'+statusColor">{{status}}</span><small v-if="p.refund_status&&p.refund_status!=='succeeded'">{{['pending','requires_action'].includes(p.refund_status)?'Refund pending':'Refund needs review'}}</small></td>
 <td class="ps-details"><button type="button" class="pay-row-action" :class="feeRegister?'pay-row-fee':'pay-row-view'" :aria-label="(feeRegister?'View payment ':'View details for payment ')+reference" :title="feeRegister?'View payment':'View details'" @click="details"><ArrowUpRight v-if="feeRegister" :size="18" aria-hidden="true"/><Eye v-else :size="18" aria-hidden="true"/></button></td>
</tr></template>
<style>
.pay-statement-row .review-payment {display:inline-flex;align-items:center;gap:6px;padding:0 10px;min-height:40px;font:inherit;font-weight:600;cursor:pointer;background:var(--warning-bg);color:var(--warning-ink);border:1px solid var(--warning-border);border-radius:8px}
.pay-statement-row .review-payment:hover {border-color:currentColor}
.pay-statement-row .ps-net .review-reason {white-space:normal;max-width:24ch;margin-inline-start:auto;line-height:1.4;overflow-wrap:anywhere}
</style>
