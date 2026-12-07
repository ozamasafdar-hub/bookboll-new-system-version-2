<script setup>
import { Wallet, CreditCard, Zap, Clock, Check } from 'lucide-vue-next'
defineProps({ modelValue:String, credit:Object, amount:String, busy:Boolean, agreed:Boolean, staff:Boolean })
const emit=defineEmits(['update:modelValue','update:agreed'])
const money=(n,c='AUD')=>{const f=new Intl.NumberFormat(undefined,{style:'currency',currency:c,currencyDisplay:'code'});return f.format(Number(n||0)/10**f.resolvedOptions().maximumFractionDigits)}
const creditLabel=c=>c?.native_balances?.length?c.native_balances.map(b=>money(b.amount_minor,b.currency)).join(' + '):c?.amount_minor?money(c.amount_minor,c.currency):'Booking credit'
</script>
<template>
  <div class="refund-methods" role="group" aria-label="Refund method">
    <button type="button" class="refund-method credit" :class="{selected:modelValue==='bookboll_credit'}" :aria-pressed="modelValue==='bookboll_credit'" :disabled="busy||!credit?.available" @click="emit('update:modelValue','bookboll_credit')">
      <span class="method-top"><Wallet :size="21"/><Check v-if="modelValue==='bookboll_credit'" :size="18"/></span>
      <strong>Bookboll credit</strong><span class="method-speed"><Zap :size="13"/> {{credit?.available?'Instant':credit?.review_required?'Admin review':'Not available yet'}}</span>
      <b>{{creditLabel(credit)}}</b>
      <span class="method-note">For future eligible bookings.<br>No additional refund fee.</span>
    </button>
    <button type="button" class="refund-method bank" :class="{selected:modelValue==='online'}" :aria-pressed="modelValue==='online'" :disabled="busy" @click="emit('update:modelValue','online')">
      <span class="method-top"><CreditCard :size="21"/><Check v-if="modelValue==='online'" :size="18"/></span>
      <strong>Original payment method</strong><span class="method-speed"><Clock :size="13"/> Usually 5–10 business days</span>
      <b>{{amount}}</b><span class="method-note">Returned to the original payment method.<template v-if="staff"><br>Additional bank refund fees may apply.</template></span>
    </button>
  </div>
  <p v-if="modelValue==='bookboll_credit'" class="refund-method-hint">Your refund keeps its original amount and currency. Use it on eligible bookings in the same currency. Credit cannot be withdrawn as cash.</p>
  <p v-else class="refund-method-hint">Bank timing starts after the refund is issued and may vary.</p>
  <p v-if="!credit?.available" class="refund-method-hint">{{staff&&credit?.reason?credit.reason:credit?.customer_reason||'Instant credit is currently unavailable for this payment.'}}</p>
  <label v-if="modelValue==='bookboll_credit'" class="refund-consent"><input type="checkbox" :checked="agreed" :disabled="busy" @change="emit('update:agreed',$event.target.checked)"/><span>{{staff?'The customer agreed to receive nonwithdrawable Bookboll credit.':'I agree to receive Bookboll credit for future bookings instead of a bank refund.'}}</span></label>
</template>
<style scoped>
.refund-methods{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:18px 0;container-type:inline-size}
.refund-method{display:flex;flex-direction:column;align-items:stretch;gap:9px;border:1px solid #dfe7e9;border-radius:14px;background:#fff;padding:17px;text-align:left;color:#172b33;cursor:pointer;font:inherit;min-width:0;transition:border-color .15s,background .15s}
.refund-method:hover:not(:disabled){border-color:var(--method-color)}.refund-method:focus-visible{outline:3px solid var(--method-color);outline-offset:3px}.credit{--method-color:#0f766e;--method-tint:#edf8f5}.bank{--method-color:#245cf6;--method-tint:#f1f5ff}.refund-method.selected{border:2px solid var(--method-color);padding:16px;background:var(--method-tint)}
.method-top{display:flex;align-items:center;justify-content:space-between;color:var(--method-color);height:32px}.method-top>svg:first-child{box-sizing:content-box;padding:7px;border-radius:9px;background:var(--method-tint)}.refund-method strong{font-size:14px;line-height:1.4}.method-speed{display:flex;align-items:center;gap:4px;color:var(--method-color);font-size:11px;font-weight:650;line-height:1.4}.refund-method b{font-size:24px;line-height:1.3;margin:4px 0;overflow-wrap:anywhere}.method-note{font-size:12px;line-height:1.55;color:#5e747f}.refund-method:disabled{cursor:default;opacity:.6}.refund-method-hint{font-size:12px!important;line-height:1.6;color:#5e747f;margin:10px 0!important}.refund-consent{display:flex!important;align-items:flex-start;gap:10px;padding:13px;border:1px solid #cce6e0;border-radius:10px;background:#f1faf7;font-size:12px!important;line-height:1.6;cursor:pointer}.refund-consent input{width:18px!important;height:18px;margin-top:2px;flex-shrink:0;accent-color:#0f766e}
@media(max-width:540px){.refund-methods{grid-template-columns:1fr}.refund-method{display:grid;grid-template-columns:minmax(0,1fr) auto;column-gap:10px;row-gap:6px;padding:14px}.refund-method.selected{padding:13px}.method-top{grid-column:1/-1}.refund-method strong,.method-speed{grid-column:1}.refund-method b{grid-column:2;grid-row:2/4;font-size:22px;align-self:center}.method-note{grid-column:1/-1}.refund-method strong{font-size:13px}.method-speed{font-size:10px}}
@media(max-width:360px){.refund-method{grid-template-columns:1fr}.refund-method b{grid-column:1;grid-row:auto;font-size:22px}.refund-method strong{font-size:14px}.method-speed{font-size:11px}}
@media(prefers-reduced-motion:reduce){.refund-method{transition:none}}
</style>
