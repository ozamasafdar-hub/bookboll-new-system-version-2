<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, CalendarDays, RefreshCw, CircleAlert, LogIn } from 'lucide-vue-next'
import { customer, isCustomer, customerTheme } from '../../lib/customerSession.js'
import { isWhiteLabel, activeBrand, isPreviewEnvironment } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
import { apiFetch, getCustomerToken, CUSTOMER_TOKEN_KEY } from '../../lib/api.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
import PersonalPage from '../components/PersonalPage.vue'
import BookingCancellation from '../../events/account/BookingCancellation.vue'
import ActivityList from '../../events/account/ActivityList.vue'
import OrderDetails from '../../events/account/OrderDetails.vue'
import JoinedBooking from '../../events/invitations/JoinedBooking.vue'
import EventDetails from '../../events/account/EventDetails.vue'
import { buildAccount } from '../../events/account/activities.js'
import { t, arabic } from '../../events/account/labels.js'
import '../../events/components/events.css'
import '../../events/account/account.css'

const route=useRoute(), router=useRouter()
const scopedSite=computed(()=> isWhiteLabel.value || isEmbedded())
const title=computed(()=>scopedSite.value ? t('My bookings','حجوزاتي') : t('My bookings & events','حجوزاتي وفعالياتي'))
useSeo({title:title.value, noindex:true, path:'/my-bookings'})
const accountChanged=ref(false)
const signedIn=computed(()=> !accountChanged.value && isCustomer.value && !!getCustomerToken())
const loading=ref(false), error=ref(false), source=ref(null), cancel=ref(null), stage=ref(null)
const now=ref(Date.now()), retry=ref(0)
const identity=computed(()=>JSON.stringify([customer.value?.id,activeBrand.value?.ownerUserId,signedIn.value,scopedSite.value]))
let timer
// Signing out in another tab must also clear this tab's loaded receipts and dialogs.
function resetSession(e) {
  if (e.type==='pageshow' ? !e.persisted : e.key && ![CUSTOMER_TOKEN_KEY,'bb_customer_identity'].includes(e.key)) return
  if(e.key==='bb_customer_identity' && e.newValue){
    try { if(JSON.parse(e.newValue)?.id===customer.value?.id) return }
    catch { /* A malformed session must clear the last view too. */ }
  }
  accountChanged.value=true
  window.location.reload()
}
onMounted(()=>{
  timer=setInterval(()=>{now.value=Date.now()},30000)
  window.addEventListener('storage',resetSession)
  window.addEventListener('pageshow',resetSession)
})
onBeforeUnmount(()=>{
  clearInterval(timer)
  window.removeEventListener('storage',resetSession)
  window.removeEventListener('pageshow',resetSession)
})
const account=computed(()=>buildAccount(source.value?.bookings || [],source.value?.hosted || [],source.value?.joined || [],now.value,source.value?.visits || []))
watch([identity,retry], async (_,previous,invalidate)=>{
  let expired=false
  invalidate(()=>{expired=true})
  error.value=false
  source.value=null
  loading.value=signedIn.value
  if (!signedIn.value) return
  try {
    const brand=activeBrand.value?.ownerUserId
    if(isWhiteLabel.value && !brand) throw Error('Brand unavailable')
    const [orders,hosts,requests,feed,guests]=await Promise.all([
      apiFetch('/customer/bookings/activity',{query:brand?{brand_owner:brand}:{}}),
      ...(!scopedSite.value ? ['/customer/games/mine/hosted','/customer/games/mine/joined','/customer/notifications/feed'].map(path=>apiFetch(path)) : []),
      !scopedSite.value && isPreviewEnvironment(location.hostname) ? apiFetch('/customer/booking-invitations/joined') : null,
    ])
    if (expired) return
    if((guests && !guests.success && guests.status!==404) || !orders.success || !Array.isArray(orders.data?.bookings) || (!scopedSite.value &&
      (!hosts?.success || !requests?.success || !feed?.success))) throw Error('Incomplete activity')
    source.value={visits:guests?.data?.visits,bookings:orders.data.bookings,hosted:hosts?.data.games,joined:requests?.data.requests,refunds:feed?.data.refundRequests || []}
    now.value=Date.now()
  } catch { if (!expired) error.value=true }
  finally { if(!expired) loading.value=false }
},{immediate:true,flush:'sync'})

