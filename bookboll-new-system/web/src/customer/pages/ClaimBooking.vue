<script setup>
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { CalendarDays, CheckCircle2, MapPin, ShieldCheck } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { applyLaravelAuth, isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
import { fmt12 } from '../../lib/slots.js'
useSeo({title:'Claim your booking',noindex:true,path:'/claim-booking'})
const route=useRoute()
const token=new URLSearchParams(route.hash.slice(1)).get('token') || window.history.state?.bookingClaimToken || ''
// Remove the bearer secret from the address bar after reading it; no local storage.
if (token) window.history.replaceState({...window.history.state,bookingClaimToken:token},'',window.location.pathname)
const booking=ref(null), loading=ref(true), busy=ref(false), error=ref(''), name=ref(''), claimed=ref(false)
onMounted(async()=>{
  const result=await apiFetch('/customer/booking-claims/inspect',{method:'POST',token:'',body:{token}})
  loading.value=false
  if(result.success) booking.value=result.data
  else error.value=result.message || 'This invitation is unavailable.'
})
async function claim() {
  error.value=''
  if (booking.value.channel==='phone' && !isCustomer.value && !await ensureSignedIn()) return
  busy.value=true
  let result=await apiFetch('/customer/booking-claims/claim',{method:'POST',body:{token,name:name.value.trim()}})
  if(result.status===401) {
    busy.value=false
    if(!await ensureSignedIn()) return
    busy.value=true
    result=await apiFetch('/customer/booking-claims/claim',{method:'POST',body:{token,name:name.value.trim()}})
  }
  if(result.success) {
    if(result.data.token) {
      const auth=await applyLaravelAuth(result.data.user,result.data.token)
      if(auth.error){error.value=auth.error;busy.value=false;return}
    }
    window.history.replaceState({...window.history.state,bookingClaimToken:null},'',window.location.pathname)
    claimed.value=true
  } else error.value=Object.values(result.errors || {}).flat()[0] || result.message || 'Could not claim booking.'
  busy.value=false
}
</script>
<template>
  <main class="claim-page"><section class="claim-card">
    <template v-if="claimed"><CheckCircle2 class="claim-icon" :size="42"/><h1>Booking claimed</h1><p>Your booking is now in your account.</p><router-link class="claim-button" to="/my-bookings">View my bookings</router-link></template>
    <template v-else><ShieldCheck class="claim-icon" :size="38"/><h1>Claim your booking</h1><p v-if="loading" role="status">Loading your invitation…</p>
      <template v-if="booking"><p>Save this booking to your Bookboll account.</p><div class="claim-details"><strong>{{booking.listing}}</strong><span><MapPin :size="16"/>{{booking.venue}}</span><span><CalendarDays :size="16"/>{{booking.date}} · {{fmt12(booking.start_time)}} – {{fmt12(booking.end_time)}}</span></div>
      <p class="claim-contact">Invitation for <strong>{{booking.contact}}</strong></p>
      <form @submit.prevent="claim"><label v-if="booking.channel==='email' && !isCustomer">Your name<input v-model="name" autocomplete="name" maxlength="120" placeholder="Your name"/></label>
        <button class="claim-button" :disabled="busy">{{busy ? 'Claiming…' : booking.channel==='phone' && !isCustomer ? 'Sign in or create account' : 'Claim booking'}}</button>
      </form><small>Your booking stays under Walk-in customer until you claim it.</small></template>
    </template><p v-if="error" role="alert" class="claim-error">{{error}}</p>
  </section></main>
</template>
<style scoped>
.claim-page{padding:64px 20px;min-height:65vh;display:grid;place-items:start center}.claim-card{width:100%;max-width:500px;padding:36px;border:1px solid var(--border);border-radius:20px;background:var(--surface);box-shadow:0 12px 40px #0000000a}.claim-card h1{font-size:28px;margin:16px 0 8px}.claim-card p,.claim-card small{color:var(--text-muted);line-height:1.6}.claim-icon{color:var(--primary)}.claim-details{display:grid;gap:10px;background:var(--bg);border-radius:12px;padding:18px;margin:24px 0}.claim-details span{display:flex;align-items:center;gap:8px;font-size:14px}.claim-contact{overflow-wrap:anywhere}.claim-card label{display:grid;gap:8px;font-size:14px;font-weight:600}.claim-card input{padding:12px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font:inherit}.claim-button{display:flex;justify-content:center;width:100%;margin:20px 0 14px;background:var(--primary);color:var(--on-primary,#fff);border:0;border-radius:9px;padding:14px;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}.claim-button:disabled{opacity:.6}.claim-card .claim-error{color:#dc2626}.claim-card small{font-size:12px}@media(max-width:540px){.claim-page{padding:28px 16px}.claim-card{padding:24px}}
</style>
