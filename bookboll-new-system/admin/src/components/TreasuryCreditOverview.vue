<script setup>
import { computed, ref } from 'vue'
import { ChartNoAxesCombined, Wallet, Clock3, HandCoins, ShieldCheck, ChevronDown, ArrowUpRight, Calculator } from 'lucide-vue-next'
import WalletDrawer from './WalletDrawer.vue'
import { walletMoney } from '../lib/walletDirectory.js'
import { apiFetch } from '../lib/api.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'

const props=defineProps({ balances:Object, editable:Boolean })
const emit=defineEmits(['saved','filter'])
const {can}=useCurrentUser()
const pool=computed(()=>props.balances.customer_credit_pool)
const money=v=>walletMoney(v??0,'AUD',100)
const open=ref(false), draft=ref(0), previous=ref(0), saving=ref(false), error=ref('')
const valid=computed(()=>Number.isInteger(draft.value)&&draft.value>=0&&draft.value<=100)
const target=computed(()=>valid.value?Math.ceil(pool.value.cleared_unused_minor*draft.value/100):0)
const protectedAmount=computed(()=>Math.min(target.value,props.balances.operating_minor))
const lines=computed(()=>{
 const b=props.balances
 return [
  ['Statement balance',b.statement_minor],
  ['Pending funds and other holds',-b.uncleared_minor],
  ['Credit reserved at checkout',-pool.value.reserved_minor],
  ['Cash after holds',b.cash_minor],
  ['Pending bank transfers',b.credit_fx_reserved_minor-b.reserved_minor],
  ['Exchange rate allowance',-b.credit_fx_reserved_minor],
  ['Refund reserve',-b.reserve_minor],
  ['Customer credit reserve',-b.credit_reserve_minor],
  [b.negative_minor?'Shortfall':'Available for payout',b.negative_minor||b.available_minor],
 ].filter(([name,value])=>value||['Statement balance','Cash after holds','Available for payout'].includes(name))
})
function configure(){
 draft.value=previous.value=props.balances.credit_reserve_percent
 error.value=''; open.value=true
}
async function save(){
 if(!valid.value||saving.value||draft.value===previous.value)return
 saving.value=true;error.value=''
 try{
  const r=await apiFetch('/admin/bookboll-balance/credit-reserve',{method:'PUT',body:{percent:draft.value,previous:previous.value}})
  if(!r.success)throw Error(r.message||'Could not save the reserve.')
  open.value=false;emit('saved')
 }catch(e){error.value=e.message}finally{saving.value=false}
}
</script>
<template>
<section class="credit-view" aria-label="Earnings and customer credit">
 <div class="figures">
  <article><span><ChartNoAxesCombined/>Net sales earnings</span><strong :class="{'wallet-negative':balances.sales_net_minor<0}">{{money(balances.sales_net_minor)}}</strong><small>All sales, including pending income</small></article>
  <article><span><Wallet/>Cleared customer credit</span><strong>{{money(pool.cleared_unused_minor)}}</strong><small>Owed to customers</small></article>
  <article><span><Clock3/>Pending customer credit</span><strong>{{money(pool.pending_unused_minor)}}</strong><small>Awaiting release or settlement</small></article>
  <article><span><HandCoins/>Providers owe Bookboll</span><strong>{{money(balances.provider_advances_minor)}}</strong><button class="link" @click="emit('filter','advance')">View advances <ArrowUpRight/></button></article>
 </div>
 <div class="reserve">
  <ShieldCheck :size="21"/>
  <div><b>Credit reserve · {{balances.credit_reserve_percent}}%</b>
   <p>{{money(balances.credit_reserve_minor)}} set aside from company payouts<span v-if="balances.credit_reserve_target_minor>balances.credit_reserve_minor"> · Target {{money(balances.credit_reserve_target_minor)}}</span></p>
  </div>
  <button v-if="editable" class="btn" @click="configure">Edit reserve</button>
 </div>
 <details>
  <summary><Calculator :size="16"/>How the payout balance is calculated <ChevronDown :size="16"/></summary>
  <div class="calculation">
   <div><b>Customer credit outstanding</b><strong>{{money(pool.outstanding_minor)}}</strong>
    <p>Includes {{money(pool.reserved_minor)}} in checkout. Cleared credit can fund company payouts unless you set it aside. When customers spend credit, the provider’s share comes out of this balance.</p>
    <router-link v-if="can(CAP.VIEW_CUSTOMER_WALLETS)" to="/customer-wallets" class="link">Customer wallets <ArrowUpRight/></router-link>
   </div>
   <dl><div v-for="[label,v] in lines" :key="label"><dt>{{label}}</dt><dd :class="{'wallet-negative':v<0}">{{money(v)}}</dd></div></dl>
  </div>
 </details>
