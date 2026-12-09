<script setup>
import { money } from '../lib/paymentReport.js'
defineProps({ costs:{type:Array,default:()=>[]} })
</script>
<template>
 <div v-if="costs.length" class="payment-costs" aria-label="Costs and who paid them">
  <div v-for="cost in costs" :key="cost.key" class="payment-cost-row">
   <div><b>{{cost.label}}</b><small v-if="cost.settlement_amount_minor!==0 && cost.amount_minor!==0">{{cost.settlement_amount_minor<0 || cost.amount_minor<0 ? 'Returned to' : 'Paid by'}} {{cost.payer_label}}</small><small v-if="cost.note">{{cost.note}}</small></div>
   <div class="payment-cost-value"><template v-if="cost.status==='confirmed'">
    <b v-if="cost.settlement_amount!=null">{{money(Math.abs(cost.settlement_amount),cost.settlement_currency)}}</b>
    <b v-else-if="cost.amount!=null">{{money(Math.abs(cost.amount),cost.currency)}}</b>
    <small v-if="cost.amount!=null && cost.settlement_amount!=null && cost.currency!==cost.settlement_currency">≈ {{money(Math.abs(cost.amount),cost.currency)}}</small>
   </template><small v-else>Awaiting Stripe confirmation</small></div>
  </div>
 </div>
</template>
<style scoped>
.payment-costs{display:grid;gap:12px;margin:12px 0}.payment-cost-row{display:flex;justify-content:space-between;gap:18px;font-size:13px}.payment-cost-row>div{display:flex;flex-direction:column;gap:4px}.payment-cost-row small{font-size:11px;line-height:1.5;color:var(--text-secondary)}.payment-cost-value{text-align:end;flex-shrink:0}.payment-cost-row b{font-weight:600}
</style>
