<script setup>
import {computed} from 'vue'
import {Landmark} from 'lucide-vue-next'
const props=defineProps({bank:{type:Object,required:true},currency:String,label:String})
const tail=computed(()=>String(props.bank.last4 || props.bank.bank_last4 || props.bank.account || props.bank.iban || '').replace(/\s/g,'').slice(-4))
const route=computed(()=>[props.bank.country||props.bank.bank_country,props.bank.currency||props.currency,tail.value && '•••• '+tail.value].filter(Boolean).join(' · '))
</script>
<template>
 <div class="recipient-card">
  <span class="bank-icon"><Landmark :size="19" aria-hidden="true"/></span>
  <div>
   <small v-if="label">{{label}}</small>
   <strong>{{bank.holder || bank.bank_name || 'Receiving bank'}}</strong>
   <span v-if="bank.holder && bank.bank_name">{{bank.bank_name}}</span>
   <span v-if="route">{{route}}</span>
  </div>
  <slot/>
 </div>
</template>
<style scoped>
.recipient-card{display:flex;align-items:center;gap:12px;flex-wrap:wrap;border-radius:12px;padding:14px;background:var(--surface-alt,var(--surface));border:1px solid var(--border);line-height:1.5;color:var(--text)}
.bank-icon{flex:none;display:grid;place-items:center;width:38px;height:38px;color:var(--info-ink);background:var(--info-bg);border-radius:11px}
.recipient-card>div{flex:1 1 148px;min-width:0;overflow-wrap:anywhere;display:grid;font-size:14px}
.recipient-card div span,.recipient-card small{font-size:13px;color:var(--text-secondary)}
.recipient-card small{font-size:12px;font-weight:600}
</style>
