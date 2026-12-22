<script setup>
import { computed } from 'vue'
import { Clock3, MapPin, CalendarDays, BadgeCheck, LockKeyhole, TicketCheck } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic, t } from '../account/labels.js'
const props = defineProps({ link:{ type:Object, required:true } })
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
      <BadgeCheck :size="18"/>{{t('Anyone with this private link can join for free.','يمكن لأي شخص لديه هذا الرابط الخاص الانضمام مجاناً.')}}
    </p>
  </article>
</template>
