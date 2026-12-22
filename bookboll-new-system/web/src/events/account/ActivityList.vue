<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { CalendarRange, Shirt, CheckCircle2, CircleAlert, CalendarCheck, ChevronRight, ChevronLeft, Clock3,
  MapPin, ArrowRight, Search, X, Plus, RefreshCw, CalendarDays, Wallet, Users, Layers3, ListFilter, TicketCheck } from 'lucide-vue-next'
import { walletMoney } from '../../lib/myWallet.js'
import { groupBookingTimes, venueDay, venueTime } from '../../lib/bookingOrder.js'
import { filterActivities, gameUrl, eventClosed, hasPass } from './activities.js'
import { arabic, t, local, label, sum, paymentLabel, statusTone } from './labels.js'
import BookingInvites from '../invitations/BookingInvites.vue'
import BookingTimeGroup from './BookingTimeGroup.vue'
import CheckoutArt from '../checkout/CheckoutArt.vue'

const props=defineProps({account:Object,refunds:Array,title:String,scopedSite:Boolean})
const emit=defineEmits(['open','refresh'])
const route=useRoute(),router=useRouter()
const periods=['upcoming','past','cancelled']
const roles={all:Layers3,booked:CalendarCheck,hosting:CalendarRange,joined:Shirt}
const actions=computed(()=>{
  const list=[]
  for(const {game,host,period,state,request} of props.account.events.values()){
    if(period!=='upcoming' || eventClosed(game)) continue
    if(host && game.pendingCount && !game.requests_closed) list.push({title:game.title,icon:Users,
      text:t('Review requests','مراجعة الطلبات')+' ('+game.pendingCount+')',to:local(gameUrl(game)+'/requests')})
    if(state==='payment_pending') list.unshift({title:game.title,icon:Clock3,
      text:t('Finish payment','إكمال الدفع')+(request.seat_reserved_until?' · '+new Date(request.seat_reserved_until).toLocaleString(arabic.value?'ar':'en-GB',{dateStyle:'short',timeStyle:'short'}):''),to:local(gameUrl(game))})
  }
  for(const refund of props.refunds) if(!refund.deadline_passed) list.push({title:walletMoney(refund.amount_minor,refund.currency),icon:Wallet,
    text:t('Choose refund method','اختيار طريقة الاسترداد'),to:local('/my-wallet?refund='+refund.id)})
  return list
})
const filters=computed(()=>{
  const {period,role,type,q,page}=route.query
  return {period:periods.includes(period)?period:'upcoming',
    role:!props.scopedSite && Object.hasOwn(roles,role)?role:'all',
    type:!props.scopedSite && ['events','bookings'].includes(type)?type:'all',
    q:typeof q==='string'?q:'',page:Number.isSafeInteger(+page)?+page:1}
})
const result=computed(()=>{
  const page=filterActivities(props.account.items,filters.value)
  return {...page,visible:page.visible.map(item=>({...item,slots:groupBookingTimes(item.rows.filter(row=>row.period===item.period))}))}
})
function set(values){
  const query={...route.query,page:undefined,...values}
  for(const k of ['role','q','type','period','page']) if(!query[k]||query[k]==='all'||query[k]==='upcoming'||query[k]===1) delete query[k]
  router.replace({path:route.path,query})
}
function page(n){
  set({page:n})
  document.getElementById('visit-filter')?.scrollIntoView({block:'center'})
}
function when(day,part){
  if(!day)return '–'
  return new Date(day+'T00:00:00').toLocaleDateString(arabic.value?'ar':'en-GB',{[part]:part==='day'?'numeric':'short'})
}
function status(item){
  if(item.event){
    const e=item.event
    if(e.game.moderation_status==='removed')return 'removed'
    if(eventClosed(e.game)) return 'cancelled'
    return e.state || (item.period==='past'?'archived':e.game.status)
  }
  const states=new Set(item.rows.map(r=>r.booking_status))
  return states.size===1?item.rows[0].booking_status:'multiple'
}
function go(item){
  if(item.event) emit('open',{event:item.event.game.id})
  else if(props.account.orders.get(item.rows[0].orderKey).length>1) emit('open',{order:item.rows[0].id})
  else emit('open',{booking:item.rows[0].id})
}
</script>

