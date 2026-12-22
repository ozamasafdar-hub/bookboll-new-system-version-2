<script setup>
import { computed } from 'vue'
import { Clock3, MapPin, CalendarDays, BadgeCheck, UserRoundCheck, LockKeyhole, TicketCheck } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic, t } from '../account/labels.js'
const props = defineProps({ link:{ type:Object, required:true } })
const auto = computed(() => props.link.approval === 'automatic')
const days = computed(() => {
  const groups = new Map()
  for (const w of props.link.windows) {
    if (!groups.has(w.date)) groups.set(w.date, [])
    groups.get(w.date).push(w)
  }
  return [...groups]
})
</script>
<template>
  <article class="inv-ticket">
    <div class="inv-strip">
      <strong><TicketCheck :size="19"/>{{t('Free to join','المشاركة مجانية')}}</strong>
      <span><LockKeyhole :size="14"/>{{t('Only by link','عبر الرابط فقط')}}</span>
    </div>
    <p v-if="link.host" class="inv-host">{{t('Hosted by','المستضيف')}} <bdi>{{link.host}}</bdi></p>
    <section v-for="[date,windows] of days" :key="date" class="inv-day">
      <h3><CalendarDays :size="17"/>{{venueDay(date,arabic)}}</h3>
      <div v-for="(w,i) in windows" :key="i" class="inv-window">
        <b><Clock3 :size="16"/><bdi dir="ltr">{{venueTime(w,arabic)}}</bdi>
          <span v-if="w.units>1" class="inv-tag">{{w.units}} {{t('courts','ملاعب')}}</span>
        </b>
        <p><MapPin :size="15"/><bdi>{{w.venue}} · {{w.listing}}</bdi></p>
        <small v-if="!i || w.timezone!==windows[i-1].timezone"><bdi>{{w.timezone}}</bdi></small>
      </div>
    </section>
    <p class="inv-rule">
      <component :is="auto ? BadgeCheck : UserRoundCheck" :size="19"/>
      {{auto ? t('Automatic approval for the full schedule.','موافقة تلقائية على كامل الجدول.') :
        t('One request for all times. The host approves each player.','طلب واحد لجميع المواعيد. يوافق المضيف على كل لاعب.')}}
    </p>
  </article>
</template>
