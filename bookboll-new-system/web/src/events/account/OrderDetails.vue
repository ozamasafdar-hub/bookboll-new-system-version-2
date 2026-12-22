<script setup>
import { computed, onMounted, ref } from 'vue'
import { Files, MapPin, Clock3, CalendarCheck, Share2, Link2, CreditCard, ReceiptText, ArrowUpRight, CalendarRange, ChevronRight, ChevronDown,
  Navigation, Phone, Wallet, Ban, CalendarDays, ListChecks, BadgeCheck } from 'lucide-vue-next'
import { useBookingRewards } from '../../customer/providerRewards.js'
import ServiceTerms from '../../customer/components/ServiceTerms.vue'
import CheckoutArt from '../checkout/CheckoutArt.vue'
import BookingInvites from '../invitations/BookingInvites.vue'
import InvitationEntry from '../invitations/InvitationEntry.vue'
import { isPreviewEnvironment } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
const invitations = isPreviewEnvironment(location.hostname) && !isEmbedded()
import { groupBookingTimes, venueDay, venueTime, canShareBooking } from '../../lib/bookingOrder.js'
import { arabic, t, local, label, paymentLabel, statusTone, money, sum } from './labels.js'
const props=defineProps({rows:Array,booking:Object,balance:Boolean,scopedSite:Boolean})
const emit=defineEmits(['open','cancel'])
const rewardLabel=useBookingRewards(()=>!props.scopedSite)
const share=ref(false),payment=ref(null)
const b=computed(()=>props.booking)
const showRows=computed(()=>b.value?[b.value]:props.rows)
const eligible=computed(()=>showRows.value.filter(r=>r.period==='upcoming'))
const active=computed(()=>showRows.value.filter(r=>r.period!=='cancelled'))
const docs=computed(()=>showRows.value.flatMap(r=>r.documents))
const days=computed(()=>{
  const result=new Map()
  for(const row of props.rows){
    if(!result.has(row.booking_date))result.set(row.booking_date,[])
    result.get(row.booking_date).push(row)
  }
  return result
})
const directions=computed(()=>b.value && (/^https:\/\/www\.google\.com\/maps\//.test(b.value.mapUrl)? b.value.mapUrl :
  'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent([b.value.locationName,b.value.address].filter(Boolean).join(', '))))
const phone=computed(()=>String(b.value?.phone||'').replace(/[^+\d]/g,''))
const openForChanges=computed(()=>b.value?.canCancel && b.value.period==='upcoming')
onMounted(()=>{if(props.balance) requestAnimationFrame(()=>{payment.value?.focus();payment.value?.scrollIntoView({block:'center'})})})
</script>
<template>
  <header class="fixture-head">
    <div>
      <span class="tag" :class="b?statusTone(b.booking_status):'blue'">
        <BadgeCheck v-if="b" :size="15"/><Files v-else :size="15"/>
        {{b ? label(b.booking_status) : rows.length+' '+t('bookings','حجوزات')}}
      </span>
      <h1 tabindex="-1">{{b?t('Booking details','تفاصيل الحجز'):t('Order details','تفاصيل الطلب')}}</h1>
      <bdi class="reference" dir="ltr">{{b?b.bookingRef:rows[0].checkoutReference || rows[0].bookingRef}}</bdi>
    </div>
    <CheckoutArt :scene="b?'03C':'03B'"/>
  </header>
  <div class="details-grid">
    <div class="detail-stack">
      <section v-if="b" class="panel">
        <h2><MapPin :size="20"/><bdi>{{b.locationName || b.listingName}}</bdi></h2>
        <p v-if="b.address">{{b.address}}</p>
        <bdi v-if="b.locationName">{{b.listingName}}</bdi>
        <div class="visit-time">
          <strong><CalendarDays :size="18"/>{{venueDay(b.booking_date,arabic)}}</strong>
          <strong><Clock3 :size="18"/><bdi dir="ltr">{{venueTime(b,arabic)}}</bdi></strong>
          <small v-if="b.timezone">{{b.timezone}}</small>
        </div>
        <div class="controls">
          <a v-if="b.locationName || b.address || b.mapUrl" class="action soft" :href="directions" target="_blank" rel="noopener noreferrer"><Navigation :size="17"/>{{t('Directions','الاتجاهات')}}</a>
          <button v-if="!balance" class="action" data-focus="balance" @click="emit('open',{balance:b.id})"><Wallet :size="17"/>{{t('View balance','عرض الرصيد')}}</button>
        </div>
        <button v-if="b.eventId" class="line-action" data-focus="event" @click="emit('open',{event:b.eventId})"><CalendarRange :size="18"/>{{t('Linked event','الفعالية المرتبطة')}}<ChevronRight class="flip" :size="17"/></button>
        <button class="line-action" data-focus="order" @click="emit('open',{order:b.id})"><Files :size="18"/>{{t('View full order','عرض الطلب بالكامل')}} ({{rows.length}})<ChevronRight class="flip" :size="17"/></button>
      </section>
      <template v-else>
        <details v-for="[date,units] in days" :key="date" open class="panel day-group">
          <summary><CalendarCheck :size="19"/>{{venueDay(date,arabic)}} <span class="tag blue">{{units.length}}</span><ChevronDown class="fold" :size="17"/></summary>
          <div v-for="slot in groupBookingTimes(units)" :key="slot.key" class="slot-line">
            <bdi>{{slot.first.listingName}}</bdi>
            <p><MapPin :size="15"/>{{slot.first.locationName}}</p>
            <p><Clock3 :size="15"/><bdi dir="ltr">{{venueTime(slot.first,arabic)}}{{slot.units.length>1?' × '+slot.units.length:''}}</bdi></p>
            <button v-for="r in slot.units" :key="r.id" class="visit-row" :data-focus="'booking'+r.id" @click="emit('open',{booking:r.id})">
              <span><bdi dir="ltr">{{r.bookingRef}}</bdi><small :class="statusTone(r.booking_status)">{{label(r.booking_status)}}</small></span>
              <bdi dir="ltr">{{money(r.total,r.currency)}}</bdi><ChevronRight class="flip" :size="17"/>
            </button>
          </div>
          <div class="price"><span>{{t('Day total','إجمالي اليوم')}}</span><bdi dir="ltr">{{sum(units,'total')}}</bdi></div>
        </details>
      </template>
      <section v-if="b && (openForChanges || b.customerCancellation)" class="panel">
        <h2><CalendarRange :size="19"/>{{t('Changes and cancellation','التعديلات والإلغاء')}}</h2>
        <template v-if="openForChanges">
          <a v-if="phone" :href="'tel:'+phone" class="action"><Phone :size="16"/>{{t('Call venue to change time','اتصل بالملعب لتغيير الوقت')}}</a>
          <p v-else>{{t('Contact the venue to change your time.','تواصل مع الملعب لتغيير الوقت.')}}</p>
          <ServiceTerms :text="b.cancellationTerms"/>
        </template>
        <button class="action" :class="{red:openForChanges}" @click="emit('cancel',b)"><Ban :size="17"/>{{openForChanges?t('Cancel booking','إلغاء الحجز'):t('Cancellation details','تفاصيل الإلغاء')}}</button>
      </section>
    </div>
    <aside class="detail-stack">
      <section class="panel" ref="payment" tabindex="-1">
        <h2><CreditCard :size="19"/>{{b?t('Booking payments','دفعات الحجز'):t('Order summary','ملخص الطلب')}}</h2>
        <span v-if="b" :class="['tag',statusTone(b.payment_status)]">{{paymentLabel(b)}}</span>
        <div v-if="b?.sessionPricing?.saved > 0" class="panel">
          <h3>{{t('Session extension discount','خصم تمديد الحجز')}}</h3>
          <div class="price"><span>{{t('Court price before extension discount','سعر الملعب قبل خصم التمديد')}}</span><bdi>{{money(b.sessionPricing.before,b.currency)}}</bdi></div>
          <div class="price"><span>{{t('You saved','وفّرت')}} <bdi v-if="b.sessionPricing.percent">({{b.sessionPricing.percent}}%)</bdi></span><bdi class="tag green">{{money(b.sessionPricing.saved,b.currency)}}</bdi></div>
          <div class="price"><span>{{t('Court subtotal','إجمالي الملعب')}}</span><bdi>{{money(b.sessionPricing.after,b.currency)}}</bdi></div>
        </div>
        <div class="price"><span>{{t('Original total','الإجمالي الأصلي')}}</span><bdi dir="ltr">{{sum(showRows,'total')}}</bdi></div>
        <div class="price"><span>{{t('Paid','المدفوع')}}</span><bdi dir="ltr">{{sum(showRows,'paid')}}</bdi></div>
        <div v-if="active.length" class="remaining">
          {{t('Remaining balance','المبلغ المتبقي')}}<strong><bdi dir="ltr">{{sum(active,'due')}}</bdi></strong>
        </div>
        <p v-if="active.length!==showRows.length">{{t('Cancelled bookings are excluded from the balance.','لا يشمل الرصيد الحجوزات الملغاة.')}}</p>
        <router-link v-if="b && !scopedSite && rewardLabel(b.id)" class="action soft" :to="local('/my-wallet/rewards')">{{rewardLabel(b.id)}}</router-link>
      </section>
      <section class="panel" v-if="!scopedSite">
        <h2><ReceiptText :size="19"/>{{t('Invoices and receipts','الفواتير والإيصالات')}}</h2>
        <a v-for="doc in docs" :key="doc.url" class="line-action" :href="doc.url" target="_blank" rel="noopener noreferrer">{{label(doc.kind)}} <bdi>{{doc.reference}}</bdi><ArrowUpRight :size="17"/></a>
        <p v-if="!docs.length">{{t('No receipt has been issued yet.','لم يصدر إيصال بعد.')}}</p>
        <router-link class="action" :to="local('/my-documents')"><Files :size="17"/>{{t('My documents','مستنداتي')}}</router-link>
      </section>
      <BookingInvites v-if="invitations" :bookings="showRows"/>
      <section v-else class="panel">
        <h2><Share2 :size="18"/>{{t('Share the schedule','مشاركة المواعيد')}}</h2>
        <button class="action solid" aria-haspopup="dialog" @click="share=true" :disabled="!eligible.some(canShareBooking)">
          <Share2 :size="17"/>{{t('Share times','مشاركة المواعيد')}}
        </button>
        <p v-if="!eligible.some(canShareBooking)">{{t('Only confirmed upcoming times can be shared.','يمكن مشاركة المواعيد القادمة المؤكدة فقط.')}}</p>
      </section>
    </aside>
  </div>
  <InvitationEntry v-if="share" :current="b?.id" :bookings="showRows.map(r=>r.period==='past'?{...r,booking_status:'completed'}:r)" @close="share=false"/>
</template>