<template>
  <header class="fixture-head">
    <div>
      <h1 tabindex="-1">{{title}}</h1>
      <div class="controls" v-if="!scopedSite">
        <router-link class="action solid" :to="local('/facilities')"><Plus :size="18"/>{{t('Book a venue','حجز ملعب')}}</router-link>
        <router-link class="action" :to="local('/host-game')"><CalendarRange :size="17"/>{{t('Host an event','استضافة فعالية')}}</router-link>
      </div>
    </div>
    <CheckoutArt scene="03A"/>
  </header>
  <section v-if="actions.length" class="due-now">
    <h2><CircleAlert :size="19"/>{{t('Needs your attention','يتطلب انتباهك')}}</h2>
    <router-link v-for="a in actions" :key="a.to" :to="a.to">
      <component :is="a.icon" :size="18"/><bdi>{{a.title}}</bdi><strong>{{a.text}}</strong><ArrowRight class="flip" :size="16"/>
    </router-link>
  </section>
  <div class="period-row" id="visit-filter">
    <div class="periods">
      <button v-for="key in periods" :key="key" :aria-pressed="filters.period===key" @click="set({period:key})">{{label(key)}} <b>{{result.counts[key]}}</b></button>
    </div>
    <label class="search"><Search :size="18"/><input type="search" :aria-label="t('Search your schedule','ابحث في جدولك')" :value="filters.q" @input="set({q:$event.target.value})" :placeholder="t('Search by name or reference','ابحث بالاسم أو المرجع')"/></label>
  </div>
  <div class="filter-line">
    <div v-if="!scopedSite" class="roles">
      <button v-for="(icon,key) in roles" :key="key" :aria-pressed="key===filters.role" @click="set({role:key})">
        <component :is="icon" :size="16"/>{{label(key)}}
      </button>
    </div>
    <label v-if="!scopedSite" class="type"><ListFilter :size="17"/><select :aria-label="t('Activity type','نوع النشاط')" :value="filters.type" @change="set({type:$event.target.value})">
      <option value="all">{{t('All activities','كل الأنشطة')}}</option>
      <option value="bookings">{{label('bookings')}}</option>
      <option value="events">{{label('events')}}</option>
    </select></label>
    <button class="refresh" :aria-label="t('Refresh','تحديث')" @click="emit('refresh')"><RefreshCw :size="17"/></button>
  </div>
  <div v-if="!result.visible.length" class="vacant">
    <CalendarDays :size="34"/><h2>{{t('No visits in this view','لا توجد زيارات في هذا العرض')}}</h2>
    <button v-if="filters.q||filters.role!=='all'||filters.type!=='all'" class="action" @click="set({q:'',type:'all',role:'all'})"><X :size="16"/>{{t('Clear filters','مسح الفلاتر')}}</button>
    <p v-else-if="account.items.length">{{t('Try another period to see your other visits.','اختر فترة أخرى لعرض باقي الزيارات.')}}</p>
    <router-link v-if="!scopedSite" class="action" :to="local(filters.type==='events'?'/games':'/facilities')">{{filters.type==='events'?t('Browse events','تصفّح الفعاليات'):t('Find a venue','ابحث عن ملعب')}}</router-link>
  </div>
  <div v-else class="visits">
    <article v-for="item in result.visible" :key="item.key" class="activity-card" :class="{'joined-visits':item.guest}">
      <div class="date-stub" aria-hidden="true"><span>{{when(item.date,'weekday')}}</span><strong>{{when(item.date,'day')}}</strong><span>{{when(item.date,'month')}}</span></div>
      <div v-if="item.guest" class="fixture-info">
        <div class="tags"><span class="tag green"><CheckCircle2 :size="14"/>{{label('joined')}}</span>
          <span v-if="item.admission" class="tag blue"><TicketCheck :size="14"/>{{item.admission==='paid'?t('Paid','مدفوع'):t('Free','مجاني')}}</span>
        </div>
        <h2><bdi>{{item.title}}</bdi></h2>
        <p><MapPin :size="15"/><bdi>{{item.venue}}</bdi></p>
        <p class="fixture-times"><Clock3 :size="15"/>{{venueDay(item.date,arabic)}} <bdi v-for="(w,i) in item.windows" :key="i" dir="ltr">{{venueTime(w,arabic)}}{{w.units>1?' × '+w.units:''}}</bdi></p>
        <p v-if="item.host"><Users :size="15"/>{{t('Hosted by','المستضيف')}} <bdi>{{item.host}}</bdi></p>
      </div>
      <div v-else class="fixture-info">
        <div class="tags">
          <span v-for="role in item.roles.filter(r=>r!=='joined')" :key="role" :class="['tag',role==='hosting'?'purple':role==='joined'?'green':'blue']"><component :is="roles[role]" :size="14"/>{{label(role)}}</span>
          <span :class="['tag',statusTone(status(item))]"><component :is="['confirmed','accepted'].includes(status(item))?CheckCircle2:statusTone(status(item))==='red'?CircleAlert:Clock3" :size="14"/>{{item.event?.state==='pending'&&!eventClosed(item.event.game)?t('Request pending','الطلب قيد المراجعة'):label(status(item))}}</span>
        </div>
        <h2><button class="visit-link" :data-focus="item.key" @click="go(item)"><bdi>{{item.title || t('Event','فعالية')}}</bdi></button></h2>
        <p v-if="item.venue"><MapPin :size="15"/><bdi>{{item.venue}}</bdi></p>
        <p v-if="!item.rows.length" class="fixture-times"><Clock3 :size="15"/><span>{{venueDay(item.date,arabic) || t('Date to be confirmed','سيتم تحديد التاريخ')}}</span>
          <bdi v-if="item.event?.game.start_time" dir="ltr">{{venueTime(item.event.game,arabic)}}</bdi>
        </p>
      </div>
      <div v-if="item.guest && item.visitId" class="fixture-end">
        <button class="action soft" :data-focus="item.key" @click="emit('open',{visit:item.visitId})">{{t('View booking','عرض الحجز')}}<ArrowRight class="flip" :size="16"/></button>
      </div>
      <div v-else-if="!item.guest" class="fixture-end">
        <template v-if="item.rows.length">
          <strong><bdi dir="ltr">{{sum(item.rows,'total')}}</bdi></strong>
          <small>{{item.rows.length===1?paymentLabel(item.rows[0]):item.rows.length+' '+t('bookings','حجوزات')}}</small>
        </template>
        <router-link v-if="item.event?.host && !eventClosed(item.event.game)" class="action solid" :to="local(gameUrl(item.event.game)+'/requests')"><Users :size="16"/>{{t('Manage players','إدارة اللاعبين')}}</router-link>
        <button v-if="item.event && item.period==='upcoming' && hasPass(item.event)" class="action solid" :data-focus="'pass'+item.key" @click="emit('open',{pass:item.event.game.id})"><TicketCheck :size="17"/>{{t('Show pass','عرض البطاقة')}}</button>
        <button v-else-if="!item.event?.host || eventClosed(item.event.game)" class="action soft" :data-focus="'view'+item.key" @click="go(item)">{{item.event?t('View activity','عرض النشاط'):account.orders.get(item.rows[0].orderKey).length>1?t('View order','عرض الطلب'):t('View booking','عرض الحجز')}}<ChevronRight class="flip" :size="16"/></button>
      </div>
      <div v-if="item.slots.length" class="activity-times">
        <BookingTimeGroup v-for="slot in item.slots" :key="slot.key" :slot="slot" :compact="!item.event" @open="emit('open',$event)"/>
        <BookingInvites v-if="item.rows[0]?.gameSize && item.period==='upcoming'" :bookings="item.rows"/>
      </div>
    </article>
    <div class="pager" v-if="result.pages>1">
      <button class="action" :disabled="result.current===1" @click="page(result.current-1)" :aria-label="t('Previous page','السابق')"><ChevronLeft class="flip" :size="18"/></button>
      <span role="status">{{result.current}} / {{result.pages}}</span>
      <button class="action" :disabled="result.current===result.pages" @click="page(result.current+1)" :aria-label="t('Next page','التالي')"><ChevronRight class="flip" :size="18"/></button>
    </div>
  </div>
</template>
<style scoped>
/* Keep the references and invitations above the card-wide order link. */
.activity-times{grid-column:1/-1;min-width:0;position:relative;z-index:1}
.activity-times .time-group:last-child{padding-bottom:0}
</style>
