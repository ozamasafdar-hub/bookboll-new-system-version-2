<script setup>
import {walletMoney as money} from '../lib/walletDirectory.js'
import {ArrowUpRight,Clock3,Wallet,Landmark,ChevronDown} from 'lucide-vue-next'
defineProps({title:String,available:Number,balances:Object,testing:Boolean})
defineEmits(['transactions','payouts','advances'])
</script>
<template>
 <section class="wallet-overview" aria-label="Wallet balance and payouts">
  <article class="wallet-balance">
   <span><Wallet :size="17"/>{{title}}</span>
   <strong>{{money(available)}}</strong>
   <slot name="action"/>
  </article>
  <article>
   <span><Clock3 :size="17"/>Under process</span>
   <strong>{{money(balances.under_process_minor)}}</strong>
   <details v-if="!testing">
    <summary>View breakdown <ChevronDown :size="14"/></summary>
    <dl><div><dt>Awaiting settlement</dt><dd>{{money(balances.under_process_minor)}}</dd></div></dl>
    <button @click="$emit('transactions')">Pending transactions <ArrowUpRight :size="14"/></button>
    <section class="recoveries">
     <b>To recover from providers</b>
     <small>Separate from pending and available funds.</small>
     <dl>
      <div><dt>Advanced</dt><dd>{{money(balances.advanced_minor)}}</dd></div>
      <div><dt>Recovered</dt><dd>{{money(balances.recovered_minor)}}</dd></div>
      <div><dt>Still owed</dt><dd>{{money(balances.provider_advances_minor)}}</dd></div>
     </dl>
     <button @click="$emit('advances')">View recoveries <ArrowUpRight :size="14"/></button>
    </section>
   </details>
  </article>
  <article>
   <span><Landmark :size="17"/>In transfer</span>
   <strong>{{money(balances.in_transfer_minor ?? balances.reserved_minor)}}</strong>
   <button @click="$emit('payouts')">Payout history <ArrowUpRight :size="14"/></button>
  </article>
 </section>
</template>
<style scoped>
.wallet-overview{display:grid;grid-template-columns:1.1fr 1fr 1fr;gap:1px;background:var(--border);border:1px solid var(--border);border-radius:14px;overflow:hidden;font-variant-numeric:tabular-nums}
article{display:flex;flex-direction:column;gap:10px;min-width:0;background:var(--surface);padding:20px;align-items:flex-start;font-size:13px;overflow-wrap:anywhere}
.wallet-balance{border-inline-start:3px solid var(--primary);background:color-mix(in srgb,var(--primary) 4%,var(--surface))}
span,button,summary{display:flex;align-items:center;gap:7px;font-weight:600}
span{color:var(--text-secondary)}span svg{color:var(--info-ink)}
strong{font-size:clamp(20px,2vw,27px);letter-spacing:-.5px}
button,summary{cursor:pointer;background:none;border:0;color:var(--info-ink);font-size:13px;min-height:42px;padding:0;list-style:none}
details{width:100%}details[open] summary svg{transform:rotate(180deg)}
dl{margin:5px 0}dl div{display:flex;justify-content:space-between;gap:6px;padding:4px 0;flex-wrap:wrap}
dd{margin:0;font-weight:650}small{display:block;font-size:12px;margin:5px 0;color:var(--text-secondary);line-height:1.5}
.recoveries{border-top:1px solid var(--border);padding-top:14px;margin-top:6px}
@media(max-width:960px){.wallet-overview{grid-template-columns:1fr 1fr}.wallet-balance{grid-column:1/-1;display:grid;grid-template-columns:1fr auto;align-items:center}.wallet-balance span{grid-column:1/-1}article{padding:14px}}
@media(max-width:540px){.wallet-overview{grid-template-columns:1fr}.wallet-balance{display:flex;align-items:flex-start}article{gap:5px}strong{font-size:23px}}
</style>
