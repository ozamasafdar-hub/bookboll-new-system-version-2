<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { ArrowUpRight, RefreshCw, Search } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { canAccessPage } from '../lib/permissions.js'
import { periods, periodDates, dateError } from '../lib/bookingActivity.js'
import { eventActivity, membershipActivity, filtersForActivity, locationMatches } from '../lib/programActivity.js'
import { eventMoney, eventPaymentModes, eventPaymentTerms } from '../lib/eventPayments.js'
import HBarChart from './viz/HBarChart.vue'
import TrendChart from './viz/TrendChart.vue'

const props = defineProps({section:{type:String,required:true},initialDates:Object})
const period = ref(props.initialDates ? 'custom' : 'all'), page = ref(1)
const isMember = computed(() => props.section === 'programs')
const {currentUser}=useCurrentUser()
const recordsSection=ref(null)
const recordPath=computed(()=>isMember.value ? '/subscriptions' : '/moderation')
const canOpenRecords=computed(()=>canAccessPage(recordPath.value,currentUser.value?.role,currentUser.value?.custom_permissions))
const filters = reactive({ ...filtersForActivity(), ...props.initialDates })
const data = ref(null), loading = ref(true), error = ref('')
let sequence = 0
async function load() {
  const current = ++sequence
  loading.value = true
  const result = await apiFetch('/admin/dashboard/analytics/programs',{query:{section:props.section}})
  if (sequence !== current) return
  error.value = result.success ? '' : result.message || 'Could not load activity.'
  data.value = result.success ? result.data : null
  loading.value = false
}
onMounted(load)
onBeforeUnmount(() => ++sequence)
const invalid = computed(() => dateError(filters.from,filters.to))
const activity = computed(() => data.value && !invalid.value
  ? (isMember.value ? membershipActivity : eventActivity)(data.value,filters) : null)
const venues = computed(() => data.value?.venues.filter(v => locationMatches(v,filters)) || [])
const programs = computed(() => (data.value?.programs || []).filter(p => {
  if (filters.venue) return String(p.venue_id) === filters.venue
  return (!filters.city && !filters.country) || venues.value.some(v => String(v.id) === String(p.venue_id))
}))
const cities = computed(() => data.value?.cities.filter(c => !filters.country || filters.country === String(c.country_id)) || [])
const statuses = computed(() => [...new Set((isMember.value ? data.value?.enrolments : data.value?.events)?.map(r => r.status).filter(Boolean))].sort())
const sports = computed(() => [...new Set(data.value?.events.map(r => r.sport).filter(Boolean))].sort())
const pageSize = 12
const pages = computed(() => Math.max(1,Math.ceil((activity.value?.rows.length || 0)/pageSize)))
const pageRows = computed(() => activity.value?.rows.slice((page.value-1)*pageSize,page.value*pageSize) || [])
const showNumber = value => typeof value === 'number' ? value.toLocaleString() : value
function setPeriod() { if (period.value !== 'custom') [filters.from,filters.to] = periodDates(period.value) }
function reset() { period.value='all'; Object.assign(filters,filtersForActivity()) }
watch(filters,() => { page.value=1 })
watch(pages,limit => { if (page.value>limit) page.value=limit })
</script>

