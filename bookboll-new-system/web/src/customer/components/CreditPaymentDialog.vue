<script setup>
import { ref, watch, nextTick } from 'vue'
import { CreditCard, X, Wallet } from 'lucide-vue-next'
import BookingCredit from './BookingCredit.vue'
const props=defineProps({open:Boolean,title:String,currency:String,amount:Number,busy:Boolean,error:String})
const emit=defineEmits(['close','pay'])
const dialog=ref(null),selected=ref(false),quote=ref(null),credit=ref(0)
const money=n=>new Intl.NumberFormat(undefined,{style:'currency',currency:props.currency||'AUD',currencyDisplay:'code'}).format(n)
watch(()=>props.open,async open=>{await nextTick();if(open){selected.value=false;quote.value=null;credit.value=0;dialog.value?.showModal()}else dialog.value?.close()})
</script>
<template>
  <dialog ref="dialog" class="credit-pay-dialog" @cancel.prevent="!busy && emit('close')">
    <header><span class="cp-icon"><Wallet :size="22"/></span><div><h2>Membership payment</h2><p>{{title}}</p></div><button type="button" :disabled="busy" aria-label="Close" @click="emit('close')"><X :size="20"/></button></header>
    <main v-if="open">
      <div class="cp-total"><span>Amount due</span><strong>{{money(amount)}}</strong></div>
      <BookingCredit checkout purpose="membership" :currency="currency" :due-now="amount" v-model="selected" @quote="quote=$event" @amount="credit=$event"/>
      <div v-if="selected" class="cp-split"><span>Bookboll credit <b>{{money(credit)}}</b></span><span>Pay online <b>{{money(Math.max(0,amount-credit))}}</b></span></div>
      <p v-if="error" role="alert" class="cp-error">{{error}}</p>
    </main>
    <footer><button type="button" :disabled="busy" @click="emit('pay',selected?quote:null)"><CreditCard :size="18"/>{{busy?'Confirming…':selected && credit>=amount?'Pay with credit':'Continue to payment'}}</button></footer>
  </dialog>
</template>
<style scoped>
.credit-pay-dialog{padding:0;width:min(460px,calc(100% - 24px));max-height:calc(100dvh - 32px);border:1px solid var(--border);border-radius:22px;background:var(--panel,#fff);color:var(--text);box-shadow:0 24px 80px #0f172a30}.credit-pay-dialog::backdrop{background:#0f172a80;backdrop-filter:blur(3px)}header{display:flex;align-items:center;gap:12px;padding:22px;border-bottom:1px solid var(--border)}header>div{min-width:0;flex:1}h2{font-size:18px;margin:0}header p{font-size:13px;margin:5px 0 0;color:var(--text-muted);overflow-wrap:anywhere}.cp-icon{display:grid;place-items:center;width:44px;height:44px;border-radius:14px;background:#e9efff;color:#245de9}header button{background:var(--panel-soft,#f3f5f8);border:0;border-radius:12px;width:40px;height:40px;color:inherit}main{padding:22px;overflow:auto;max-height:calc(100dvh - 240px)}.cp-total,.cp-split span{display:flex;justify-content:space-between;gap:12px;align-items:center}.cp-total strong{font-size:24px}.cp-split{display:grid;gap:12px;padding:16px;background:var(--panel-soft,#f6f8fb);border-radius:12px;font-size:14px}.cp-error{color:var(--danger-ink,#a62539);font-size:13px}footer{padding:18px 22px;border-top:1px solid var(--border)}footer button{display:flex;align-items:center;justify-content:center;gap:8px;min-height:48px;width:100%;border:0;border-radius:12px;background:var(--brand,#2462f5);color:#fff;font-weight:650;font-size:14px}button{cursor:pointer}button:disabled{opacity:.6;cursor:wait}@media(max-width:380px){header,main,footer{padding:16px}.cp-total strong{font-size:21px}}
</style>
