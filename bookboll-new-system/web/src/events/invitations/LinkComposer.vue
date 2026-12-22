<script setup>
import { ref, nextTick, onMounted, onBeforeUnmount, watch, computed } from 'vue'
import { TicketCheck, LockKeyhole, Pause, Play, Replace, X, RefreshCw, Users, Globe, ChevronDown, Check, ChevronRight } from 'lucide-vue-next'
import { apiFetch, CUSTOMER_TOKEN_KEY, getCustomerToken } from '../../lib/api.js'
import { venueTime,venueDay } from '../../lib/bookingOrder.js'
import { activeBrand } from '../../lib/brand.js'
import { customer, customerTheme } from '../../lib/customerSession.js'
import { arabic,t,money } from '../account/labels.js'
import CheckoutArt from '../checkout/CheckoutArt.vue'
import OfferTicket from './OfferTicket.vue'
import ShareActions from './ShareActions.vue'
import BookingRoster from './BookingRoster.vue'
import { ownerRoster } from './ownerRoster.js'
import lightTeam from './art/05D-light.svg'
import darkTeam from './art/05D-dark.svg'
import { validHeadcount } from './schedule.js'
import '../components/events.css'
import './invitations.css'

const props=defineProps({anchor:Number,paid:Boolean,players:Boolean,reference:String})
const emit=defineEmits(['close'])
const dialog=ref(null),link=ref(null),busy=ref(false),error=ref(false),confirmReplace=ref(false)
const showingPlayers=ref(props.players),roster=ref(null),title=ref(null)
const places=ref(''),saved=ref(false)
const valid=computed(()=>validHeadcount(places.value))
const account=getCustomerToken()
const scope=activeBrand.value?.ownerUserId ? {brand_owner:String(activeBrand.value.ownerUserId)} : {}
function close(){
  dialog.value?.close()
  emit('close')
}
function changed(e){
  if((!e.key || e.key===CUSTOMER_TOKEN_KEY) && account!==getCustomerToken()) close()
}
onMounted(()=>{
  dialog.value.showModal()
  window.addEventListener('storage',changed)
  request(showingPlayers.value?'roster':'free')
})
onBeforeUnmount(()=>window.removeEventListener('storage',changed))
watch([()=>props.anchor,()=>customer.value?.id,()=>activeBrand.value?.ownerUserId],close)
async function switchView(players){
  if(busy.value)return
  showingPlayers.value=players
  confirmReplace.value=false
  link.value=roster.value=null
  request(players?'roster':'free')
  await nextTick()
  title.value?.focus()
}
async function request(action='free') {
  if(busy.value || (action==='paid-draft' && !valid.value))return
  if(!account || account!==getCustomerToken())return close()
  busy.value=true
  error.value=false
  const control=!['free','paid-draft','roster'].includes(action)
  const path=control?link.value.id+'/'+action:action
  const body=control?{...scope,version:link.value.version,retry_key:crypto.randomUUID()}:
    {...scope,booking_id:props.anchor,...(action==='paid-draft'?{paid_places:places.value}:{})}
  const r=await apiFetch('/customer/booking-invitations/'+path,{method:'POST',body,timeout:15000})
  busy.value=false
  if(account!==getCustomerToken())return close()
  if(!r.success) {error.value=r.status||true;link.value=roster.value=null;return}
  if(action==='roster'){
    roster.value=ownerRoster(r.data)
    if(!roster.value) error.value=true
    return
  }
  if(action==='paid-draft'){
    link.value={...link.value,...r.data}
    saved.value=true
    return
  }
  confirmReplace.value=false
  link.value=r.data.link
  places.value=link.value.paid_places??''
}
</script>
<template>
  <Teleport to="body">
    <dialog ref="dialog" aria-labelledby="invite-title" class="ev-root invites inv-dialog simple-link" :class="{'ev-dark':customerTheme==='dark','roster-dialog':showingPlayers}"
      :dir="arabic?'rtl':'ltr'" data-no-translate @cancel.prevent="close">
      <div class="inv-frame">
        <header class="inv-hero" :data-art="showingPlayers?'05D':paid?'04B':'04C'">
          <div>
            <span class="inv-tag"><component :is="paid?Globe:LockKeyhole" :size="14"/>{{showingPlayers?t('Host only','للمستضيف فقط'):paid?(link?.test_checkout?t('Test funds only','رصيد تجريبي فقط'):t('Draft · Not listed','مسودة · غير منشورة')):t('Private · Free','خاصة · مجانية')}}</span>
            <h2 id="invite-title" ref="title" tabindex="-1">{{showingPlayers?t('Players','اللاعبون'):paid?t('Open paid places','فتح أماكن مدفوعة'):t('Share free link','مشاركة الرابط المجاني')}}</h2>
            <small v-if="reference"><bdi dir="ltr">{{reference}}</bdi></small>
          </div>
          <img v-if="showingPlayers" class="team-art" :src="customerTheme==='dark'?darkTeam:lightTeam" width="240" height="146" alt="" aria-hidden="true"/>
          <CheckoutArt v-else :scene="paid?'04B':'04C'"/>
          <button class="iv-btn inv-close" :aria-label="t('Close','إغلاق')" @click="close"><X :size="19"/></button>
        </header>
        <BookingRoster v-if="showingPlayers" :roster="roster" :busy="busy" :error="error" @refresh="request('roster')" @share="switchView(false)"/>
        <div v-else class="inv-scroll">
          <div class="inv-body">
            <template v-if="error">
              <p role="alert">{{t('Couldn’t open this booking. Check that it’s still confirmed and upcoming.','تعذّر فتح الحجز. تأكد أنه مؤكد وقادم.')}}</p>
              <button class="iv-btn" @click="request()"><RefreshCw :size="16"/>{{t('Try again','إعادة المحاولة')}}</button>
            </template>
            <p v-else-if="!link" role="status">{{t('Checking booking…','جارٍ التحقق من الحجز…')}}</p>
            <template v-else-if="paid">
              <h3><Users :size="18"/><bdi>{{link.windows[0].listing}}</bdi></h3>
              <p>{{venueDay(link.windows[0].date,arabic)}} · {{t('All times included','جميع المواعيد مشمولة')}}</p>
              <div class="game-hours"><bdi v-for="(w,i) in link.windows" :key="i" dir="ltr">{{venueTime(w,arabic)}}{{w.units>1?' × '+w.units:''}}</bdi></div>
              <label class="inv-field">{{t('How many paid places do you want to open?','كم مكاناً مدفوعاً تريد إتاحته؟')}}
                <input type="number" min="1" step="1" inputmode="numeric" placeholder="8" :disabled="busy" v-model="places" @input="saved=false"/>
                <small>{{t('Free guests don’t use paid places.','الضيوف المجانيون لا يشغلون الأماكن المدفوعة.')}}</small>
              </label>
              <p v-if="link.test_checkout" class="inv-note"><TicketCheck :size="18"/>{{money(link.test_checkout.price_minor/100,link.test_checkout.currency)}} · {{t('One place per person for the whole time. Only preview test players can pay.','مكان واحد لكل لاعب طوال الموعد. الدفع متاح للاعبين التجريبيين فقط.')}}</p>
              <p v-else class="inv-note"><Globe :size="18"/>{{t('Publishing will list this booking as a public event on Bookboll. Only draft setup is available now. No payments are collected.','سيؤدي النشر إلى إدراج حجزك كفعالية عامة على بوكبول. المتاح الآن حفظ مسودة فقط دون تحصيل أي مبالغ.')}}</p>
              <ShareActions v-if="link.test_checkout?.offer && Number(places)===link.paid_places" :link="link" trial/>
              <button v-else class="iv-btn solid" :disabled="busy || !valid || saved" @click="request('paid-draft')"><Check :size="17"/>{{link.test_checkout?t('Create test payment link','إنشاء رابط دفع تجريبي'):saved?t('Draft saved','تم حفظ المسودة'):t('Save draft','حفظ المسودة')}}</button>
            </template>
            <template v-else>
              <OfferTicket :link="link"/>
              <ShareActions v-if="link.status==='active'" :link="link"/>
              <p v-else class="inv-note warning">{{t('This private link is paused.','هذا الرابط متوقف مؤقتاً.')}}</p>
              <button class="iv-btn view-players" :aria-label="t('View players','عرض اللاعبين')" :disabled="busy" @click="switchView(true)">
                <Users :size="17"/>{{t('View players','عرض اللاعبين')}}
                <span>{{link.claimed}} {{t('joined','انضموا')}}</span><ChevronRight class="iv-flip" :size="16"/>
              </button>
              <details class="inv-refs">
                <summary>{{t('Link options','خيارات الرابط')}}<ChevronDown :size="16"/></summary>
                <div v-if="confirmReplace" class="inv-stack">
                  <p>{{t('This ends the old link. Everyone who joined keeps their booking.','سيتوقف الرابط السابق ويحتفظ المشاركون بحجوزاتهم.')}}</p>
                  <button class="iv-btn solid" :disabled="busy" @click="request('replace')">{{t('Replace link','استبدال الرابط')}}</button>
                  <button class="iv-btn" @click="confirmReplace=false">{{t('Cancel','إلغاء')}}</button>
                </div>
                <div v-else class="inv-share">
                  <button v-if="link.status==='paused'" class="iv-btn" :disabled="busy" @click="request('resume')"><Play :size="16"/>{{t('Resume','استئناف')}}</button>
                  <button v-else class="iv-btn" :disabled="busy" @click="request('pause')"><Pause :size="16"/>{{t('Pause','إيقاف مؤقت')}}</button>
                  <button class="iv-btn" :disabled="busy" @click="confirmReplace=true"><Replace :size="16"/>{{t('Replace','استبدال')}}</button>
                </div>
              </details>
            </template>
          </div>
        </div>
      </div>
    </dialog>
  </Teleport>