</section>
<WalletDrawer v-if="open" title="Customer credit reserve" subtitle="Company payouts" @close="!saving&&(open=false)">
 <form class="reserve-editor" @submit.prevent="save">
  <p>Choose how much cleared customer credit to protect from company withdrawals. Customers can still use their full credit. Provider payouts stay the same.</p>
  <label for="credit-percent">Share to protect (%)</label>
  <input id="credit-percent" v-model.number="draft" type="number" inputmode="numeric" min="0" max="100" step="1" required/>
  <div class="presets"><button v-for="n in [0,25,50,75,100]" :key="n" type="button" :aria-pressed="draft===n" @click="draft=n">{{n}}%</button></div>
  <template v-if="valid">
   <dl aria-live="polite">
    <dt>Cleared credit</dt><dd>{{money(pool.cleared_unused_minor)}}</dd>
    <dt>Protected now</dt><dd>{{money(balances.credit_reserve_minor)}}</dd>
    <dt>Protected after saving</dt><dd>{{money(protectedAmount)}}</dd>
    <dt>Available for payout</dt><dd><strong>{{money(balances.operating_minor-protectedAmount)}}</strong></dd>
   </dl>
   <p v-if="target>protectedAmount" class="warning">Current funds are {{money(target-protectedAmount)}} below the target. Future funds will fill the gap first.</p>
   <p v-else>The amount updates automatically as customers earn, spend or return credit.</p>
  </template>
  <p v-else role="alert">Enter a whole number from 0 to 100.</p>
  <p v-if="error" role="alert">{{error}}</p>
  <footer><button type="button" class="btn" :disabled="saving" @click="open=false">Cancel</button><button class="btn btn-primary" :disabled="!valid||draft===previous||saving">{{saving?'Saving…':'Save reserve'}}</button></footer>
 </form>
</WalletDrawer>
</template>
<style scoped>
.credit-view{background:var(--surface);border:1px solid var(--border);border-radius:12px;margin:12px 0;overflow:hidden;font-size:13px;font-variant-numeric:tabular-nums}
.figures{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))}.figures article{padding:20px;display:grid;align-content:start;gap:8px;border-inline-end:1px solid var(--border)}.figures article:last-child{border:0}
.figures span,.link,summary,.reserve,footer,.presets{display:flex;gap:8px;align-items:center}.figures span,.credit-view small,.credit-view p,.reserve-editor p{color:var(--text-secondary);line-height:1.55;margin:0}.figures span,.link{font-size:12px;font-weight:550}.figures svg,.link svg{width:16px;height:16px;flex-shrink:0;color:var(--primary)}.figures article:nth-child(2) svg,.reserve>svg{color:var(--positive-ink)}.figures article:nth-child(3) svg{color:var(--warning-ink)}
.credit-view strong{font-size:clamp(16px,1.5vw,21px);letter-spacing:-.4px;overflow-wrap:anywhere}.link{color:var(--primary);background:none;border:0;padding:0;cursor:pointer;justify-self:start}
.reserve,summary{padding:13px 20px;border-top:1px solid var(--border)}.reserve{gap:12px;background:color-mix(in srgb,var(--positive-ink) 5%,var(--surface))}.reserve div{flex:1}.reserve p{font-size:12px;margin-top:3px}
summary{cursor:pointer;list-style:none;font-weight:600}summary::-webkit-details-marker{display:none}summary svg:last-child{margin-inline-start:auto}details[open] summary svg:last-child{transform:rotate(180deg)}
.calculation{display:grid;grid-template-columns:1fr 1.3fr;gap:30px;padding:12px 20px 22px}.calculation strong{display:block;margin:8px 0}.calculation p{margin-bottom:12px}.calculation dl{margin:0}.calculation dl div{display:flex;justify-content:space-between;padding:6px 0;gap:12px}.calculation dl div:last-child{font-weight:bold;border-top:1px solid var(--border)}.calculation dd{margin:0;text-align:end}
.reserve-editor{display:grid;gap:16px;font-size:14px}.reserve-editor label{font-weight:600}.reserve-editor input{padding:12px;background:var(--surface);border:1px solid var(--border);border-radius:8px;color:var(--text);font-size:18px;min-width:0;width:100%}.reserve-editor dl{padding:18px;background:var(--bg);border-radius:12px}.presets button{flex:1;min-height:42px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);cursor:pointer}.presets button[aria-pressed=true]{background:var(--primary);color:white}.reserve-editor [role=alert]{color:var(--danger-ink)}.reserve-editor .warning{color:var(--warning-ink)}footer{justify-content:flex-end}
@media(max-width:1050px){.figures{grid-template-columns:1fr 1fr}.figures article:nth-child(-n+2){border-bottom:1px solid var(--border)}.figures article{padding:15px}.calculation{grid-template-columns:1fr}}
@media(max-width:580px){.reserve{flex-wrap:wrap}.reserve div{flex-basis:75%}.figures article{padding:14px 12px}.figures span{align-items:flex-start}.reserve,.calculation,summary{padding-inline:14px}.presets{gap:4px}.presets button{padding-inline:3px}}
</style>