const keys=['visit','order','booking','balance','event','pass','booking_id','game','game_id','request']
const detail=computed(()=>keys.find(k=>route.query[k]!=null))
const target=computed(()=>String(route.query[detail.value] || ''))
const visit=computed(()=>!scopedSite.value && source.value?.visits?.find(v=>v.visit_id && v.visit_id===target.value))
function left(){
  router.replace({path:route.path,query:listQuery()})
  retry.value++
}
const row=computed(()=>account.value.units.find(b=>String(b.id)===target.value||b.bookingRef===target.value||
  (detail.value==='order' && b.checkoutReference && b.checkoutReference===target.value)))
const eventOnly=computed(()=>['event','pass','game','game_id','request'].includes(detail.value))
const event=computed(()=>detail.value==='request'?Array.from(account.value.events.values()).find(e=>[e.request,...e.history].some(r=>r?.id===target.value)):account.value.events.get(target.value))
const listQuery=()=>Object.fromEntries(Object.entries(route.query).filter(([key])=>!keys.includes(key)))
function open(record){
  const focused=document.activeElement?.closest('[data-focus]')
  history.replaceState({...history.state,accountRestore:{y:scrollY,focus:focused?.dataset.focus,identity:identity.value}},'')
  router.push({path:route.path,query:{...listQuery(),...record},state:{accountChild:identity.value}})
}
function back(){
  if(history.state?.accountChild===identity.value) router.back()
  else router.replace({path:route.path,query:listQuery()})
}
watch([()=>detail.value+':'+target.value,loading,signedIn],async ([,busy,auth],prev)=>{
  if(busy||!auth) return
  await nextTick()
  const pos=history.state?.accountRestore
  if(pos && pos.identity===identity.value){
    const el=[...stage.value?.querySelectorAll('[data-focus]')||[]].find(x=>x.dataset.focus===pos.focus)
    el?.focus({preventScroll:true})
    window.scrollTo({top:pos.y,behavior:'instant'})
  }else if(prev?.[0]!==detail.value+':'+target.value || detail.value) {
    stage.value?.querySelector('h1')?.focus({preventScroll:true})
    if(detail.value) window.scrollTo({top:0,behavior:'instant'})
  }
},{flush:'post'})
</script>
<template>
  <PersonalPage :navigation="!detail">
    <BookingCancellation :key="identity" ref="cancel" @updated="retry++"/>
    <div ref="stage" class="account-stage ev-root" :class="{'ev-dark':customerTheme==='dark',narrow:detail}" :dir="arabic?'rtl':'ltr'" data-no-translate>
      <button v-if="detail" class="route-back" @click="back"><ArrowLeft class="flip" :size="18"/>{{t('Back','رجوع')}}</button>
      <section v-if="!signedIn" class="vacant">
        <CalendarDays :size="34"/><h1>{{title}}</h1><p>{{t('Sign in to see your schedule.','سجّل الدخول لعرض جدولك.')}}</p>
        <button class="action solid" @click="ensureSignedIn()"><LogIn :size="18"/>{{t('Sign in','تسجيل الدخول')}}</button>
      </section>
      <section v-else-if="loading" class="vacant loading" role="status"><RefreshCw :size="26"/>{{t('Loading your schedule…','جارٍ تحميل جدولك…')}}</section>
      <section v-else-if="error" class="vacant" role="alert"><CircleAlert :size="34"/><h1>{{t('Couldn’t load your schedule','تعذر تحميل جدولك')}}</h1>
        <button class="action solid" @click="retry++"><RefreshCw :size="17"/>{{t('Try again','حاول مجددًا')}}</button>
      </section>
      <ActivityList v-else-if="!detail" :account="account" :refunds="source?.refunds || []" :scoped-site="scopedSite" :title="title" @open="open" @refresh="retry++"/>
      <JoinedBooking v-else-if="detail==='visit' && visit" :key="target" :visit="visit" @left="left"/>
      <EventDetails v-else-if="eventOnly && event" :key="target" :event="event" :show-pass="detail==='pass'" @open="open"/>
      <OrderDetails v-else-if="detail!=='visit' && !eventOnly && row" :key="detail+target" :rows="account.orders.get(row.orderKey)" :booking="detail==='order'?null:row" :balance="detail==='balance'" :scoped-site="scopedSite" @open="open" @cancel="cancel.reviewCancellation($event)"/>
      <section v-else class="vacant" role="alert"><CircleAlert :size="34"/><h1 tabindex="-1">{{t('This visit isn’t available in this account','هذه الزيارة غير متاحة في هذا الحساب')}}</h1>
        <button class="action solid" @click="router.replace({path:route.path,query:listQuery()})">{{title}}</button>
      </section>
    </div>
  </PersonalPage>
</template>
