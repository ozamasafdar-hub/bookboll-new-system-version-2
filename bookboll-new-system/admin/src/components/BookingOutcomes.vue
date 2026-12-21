<script setup>
import { computed } from 'vue'
import InfoTip from './InfoTip.vue'
import { CalendarDays, CalendarX2, UserRound, Building2, ShieldCheck, Timer, CircleHelp } from 'lucide-vue-next'
import { activityCount } from '../lib/bookingActivity.js'
import { share } from '../lib/serviceAnalytics.js'

const props = defineProps({ data:{type:Object,required:true} })
const bookings = computed(() => props.data.reservations)
const cancelled = computed(() => props.data.cancellations)
const outcomes = computed(() => [
  ['confirmed','Confirmed','#3b82e4',bookings.value.confirmed],
  ['completed','Completed','#149987',bookings.value.completed],
  ['pending','Pending','#d9952d',bookings.value.pending],
  ['cancelled','Cancelled','#de6477',cancelled.value.total],
  ['no_show','No show','#9664d8',bookings.value.no_show],
  ['other','Other','#8899ad',bookings.value.other],
].filter(([key,,,n]) => n || !['no_show','other'].includes(key)))
const actors = computed(() => [
  ['customer','Customer',UserRound],
  ['provider','Provider',Building2],
  ['platform','Platform',ShieldCheck],
  ['automated','Automatic',Timer],
  ['unknown','Not recorded',CircleHelp],
].filter(([key]) => key !== 'unknown' || cancelled.value.unknown))
</script>

<template>
  <div v-if="bookings && cancelled" class="booking-outcomes">
    <section>
      <h2><CalendarDays :size="18" aria-hidden="true"/>Venue booking status</h2>
      <div class="total"><strong>{{ activityCount(bookings.total) }}</strong> reservations</div>
      <div class="distribution" aria-hidden="true">
        <span v-for="[key,,color,n] in outcomes" :key="key" :style="{flex:n,background:color}" />
      </div>
      <dl class="statuses">
        <div v-for="[key,label,color,n] in outcomes" :key="key">
          <dt><i :style="{background:color}" />{{ label }}</dt><dd>{{ activityCount(n) }}</dd>
        </div>
      </dl>
      <p>Includes refunded reservations. Excludes slot blocks and membership sessions.</p>
    </section>
    <section>
      <h2><CalendarX2 :size="18" aria-hidden="true"/>Who cancelled?<InfoTip label="About cancellation sources" text="We use recorded cancellation details, then the account’s current team role when it is clear. Missing or ambiguous sources appear as Not recorded." /></h2>
      <div class="total"><strong>{{ activityCount(cancelled.total) }}</strong> cancelled
        <span v-if="bookings.total">{{ share(cancelled.total,bookings.total) }} of reservations</span>
      </div>
      <dl v-if="cancelled.total" class="actors">
        <div v-for="[key,label,icon] in actors" :key="key">
          <dt><component :is="icon" :size="15" aria-hidden="true"/>{{ label }}</dt>
          <dd><div class="actor-track" aria-hidden="true"><div :style="{width:100*cancelled[key]/cancelled.total+'%',background:key==='unknown'?'var(--text-muted)':null}"/></div>
            <b>{{ activityCount(cancelled[key]) }}</b><small>{{ share(cancelled[key],cancelled.total) }}</small>
          </dd>
        </div>
      </dl>
      <p v-else>No cancellations match these filters.</p>
    </section>
  </div>
</template>

<style scoped>
.booking-outcomes{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin:18px 0;font-variant-numeric:tabular-nums}
section{background:var(--surface);border:1px solid var(--border);padding:20px 22px;border-radius:12px}
h2,.total,dt,dd,.statuses>div,.actors>div{display:flex;gap:8px;align-items:center}
h2{font-size:16px}
h2 svg{color:var(--primary-ink)}
.total{flex-wrap:wrap;margin:14px 0;color:var(--text-muted);font-size:13px}
.total strong{font-size:27px;color:var(--text);line-height:1.2;letter-spacing:-.6px}
.total span{margin-inline-start:auto;font-weight:600;font-size:12px}
.distribution,.actor-track,.actor-track div{border-radius:6px;overflow:hidden;background:var(--border)}
.distribution{display:flex;height:10px;margin-bottom:20px}
dl{display:grid;gap:10px;font-size:13px}
.statuses{grid-template-columns:repeat(2,minmax(0,1fr));column-gap:24px}
.statuses>div{justify-content:space-between}
.statuses dd,b{font-weight:600}
i{width:9px;height:9px;border-radius:3px;flex-shrink:0}
.actors dt{min-width:118px}
dt svg,small,p{color:var(--text-muted)}
.actors dd,.actor-track{flex:1}
.actor-track,.actor-track div{height:6px}
.actor-track div{background:#5084e8}
.actors b,small{min-width:48px;text-align:end}
small,p{font-size:12px}
p{margin:18px 0 0}
@media(max-width:1000px){.booking-outcomes{grid-template-columns:1fr;gap:12px}}
@media(max-width:550px){section{padding:16px}.statuses{grid-template-columns:1fr}.actors dt{min-width:108px}.total span{font-size:11px}dl{font-size:12px}}
</style>
