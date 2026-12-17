<script setup>
import {computed} from 'vue'
import {Undo2} from 'lucide-vue-next'
import RefundBreakdown from './RefundBreakdown.vue'
import {walletMoney} from '../lib/walletDirectory.js'
import {walletStatusTone,walletEarningsQuote} from '../lib/walletAmounts.js'
import WalletAmount from './WalletAmount.vue'
import {refundReason} from '../lib/walletMovements.js'

const props=defineProps({row:{type:Object,required:true}})
const evidence=computed(()=>props.row.refund_evidence)
const quote=computed(()=>walletEarningsQuote(props.row))
const pending=computed(()=>props.row.refund_status==='Refund pending')
const payer=computed(()=>({bookboll:'Bookboll',provider:'Provider'}[props.row.fee_payer] || 'Unconfirmed'))
const total=computed(()=>evidence.value?.amount == null ? null : Math.round(evidence.value.amount*props.row.original_factor))
</script>

<template>
 <section class="refund-summary" aria-label="Refund breakdown">
  <span class="treasury-status" :data-tone="walletStatusTone(row.refund_status)"><Undo2 :size="15" aria-hidden="true"/>{{row.refund_status}}</span>
  <p>{{refundReason(row)}}</p>
  <small v-if="row.balance_after_minor==null">{{row.payment_ref || 'Payment #'+row.payment_id}}</small>
  <RefundBreakdown embedded :pending="pending" :summary="{
    ...evidence, currency:row.original_currency, factor:row.original_factor,
    original_minor:row.original_minor, total_minor:evidence?.total_minor ?? total,
  }"/>
  <h3>Bookboll balance</h3>
  <dl>
   <dt>{{row.ownership==='Bookboll fee'?'Original commission':'Original income'}}</dt>
   <dd><WalletAmount :minor="row.income_minor" :quote="quote" signed/></dd>
   <dt>{{pending?'Refund hold':'Share reversed'}}</dt>
   <dd><WalletAmount :minor="row.adjustment_minor" :quote="quote" signed/></dd>
   <dt>Stripe processing fee<small>Paid by {{payer}}</small></dt>
   <dd><WalletAmount :minor="row.stripe_fee_minor==null?null:-row.bookboll_processing_minor" :quote="quote" :recorded-minor="row.bookboll_processing_minor && row.original_processing_minor!=null ? -row.original_processing_minor : null" signed/>
    <small v-if="row.fee_payer==='provider' && row.stripe_fee_minor>0">Provider paid {{walletMoney(row.stripe_fee_minor,'AUD',100)}}</small></dd>
   <template v-if="row.fx_adjustment_minor"><dt>Exchange adjustment</dt><dd><WalletAmount :minor="row.fx_adjustment_minor" :quote="quote" signed/></dd></template>
   <dt class="net">{{pending?'Current impact':'Net wallet impact'}}</dt>
   <dd class="net"><WalletAmount :minor="row.amount_minor" :quote="quote" signed/></dd>
  </dl>
 </section>
</template>
<style scoped>
.refund-summary{min-width:0;font-size:14px;line-height:1.45}
.refund-summary .treasury-status{display:inline-flex;align-items:center;gap:6px;padding:5px 9px;font-weight:650}
.refund-summary p{margin:10px 0 16px;font-weight:550}
.refund-summary h3{font-size:15px;margin:22px 0 10px}
.refund-summary dl{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.2fr);margin:0;gap:12px 0}
.refund-summary dt{color:var(--text-secondary);padding-inline-end:8px}
.refund-summary dd{margin:0;text-align:end;font-variant-numeric:tabular-nums;font-weight:600;overflow-wrap:anywhere}
.refund-summary small{display:block;color:var(--text-secondary);font-size:12px;font-weight:450}
.refund-summary .net{font-size:15px;font-weight:700;color:var(--text);border-top:1px solid var(--border);padding-top:13px}
</style>
