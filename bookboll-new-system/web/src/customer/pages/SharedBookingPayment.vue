<script setup>
import ServiceTerms from '../components/ServiceTerms.vue'
import { ref, onMounted, computed } from 'vue'
import { useRoute } from 'vue-router'
import { CalendarDays, MapPin, ShieldCheck, CreditCard, ArrowRight, CheckCircle2, CircleAlert, LoaderCircle } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
import { fmt12 } from '../../lib/slots.js'
import ProviderPoints from '../components/ProviderPoints.vue'
useSeo({title:'Pay for your booking',noindex:true,path:'/pay-booking'})
const route=useRoute()
const token=new URLSearchParams(route.hash.slice(1)).get('token') || window.history.state?.bookingPaymentToken || ''
if(token) window.history.replaceState({...window.history.state,bookingPaymentToken:token},'',window.location.pathname)
const details=ref(null),loading=ref(true),busy=ref(false),error=ref('')
const reward=ref(null)
const money=computed(()=>details.value ? new Intl.NumberFormat(undefined,{style:'currency',currency:details.value.currency,currencyDisplay:'code'}).format(details.value.amount-(reward.value?.amount||0)) : '')
onMounted(async()=>{
  const r=await apiFetch('/customer/booking-payment-links/inspect',{method:'POST',body:{token},token:''})
  loading.value=false
  if(r.success) details.value=r.data
  else error.value=r.message || 'This payment link is unavailable. Ask the venue for a new link.'
})
async function pay() {
  if(busy.value) return
  error.value=''
  busy.value=true
  try {
    if(details.value.requires_account && !isCustomer.value) { await ensureSignedIn(); return }
    let r=await apiFetch('/customer/booking-payment-links/checkout',{method:'POST',body:{token,provider_reward:reward.value?.proof}})
    if(r.status===401) {
      if(!await ensureSignedIn()) return
      return
    }
    if(!r.success) throw Error(Object.values(r.errors || {}).flat()[0] || r.message || 'Could not open checkout. Please try again.')
    if(r.data.paid) {details.value.status='paid';return}
    const url=new URL(r.data.checkout_url)
    if(url.protocol!=='https:' || url.hostname!=='checkout.stripe.com') throw Error('Checkout is unavailable. Please contact the venue.')
    window.location.assign(url.href)
  } catch(e) {error.value=e.message} finally {busy.value=false}
}
</script>
<template>
  <main class="booking-pay"><section class="booking-pay-sheet" aria-labelledby="booking-pay-title">
    <header><span class="booking-pay-icon"><CheckCircle2 v-if="details?.status==='paid'" :size="28"/><CreditCard v-else :size="28"/></span><div><h1 id="booking-pay-title">{{details?.status==='paid'?'Payment received':details?'Payment pending':'Booking payment'}}</h1><p>{{details?.status==='paid'?'You’re all set.':details?'Pay online before you arrive.':'Secure online payment'}}</p></div></header>
    <p v-if="loading" class="booking-pay-loading" role="status"><LoaderCircle :size="22"/>Loading your booking…</p>
    <template v-if="details">
      <div class="booking-pay-bookings"><article v-for="b in details.bookings" :key="b.reference"><strong>{{b.listing}}</strong><span><MapPin :size="16"/>{{b.venue}}</span><span><CalendarDays :size="16"/>{{b.date}} · {{fmt12(b.start_time)}}–{{fmt12(b.end_time)}}</span><small>{{b.reference}}</small><ServiceTerms v-if="details.status==='offered'" :text="b.cancellation_terms" /></article></div>
      <div v-if="details.status==='offered'" class="booking-pay-points">
        <ProviderPoints v-if="isCustomer" v-model="reward" kind="booking_link" :subject="token" :total="details.amount" :currency="details.currency" :busy="busy" />
        <button v-else-if="!details.requires_account" type="button" @click="ensureSignedIn()">Sign in for provider rewards</button>
      </div>
      <div class="booking-pay-total"><span>{{details.status==='paid'?'Paid':'Pay now'}}<small>{{details.bookings.length}} booking{{details.bookings.length===1?'':'s'}}</small></span><strong>{{money}}</strong></div>
      <template v-if="details.status!=='paid'">
        <p v-if="details.requires_account && !isCustomer" class="booking-pay-account"><ShieldCheck :size="20"/><span>Sign in or create an account to save these bookings to your profile.</span></p>
        <button class="booking-pay-button" :disabled="busy" @click="pay"><LoaderCircle v-if="busy" :size="20"/><CreditCard v-else :size="20"/>{{busy?'Opening secure checkout…':details.requires_account && !isCustomer?'Sign in to pay':'Continue to payment'}}<ArrowRight v-if="!busy" :size="18"/></button>
        <p v-if="details.cancel_unpaid_at" class="booking-pay-deadline">Pay by {{new Date(details.cancel_unpaid_at).toLocaleString()}} to keep these bookings. Unpaid bookings cancel automatically.</p><p v-else class="booking-pay-later">Not paying now? Your booking stays confirmed for payment on arrival.</p>
      </template>
      <router-link v-else class="booking-pay-button" to="/my-bookings">View my bookings<ArrowRight :size="18"/></router-link>
    </template>
    <p v-if="error" role="alert" class="booking-pay-error"><CircleAlert :size="20"/><span>{{error}}</span></p>
  </section></main>
