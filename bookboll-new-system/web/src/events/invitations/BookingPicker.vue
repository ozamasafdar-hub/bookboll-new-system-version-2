<script setup>
import { computed, ref, watch } from 'vue'
import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight, Search, Check, Ticket, Tickets, ListChecks } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic,t } from '../account/labels.js'
import { groupTimes, visibleRows, eligibleIds } from './schedule.js'

const props = defineProps({ bookings:Array, current:Number })
const selected = defineModel({ type:Array, required:true })
const query = ref('')
const page = ref(0)
const size = 12
const eligible = computed(() => eligibleIds(props.bookings))
const filtered = computed(() => visibleRows(props.bookings,query.value))
const pages = computed(() => Math.ceil(filtered.value.length/size))
const groups = computed(() => groupTimes(filtered.value.slice(page.value*size,(page.value+1)*size)))
watch(query, () => { page.value = 0 })
const mode = computed(() => eligible.value.length && selected.value.length === eligible.value.length ? 'all'
  : selected.value.length === 1 && selected.value[0] === props.current ? 'one' : 'custom')
const reasons = computed(() => ({
  pending:t('Pending','قيد الانتظار'), cancelled:t('Cancelled','ملغى'), past:t('Past','سابق'),
  transferred:t('Transferred','منقول'), not_reservation:t('Blocked time','موعد محظور'),
  needs_review:t('Needs review','يحتاج للمراجعة'), refunded:t('Refunded','مسترد'),
}))
function changePage(delta) {
  page.value += delta
  list.value?.scrollIntoView({block:'start'})
}
const list = ref(null)
</script>
<template>
  <div class="inv-stack">
    <div v-if="bookings.length>1" class="inv-modes">
      <button v-if="current && eligible.includes(current)" :aria-pressed="mode==='one'" @click="selected=[current]">
        <Ticket :size="17"/>{{t('This booking','هذا الحجز')}}
      </button>
      <button :aria-pressed="mode==='custom'" @click="selected=[]">
        <ListChecks :size="17"/>{{t('Choose bookings','اختيار الحجوزات')}}
      </button>
      <button :aria-pressed="mode==='all'" :disabled="!eligible.length" @click="selected=[...eligible]">
        <Tickets :size="17"/>{{t('Entire checkout','الطلب بالكامل')}}
      </button>
    </div>
    <label v-if="bookings.length>1" class="inv-search"><Search :size="18"/>
      <input type="search" v-model="query" :placeholder="t('Search reference, venue or listing','ابحث برقم الحجز أو الملعب أو القائمة')" :aria-label="t('Search bookings','بحث في الحجوزات')"/>
    </label>
    <div class="inv-between" ref="list">
      <strong aria-live="polite">{{selected.length}} {{t('selected','محدد')}} · {{eligible.length}} / {{bookings.length}} {{t('eligible','متاح')}}</strong>
      <button v-if="selected.length" class="iv-btn plain" @click="selected=[]">{{t('Clear all','مسح الكل')}}</button>
    </div>
    <p v-if="!filtered.length">{{t('No bookings match. Try another reference.','لا توجد نتائج. جرّب رقماً آخر.')}}</p>
    <div v-for="({first,units,key},index) in groups" :key="key" class="inv-time">
      <h3 v-if="!index || first.date!==groups[index-1].first.date"><CalendarDays :size="17"/>{{venueDay(first.date,arabic)}}</h3>
      <details open>
        <summary>
          <span><strong><bdi dir="ltr">{{venueTime(first,arabic)}}</bdi></strong> <small>{{first.timezone}}</small>
            <span class="inv-sub"><bdi>{{first.venue?.name}} · {{first.listing?.name}}</bdi></span>
          </span>
          <span v-if="units.length>1" class="inv-tag">{{units.filter(r=>selected.includes(r.id)).length}} / {{units.length}}</span>
          <ChevronDown :size="17"/>
        </summary>
        <label v-for="row of units" :key="row.id" :class="{picked:selected.includes(row.id),excluded:row.reason}">
          <input v-model="selected" type="checkbox" :value="row.id" :disabled="!!row.reason"/>
          <bdi dir="ltr">{{row.booking_id}}</bdi>
          <small v-if="row.reason">{{reasons[row.reason] || t('Unavailable','غير متاح')}}</small>
          <Check v-else-if="selected.includes(row.id)" :size="17"/>
        </label>
      </details>
    </div>
    <nav v-if="pages>1" class="inv-between" :aria-label="t('Booking pages','صفحات الحجوزات')">
      <button class="iv-btn" :disabled="page===0" @click="changePage(-1)"><ChevronLeft class="iv-flip" :size="16"/>{{t('Previous','السابق')}}</button>
      <span aria-live="polite">{{page+1}} / {{pages}}</span>
      <button class="iv-btn" :disabled="page+1===pages" @click="changePage(1)">{{t('Next','التالي')}}<ChevronRight class="iv-flip" :size="16"/></button>
    </nav>
  </div>
</template>