<template>
  <section class="program-activity" :aria-label="isMember ? 'Membership analytics' : 'Event analytics'">
    <div class="pr-head">
      <h2>{{ isMember ? 'Membership analytics' : 'Event analytics' }}</h2>
      <div class="pr-actions"><button class="btn" :disabled="loading" @click="load"><RefreshCw :size="15" />Refresh</button>
      <router-link v-if="canOpenRecords" class="btn btn-primary" :to="recordPath">{{ isMember ? 'View members' : 'View events' }}<ArrowUpRight :size="15"/></router-link><button v-else class="btn btn-primary" :disabled="!activity" @click="recordsSection?.scrollIntoView({behavior:'smooth',block:'start'})">{{ isMember ? 'View membership records' : 'View event registrations' }}<ArrowUpRight :size="15"/></button></div>
    </div>
    <p v-if="loading" role="status">Loading activity…</p>
    <p v-else-if="error" class="pr-error" role="alert">{{ error }} <button class="btn" @click="load">Try again</button></p>
    <template v-else-if="data">
      <div class="pr-panel pr-controls">
        <label class="pr-search"><Search :size="16"/><input v-model="filters.search" type="search" :aria-label="isMember ? 'Search membership listings and venues' : 'Search events, sports and venues'" :placeholder="isMember ? 'Search membership listings or venues…' : 'Search events, sports or venues…'" /></label>
        <div class="pr-fields">
          <label>{{ isMember ? 'Membership start date' : 'Event date' }}<select v-model="period" @change="setPeriod"><option v-for="[key,text] in periods" :key="key" :value="key">{{ text }}</option></select></label>
          <template v-if="period==='custom'"><label>From<input v-model="filters.from" type="date" /></label><label>To<input v-model="filters.to" type="date" :min="filters.from || undefined" /></label></template>
          <label>Country<select v-model="filters.country" @change="filters.city='';filters.venue='';filters.program=''"><option value="">All countries</option><option v-for="c in data.countries" :key="c.id" :value="String(c.id)">{{ c.name }}</option></select></label>
          <label>City<select v-model="filters.city" @change="filters.venue='';filters.program=''"><option value="">All cities</option><option v-for="c in cities" :key="c.id" :value="String(c.id)">{{ c.name }}</option></select></label>
          <label>Venue<select v-model="filters.venue" @change="filters.program=''"><option value="">All venues</option><option v-for="v in venues" :key="v.id" :value="String(v.id)">{{ v.name }}</option></select></label>
          <label v-if="isMember">Membership listing<select v-model="filters.program"><option value="">All membership listings</option><option v-for="p in programs" :key="p.id" :value="String(p.id)">{{ p.name }}</option></select></label>
          <label v-else>Sport<select v-model="filters.sport"><option value="">All sports</option><option v-for="s in sports" :key="s">{{ s }}</option></select></label>
          <label v-if="!isMember">Payment option<select v-model="filters.paymentMode"><option value="">All payment options</option><option v-for="[key,label] in eventPaymentModes" :key="key" :value="key">{{ label }}</option></select></label>
          <label>{{ isMember ? 'Membership status' : 'Event status' }}<select v-model="filters.status"><option value="">All statuses</option><option v-for="s in statuses" :key="s" :value="s">{{ s[0].toUpperCase()+s.slice(1) }}</option></select></label>
          <button class="pr-reset" @click="reset">Reset filters</button>
        </div>
      </div>
      <p v-if="invalid" class="pr-error" role="alert">{{ invalid }}</p>
      <template v-if="activity">
        <div class="pr-cards" :class="{events:!isMember}"><article v-for="[key,n] in activity.kpis" :key="key"><h3>{{ key }}</h3><strong>{{ showNumber(n) }}</strong>
          <small v-if="!isMember && key==='Published events'">{{ activity.cancelled }} cancelled</small>
          <small v-if="!isMember && key==='Seats filled'">{{ activity.capacity ? activity.occupied+' of '+activity.capacity+' seats' : 'No eligible capacity' }}</small>
        </article></div>
        <section v-if="!isMember && data.event_financials_visible" class="pr-panel pr-event-finance" aria-label="Event payments">
          <div class="pr-finance-heading"><h3>Event payments</h3><span>Joiner payments only</span></div>
          <div v-for="money in activity.financials" :key="money.currency" class="pr-currency">
            <h4>{{ money.currency }} <span>{{ money.paid_spots }} paid · {{ money.refunded_spots }} refunded</span></h4>
            <dl class="pr-money-grid">
              <div><dt>Online after reversals</dt><dd>{{ eventMoney(money.online_net_minor,money.currency,true) }}</dd><small>Collected {{ eventMoney(money.online_collected_minor,money.currency,true) }} · refunded {{ eventMoney(money.online_refunded_minor,money.currency,true) }}<template v-if="money.online_disputed_minor"> · disputed {{ eventMoney(money.online_disputed_minor,money.currency,true) }}</template></small></div>
              <div class="pr-platform-money"><dt>Bookboll fees</dt><dd>{{ eventMoney(money.platform_fee_minor,money.currency,true) }}</dd><small>Before processing costs</small></div>
              <div class="pr-host-money"><dt>Host credit allocated</dt><dd>{{ eventMoney(money.host_credit_minor,money.currency,true) }}</dd><small>Includes credit awaiting event completion</small></div>
            </dl>
            <p v-if="money.arrival_due_minor" class="pr-arrival">{{ eventMoney(money.arrival_due_minor,money.currency,true) }} agreed on arrival · collected by hosts, not verified by Bookboll.</p>
            <p v-if="money.pending_payments">{{ money.pending_payments }} payments awaiting confirmation</p>
            <p v-if="money.refund_pending_minor" class="pr-arrival">{{ eventMoney(money.refund_pending_minor,money.currency,true) }} awaiting refund confirmation. Excluded from Bookboll fees and host credit.</p>
          </div>
          <p v-if="!activity.financials.length">No recorded joiner payments in this view.</p>
          <p v-if="activity.legacyCount" class="pr-legacy-note">{{ activity.legacyCount }} {{ activity.legacyCount===1 ? 'event uses' : 'events use' }} earlier payment terms. Their hosting fees remain in Transactions.</p>
        </section>
        <div v-if="!activity.rows.length" class="pr-empty pr-panel"><h3>{{ isMember ? 'No enrolments in this view' : 'No published events in this view' }}</h3><p>{{ isMember ? 'Enrolments appear on their membership start date.' : 'Published events appear on their scheduled date.' }} Try a different period or clear the filters.</p></div>
        <template v-else>
          <div class="pr-charts">
            <section class="pr-panel"><h3>{{ isMember ? 'Enrolments by month' : 'Published events by month' }}</h3><TrendChart :points="activity.trend" whole-numbers mode="bars" :color="isMember ? '#3564cc' : '#078275'" :height="175" /></section>
            <section class="pr-panel"><h3>{{ isMember ? 'Current membership status' : 'Event status' }}</h3><HBarChart :rows="activity.states" :color="isMember ? '#3564cc' : '#078275'" /></section>
          </div>
          <section v-if="!isMember && activity.registrations.some(r => r.value)" class="pr-panel"><h3>Registration demand</h3><HBarChart :rows="activity.registrations" color="var(--primary)" /></section>
          <section ref="recordsSection" class="pr-panel pr-table"><h3>{{ isMember ? 'Membership listing performance' : 'Event registrations' }}</h3>
            <p>{{ isMember ? 'Current status and all recorded present visits for memberships that started in the selected period.' : 'Totals use registrations at non-cancelled events. Cancelled rows retain their recorded roster. Seat fill counts accepted players at events with a capacity.' }}</p>
            <div class="pr-scroll"><table v-if="isMember"><thead><tr><th>Membership listing</th><th>Enrolments</th><th>Active now</th><th>Present visits</th></tr></thead><tbody><tr v-for="r in pageRows" :key="r.id"><td><strong>{{ r.name }}</strong><small>{{ r.venue }}</small></td><td>{{ showNumber(r.members) }}</td><td>{{ showNumber(r.active) }}</td><td>{{ showNumber(r.visits) }}</td></tr></tbody></table>
            <table v-else class="pr-event-table"><thead><tr><th>Event</th><th>Payment option</th><th>Status</th><th>Accepted</th><th>Pending</th><th>Seats filled</th></tr></thead><tbody><tr v-for="r in pageRows" :key="r.id"><td class="pr-event-name"><router-link v-if="canOpenRecords" :to="{path:'/moderation',query:{event:r.id}}"><strong>{{ r.title || r.sport }}</strong></router-link><strong v-else>{{ r.title || r.sport }}</strong><small>{{ r.game_date?.slice(0,10) }} · {{ r.sport }}</small></td><td data-label="Payment option"><span class="pr-payment-mode" :class="eventPaymentTerms(r).mode">{{ eventPaymentTerms(r).label }}</span><small>{{ eventMoney(r.price_per_person,r.currency) }} / spot</small></td><td data-label="Status"><span class="pr-status" :class="{cancelled:r.status==='cancelled'}">{{ r.status }}</span></td><td data-label="Accepted">{{ r.accepted }}</td><td data-label="Pending">{{ r.pending }}<small v-if="r.waitlisted">{{ r.waitlisted }} waitlisted</small></td><td data-label="Seats filled"><template v-if="r.status!=='cancelled' && r.max_players>0"><b>{{ Math.round(100*r.accepted/r.max_players) }}%</b><small>{{ r.accepted }} of {{ r.max_players }}</small></template><span v-else>—</span></td></tr></tbody></table></div>
            <div v-if="pages>1" class="pr-pager"><button class="btn" :disabled="page<=1" @click="page--">Previous</button><span>Page {{ page }} of {{ pages }}</span><button class="btn" :disabled="page>=pages" @click="page++">Next</button></div>
          </section>
        </template>
      </template>
    </template>
  </section>