</template>
<style scoped>
.booking-pay-points { margin-inline:clamp(16px,5vw,28px) }
.booking-pay-points button { color:inherit; background:none; border:none; font:inherit; text-decoration:underline; min-height:44px; cursor:pointer }
.booking-pay .booking-pay-total { flex-wrap:wrap }
.booking-pay-deadline{margin:0 28px 24px;padding:14px;background:#fff4cf;color:#805008;border-radius:9px;font-size:13px;line-height:1.5}
.booking-pay{padding:40px 20px 64px;min-height:70vh;display:flex;justify-content:center;align-items:flex-start}.booking-pay-sheet{max-width:600px;width:100%;background:var(--surface,#fff);border:1px solid var(--border,#dbe5ed);border-radius:20px;overflow:hidden}.booking-pay header{display:flex;gap:16px;align-items:center;padding:28px;border-bottom:1px solid var(--border,#dbe5ed)}.booking-pay-icon{display:grid;place-items:center;background:#e5f7f1;color:#087c65;width:56px;height:56px;border-radius:16px;flex:none}.booking-pay h1{font-size:23px;line-height:1.25;margin:0 0 6px}.booking-pay header p{margin:0;color:var(--text-muted,#617285);font-size:14px}.booking-pay-bookings{max-height:310px;overflow:auto;padding:4px 28px}.booking-pay article{display:grid;gap:8px;padding:20px 0;border-bottom:1px solid var(--border,#dbe5ed)}.booking-pay article:last-child{border:0}.booking-pay article strong{font-size:16px}.booking-pay article span{display:flex;align-items:center;gap:8px;color:var(--text-muted,#617285);font-size:13px;line-height:1.5}.booking-pay article svg{flex:none}.booking-pay article small{font-size:11px;color:var(--text-muted,#617285)}.booking-pay-total{margin:12px 28px 24px;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:20px;background:var(--bg,#f5f8fc);border-radius:12px}.booking-pay-total span{font-weight:600}.booking-pay-total small{display:block;font-size:12px;font-weight:400;color:var(--text-muted,#617285);margin-top:5px}.booking-pay-total strong{font-size:28px;font-variant-numeric:tabular-nums;white-space:nowrap}.booking-pay-account{display:flex;gap:10px;line-height:1.5;font-size:13px;margin:0 28px 18px;color:var(--text-muted,#617285)}.booking-pay-account svg{flex:none;color:#2463eb}.booking-pay-button{display:flex;align-items:center;justify-content:center;gap:10px;min-height:50px;width:calc(100% - 56px);margin:0 28px 20px;border:0;border-radius:10px;background:#2463eb;color:white;font:inherit;font-size:15px;font-weight:600;text-decoration:none;cursor:pointer;padding:14px}.booking-pay-button:disabled{opacity:.6;cursor:wait}.booking-pay-button:focus-visible{outline:3px solid #9cbcff;outline-offset:3px}.booking-pay-later{font-size:12px;text-align:center;color:var(--text-muted,#617285);line-height:1.5;margin:0 28px 28px}.booking-pay-error{margin:20px 28px;padding:12px;display:flex;gap:10px;color:#b42318;background:#fff0ee;border-radius:8px;font-size:14px;line-height:1.5}.booking-pay-error svg{flex:none}.booking-pay-loading{display:flex;gap:10px;align-items:center;padding:28px;font-size:14px}@media(max-width:440px){.booking-pay{padding:20px 12px}.booking-pay header{padding:20px 16px;gap:12px}.booking-pay h1{font-size:20px}.booking-pay-icon{width:44px;height:44px;border-radius:12px}.booking-pay-bookings{padding:0 16px}.booking-pay-total{margin:12px 16px 20px;padding:16px}.booking-pay-total strong{font-size:24px}.booking-pay-account,.booking-pay-later,.booking-pay-error{margin-left:16px;margin-right:16px}.booking-pay-button{width:calc(100% - 32px);margin-left:16px;margin-right:16px}}
</style>
