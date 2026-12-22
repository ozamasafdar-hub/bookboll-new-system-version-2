<script setup>
import { computed } from 'vue'
import { CalendarCheck2, CalendarX2, Files, Repeat2, UsersRound } from 'lucide-vue-next'
import { activityCount } from '../lib/bookingActivity.js'

const props = defineProps({ data: Object, busy: Boolean, analytics: Boolean })
const s = computed(() => props.busy ? null : props.data)
const showCancellations = computed(() => props.analytics || !!props.data?.cancellations)
const cancellationRate = computed(() => {
  const cancelled = s.value?.cancellations?.total
  const reservations = s.value?.reservations?.total
  return cancelled == null || !reservations ? null
    : (cancelled / reservations).toLocaleString(undefined, { style: 'percent', maximumFractionDigits: 1 })
})
</script>

<template>
  <section class="bk-summary" aria-label="Booking activity totals" :aria-busy="busy">
    <article v-if="showCancellations" class="cancelled" title="Excludes slot blocks and membership sessions">
      <div class="symbol" aria-hidden="true"><CalendarX2 /></div>
      <span>Cancelled reservations</span>
      <strong>{{ activityCount(s?.cancellations?.total) }}</strong>
      <small v-if="cancellationRate">{{ cancellationRate }} of venue reservations</small>
      <small v-else>Venue reservations only</small>
    </article>
    <article v-else class="records">
      <div class="symbol" aria-hidden="true"><Files /></div>
      <span>Matching records</span>
      <strong>{{ activityCount(s?.matched) }}</strong>
      <small v-if="s?.slot_blocks">Includes {{ activityCount(s.slot_blocks) }} {{ s.slot_blocks === 1 ? 'slot block' : 'slot blocks' }}</small>
      <small v-else-if="s?.slot_blocks === 0">No slot blocks</small>
      <small v-else>One record per reserved slot</small>
    </article>

    <article class="bookings" title="Pending, confirmed and completed customer bookings">
      <div class="symbol" aria-hidden="true"><CalendarCheck2 /></div>
      <span>Customer bookings</span>
      <strong>{{ activityCount(s?.active) }}</strong>
      <small>Excludes refunds and slot blocks</small>
    </article>

    <article class="customers" title="Distinct customers with an identified account">
      <div class="symbol" aria-hidden="true"><UsersRound /></div>
      <span>Booking customers</span>
      <strong>{{ activityCount(s?.customers) }}</strong>
      <small v-if="s?.repeat_customers != null">{{ activityCount(s.repeat_customers) }} repeat {{ s.repeat_customers === 1 ? 'customer' : 'customers' }}</small>
      <small v-else>Unique customers</small>
    </article>

    <article class="frequency" title="Average bookings per identified customer. Excludes anonymous walk-ins.">
      <div class="symbol dial" aria-hidden="true">
        <svg v-if="s?.repeat_pct != null" viewBox="0 0 40 40" class="rate-ring">
          <circle cx="20" cy="20" r="18" />
          <circle v-if="s.repeat_pct > 0" cx="20" cy="20" r="18" pathLength="100" :stroke-dasharray="s.repeat_pct + ' 100'" />
        </svg>
        <Repeat2 />
      </div>
      <span>Bookings per customer</span>
      <strong>{{ s?.per_customer == null ? '—' : `${s.per_customer.toFixed(2)}×` }}</strong>
      <small v-if="s">{{ s.repeat_pct == null ? 'No identified booking customers' : `${s.repeat_pct}% booked more than once` }}</small>
    </article>
  </section>
</template>

<style scoped>
.bk-summary {
  container-type: inline-size;
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 16px;
  margin-block: 18px;
  color: var(--text);
}
.records { --accent: #245bda; }
.cancelled { --accent: #bf304a; }
.bookings { --accent: #017a69; }
.customers { --accent: #7041c2; }
.frequency { --accent: #ad5c00; }
html.adm-dark .records { --accent: #89b8ff; }
html.adm-dark .cancelled { --accent: #ff97a8; }
html.adm-dark .bookings { --accent: #4de1bd; }
html.adm-dark .customers { --accent: #c0a3ff; }
html.adm-dark .frequency { --accent: #ffc266; }

article {
  min-width: 0;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  grid-template-areas: 'symbol label' 'symbol count' 'caption caption';
  align-content: start;
  gap: 5px 12px;
  margin-block: 20px;
  padding-inline: clamp(15px, 1.9cqi, 28px);
  overflow-wrap: anywhere;
}
article + article { border-inline-start: 1px solid var(--border); }
.symbol {
  grid-area: symbol;
  align-self: center;
  display: grid;
  place-items: center;
  width: 42px;
  aspect-ratio: 1;
  color: var(--accent);
  border-radius: 13px;
  background: color-mix(in srgb, var(--accent) 11%, var(--surface));
}
.symbol svg { width: 22px; height: 22px; }
.dial { position: relative; border-radius: 50%; }
.dial .rate-ring { position: absolute; width: 100%; height: 100%; transform: rotate(-90deg); fill: none; stroke: currentColor; stroke-width: 2.5; }
.rate-ring circle:first-child { opacity: .17; }
span { grid-area: label; font-weight: 600; font-size: 13px; line-height: 1.35; color: var(--text-secondary); }
strong {
  grid-area: count;
  font-size: clamp(26px, 2.5cqi, 32px);
  line-height: 1.08;
  font-weight: 730;
  letter-spacing: -.035em;
  font-variant-numeric: tabular-nums;
}
small {
  grid-area: caption;
  margin-top: 6px;
  color: var(--text-muted);
  font-size: 12px;
  line-height: 1.45;
}

@container (max-width: 1000px) {
  article {
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: 'label label' 'count symbol' 'caption caption';
    gap: 6px;
    margin-block: 16px;
  }
  .symbol { width: 32px; border-radius: 10px; }
  .dial { border-radius: 50%; }
  .symbol svg { width: 18px; height: 18px; }
  strong { align-self: center; }
  small { margin-top: 1px; }
}
@container (max-width: 790px) {
  article { grid-column: span 2; margin: 0; padding: 16px; }
  article:nth-child(odd) { border-inline-start: 0; }
  article:nth-child(n+3) { border-top: 1px solid var(--border); }
}
@container (max-width: 425px) {
  article { padding: 13px 12px; }
  .symbol { width: 28px; }
  .symbol svg { width: 16px; height: 16px; }
  span { font-size: 12px; text-wrap: balance; }
  strong { font-size: 23px; }
  small { font-size: 11.5px; }
}
@container (max-width: 355px) {
  span { min-height: 2.7em; }
}
</style>
