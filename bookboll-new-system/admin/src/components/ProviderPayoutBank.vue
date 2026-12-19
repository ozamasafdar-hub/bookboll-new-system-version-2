<script setup>
import {computed,ref,watch} from 'vue'
import {ArrowRight,RefreshCw,ShieldCheck} from 'lucide-vue-next'
import PayoutBankDrawer from './PayoutBankDrawer.vue'
import PayoutRecipient from './PayoutRecipient.vue'
import BusinessBankFields from '../../../shared/BusinessBankFields.vue'

const props=defineProps({business:Object,source:Object,countries:Array,currency:String,save:Function,preview:Boolean})
const emit=defineEmits(['close','saved'])
const step=ref(props.source.bank_last4?'current':'edit')
const bank=ref({country:props.source.bank_country||'',bank_name:'',holder:'',iban:'',account:'',routing:'',swift:''})
const auto=ref(props.source.auto_payout??true)
const confirmed=ref(false), busy=ref(false), error=ref('')
const heading=computed(()=>step.value==='current'?'Receiving bank':step.value==='review'?'Review bank details':props.source.bank_last4?'Replace bank account':'Add bank account')
const backLabel=computed(()=>step.value==='review'||(step.value==='edit' && props.source.bank_last4)?'Back':'Cancel')
watch(()=>bank.value.country,()=>{
  Object.assign(bank.value,{iban:'',account:'',routing:'',swift:'',bank_name:''})
  confirmed.value=false
  error.value=''
})
function back(){
  if(busy.value)return
  error.value=''
  confirmed.value=false
  if(step.value==='review') step.value='edit'
  else if(step.value==='edit' && props.source.bank_last4) step.value='current'
  else emit('close')
}
function review(){
  error.value=''
  if(!bank.value.bank_name.trim() || !bank.value.holder.trim() || !(bank.value.account||bank.value.iban).trim()){
    error.value='Enter the bank, account holder and account number.'
    return
  }
  step.value='review'
}
async function submit(){
  if(busy.value||!confirmed.value||step.value!=='review')return
  busy.value=true
  try {
    await props.save({bank:{...bank.value},auto_payout:auto.value,confirmed:true})
    error.value=''
    emit('saved')
  } catch(e) {
    error.value=e.message
    confirmed.value=false
    step.value='edit'
  } finally {busy.value=false}
}
</script>
<template>
  <PayoutBankDrawer :title="heading" :wallet="business.name" :preview="preview" :busy="busy" :error="error" :back="backLabel" @back="back" @close="emit('close')">
    <template v-if="step==='current'">
      <PayoutRecipient :bank="{...source,...source.recipient}" :currency="currency" label="Current receiving bank"/>
      <p>{{auto?'Automatic payout requests are on.':'Automatic payout requests are off.'}}</p>
    </template>
    <form v-else-if="step==='edit'" id="provider-bank-form" autocomplete="off" @submit.prevent="review">
      <BusinessBankFields :form="bank" :countries="countries" country-first/>
      <label v-if="bank.country" class="bank-check"><input type="checkbox" v-model="auto"/>Request payouts automatically when eligible</label>
    </form>
    <template v-else>
      <PayoutRecipient :bank="bank" :currency="currency" label="New receiving bank"/>
      <p>{{auto?'Automatic requests on':'Automatic requests off'}} · Existing payout requests keep their saved bank.</p>
      <label class="bank-check"><input type="checkbox" :disabled="busy" v-model="confirmed"/>I confirm this account belongs to {{business.name}} and accepts {{currency}} payouts.</label>
    </template>
    <template #actions>
      <button v-if="step==='current'" class="btn btn-primary" type="button" @click="step='edit'"><RefreshCw :size="16"/>Replace bank account</button>
      <button v-else-if="step==='edit'" class="btn btn-primary" type="submit" form="provider-bank-form" :disabled="!bank.country">Review details <ArrowRight :size="16"/></button>
      <button v-else class="btn btn-primary" type="button" :disabled="busy||!confirmed" @click="submit"><ShieldCheck :size="16"/>{{busy?'Saving…':'Save bank account'}}</button>
    </template>
  </PayoutBankDrawer>
</template>
