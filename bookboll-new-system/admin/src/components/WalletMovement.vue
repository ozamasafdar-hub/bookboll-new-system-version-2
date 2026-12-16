<script setup>
import {computed} from 'vue'
import {ReceiptText,Percent,Wallet,ArrowUpRight,Undo2,HandCoins,Landmark,RotateCcw,History,LockKeyhole,LockOpen,Users,ArrowLeftRight,SlidersHorizontal} from 'lucide-vue-next'
import InfoTip from './InfoTip.vue'
import {movement,effect} from '../lib/walletMovements.js'
import {walletAmountTone} from '../lib/walletAmounts.js'

const props=defineProps({row:{type:Object,required:true},ledger:{type:String,required:true},title:String,explanation:String})
const icons={sale:ReceiptText,fee:Percent,issued:Wallet,spent:ArrowUpRight,refund:Undo2,recovery:HandCoins,advance:HandCoins,
  payout:Landmark,reversal:RotateCcw,history:History,hold:LockKeyhole,release:LockOpen,host:Users,exchange:ArrowLeftRight,adjustment:SlidersHorizontal}
const info=computed(()=>movement(props.row,props.ledger))
const tip=computed(()=>[info.value[0]==='history'?info.value[2]:props.explanation||info.value[2], effect(props.row,props.ledger)].filter(Boolean).join(' '))
</script>
<template>
 <span class="movement" :data-tone="walletAmountTone(row.amount_minor,true)">
  <span class="movement-icon"><component :is="icons[info[0]]" :size="16" aria-hidden="true"/></span>
  <span class="movement-name"><slot>{{title || info[1]}}</slot><small v-if="info[1]==='Historical fee'">Historical fee</small></span>
  <InfoTip class="movement-info" :label="'About '+(title || info[1])" :text="tip" :width="295"/>
 </span>
</template>
<style scoped>
.movement{display:flex;align-items:flex-start;gap:8px;min-width:0;line-height:1.45;text-align:start}
.movement-icon{width:29px;height:29px;flex:none;display:grid;place-items:center;border-radius:9px;background:var(--info-bg);color:var(--info-ink)}
.movement[data-tone=credit] .movement-icon{color:var(--positive-ink);background:var(--positive-bg)}
.movement[data-tone=debit] .movement-icon{color:var(--danger-ink);background:color-mix(in srgb,var(--danger-ink) 11%,var(--surface))}
.movement-name{font-weight:650;min-width:0;overflow-wrap:anywhere;padding-block:5px;color:var(--text)}
.movement-name small{display:block;color:var(--text-secondary);font-size:12px;font-weight:500}
.movement .movement-info{width:30px;height:30px;margin:0;border-radius:8px;flex:none}
.movement .movement-info:hover,.movement .movement-info:focus-visible{background:var(--info-bg);color:var(--info-ink)}
@media(max-width:700px){.movement .movement-info{height:40px;width:40px;margin-top:-5px}.movement{gap:6px}}
</style>
