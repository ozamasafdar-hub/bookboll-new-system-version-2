<script setup>
import { safeStripeUrl } from '../lib/stripeInvoice.js'
defineProps({ refund:Object, showReceipt:Boolean, feePayer:String })
const date=v=>v?new Date(v).toLocaleString():''
</script>
<template>
 <aside v-if="refund" class="refund-attribution" aria-label="Refund attribution">
  <strong>{{['customer','provider','bookboll'].includes(refund.requested_for)?(refund.requested_for_label+'-requested refund'):'Refund initiator not recorded'}}</strong>
  <span>Submitted by {{refund.submitted_by||'Not recorded'}}<template v-if="refund.requested_at"> · {{date(refund.requested_at)}}</template></span>
  <p v-if="refund.delivery_method==='bookboll_credit'">Refunded as Bookboll credit in the original payment currency. No additional bank refund charge was created.</p>
  <p v-if="refund.refund_fee_payer">Sale reversed from provider. {{refund.refund_fee_payer==='provider'?'Provider':'Bookboll'}} covers the platform and processing fees.</p>
  <template v-else>
  <p v-if="feePayer">{{refund.delivery_method==='bookboll_credit'?'Original processing costs remain paid':'Processing and refund costs are paid'}} by {{feePayer==='bookboll'?'Bookboll':'the provider'}}. The person requesting the refund does not change this payer.</p>
  <p v-if="refund.retains_bookboll_fee">{{refund.policy_version>=4?'The original platform fee is charged to the provider wallet. Any shortfall is owed against future payouts.':'Earlier refund policy: the Bookboll fee was retained. The original record is preserved.'}}</p><p v-else-if="refund.policy_version>=2">Bookboll does not retain its fee on this refund. Actual processing costs not returned by Stripe remain with their original payer.</p><p v-else-if="refund.requested_for==='provider'">Provider request processed by Bookboll. See the recorded fee breakdown.</p>
  </template>
  <a v-if="showReceipt&&safeStripeUrl(refund.receipt_url)" :href="safeStripeUrl(refund.receipt_url)" target="_blank" rel="noopener noreferrer">Open Stripe refund receipt ↗</a>
  <span v-else-if="showReceipt&&refund.delivery_method!=='bookboll_credit'">Stripe refund receipt {{refund.status==='succeeded'?'not available for this record':'awaiting confirmation'}}.</span>
 </aside>
</template>
<style scoped>
.refund-attribution{display:flex;flex-direction:column;gap:6px;margin:14px 0;padding:14px 16px;border-left:3px solid var(--primary);background:var(--bg);font-size:12px;line-height:1.6;color:var(--text-secondary)}strong{color:var(--text);font-size:13px}p{margin:0}a{color:var(--primary);font-weight:600;align-self:flex-start;padding:4px 0}
</style>
