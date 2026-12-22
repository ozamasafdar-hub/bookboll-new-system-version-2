<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  ArrowLeft, ArrowRight, Check, CircleAlert, CircleCheck, CopyPlus, Eye, Info, Link2, ListChecks,
  LockKeyhole, Pause, Play, Plus, RefreshCw, Replace, Send, Share2, Ticket, Tickets, CalendarDays,
  UserRoundCheck, X, Zap, ChevronDown,
} from 'lucide-vue-next'
import { apiFetch, CUSTOMER_TOKEN_KEY, getCustomerToken } from '../../lib/api.js'
import { activeBrand } from '../../lib/brand.js'
import { customerTheme } from '../../lib/customerSession.js'
import { arabic,t } from '../account/labels.js'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import CheckoutArt from '../checkout/CheckoutArt.vue'
import BookingPicker from './BookingPicker.vue'
import OfferTicket from './OfferTicket.vue'
import ShareActions from './ShareActions.vue'
import { eligibleIds, pickedTimes, planStats } from './schedule.js'
import '../components/events.css'
import './invitations.css'

const props = defineProps({ anchor:Number, current:Number, manage:Boolean })
const emit = defineEmits(['close','schedule'])
const endpoint = '/customer/booking-invitations'
const dialog=ref(null), heading=ref(null), scroller=ref(null), alert=ref(null)
const stage=ref(props.manage?'manage':'choose')
const selected=ref([]), order=ref(null), busy=ref(false), error=ref(''), notice=ref('')
const label=ref(''), approval=ref('automatic'), grouping=ref('together'), places=ref('')
const links=ref([]), index=ref(0), confirmReplace=ref(false), showPreview=ref(false)
const picked=computed(()=>pickedTimes(order.value?.bookings || [],selected.value))
const stats=computed(()=>planStats(picked.value,grouping.value))
const limit=computed(()=>stats.value.limit ?? Number(places.value))
const valid=computed(()=>label.value.trim() && Number.isInteger(limit.value) && limit.value>0 && limit.value<=2147483647 && !stats.value.conflict)
const countText=n=>n===1?t('1 link','رابط واحد'):n+' '+t('links','روابط')
const link=computed(()=>links.value[index.value])
const scene=computed(()=>({choose:'04A',group:'04B',review:'04C',share:'04C',manage:'04D'})[stage.value])
const title=computed(()=>({
  choose:t('Choose bookings','اختر الحجوزات'), group:t('Group bookings','تجميع الحجوزات'),
  review:t('Review invitations','راجع الدعوات'), share:t('Share invitation','مشاركة الدعوة'),
  manage:t('Manage links','إدارة الروابط'),
})[stage.value])
const groupChoices=computed(()=>[
  ['together',Tickets,t('One link for everything','رابط واحد لكل المواعيد'),1],
  ['date',CalendarDays,t('One per date','رابط لكل تاريخ'),stats.value.dates],
  ['booking',Ticket,t('One per booking','رابط لكل حجز'),picked.value.length],
])
const approvals=computed(()=>[
  ['automatic',Zap,t('Automatic','تلقائية'),t('Players join without waiting.','ينضم اللاعبون مباشرة.')],
  ['manual',UserRoundCheck,t('Manual','يدوية'),t('You review each request.','تراجع كل طلب بنفسك.')],
])
const actionLabel = action => ({
  pause:t('Pause','إيقاف مؤقت'),resume:t('Resume','استئناف'),replace:t('Replace','استبدال'),
})[action]
const accountToken=getCustomerToken()
const scope=activeBrand.value?.ownerUserId ? {brand_owner:String(activeBrand.value.ownerUserId)} : {}
let reviewBody, manageBody, closed=false
const close=()=>emit('close')
function changed(e) {
  if(!e || !e.key || e.key===CUSTOMER_TOKEN_KEY) {
    if(accountToken!==getCustomerToken()) close()
  }
}
onMounted(()=>{
  dialog.value.showModal()
  window.addEventListener('storage',changed)
  load()
})
onBeforeUnmount(()=>{
  closed=true
  window.removeEventListener('storage',changed)
  dialog.value?.close()
})
watch(()=>props.anchor,close)
async function focusTitle(){
  await nextTick()
  if (scroller.value) scroller.value.scrollTop=0
  heading.value?.focus({preventScroll:true})
}
function go(view,i=0) {
  error.value=''
  notice.value=''
  confirmReplace.value=false
  showPreview.value=false
  stage.value=view
  index.value=i
  focusTitle()
}
async function request(path,body,query) {
  if(!accountToken || accountToken!==getCustomerToken()) { close();return }
  busy.value=true
  error.value=''
  notice.value=''
  const r=await apiFetch(endpoint+path,{method:body?'POST':'GET',body,query,timeout:15000})
  busy.value=false
  if(closed || accountToken!==getCustomerToken()) { close();return }
  if(!r.success) {
    error.value=[404,409,422].includes(r.status)?'changed':'retry'
    nextTick(()=>alert.value?.focus())
    return
  }
  return r.data
}
async function load(view=stage.value,keep=false) {
  if(busy.value) return
  const data=await request('',null,{booking_id:props.anchor,...scope})
  if(!data) return
  order.value=data
  const ids=eligibleIds(data.bookings)
  selected.value=keep?selected.value.filter(id=>ids.includes(id)):
    props.current && ids.includes(props.current)?[props.current]:ids.length===1?ids:[]
  links.value=data.links
  go(view)
  if(keep) notice.value=t('Bookings updated. Check your selection again.','تم تحديث الحجوزات. راجع اختيارك.')
}
function duplicate() {
  const original=link.value
  selected.value=pickedTimes(order.value.bookings,original.booking_ids).map(r=>r.id)
  label.value=original.label.slice(0,80)
  approval.value=original.approval
  places.value=original.places
  grouping.value='together'
  go('choose')
  notice.value=t('Edit this copy. The original invitation stays the same.','عدّل النسخة. لن تتغير الدعوة الأصلية.')
}
function group() {
  if(picked.value.length<=1 || (grouping.value==='date' && stats.value.dates<=1)) grouping.value='together'
  go('group')
}
async function review() {
  if(busy.value || !valid.value) return
  const draft={...scope,booking_id:props.anchor,booking_ids:picked.value.map(r=>r.id),revision:order.value.revision,
    approval:approval.value,grouping:grouping.value,label:label.value.trim(),places:limit.value}
  const data=await request('/review',draft)
  if(!data) return
  reviewBody={...draft,revision:data.revision,retry_key:crypto.randomUUID()}
  links.value=data.links
  go('review')
}
async function create() {
  if(busy.value || !reviewBody) return
  const data=await request('',reviewBody)
  if(!data) return
  links.value=data.links
  go('share')
  notice.value=t('Ready to share. Nothing was sent.','جاهز للمشاركة. لم يتم إرسال أي شيء.')
}
async function manage(action) {
  if(busy.value) return
  const current=link.value
  const path='/'+current.id+'/'+action
  if(manageBody?.path!==path || manageBody.body.version!==current.version) {
    manageBody={path,body:{...scope,version:current.version,retry_key:crypto.randomUUID()}}
  }
  const data=await request(path,manageBody.body)
  if(!data) return
  links.value[index.value]=data.link
  confirmReplace.value=false
  showPreview.value=action==='replace'
  notice.value=action==='replace'?t('Link replaced. The old address has stopped working.','تم استبدال الرابط وإيقاف العنوان القديم.'):
    action==='pause'?t('Paused. No new players can use this link.','تم الإيقاف. لا يمكن للاعبين الجدد استخدام الرابط.'):t('Link active again.','تم تفعيل الرابط مجدداً.')
  focusTitle()
}
function reset() {
  grouping.value='together'
  label.value=''
  places.value=''
  approval.value='automatic'
  load('choose')
}
function chooseLink(i){
  index.value=i
  confirmReplace.value=false
  showPreview.value=false
  notice.value=''
  error.value=''
}
</script>
<template>
  <Teleport to="body">
    <dialog ref="dialog" aria-labelledby="invite-title" class="ev-root invites inv-dialog" :class="{'ev-dark':customerTheme==='dark'}"
      :dir="arabic?'rtl':'ltr'" data-no-translate @cancel.prevent="!busy && close()">
      <div class="inv-frame" :data-view="stage">
        <header class="inv-hero" :data-art="scene">
          <div>
            <span class="inv-tag"><LockKeyhole :size="14"/>{{t('Private · Free','خاصة · مجانية')}}</span>
            <h2 ref="heading" tabindex="-1" id="invite-title">{{title}}</h2>
            <div v-if="['choose','group','review'].includes(stage)" class="inv-progress" aria-hidden="true">
              <i v-for="n in 3" :key="n" :class="{done:n<=['','choose','group','review'].indexOf(stage)}"/>
            </div>
          </div>
          <CheckoutArt :scene="scene"/>
          <button class="iv-btn inv-close" :aria-label="t('Close','إغلاق')" :disabled="busy" @click="close"><X :size="19"/></button>
        </header>
        <div ref="scroller" class="inv-scroll">
          <div v-if="error" class="inv-note warning" tabindex="-1" ref="alert" role="alert">
            <CircleAlert :size="18"/>
            <div>{{error==='changed'?t('These bookings or links changed. Refresh to check the latest details.','تغيرت الحجوزات أو الروابط. حدّث لعرض التفاصيل.') :
              t('Couldn’t reach Bookboll. Check your connection and try again.','تعذّر الاتصال ببوكبول. تحقق من الاتصال وحاول مجدداً.')}}
              <button v-if="!order || error==='changed'" class="iv-btn" :disabled="busy" @click="load(stage==='manage'?'manage':'choose',true)">
                <RefreshCw :size="16"/>{{t('Refresh','تحديث')}}
              </button>
            </div>
          </div>
          <p v-if="notice" class="inv-note success" role="status"><CircleCheck :size="18"/>{{notice}}</p>
          <p v-if="!order && busy" class="inv-body" role="status">{{t('Checking your bookings…','جارٍ التحقق من حجوزاتك…')}}</p>
          <fieldset v-if="order" class="inv-layout" :disabled="busy || error==='changed'">
            <template v-if="stage==='choose'">
              <BookingPicker v-model="selected" :current="current" :bookings="order.bookings"/>
              <aside class="inv-stack">
                <div class="inv-stub">
                  <ListChecks :size="23"/>
                  <strong>{{picked.length}} {{t('bookings','حجوزات')}} · {{stats.dates}} {{t('dates','تواريخ')}}</strong>
                  <span>{{t('Choose the exact times for your players. They’ll receive a fixed schedule.','حدّد المواعيد بدقة. سيتلقى اللاعبون جدولاً ثابتاً.')}}</span>
                </div>

                <button class="iv-btn" @click="emit('schedule')"><Share2 :size="16"/>{{t('Share times only','مشاركة المواعيد فقط')}}</button>
                <p v-if="stats.conflict" class="inv-note warning">{{t('These times have different player limits. Create a separate invitation for each limit.','تختلف أعداد اللاعبين لهذه المواعيد. أنشئ دعوة منفصلة لكل عدد.')}}</p>
              </aside>
            </template>
            <template v-else-if="stage==='group'">
              <div class="inv-stack">
                <label class="inv-field">{{t('Invitation name','اسم الدعوة')}}<input v-model="label" maxlength="80" :placeholder="t('Friday football','كرة القدم يوم الجمعة')"/>
                  <small>{{t('Only you see this name.','أنت فقط ترى هذا الاسم.')}}</small>
                </label>
                <fieldset class="inv-stack">
                  <legend>{{t('How should we split the links?','كيف نوزّع الروابط؟')}}</legend>
                  <label v-for="[value,icon,text,count] of groupChoices" :key="value" class="inv-choice" :class="{picked:grouping===value,excluded:value!=='together' && count===1}">
                    <component :is="icon" :size="18"/><span>{{text}}<small>{{countText(count)}}</small></span>
                    <input type="radio" v-model="grouping" :value="value" :disabled="value!=='together' && count===1"/>
                  </label>
                </fieldset>
                <fieldset class="inv-stack">
                  <legend>{{t('Player approval','الموافقة على اللاعبين')}}</legend>
                  <label v-for="[value,icon,text,hint] of approvals" :key="value" class="inv-choice" :class="{picked:approval===value}">
                    <component :is="icon" :size="18"/><span>{{text}}<small>{{hint}}</small></span><input type="radio" v-model="approval" :value="value"/>
                  </label>
                </fieldset>
              </div>
              <aside class="inv-stack">
                <div class="inv-stub"><Link2 :size="22"/><strong>{{countText(stats.links)}}</strong>
                  <span>{{picked.length}} {{t('bookings','حجوزات')}} · {{stats.dates}} {{t('dates','تواريخ')}}</span>
                </div>
                <label class="inv-field">{{t('Player places per time','عدد اللاعبين لكل موعد')}}
                  <input v-if="!stats.limit" type="number" inputmode="numeric" v-model="places" min="1" step="1" placeholder="12"/>
                  <strong v-else>{{stats.limit}} · {{t('Already set','محدد سابقاً')}}</strong>
                  <small>{{t('All links for the same time share these places, including parallel courts. The venue price stays the same.','تشترك جميع روابط الموعد نفسه في هذه الأماكن بما فيها الملاعب المتزامنة. لا يتغير سعر الملعب.')}}</small>
                  <small v-if="places!=='' && (!Number.isInteger(limit) || limit<1 || limit>2147483647)" role="alert">{{t('Enter a positive whole number.','أدخل عدداً صحيحاً موجباً.')}}</small>
                </label>
              </aside>
            </template>
            <template v-else-if="link">
              <div class="inv-stack">
                <h3><Link2 :size="18"/>{{stage==='manage'?t('Checkout links','روابط الطلب'):t('Your invitations','دعواتك')}} · {{links.length}}</h3>
                <div class="inv-links">
                  <button v-for="(item,i) in links" :key="item.id??i" class="inv-choice" :aria-pressed="i===index" @click="chooseLink(i)">
                    <span><bdi>{{item.label}}</bdi>
                      <small>{{venueDay(item.windows[0].date,arabic)}} · <bdi dir="ltr">{{venueTime(item.windows[0],arabic)}}</bdi></small>
                      <small>{{item.booking_ids.length}} {{t('bookings','حجوزات')}} · {{item.claimed}} / {{item.places}} {{t('places used','أماكن مستخدمة')}}</small>
                    </span>
                    <span v-if="item.status==='paused'" class="inv-tag amber"><Pause :size="13"/>{{t('Paused','متوقف')}}</span>
                    <span v-else-if="item.status==='unavailable'" class="inv-tag amber">{{t('Unavailable','غير متاح')}}</span>
                    <Check v-else-if="i===index" :size="18"/>
                  </button>
                </div>
                <details class="inv-refs">
                  <summary>{{t('Included references · Only you','أرقام الحجوزات · لك فقط')}}<ChevronDown :size="16"/></summary>
                  <bdi v-for="r in pickedTimes(order.bookings,link.booking_ids)" :key="r.id" dir="ltr">{{r.booking_id}}</bdi>
                </details>
              </div>
              <div class="inv-stack" :key="index">
                <template v-if="stage==='manage'">
                  <h3><LockKeyhole :size="17"/><bdi>{{link.label}}</bdi></h3>
                  <span v-if="link.status==='active'" class="inv-tag"><CircleCheck :size="15"/>{{t('Active','نشط')}}</span>
                  <p>{{link.approval==='manual'?t('Manual approval','موافقة يدوية'):t('Automatic approval','موافقة تلقائية')}} · {{t('Only by link','عبر الرابط فقط')}}</p>
                  <p v-if="link.status==='unavailable'" class="inv-note warning">{{t('This schedule changed or ended. Make a new link for upcoming bookings.','تغيّر الجدول أو انتهى. أنشئ رابطاً جديداً للمواعيد القادمة.')}}</p>
                  <template v-else-if="confirmReplace">
                    <p class="inv-note warning"><CircleAlert :size="17"/>{{t('The old link will stop working immediately. Existing players and other links stay unchanged.','سيتوقف الرابط القديم فوراً. لن يتأثر اللاعبون الحاليون أو الروابط الأخرى.')}}</p>
                    <button class="iv-btn solid" @click="manage('replace')">{{t('Replace link','استبدال الرابط')}}</button>
                    <button class="iv-btn" @click="confirmReplace=false">{{t('Cancel','إلغاء')}}</button>
                  </template>
                  <div v-else class="inv-share">
                    <button class="iv-btn" @click="showPreview=!showPreview" :aria-expanded="showPreview">
                      <Eye :size="16"/>{{showPreview?t('Hide preview','إخفاء المعاينة'):t('Preview','معاينة')}}
                    </button>
                    <button class="iv-btn" @click="duplicate"><CopyPlus :size="16"/>{{t('Duplicate','نسخ الدعوة')}}</button>
                    <button class="iv-btn" v-if="link.status==='paused'" @click="manage('resume')"><Play :size="16"/>{{actionLabel('resume')}}</button>
                    <button class="iv-btn" v-else @click="manage('pause')"><Pause :size="16"/>{{actionLabel('pause')}}</button>
                    <button class="iv-btn" @click="confirmReplace=true"><Replace :size="16"/>{{actionLabel('replace')}}</button>
                  </div>
                </template>
                <template v-if="stage!=='manage' || (showPreview && !confirmReplace)">
                  <h3><Eye :size="17"/>{{t('Recipient preview','معاينة المستلم')}}</h3>
                  <OfferTicket :link="link"/>
                </template>
                <template v-if="stage==='share' || (stage==='manage' && link.status==='active' && !confirmReplace)">
                  <h3 v-if="stage==='manage'"><Share2 :size="17"/>{{t('Share again','المشاركة مجدداً')}}</h3>
                  <ShareActions :link="link"/>
                </template>
                <p v-if="stage!=='manage' || showPreview" class="inv-note"><Info :size="16"/>{{t('Guests can preview these times. Joining and entry passes aren’t open yet.','يمكن للضيوف معاينة المواعيد. الانضمام وتصاريح الدخول غير متاحة بعد.')}}</p>
              </div>
            </template>
            <p v-else class="inv-note"><Link2 :size="18"/>{{t('No links yet. Choose bookings to create a private invitation.','لا توجد روابط بعد. اختر الحجوزات لإنشاء دعوة خاصة.')}}</p>
          </fieldset>
        </div>
        <footer v-if="order" class="inv-footer">
          <button class="iv-btn plain" :disabled="busy" v-if="stage==='group' || stage==='review'" @click="go(stage==='group'?'choose':'group')">
            <ArrowLeft class="iv-flip" :size="17"/>{{t('Back','رجوع')}}
          </button>
          <button v-if="stage==='choose'" class="iv-btn plain" :disabled="busy" @click="load('manage')"><Link2 :size="17"/>{{t('Manage links','إدارة الروابط')}} ({{order.links.length}})</button>
          <button v-if="stage==='share'" class="iv-btn" :disabled="busy" @click="load('manage')"><Link2 :size="16"/>{{t('Manage links','إدارة الروابط')}}</button>
          <button v-if="stage==='manage'" class="iv-btn" :disabled="busy" @click="reset"><Plus :size="17"/>{{t('New invitation','دعوة جديدة')}}</button>
          <button v-if="['share','manage'].includes(stage)" class="iv-btn solid" :disabled="busy" @click="close">{{t('Done','تم')}}</button>
          <button v-else-if="stage==='choose'" class="iv-btn solid" :disabled="busy || !picked.length || stats.conflict || error==='changed'" @click="group">
            {{t('Review selection','مراجعة التحديد')}} ({{picked.length}})<ArrowRight class="iv-flip" :size="17"/>
          </button>
          <button v-else-if="stage==='group'" class="iv-btn solid" :disabled="busy || !valid || error==='changed'" @click="review">
            <Eye :size="17"/>{{busy?t('Checking…','جارٍ التحقق…'):t('Preview','معاينة')+' · '+countText(stats.links)}}
          </button>
          <button v-else-if="stage==='review'" class="iv-btn solid" :disabled="busy || error==='changed'" @click="create">
            <Send :size="17"/>{{busy?t('Creating…','جارٍ الإنشاء…'):t('Create','إنشاء')+' '+countText(links.length)}}
          </button>
        </footer>
      </div>
    </dialog>
  </Teleport>
</template>
