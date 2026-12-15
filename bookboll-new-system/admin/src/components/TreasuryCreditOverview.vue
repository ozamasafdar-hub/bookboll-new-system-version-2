<script setup>
import { computed } from 'vue'
import { ChartNoAxesCombined, HandCoins, LockKeyhole, ChevronDown, ArrowUpRight, Calculator } from 'lucide-vue-next'
import { walletMoney } from '../lib/walletDirectory.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'

const props=defineProps({ balances:Object })
const emit=defineEmits(['filter'])
const {can}=useCurrentUser()
const pool=computed(()=>props.balances.customer_credit_pool)
const money=v=>walletMoney(v??0,'AUD',100)
const buckets=computed(()=>[
 ['Cleared',pool.value.cleared_minor],
 ['Pending release',pool.value.pending_minor],
 ['At checkout',pool.value.reserved_minor],
 ['Returning to cards',pool.value.card_pending_minor],
 ...(pool.value.return_pending_minor ? [['Restoring credit',pool.value.return_pending_minor]] : []),
])
const lines=computed(()=>{
 const b=props.balances
 return [
  ['Statement balance',b.statement_minor],
  ['Pending funds and other holds',-b.uncleared_minor],
  ['Cash after holds',b.cash_minor],
  ['Pending bank transfers',b.credit_fx_reserved_minor-b.reserved_minor],
  ['Exchange rate allowance',-b.credit_fx_reserved_minor],
  ['Refund reserve',-b.reserve_minor],
  [b.negative_minor?'Shortfall':'Available for payout',b.negative_minor||b.available_minor],
 ].filter(([name,value])=>value||['Statement balance','Cash after holds','Available for payout'].includes(name))
})
</script>
<template>
<section class="credit-view" aria-label="Earnings and customer credit">
 <div class="figures">
  <article><span><ChartNoAxesCombined/>Net sales earnings</span><strong :class="{'wallet-negative':balances.sales_net_minor<0}">{{money(balances.sales_net_minor)}}</strong><small>All sales, including pending income</small></article>
  <article><span><HandCoins/>Providers owe Bookboll</span><strong>{{money(balances.provider_advances_minor)}}</strong><button class="link" @click="emit('filter','advance')">View advances <ArrowUpRight/></button></article>
 </div>
 <section class="protected" aria-label="Protected customer credit">
  <div class="pool-heading">
   <LockKeyhole :size="19"/>
   <div><b>Protected customer credit</b><p>100% excluded from company and provider payouts.</p></div>
   <strong>{{money(pool.protected_minor)}}</strong>
  </div>
  <dl class="buckets"><div v-for="[name,value] in buckets" :key="name"><dt>{{name}}</dt><dd>{{money(value)}}</dd></div></dl>
  <div class="pool-links">
   <button class="link" @click="emit('filter','credit')">View pool activity <ArrowUpRight/></button>
   <router-link v-if="can(CAP.VIEW_CUSTOMER_WALLETS)" to="/customer-wallets" class="link">Customer wallets <ArrowUpRight/></router-link>
  </div>
 </section>
 <details>
  <summary><Calculator :size="16"/>How the payout balance is calculated <ChevronDown :size="16"/></summary>
  <div class="calculation">
   <div><b>Bookboll earnings</b><p>The statement includes cleared and pending earnings. Customer credit stays in its own ledger. When customers spend it, only Bookboll’s share enters this balance.</p></div>
   <dl><div v-for="[label,v] in lines" :key="label"><dt>{{label}}</dt><dd :class="{'wallet-negative':v<0}">{{money(v)}}</dd></div></dl>
  </div>
 </details>
</section>
</template>
<style scoped>
.credit-view{background:var(--surface);border:1px solid var(--border);border-radius:12px;margin:12px 0;overflow:hidden;font-size:13px;font-variant-numeric:tabular-nums}
.figures{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}.figures article{padding:20px;display:grid;align-content:start;gap:8px;border-inline-end:1px solid var(--border)}.figures article:last-child{border:0}
.figures span,.link,summary,.pool-heading,.pool-links{display:flex;gap:8px;align-items:center}.figures span,.credit-view small,.credit-view p{color:var(--text-secondary);line-height:1.55;margin:0}.figures span,.link{font-size:12px;font-weight:550}.figures svg,.link svg{width:16px;height:16px;flex-shrink:0;color:var(--primary)}.pool-heading svg{color:var(--positive-ink);flex-shrink:0}
.credit-view strong{font-size:clamp(16px,1.5vw,21px);letter-spacing:-.4px;overflow-wrap:anywhere}.link{color:var(--primary);background:none;border:0;padding:0;cursor:pointer;justify-self:start}
.protected,summary{padding:14px 20px;border-top:1px solid var(--border)}
.protected{background:color-mix(in srgb,var(--positive-ink) 5%,var(--surface))}
.pool-heading{gap:12px;flex-wrap:wrap}.pool-heading div{flex:1 1 175px}.pool-heading p{font-size:12px;margin-top:3px}
.buckets{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}
.buckets dt{font-size:12px;color:var(--text-secondary)}.buckets dd{font-weight:600;margin:4px 0 0;overflow-wrap:anywhere}
.pool-links{gap:8px 24px;flex-wrap:wrap}.link{min-height:36px}.link:focus-visible,summary:focus-visible{outline:2px solid var(--primary);outline-offset:-2px}
summary{cursor:pointer;list-style:none;font-weight:600}summary::-webkit-details-marker{display:none}summary svg:last-child{margin-inline-start:auto}details[open] summary svg:last-child{transform:rotate(180deg)}
.calculation{display:grid;grid-template-columns:1fr 1.3fr;gap:30px;padding:12px 20px 22px}.calculation strong{display:block;margin:8px 0}.calculation p{margin-bottom:12px}.calculation dl{margin:0}.calculation dl div{display:flex;justify-content:space-between;padding:6px 0;gap:12px}.calculation dl div:last-child{font-weight:bold;border-top:1px solid var(--border)}.calculation dd{margin:0;text-align:end}
@media(max-width:840px){.calculation{grid-template-columns:1fr;gap:8px}.buckets{grid-template-columns:1fr 1fr}}
@media(max-width:580px){.figures article{padding:14px 12px}.figures span{align-items:flex-start}.protected,.calculation,summary{padding-inline:14px}.pool-heading strong{flex-basis:100%}.link{min-height:42px}}
</style>
