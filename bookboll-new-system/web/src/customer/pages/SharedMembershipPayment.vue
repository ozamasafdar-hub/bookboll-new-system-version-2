<script setup>
import ServiceTerms from '../components/ServiceTerms.vue'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Dumbbell, CalendarDays, CreditCard, ArrowRight, CircleAlert, CheckCircle2, Clock3, Wallet, LoaderCircle } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
import BookingCredit from '../components/BookingCredit.vue'
import ProviderPoints from '../components/ProviderPoints.vue'
const reward=ref(null)
const due=computed(()=>Math.max(0,details.value.amount-(reward.value?.amount||0)))
useSeo({ title:'Membership payment', noindex:true, path:'/pay-membership' })
const route=useRoute(),router=useRouter()
const reference=new URLSearchParams(route.hash.slice(1)).get('reference') || window.history.state?.membershipPaymentReference || ''
if(reference) window.history.replaceState({...window.history.state,membershipPaymentReference:reference},'',window.location.pathname)
const details=ref(null),loading=ref(true),busy=ref(false),error=ref(''),selected=ref(false),quote=ref(null),credit=ref(0)
const open=computed(()=>details.value?.status==='open')
const paid=computed(()=>['paid','settling'].includes(details.value?.status))
const money=n=>new Intl.NumberFormat(undefined,{style:'currency',currency:details.value?.currency||'AUD',currencyDisplay:'code'}).format(n)
async function load(){
  loading.value=true
  try{const r=await apiFetch(`/membership-payment/${encodeURIComponent(reference)}`);if(!r.success)throw Error(r.message||'This payment link is unavailable.');details.value=r.data}
  catch(e){error.value=e.message}finally{loading.value=false}
}
onMounted(load)
async function pay(){
  if(busy.value || (selected.value&&!quote.value))return
  busy.value=true;error.value=''
  try{
    const r=await apiFetch(`/membership-payment/${encodeURIComponent(reference)}/checkout`,{method:'POST',body:{provider_reward:reward.value?.proof,credit_quote_id:selected.value?quote.value:null}})
    if(!r.success){if(r.status===409)await load();throw Error(r.message||'Could not start your payment.')}
    if(r.data.status==='paid'){details.value.status='paid';return}
    if(r.data.url==='/my-memberships'){await router.push('/my-memberships');return}
    const url=new URL(r.data.url)
    if(url.origin!=='https://checkout.stripe.com')throw Error('The payment link could not be verified.')
    window.location.assign(url.href)
  }catch(e){error.value=e.message}finally{busy.value=false}
}
</script>
<template>
  <main class="membership-pay"><section class="mp-sheet" aria-label="Membership payment">
    <header><span class="mp-icon"><CheckCircle2 v-if="paid" :size="25"/><Dumbbell v-else :size="25"/></span><div><h1>{{paid?'Payment received':open?'Membership payment':'Payment link'}}</h1><p>{{details?.title||'Your membership'}}</p></div></header>
    <div v-if="loading" class="mp-loading" role="status"><LoaderCircle :size="20"/>Checking payment…</div>
    <template v-else-if="details">
      <div v-if="paid" class="mp-result"><CheckCircle2 :size="32"/><h2>Thank you</h2><p>Your membership payment has been recorded.</p><router-link to="/my-memberships">View my memberships <ArrowRight :size="16"/></router-link></div>
      <template v-else-if="open">
        <div class="mp-content">
          <ProviderPoints v-if="isCustomer" v-model="reward" kind="membership_link" :subject="reference" :total="details.amount" :currency="details.currency" :busy="busy" />
          <div class="mp-total" aria-live="polite"><div><span>{{reward?'Discounted total':'Amount to pay'}}</span><small>{{details.periods?.length||1}} {{details.periods?.length>1?'periods':'period'}}</small></div><strong>{{money(due)}}</strong></div>
          <details v-if="details.periods?.length" class="mp-periods"><summary><CalendarDays :size="17"/>View payment periods</summary><article v-for="(p,i) in details.periods" :key="i"><span>{{p.start}} – {{p.end}}</span><b>{{money(p.amount)}}</b></article></details>
          <p v-if="details.expires_at" class="mp-expiry"><Clock3 :size="16"/>Pay before {{new Date(details.expires_at).toLocaleString()}}</p>
          <ServiceTerms :text="details.cancellation_terms" />
        <BookingCredit v-if="isCustomer" checkout purpose="membership" :currency="details.currency" :due-now="due" v-model="selected" @quote="quote=$event" @amount="credit=$event"/>
          <button v-else type="button" class="mp-credit-login" @click="ensureSignedIn()"><Wallet :size="20"/><span>Have credit or points?<small>Sign in to see your balance</small></span><ArrowRight :size="18"/></button>
          <div v-if="selected" class="mp-split"><span>Bookboll credit <b>{{money(credit)}}</b></span><span>Pay by card <b>{{money(Math.max(0,due-credit))}}</b></span></div>
        </div>
        <footer><button type="button" :disabled="busy || (selected&&!quote)" @click="pay"><CreditCard :size="18"/>{{busy?'Confirming…':selected && credit>=due?'Pay with credit':'Continue to payment'}}<ArrowRight :size="18"/></button><p>This pays the selected periods. No automatic card renewal is added.</p></footer>
      </template>
      <div v-else class="mp-result"><Clock3 :size="30"/><h2>This link is closed</h2><p>Ask your provider for a new payment link.</p></div>
    </template>
    <p v-if="error" class="mp-error" role="alert"><CircleAlert :size="18"/>{{error}}</p>
  </section></main>
