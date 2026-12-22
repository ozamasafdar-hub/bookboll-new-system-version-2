<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { Link2, Layers, Split, Clock, CalendarDays, CircleAlert } from 'lucide-vue-next'
import PickerSelect from './PickerSelect.vue'
import { fmt12 } from '../lib/slots.js'
const props=defineProps({rows:{type:Array,required:true},currency:{type:String,required:true},rate:{type:Number,default:5}})
const emit=defineEmits(['change'])
const root=ref(null),showErrors=ref(false)
const moneyFormat=computed(()=>{try{return new Intl.NumberFormat(undefined,{style:'currency',currency:props.currency})}catch{return null}})
const amountInvalid=value=>!Number.isFinite(Number(value))||Number(value)<=0
const validationMessage=computed(()=>!moneyFormat.value?'The venue currency could not be loaded. Re-select the venue and try again.':!chosen.value.length?'Select at least one booking below.':mode.value==='combined'&&amountInvalid(total.value)?'Enter an amount greater than zero.':mode.value==='separate'&&chosen.value.some(r=>amountInvalid(amounts.value[r.index]))?'Enter an amount greater than zero for each selected booking.':'')
function validate(){showErrors.value=true;nextTick(()=>{const target=root.value?.querySelector('[aria-invalid="true"]')||root.value?.querySelector('input');target?.scrollIntoView({block:'center',behavior:'smooth'});target?.focus({preventScroll:true})});return !validationMessage.value}
defineExpose({validate})
const selected=ref([]),mode=ref('combined'),total=ref(0),amounts=ref({}),timeout=ref('never')
const expiryOptions=[{value:'never',label:'Never',sub:'Keep unpaid bookings for payment on arrival'},{value:'10',label:'10 minutes'},{value:'30',label:'30 minutes'},{value:'60',label:'1 hour'}]
watch(()=>props.rows,rows=>{selected.value=rows.filter(r=>r.amount>0).map(r=>r.index);amounts.value=Object.fromEntries(rows.map(r=>[r.index,r.amount]))},{immediate:true})
const chosen=computed(()=>props.rows.filter(r=>selected.value.includes(r.index)))
const minorUnits = computed(() => 10 ** (moneyFormat.value?.resolvedOptions().maximumFractionDigits ?? 2))
watch([chosen, minorUnits], ([rows, factor]) => {
  total.value = rows.reduce((sum, r) => sum + Math.round(r.amount * factor), 0) / factor
}, {immediate:true})
const money=n=>moneyFormat.value?.format(n) ?? new Intl.NumberFormat(undefined,{maximumFractionDigits:2}).format(n)
const allocation=computed(()=>{
  if(mode.value==='separate')return chosen.value.map(r=>({...r,collect:Number(amounts.value[r.index])||0}))
  const f=minorUnits.value
  const minor=Math.round(Number(total.value)*f),sum=chosen.value.reduce((s,r)=>s+Math.round(r.amount*f),0)
  if(!sum||!Number.isFinite(minor)||minor<=0)return chosen.value.map(r=>({...r,collect:0}))
  const rows=chosen.value.map(r=>{const exact=minor*Math.round(r.amount*f)/sum;return {...r,minor:Math.floor(exact),fraction:exact-Math.floor(exact)}})
  let left=minor-rows.reduce((s,r)=>s+r.minor,0)
  for(const r of [...rows].sort((a,b)=>b.fraction-a.fraction||a.index-b.index)){if(left--<=0)break;r.minor++}
  return rows.map(r=>({...r,collect:r.minor/f}))
})
watch([allocation,mode,timeout,moneyFormat],()=>emit('change',{
  valid:!!moneyFormat.value&&allocation.value.length>0&&allocation.value.every(r=>r.collect>0&&Number.isFinite(r.collect)),
  mode:mode.value,slot_indices:chosen.value.map(r=>r.index),amount:Number(total.value),amounts:Object.fromEntries(chosen.value.map(r=>[r.index,amounts.value[r.index]])),
  cancel_after_minutes:timeout.value==='never'?null:Number(timeout.value),
}),{immediate:true})
</script>
<template>
  <section ref="root" class="bls" aria-label="Payment link settings">
    <div class="bls-heading"><Link2 :size="20"/><div><strong>Online payment link</strong><small>Copy and share after creating the bookings.</small></div></div>
    <p v-if="!moneyFormat" class="bls-error" role="alert">The venue currency could not be loaded. Re-select the venue and try again.</p>
    <span class="bls-fee">{{rate}}% Bookboll fee + payment processing fees</span>
    <fieldset class="bls-mode"><legend>Link type</legend><button type="button" :aria-pressed="mode==='combined'" @click="mode='combined'"><Layers :size="20"/><strong>Combined link</strong><small>One checkout</small></button><button type="button" :aria-pressed="mode==='separate'" @click="mode='separate'"><Split :size="20"/><strong>Separate links</strong><small>One per booking</small></button></fieldset>
    <label v-if="mode==='combined'" class="bls-total">Amount to collect ({{currency}})<input v-model="total" :aria-invalid="showErrors && chosen.length>0 && amountInvalid(total)" :aria-describedby="showErrors && chosen.length>0 && amountInvalid(total)?'bls-total-error':undefined" type="number" min="0" step="any" inputmode="decimal"/><small>Split proportionally across selected bookings.</small><span v-if="showErrors && chosen.length>0 && amountInvalid(total)" id="bls-total-error" class="bls-error" role="alert">Enter an amount greater than zero.</span></label>
    <h3>Bookings to include <span>{{chosen.length}} / {{rows.length}}</span></h3>
    <p v-if="showErrors && !chosen.length" id="bls-selection-error" class="bls-error" role="alert">Select at least one booking below.</p>
    <div class="bls-list" :class="{'bls-invalid':showErrors && !chosen.length}" tabindex="0" role="region" aria-label="Bookings for payment link">
      <article v-for="r in rows" :key="r.index" :class="{muted:!selected.includes(r.index)}">
        <label class="bls-booking">
          <input v-model="selected" type="checkbox" :aria-invalid="showErrors && !chosen.length"
            :aria-describedby="showErrors && !chosen.length?'bls-selection-error':undefined"
            :value="r.index" :disabled="r.amount<=0"
            :aria-label="['Include', r.date, fmt12(r.start_time), r.label].filter(Boolean).join(' ')"/>
          <CalendarDays :size="17"/>
          <span>
            <strong>{{r.date}}</strong>
            <small>{{fmt12(r.start_time)}}–{{fmt12(r.end_time)}}</small>
            <small v-if="r.label">{{r.label}}</small>
          </span>
          <b>{{money(r.amount)}}</b>
        </label>
        <template v-if="selected.includes(r.index)">
          <label v-if="mode==='separate'" class="bls-amount">Collect ({{currency}})<input v-model="amounts[r.index]" :aria-invalid="showErrors && amountInvalid(amounts[r.index])" :aria-describedby="showErrors && amountInvalid(amounts[r.index])?'bls-amount-error-'+r.index:undefined" type="number" min="0" step="any" inputmode="decimal"/><span v-if="showErrors && amountInvalid(amounts[r.index])" :id="'bls-amount-error-'+r.index" class="bls-error" role="alert">Enter an amount greater than zero.</span></label>
          <template v-for="a in allocation.filter(a=>a.index===r.index)" :key="a.index"><div v-if="mode==='combined'" class="bls-allocation">Via this link <b>{{money(a.collect)}}</b></div><div v-if="a.collect<r.amount" class="bls-balance">Remaining on arrival <b>{{money(r.amount-a.collect)}}</b></div><div v-else-if="a.collect>r.amount" class="bls-increase">New total after payment <b>{{money(a.collect)}}</b></div></template>
        </template>
        <small v-else class="bls-excluded">{{r.amount>0?'Stays payable on arrival · no timer':'No payment due'}}</small>
      </article>
    </div>
    <div class="bls-expiry"><label for="booking-link-expiry"><Clock :size="17"/>Cancel unpaid bookings after</label><PickerSelect input-id="booking-link-expiry" v-model="timeout" :options="expiryOptions" aria-label="Cancel unpaid bookings after"/><p v-if="timeout!=='never'" class="bls-warning"><CircleAlert :size="18"/><span>Timer starts when links are created. Unpaid selected bookings are cancelled automatically. Paying the requested amount keeps the booking.</span></p><p v-else class="bls-helper">No automatic cancellation. Collect on arrival if the link is not paid.</p></div>
  </section>
