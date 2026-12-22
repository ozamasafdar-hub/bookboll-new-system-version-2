<script setup>
import { ref, computed } from 'vue'
import { Share2, CalendarDays, CalendarRange, Clock3, MapPin, MessageCircle, Shirt, TicketCheck, Users, History, CreditCard, ArrowUpRight, CircleAlert, Wallet, Navigation } from 'lucide-vue-next'
import CheckoutArt from '../checkout/CheckoutArt.vue'
import ServiceTerms from '../../customer/components/ServiceTerms.vue'
import { venueDay,venueTime } from '../../lib/bookingOrder.js'
import { arabic, t, label, local, money, statusTone } from './labels.js'
import { gameUrl,eventClosed,hasPass } from './activities.js'
import InvitationEntry from '../invitations/InvitationEntry.vue'
import { canShareBooking } from '../../lib/bookingOrder.js'
const invite = ref(false)
const props=defineProps({event:Object,showPass:Boolean})
defineEmits(['open'])
const game=computed(()=>props.event.game)
const request=computed(()=>props.event.request)
const closed=computed(()=>eventClosed(game.value))
const available=computed(()=>!closed.value && props.event.period==='upcoming')
const valid=computed(()=>hasPass(props.event))
const url=computed(()=>local(gameUrl(game.value)))
const venue=computed(()=>game.value.hide_location && !props.event.host && !props.event.playing ? '' :
  [game.value.locationName || game.value.custom_location_name,game.value.locationAddress || game.value.custom_location_address].filter(Boolean).join(', '))
