<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { ArrowRight, RefreshCw, LogIn, Check, UserRound, ShieldCheck, Wallet, AlertTriangle } from 'lucide-vue-next'
import { ensureSignedIn } from '../../lib/authGate.js'
import { apiFetch, getCustomerToken, CUSTOMER_TOKEN_KEY } from '../../lib/api.js'
import { customer, customerSignOut, customerTheme } from '../../lib/customerSession.js'
import { isPreviewEnvironment, isWhiteLabel } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
import { useSeo } from '../../lib/seo.js'
import { t, arabic, local, money } from '../account/labels.js'
import VisitTicket from './VisitTicket.vue'
import '../components/events.css'

useSeo({title:t('Invitation','دعوة'), noindex:true, path:'/invitation'})
const ticket=ref(null), status=ref('loading'), busy=ref(false), accepted=ref(false)
const trial=history.state?.trial
const secret=history.state?.invitation
const signedIn=computed(()=>!!customer.value?.id && !!getCustomerToken())
const joined=computed(()=>status.value==='joined')
const paid=computed(()=>!!trial || ticket.value?.admission==='paid')
const scene=computed(()=>joined.value?'joined':status.value==='login'?'key':
  status.value==='open' && trial?'payment':['loading','open','owner'].includes(status.value)?'invite':'closed')
const title=computed(()=>{
  if(joined.value) return t('You’re on the team','أنت ضمن الفريق')
  if(status.value==='login') return t('Sign in to join','سجّل الدخول للانضمام')
  if(status.value==='owner') return t('You’re hosting','أنت المستضيف')
  if(status.value==='full') return t('All places taken','اكتمل العدد')
  if(scene.value==='closed') return t('Can’t join right now','لا يمكنك الانضمام الآن')
  return paid.value?t('One paid place','مكان مدفوع واحد'):t('You’re invited','أنت مدعو')
})
const message=computed(()=>({
  paused:t('The host paused this link. Ask them to resume it.','أوقف المضيف هذا الرابط مؤقتاً. اطلب منه إعادة تفعيله.'),
  expired:t('This booking has already started or ended. Invitations are closed.','بدأ هذا الحجز أو انتهى بالفعل. لم يعد الانضمام متاحاً.'),
  unavailable:t('This link is no longer available. Ask the host for the latest link.','هذا الرابط لم يعد متاحاً. اطلب من المضيف الرابط الحالي.'),
  full:t('The last paid place has been taken. You haven’t been charged.','تم حجز آخر مكان مدفوع. لم يُخصم منك شيء.'),
  already_free:t('You’ve already joined for free. No payment is needed.','انضممت مجاناً بالفعل. لا حاجة للدفع.'),
  owner:t('Share your invitation with players from My bookings.','شارك الدعوة مع اللاعبين من حجوزاتي.'),
  error:t('We couldn’t confirm your place. Check your connection and try again.','تعذّر التحقق من مكانك. تحقق من اتصالك وأعد المحاولة.'),
  loading:t('Checking your invitation…','جارٍ التحقق من دعوتك…'),
  login:t('Return here after sign-in to confirm your place.','ستعود إلى هنا بعد تسجيل الدخول لتأكيد مكانك.'),
})[status.value])
const booking=computed(()=>({path:local('/my-bookings'),query:joined.value?{visit:ticket.value.visit_id}:{}}))
let serial=0, disposed=false, checkedAccount=''
const post=(action,body,token)=>apiFetch('/customer/booking-invitations/'+action,{method:'POST',body,token,timeout:25000})
async function check(){
  if(disposed || busy.value) return
  const id=++serial
  accepted.value=false
  checkedAccount=''
  ticket.value=null
  if(!isPreviewEnvironment(location.hostname)||isEmbedded()||isWhiteLabel.value||(!secret&&!trial)){
    status.value='unavailable'
    return
  }
  const account=signedIn.value ? getCustomerToken() : ''
  if(trial && !account){status.value='login';return}
  status.value='loading'
  const r=trial ? await post('rehearsal/review',{offer:trial},account)
    : await post(account?'status':'inspect',{token:secret},account)
  if(disposed || serial!==id || (account && account!==getCustomerToken())) return
  if(!r.success){
    status.value=[403,404,410,422].includes(r.status)?r.data?.reason||'unavailable':'error'
    return
  }
  if(r.data?.windows?.length) ticket.value=r.data
  checkedAccount=account
  status.value=!account?'login':r.data.status||'unavailable'
}
async function signIn(change=false){
  if(busy.value)return
  busy.value=true
  ++serial
  if(change){ticket.value=null;status.value='login'}
  try{
    if(change)await customerSignOut()
    await ensureSignedIn()
  }finally{busy.value=false;await check()}
}
async function join(){
  if(busy.value || status.value!=='open'||(trial&&!accepted.value))return
  if(!checkedAccount || checkedAccount!==getCustomerToken())return check()
  const id=++serial
  busy.value=true
  const r=trial ? await post('rehearsal/pay',{offer:trial,amount_minor:ticket.value.price_minor,
    currency:ticket.value.currency,accepted:accepted.value},checkedAccount)
    : await post('join',{token:secret},checkedAccount)
  busy.value=false
  if(disposed)return
  if(id!==serial || checkedAccount!==getCustomerToken())return check()
  if(!r.success || !r.data?.visit_id){
    if([404,409,410].includes(r.status))return check()
    ticket.value=null
    status.value='error'
    return
  }
  ticket.value=r.data
  status.value='joined'
}
function changed(e){
  if(!e.key||[CUSTOMER_TOKEN_KEY,'bb_customer_identity'].includes(e.key)){
    ++serial
    ticket.value=null
    status.value='loading'
    location.reload()
  }
}
function recheck(){if(!document.hidden)check()}
watch(()=>customer.value?.id,()=>check())
onMounted(()=>{
  check()
  document.addEventListener('visibilitychange',recheck)
  window.addEventListener('storage',changed)
  window.addEventListener('pageshow',recheck)
})
onBeforeUnmount(()=>{
  disposed=true
  ++serial
  document.removeEventListener('visibilitychange',recheck)
  window.removeEventListener('storage',changed)
  window.removeEventListener('pageshow',recheck)
})
</script>