</template>
<style scoped>
.bls-error{display:block;color:#b42318;font-size:12px;font-weight:500;line-height:1.5;margin:8px 0}.bls input[aria-invalid=true],.bls .bls-invalid{border-color:#d92d20;box-shadow:0 0 0 1px #d92d20;background:#fff8f7}

.bls{border:1px solid #cbdcf5;border-radius:14px;padding:18px;background:var(--surface,#fff);margin-top:16px}.bls *{box-sizing:border-box}.bls-heading{display:flex;gap:10px;align-items:center;color:#2058bb}.bls-heading strong{font-size:15px}.bls-heading small{display:block;color:var(--text-muted,#61798a);font-size:12px;margin-top:5px;line-height:1.5}.bls-fee{display:inline-block;background:#fff1cd;color:#805008;font-size:11px;font-weight:600;padding:7px 9px;border-radius:6px;margin-top:14px;line-height:1.5}.bls-mode{border:0;padding:0;margin:20px 0;display:grid;grid-template-columns:1fr 1fr;gap:10px}.bls-mode legend,.bls-total,.bls-amount{font-size:13px;font-weight:600;margin-bottom:9px}.bls-mode button{display:grid;gap:7px;padding:14px;text-align:left;background:var(--surface,#fff);border:1px solid #dbe4ec;border-radius:10px;color:inherit;cursor:pointer}.bls-mode button[aria-pressed=true]{background:#edf4ff;border-color:#2463eb;box-shadow:0 0 0 1px #2463eb}.bls-mode svg{color:#2463eb}.bls-mode small{font-size:12px;color:#61798a}.bls-total{display:block}.bls input[type=number]{width:100%;min-width:0;border:1px solid #bacde2;border-radius:8px;background:var(--surface,#fff);color:inherit;padding:12px;font-size:18px;margin-top:8px}.bls-total small{display:block;font-size:11px;font-weight:400;color:#61798a;margin-top:6px}.bls h3{display:flex;justify-content:space-between;font-size:13px;margin:22px 0 10px}.bls h3 span{color:#61798a}.bls-list{max-height:290px;overflow:auto;overscroll-behavior:contain;scrollbar-gutter:stable;border:1px solid #dbe4ec;border-radius:10px}.bls-list article{padding:12px;border-bottom:1px solid #dbe4ec}.bls-list article:last-child{border:0}.bls-booking{display:flex;align-items:center;gap:8px;cursor:pointer}.bls-booking input{width:17px;height:17px;accent-color:#2463eb;flex:none}.bls-booking svg{color:#61798a;flex:none}.bls-booking span{flex:1;min-width:0}.bls-booking strong,.bls-booking b{font-size:12px}.bls-booking small{display:block;font-size:11px;color:#61798a;margin-top:5px}.bls-booking b{white-space:nowrap}.bls-amount{display:block;margin-top:12px}.bls-allocation,.bls-balance,.bls-increase{display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;font-size:11px;margin-top:10px;padding:8px;border-radius:6px}.bls-balance{background:#fff4cf;color:#805008}.bls-increase{background:#eaf2ff;color:#1957b7}.bls-excluded{display:block;margin:8px 0 0 25px;color:#61798a;font-size:11px}.bls-expiry{border-top:1px solid #dbe4ec;margin-top:20px;padding-top:18px}.bls-expiry>label{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;margin-bottom:10px}.bls-warning{display:flex;gap:8px;background:#fff6df;color:#805008;padding:12px;border-radius:8px;font-size:12px;line-height:1.5}.bls-warning svg{flex:none}.bls-helper{color:#61798a;font-size:12px;line-height:1.5}.bls :focus-visible{outline:3px solid #abc6ff;outline-offset:2px}@media(max-width:400px){.bls{padding:12px}.bls-mode button{padding:10px}.bls-booking{display:grid;grid-template-columns:17px 17px minmax(0,1fr);gap:8px}.bls-booking strong{white-space:nowrap}.bls-booking b{grid-column:3;margin:0}.bls-heading>svg{flex:none}.bls-list{max-height:260px}}
</style>