</template>

<style scoped>
.pr-actions{display:flex;gap:10px;flex-wrap:wrap}
.program-activity{display:grid;gap:16px;min-width:0}.pr-head,.pr-pager{display:flex;align-items:center;gap:8px}.pr-head{justify-content:space-between}.pr-head h2{margin:0;font-size:19px}.pr-cards small{display:block;margin-top:6px;color:var(--muted);font-size:12px}.pr-status{display:inline-block;padding:3px 8px;border-radius:6px;background:var(--info-bg);color:var(--info-ink);text-transform:capitalize}.pr-status.cancelled{background:var(--warning-bg);color:var(--warning-ink)}.pr-panel,.pr-cards article{min-width:0;background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:20px}.pr-fields{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(min(145px,100%),1fr));align-items:end}.pr-fields label{display:grid;gap:5px;font-size:12px;font-weight:600;min-width:0}.pr-fields select,.pr-fields input,.pr-search{box-sizing:border-box;width:100%;min-width:0;border:1px solid var(--border);background:var(--surface);color:var(--text);border-radius:7px;padding:8px;font:inherit}.pr-search{display:flex;align-items:center;gap:8px;margin-bottom:14px;max-width:420px;color:var(--muted)}.pr-search input{width:100%;min-width:0;border:0;font:inherit;font-size:13px;color:var(--text);background:transparent}.pr-reset{background:none;border:0;color:var(--primary);font:inherit;font-size:12px;text-decoration:underline;cursor:pointer;padding:8px}.pr-cards,.pr-charts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.pr-charts{grid-template-columns:minmax(0,1.5fr) minmax(0,1fr)}.pr-cards article:first-child{background:var(--info-bg);border-color:var(--info-line,var(--border))}.pr-cards.events article:first-child{background:var(--success-bg)}.program-activity h3{font-size:15px;margin:0 0 14px}.pr-cards h3{font-size:13px;margin-bottom:10px}.pr-cards strong{font-size:clamp(22px,3vw,31px);line-height:1.2;font-variant-numeric:tabular-nums}.program-activity p,.pr-pager{font-size:13px;color:var(--muted);line-height:1.5}.pr-empty{text-align:center;padding:32px}.pr-scroll{overflow:auto}.pr-table table{width:100%;border-collapse:collapse;font-size:13px}.pr-table th,.pr-table td{text-align:end;padding:12px 8px;border-bottom:1px solid var(--border);font-variant-numeric:tabular-nums}.pr-table th{font-size:12px;color:var(--muted)}.pr-table :is(td,th):first-child{text-align:start}.pr-table small{display:block;color:var(--muted);margin-top:4px}.pr-pager{justify-content:flex-end;margin-top:12px}.pr-error{color:var(--danger)!important}@media(max-width:760px){.pr-cards{grid-template-columns:repeat(2,minmax(0,1fr))}.pr-charts{grid-template-columns:1fr}.pr-panel,.pr-cards article{padding:14px}}
</style>
<style scoped>
.pr-finance-heading{display:flex;align-items:baseline;justify-content:space-between;gap:10px}.pr-finance-heading h3{margin:0}.pr-finance-heading>span{font-size:12px;color:var(--muted)}.pr-currency{padding-top:18px}.pr-currency+.pr-currency{border-top:1px solid var(--border);margin-top:18px}.pr-currency h4{margin:0 0 12px;font-size:14px}.pr-currency h4 span{color:var(--muted);font-size:12px;font-weight:400;margin-left:8px}.pr-money-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin:0}.pr-money-grid>div{min-width:0;border-inline-start:3px solid var(--border);padding-inline-start:12px}.pr-money-grid .pr-platform-money{border-color:#3564cc}.pr-money-grid .pr-host-money{border-color:#078275}.pr-money-grid dt{font-size:12px;color:var(--muted)}.pr-money-grid dd{margin:8px 0;font-size:22px;font-weight:750;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.pr-money-grid small{font-size:11px;color:var(--muted);line-height:1.5;display:block}.pr-event-finance .pr-arrival{padding:10px 12px;background:var(--warning-bg,#fff7e6);border-radius:7px;color:var(--warning-ink,#a15c12);margin-bottom:0}.pr-legacy-note{margin-bottom:0}.pr-payment-mode{display:inline-block;border-radius:6px;padding:4px 7px;background:var(--bg);font-size:11px;white-space:nowrap}.pr-payment-mode.full_online{background:var(--success-bg,#edf9f4);color:var(--success-ink,#087f69)}.pr-payment-mode.deposit{background:var(--warning-bg,#fff7e6);color:var(--warning-ink,#a15c12)}.pr-event-name a{color:var(--primary);text-decoration:none}.pr-event-name a:hover{text-decoration:underline}
@media(max-width:700px){.pr-head{align-items:flex-start;flex-direction:column;gap:12px}.pr-money-grid{grid-template-columns:1fr;gap:16px}.pr-finance-heading{align-items:flex-start;flex-direction:column}.pr-event-table,.pr-event-table tbody{display:block}.pr-event-table thead{display:none}.pr-event-table tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 12px;padding:16px 0;border-bottom:1px solid var(--border)}.pr-table .pr-event-table td{display:block;min-width:0;padding:0!important;border:0;text-align:start}.pr-event-table td::before{content:attr(data-label);display:block;color:var(--muted);font-size:11px;margin-bottom:5px}.pr-event-table .pr-event-name{grid-column:1/-1}.pr-event-name strong{overflow-wrap:anywhere}.pr-pager{flex-wrap:wrap}.pr-fields select,.pr-fields input{min-height:44px;font-size:16px}.pr-actions .btn{min-height:44px}}
</style>