<template>
  <main class="ev-root inv-recipient" :class="{'ev-dark':customerTheme==='dark'}" :dir="arabic?'rtl':'ltr'" data-no-translate>
    <VisitTicket :visit="ticket" :scene="scene" :title="title" :paid="paid" :joined="joined">
      <p v-if="message" role="status">{{message}}</p>
      <div v-if="signedIn && ticket" class="joining-as">
        <UserRound :size="18"/><bdi>{{customer.full_name}}</bdi>
        <button :disabled="busy" @click="signIn(true)">{{t('Switch account','تبديل الحساب')}}</button>
      </div>
      <template v-if="joined">
        <p role="status" class="player-success"><ShieldCheck :size="19"/>{{t('Saved in My bookings. Show your visit at the venue.','تم الحفظ في حجوزاتي. أبرز تفاصيل زيارتك عند الدخول.')}}</p>
        <p v-if="trial && ticket.receipt">{{t('Paid from test funds','دُفع من الرصيد التجريبي')}} · <bdi dir="ltr">{{money(ticket.price_minor/100,ticket.currency)}}</bdi></p>
        <router-link :to="booking" class="player-action solid">{{t('View booking','عرض الحجز')}}<ArrowRight class="flip" :size="18"/></router-link>
      </template>
      <button v-else-if="status==='login'" class="player-action solid" :disabled="busy" @click="signIn()"><LogIn :size="18"/>{{t('Continue','متابعة')}}</button>
      <template v-else-if="status==='open'">
        <template v-if="trial">
          <div class="test-payment"><Wallet :size="18"/>{{t('Preview balance','الرصيد التجريبي')}} <strong dir="ltr">{{money(ticket.balance_minor/100,ticket.currency)}}</strong></div>
          <p>{{t('One place for the whole booking. Only test funds will be used.','مكان واحد للحجز بأكمله. سيُستخدم الرصيد التجريبي فقط.')}}</p>
          <label class="consent"><input type="checkbox" v-model="accepted" :disabled="busy"/>
            <span><b><AlertTriangle :size="16"/>{{t('Non-refundable if you cancel','لا يُرد المبلغ إذا ألغيت')}}</b>{{t('I understand. If the organiser or venue cancels, I’m eligible for a refund.','أفهم ذلك. يحق لي استرداد المبلغ إذا ألغى المنظّم أو الملعب.')}}</span>
          </label>
        </template>
        <button class="player-action solid" :disabled="busy || (!!trial&&!accepted)" @click="join"><Check :size="18"/>{{busy?t('Confirming…','جارٍ التأكيد…'):trial?t('Pay & join for ','ادفع وانضم مقابل ')+money(ticket.price_minor/100,ticket.currency):t('Join free','انضم مجاناً')}}</button>
      </template>
      <button v-else-if="status==='error'" class="player-action" @click="check"><RefreshCw :size="17"/>{{t('Try again','أعد المحاولة')}}</button>
      <router-link v-else-if="status!=='loading'" class="player-action" :to="booking">{{t('My bookings','حجوزاتي')}}</router-link>
    </VisitTicket>
  </main>
</template>
<style scoped>
.inv-recipient{width:min(100%,564px);padding:clamp(14px,4vw,30px) clamp(10px,3vw,20px);margin:0 auto;background:transparent}
.joining-as,.player-success,.test-payment,.consent,.consent b{display:flex;align-items:center;gap:9px;overflow-wrap:anywhere}
.joining-as{color:var(--ev-secondary);flex-wrap:wrap;gap:4px 8px}
.joining-as bdi{min-width:0;flex:1 1 105px;font-weight:600}
.joining-as button{color:var(--ev-blue);background:none;font:inherit;font-weight:650;border:none;cursor:pointer;min-height:44px;padding:0}
.player-success{color:var(--ev-green);font-weight:600}
.test-payment strong{margin-inline-start:auto}
.consent{align-items:start;background:color-mix(in srgb,#f4a500 10%,var(--ev-paper));border-radius:12px;padding:13px;cursor:pointer}
.consent b{color:var(--ev-amber);margin-bottom:4px}
.consent input{width:19px;height:19px;flex:none;margin:1px 0;accent-color:#1e53d0}
</style>
