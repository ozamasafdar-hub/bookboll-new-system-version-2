<script setup>
import {computed} from 'vue'
import {movement,traceAmounts} from '../lib/walletMovements.js'
import {walletMoney} from '../lib/walletDirectory.js'

const props=defineProps({row:{type:Object,required:true}, ledger:{type:String,required:true}, currency:{type:String,default:'AUD'},factor:{type:Number,default:100}})
const trace=computed(()=>traceAmounts(props.row))
const info=computed(()=>movement(props.row,props.ledger))
const money=n=>walletMoney(n,props.currency,props.factor)
const owner=computed(()=>({company:'Bookboll balance',provider:'Provider wallet',pool:'Protected credit pool',cash:'Bank activity'})[props.ledger])
const reference=computed(()=>props.row.payment_ref || props.row.payment?.payment_id || (props.row.payment_id?'Payment #'+props.row.payment_id:null))
</script>
<template>
 <section class="movement-trace" aria-label="Balance history">
  <header><b>{{info[1]}}</b><span>{{owner}}</span></header>
  <p>{{info[2]}}</p>
  <dl v-if="trace">
   <dt>Before</dt><dd>{{money(trace.before)}}</dd>
   <dt>Change</dt><dd :class="{gain:trace.delta>0,loss:trace.delta<0}">{{trace.delta>0?'+':''}}{{money(trace.delta)}}</dd>
   <dt>After</dt><dd :class="{loss:trace.after<0}">{{money(trace.after)}}</dd>
  </dl>
  <p v-if="trace && ledger==='provider'" class="order-note">Balances follow posting order. Transaction dates can differ.</p>
  <footer v-if="reference || row.credit_id || row.id">
   <span v-if="reference">{{reference}}</span>
   <span v-if="row.credit_id">Credit #{{row.credit_id}}</span>
   <span v-else-if="row.id && row.type!=='receipt'">Record #{{row.id}}</span>
   <time v-if="row.created_at" :datetime="row.created_at">{{new Date(row.created_at).toLocaleString()}}</time>
  </footer>
 </section>
</template>
<style scoped>
.movement-trace{padding:15px 16px;border:1px solid var(--border);background:var(--bg);border-radius:12px;font-size:13px;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
header,footer{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px 14px}
header span,footer,.order-note{color:var(--text-secondary);font-size:12px}
p{line-height:1.55;margin:7px 0 0}
.movement-trace dl,footer{border-top:1px solid var(--border);padding-top:12px;margin:12px 0 0}
.movement-trace dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:8px 12px}
.movement-trace dd{margin:0;text-align:end;font-size:13px;font-weight:650}
.gain{color:var(--positive-ink)}.loss{color:var(--danger-ink)}
</style>