const personalState=computed(()=>closed.value?'cancelled':props.event.state)
</script>
<template>
  <header class="fixture-head">
    <div>
      <div class="tags">
        <span v-if="event.host" class="tag purple"><CalendarRange :size="15"/>{{label('hosting')}}</span>
        <span v-if="personalState" class="tag" :class="statusTone(personalState)"><Shirt :size="15"/>{{label(personalState)}}</span>
      </div>
      <h1 tabindex="-1">{{showPass?t('My event pass','بطاقة الفعالية'):t('Activity details','تفاصيل النشاط')}}</h1>
      <p><bdi>{{game.title || game.sport || t('Event','فعالية')}}</bdi></p>
    </div>
    <CheckoutArt scene="03D"/>
  </header>
  <div v-if="showPass && !valid" role="status" class="panel"><h2><CircleAlert :size="19"/>{{t('No active pass for this visit','لا توجد بطاقة سارية لهذه الزيارة')}}</h2></div>
  <div class="details-grid">
    <div class="detail-stack">
      <section class="panel" :class="{'player-pass':showPass&&valid}">
        <h2 v-if="showPass && valid"><TicketCheck :size="20"/>{{t('Confirmed place','مكان مؤكد')}}</h2>
        <h2 v-else><CalendarDays :size="19"/>{{available?t('Next visit','الزيارة التالية'):t('Event schedule','جدول الفعالية')}}</h2>
        <strong v-if="showPass && valid"><bdi>{{request.joiner_name}}</bdi></strong>
        <p v-if="game.hostName">{{t('Hosted by','المستضيف')}} <bdi>{{game.hostName}}</bdi></p>
        <div class="visit-time">
          <strong><CalendarDays :size="17"/>{{venueDay(game.game_date,arabic)||t('Date to be confirmed','سيتم تحديد التاريخ')}}</strong>
          <strong v-if="game.start_time"><Clock3 :size="17"/><bdi dir="ltr">{{venueTime(game,arabic)}}</bdi></strong>
          <small>{{game.timezone}}</small>
        </div>
        <p v-if="venue"><MapPin :size="16"/> {{venue}}</p>
        <p v-if="showPass && valid">{{t('This confirms your place on the roster. Follow the venue’s entry rules.','تؤكد هذه البطاقة تسجيلك في قائمة اللاعبين. اتبع قواعد الدخول الخاصة بالملعب.')}}</p>
        <p v-if="closed" class="red">{{game.moderation_status==='removed'?label('removed'):t('Event cancelled','أُلغيت الفعالية')}} <bdi v-if="event.host">{{game.moderation_reason}}</bdi></p>
        <div class="controls">
          <a v-if="venue && available" class="action" :href="'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent(venue)" target="_blank" rel="noopener noreferrer"><Navigation :size="17"/>{{t('Directions','الاتجاهات')}}</a>
          <router-link v-if="!closed && (event.host || event.playing) && game.game_type!=='tournament'" class="action" :to="url+'?chat=1'"><MessageCircle :size="17"/>{{t('Event chat','محادثة الفعالية')}}</router-link>
          <router-link v-if="game.community_id" class="action" :to="local('/communities/'+game.community_id)">{{game.communityName || t('Community','المجتمع')}}</router-link>
        </div>
        <router-link v-if="!closed" class="action soft" :to="url">{{game.game_type==='tournament'?t('View tournament','عرض البطولة'):t('View event','عرض الفعالية')}}<ArrowUpRight :size="17"/></router-link>
      </section>
      <section class="panel" v-if="event.rows.length">
        <h2><CalendarRange :size="19"/>{{t('Venue bookings','حجوزات الملاعب')}}</h2>
        <button class="line-action" v-for="r in event.rows" :key="r.id" :data-focus="'ref'+r.id" @click="$emit('open',{booking:r.id})"><bdi>{{r.bookingRef}}</bdi>{{venueDay(r.booking_date,arabic)}} · {{label(r.booking_status)}}<ArrowUpRight :size="16"/></button>
        <button v-if="available && event.host && event.rows.some(canShareBooking)" class="action" aria-haspopup="dialog" @click="invite=true"><Share2 :size="16"/>{{t('Share link','مشاركة الرابط')}}</button>
        <InvitationEntry v-if="invite" :bookings="event.rows" :current="event.rows.find(canShareBooking)?.id" @close="invite=false"/>
      </section>
    </div>
    <aside class="detail-stack">
      <section v-if="event.host" class="panel">
        <h2><Users :size="19"/>{{t('Host controls','أدوات المستضيف')}}</h2>
        <strong>{{game.acceptedCount}} / {{game.max_players || '—'}} {{t('players','لاعبين')}}</strong>
        <p v-if="game.payment_model_version===2">{{game.payment_mode==='deposit'?t('Deposit and pay on arrival','عربون والدفع عند الوصول'):t('Full online payment · booking credit','دفع كامل عبر الإنترنت · رصيد الحجز')}}</p>
        <router-link v-if="!closed" class="action solid" :to="url+'/requests'">{{t('Manage players','إدارة اللاعبين')}}{{game.pendingCount?' ('+game.pendingCount+')':''}}</router-link>
        <router-link class="action" :to="local('/my-wallet')"><Wallet :size="17"/>{{t('My wallet','محفظتي')}}</router-link>
      </section>
      <section class="panel" v-if="request">
        <h2><Shirt :size="19"/>{{t('My place','مكاني')}}</h2>
        <span :class="['tag',statusTone(personalState)]">{{label(personalState)}}</span>
        <template v-if="request.amount_paid>0">
          <div class="price"><span>{{t('Paid','المدفوع')}}</span><bdi dir="ltr">{{money(request.amount_paid,request.currency)}}</bdi></div>
          <ServiceTerms v-if="valid" :text="request.leaving_terms"/>
        </template>
        <p v-if="valid && request.arrival_due>0">{{t('Due on arrival','مستحق عند الوصول')}} <bdi dir="ltr">{{money(request.arrival_due,request.currency)}}</bdi></p>
        <button v-if="valid && !showPass" class="action solid" data-focus="pass" @click="$emit('open',{pass:game.id})"><TicketCheck :size="18"/>{{t('Show pass','عرض البطاقة')}}</button>
        <router-link v-if="available && event.state==='payment_pending'" class="action solid" :to="url"><CreditCard :size="17"/>{{t('Finish payment','إكمال الدفع')}}</router-link>
        <router-link v-else-if="available && !event.host" class="action" :to="url">{{valid?t('Manage my place','إدارة مكاني'):t('View request','عرض الطلب')}}</router-link>
        <router-link v-if="request.payment_status?.includes('refund')" class="action" :to="local('/my-wallet')">{{t('View my refund','عرض الاسترداد')}}</router-link>
      </section>
      <section v-if="event.history.length" class="panel">
        <h2><History :size="18"/>{{t('Previous requests','الطلبات السابقة')}}</h2>
        <div v-for="r in event.history" :key="r.id">
          <bdi>{{new Date(r.created_at).toLocaleDateString(arabic?'ar':'en-GB')}}</bdi> · {{label(r.status)}}
          <p v-if="r.amount_paid">{{money(r.amount_paid,r.currency)}} · {{label(r.payment_status)}}</p>
        </div>
      </section>
    </aside>
  </div>
</template>