</template>
<style scoped>
.invites .view-players{color:var(--ev-accent);background:var(--iv-mint);flex-wrap:wrap;border-color:transparent}
.view-players span{font-size:.82rem;font-weight:500;color:var(--ev-secondary);margin-inline-start:auto}
.invites.roster-dialog{container-type:inline-size}
.invites.roster-dialog .inv-hero{background:linear-gradient(114deg,var(--iv-mint),var(--iv-tint));gap:12px}
.roster-dialog .inv-hero h2{font-size:clamp(1.625rem,4vw,1.875rem);margin-block:6px 3px}
.roster-dialog .team-art{width:min(40%,172px);flex:none;height:auto;margin-inline-start:auto}
@media (max-width:410px){.roster-dialog .team-art{width:32%}}
@container (max-width:16rem){
  .roster-dialog .inv-frame{overflow-y:auto}
  .roster-dialog .inv-frame .inv-scroll{overflow:visible}
  .roster-dialog .team-art{display:none}
  .roster-dialog .inv-close{margin-inline-start:auto}
}
</style>
<style scoped>
.game-hours{display:flex;flex-wrap:wrap;gap:6px}.game-hours bdi{color:var(--ev-blue);background:var(--ev-cloud);border-radius:8px;border:1px solid var(--ev-border);padding:6px 9px;font-size:.825rem;font-weight:600}
</style>
