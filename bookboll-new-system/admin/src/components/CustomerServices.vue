<script setup>
import { computed } from 'vue'
import { CalendarDays, IdCard, Trophy, UsersRound, Layers } from 'lucide-vue-next'
import InfoTip from './InfoTip.vue'
import { services, share } from '../lib/serviceAnalytics.js'
import { activityCount } from '../lib/bookingActivity.js'

const props = defineProps({ data:{type:Object,required:true} })
const icons = { venue:CalendarDays, subscription:IdCard, event:Trophy }
const counts = computed(() => props.data.customer_activity)
const groups = computed(() => services.filter(s => counts.value?.[s.customers] != null))
</script>

<template>
  <section v-if="groups.length" class="service-people" aria-label="Customers by activity">
    <header>
      <div class="people-heading"><UsersRound :size="19" aria-hidden="true" /><h2>Customers by activity</h2><InfoTip label="About customer counts" text="Counts linked accounts with eligible venue bookings, activated memberships or accepted places at events. Cancelled events and anonymous guests are excluded." /></div>
      <span v-if="data.directory_customers != null">{{ activityCount(data.directory_customers) }} in directory · all time</span>
    </header>
    <div class="people-total">
      <strong>{{ activityCount(counts.unique_customers) }}</strong> unique customers
      <span v-if="groups.length > 1 && counts.multi_service_customers != null"><Layers :size="14" aria-hidden="true" />{{ activityCount(counts.multi_service_customers) }} used multiple services</span>
    </div>
    <dl>
      <div v-for="g in groups" :key="g.key" :style="{'--tone':g.color}">
        <dt><i><component :is="icons[g.key]" :size="17" aria-hidden="true" /></i>{{ g.people }}</dt>
        <dd>
          <strong>{{ activityCount(counts[g.customers]) }}</strong>
          <span v-if="counts.unique_customers">{{ share(counts[g.customers],counts.unique_customers) }}</span>
        </dd>
        <div class="people-track" aria-hidden="true"><div :style="{width:(100*counts[g.customers]/(counts.unique_customers || 1))+'%'}" /></div>
      </div>
    </dl>
    <p>Each customer counts once per service and once overall.
      <span v-if="counts.unlinked_event_places">{{ activityCount(counts.unlinked_event_places) }} confirmed event {{ counts.unlinked_event_places === 1 ? 'place has' : 'places have' }} no linked account.</span>
    </p>
  </section>
</template>

<style scoped>
.service-people{margin:18px 0;padding:20px 22px;border:1px solid var(--border);background:var(--surface);border-radius:12px;font-variant-numeric:tabular-nums}
header,.people-heading,.people-total,.people-total span,dt,dd,i{display:flex;align-items:center;gap:9px}
header,dd{justify-content:space-between}
header,.people-total{flex-wrap:wrap}
.people-heading svg{color:var(--primary-ink)}
h2{font-size:16px}
header span,p,.people-total,dd span{font-size:12px;color:var(--text-muted)}
.people-total{margin:12px 0 18px;font-size:14px}
.people-total span{margin-inline-start:6px;gap:6px;font-size:12px}
strong{color:var(--text);font-size:25px;line-height:1.2;letter-spacing:-.6px}
.people-total strong{font-size:30px}
dl{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);gap:24px}
dt{font-size:13px;font-weight:600}
i{justify-content:center;color:color-mix(in srgb,var(--tone) 78%,var(--text));background:color-mix(in srgb,var(--tone) 12%,transparent);width:30px;height:30px;border-radius:8px;flex-shrink:0}
dd{margin:10px 0 8px;align-items:baseline}
.people-track,.people-track div{height:6px;background:var(--border);border-radius:4px}
.people-track div{background:var(--tone)}
p{margin:16px 0 0}
@media(max-width:750px){
  .service-people{padding:16px}
  .people-total span{margin-inline-start:0;width:100%}
  dl{grid-auto-flow:row;gap:16px}
  dl>div{display:grid;grid-template-columns:1fr auto;align-items:center;gap:6px}
  dd{margin:0;flex-direction:column;align-items:end;gap:1px}
  dd strong{font-size:19px}
  .people-track{grid-column:1/-1}
}
</style>