</template>
<style scoped>
.membership-pay{padding:40px 16px 72px;min-height:70vh}.mp-sheet{max-width:560px;margin:auto;border:1px solid var(--border,#dce4ed);border-radius:24px;background:var(--surface,#fff);overflow:hidden;color:var(--text,#122033);box-shadow:0 12px 40px #1e3a5f08}header{display:flex;gap:14px;align-items:center;padding:26px;border-bottom:1px solid var(--border,#dce4ed)}header>div{min-width:0}.mp-icon{width:52px;height:52px;border-radius:16px;background:#eaf0ff;color:#215ce9;display:grid;place-items:center;flex:none}h1{font-size:23px;line-height:1.3;margin:0}header p{margin:6px 0 0;font-size:14px;color:var(--text-muted,#617285);overflow-wrap:anywhere}.mp-content{padding:24px}.mp-total{padding:20px;border-radius:16px;background:var(--bg,#f5f7fb);display:flex;justify-content:space-between;align-items:center;gap:12px}.mp-total span{font-weight:600;font-size:14px}.mp-total small{display:block;font-size:12px;color:var(--text-muted,#617285);margin-top:5px}.mp-total strong{font-size:26px;white-space:nowrap;font-variant-numeric:tabular-nums}.mp-periods{margin:18px 0;font-size:13px}.mp-periods summary{display:flex;align-items:center;gap:8px;padding:10px 0;cursor:pointer;color:#245de9;font-weight:600}.mp-periods[open]{max-height:220px;overflow:auto}.mp-periods article{display:flex;justify-content:space-between;gap:16px;border-bottom:1px solid var(--border,#dce4ed);padding:14px 0}.mp-periods article b{white-space:nowrap}.mp-expiry{display:flex;gap:8px;align-items:center;background:#fff6db;color:#80510c;padding:12px;border-radius:10px;font-size:12px}.mp-credit-login{display:flex;align-items:center;gap:12px;width:100%;text-align:left;padding:18px;margin-top:20px;background:transparent;border:1px solid var(--border,#dce4ed);border-radius:14px;color:inherit}.mp-credit-login>span{flex:1;font-weight:600}.mp-credit-login small{display:block;font-size:12px;font-weight:400;color:var(--text-muted,#617285);margin-top:5px}.mp-credit-login>svg{color:#245de9;flex:none}.mp-split{display:grid;gap:12px;font-size:14px;margin-top:18px}.mp-split span{display:flex;justify-content:space-between;gap:12px}footer{padding:0 24px 24px}footer button{display:flex;justify-content:center;align-items:center;gap:10px;width:100%;min-height:50px;background:#245de9;color:#fff;border:0;border-radius:12px;font-size:15px;font-weight:650}footer p{text-align:center;font-size:12px;line-height:1.6;color:var(--text-muted,#617285);margin:14px 0 0}.mp-result{display:grid;justify-items:center;text-align:center;gap:12px;padding:32px 24px}.mp-result>svg{color:#087b65}.mp-result h2,.mp-result p{margin:0}.mp-result p{color:var(--text-muted,#617285);font-size:14px}.mp-result a{display:flex;align-items:center;gap:8px;color:#245de9;margin-top:10px;text-decoration:none;font-weight:600}.mp-error{display:flex;gap:10px;padding:14px;margin:0 24px 24px;background:#fff0ee;color:#a12424;border-radius:12px;font-size:13px;line-height:1.6}.mp-error svg{flex:none;margin-top:2px}.mp-loading{display:flex;gap:10px;align-items:center;padding:28px;font-size:14px}button{cursor:pointer}button:disabled{opacity:.55;cursor:wait}button:focus-visible,summary:focus-visible{outline:3px solid #90b3ff;outline-offset:3px}@media(max-width:420px){.membership-pay{padding:20px 12px 48px}header,.mp-content{padding:20px 16px}footer{padding:0 16px 20px}h1{font-size:20px}.mp-icon{width:44px;height:44px}.mp-total{padding:16px;flex-wrap:wrap}.mp-total strong{font-size:24px}.mp-error{margin:0 16px 20px}.mp-periods article{flex-wrap:wrap;gap:6px}}
</style>
