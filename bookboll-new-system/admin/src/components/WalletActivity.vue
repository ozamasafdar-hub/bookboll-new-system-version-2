<script setup>
import { computed, ref, watch, onUnmounted } from 'vue'
import { Search, SlidersHorizontal, X, ArrowUpRight, ChevronRight, Copy, Check, CalendarDays, ReceiptText } from 'lucide-vue-next'
import BookingDetailModal from './BookingDetailModal.vue'
import StripeProcessingCost from './StripeProcessingCost.vue'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'

const props = defineProps({ wallet: Object, detail: Object, filters: Object, loading: Boolean, admin: Boolean })
const emit = defineEmits(['update:filters', 'updated'])
const { can } = useCurrentUser()
const selected = ref(null), bookingId = ref(null), moreFilters = ref(false), copied = ref(false), copyError = ref('')
const view = ref('provider')
const search = ref(props.filters.search || '')
let searchTimer
onUnmounted(() => clearTimeout(searchTimer))
const types = {
  online_payment: 'Online payment', platform_fee: 'Bookboll fee', processing_fee: 'Stripe processing',
  offline_fee: 'Offline booking fee', refund: 'Refund', fee_reversal: 'Fee returned', retained_fee: 'Retained fee',
  processor_reversal: 'Stripe reversal', processor_recovery: 'Recovered earnings', payout: 'Bank payout',
}
const sources = { marketplace: 'Marketplace', site: 'Own website', admin: 'Staff booking' }
const money = value => new Intl.NumberFormat(undefined, { style: 'currency', currency: props.wallet.currency }).format(Number(value || 0) / props.wallet.minor_factor)
const signed = value => (value > 0 ? '+' : '') + money(value)
const date = value => value ? new Date(value).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric', timeZone: props.wallet.timezone || undefined }) : '—'
const time = value => value ? new Date(value).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', timeZone: props.wallet.timezone || undefined }) : ''
const bookingDate = value => value ? new Date(String(value).slice(0, 10) + 'T12:00:00').toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—'
const original = e => new Intl.NumberFormat(undefined, { style: 'currency', currency: e.metadata.original_currency }).format(e.metadata.original_amount_minor / e.original_minor_factor)
const processing = e => e.metadata?.settlement_version === 2 ? (e.payment?.processing_cost?.settlement_fee_minor || 0) : (e.payment?.processing_cost?.amount_minor || 0)
const net = e => e.amount_minor - (e.metadata?.fee_minor || 0) - processing(e)
const typeLabel = e => types[e.type] || e.type.replaceAll('_', ' ')
const held = e => new Date(e.available_at).getTime() > Date.now()
const mayOpen = e => e.can_view_booking && [CAP.VIEW_BOOKINGS, CAP.MANAGE_BOOKINGS, CAP.VIEW_CALENDAR].some(cap => can(cap))
const entries = computed(() => props.detail?.entries?.data || [])
const pagination = computed(() => props.detail?.entries || {})
const filterCount = computed(() => ['from', 'to', 'channel', 'type', 'state'].filter(k => props.filters[k]).length)
const filtered = computed(() => filterCount.value || props.filters.search || props.filters.booking_id)
const invalidDates = computed(() => props.filters.from && props.filters.to && props.filters.from > props.filters.to)
const bookbollAmount = e => e.type === 'online_payment' ? -net(e) : ['platform_fee', 'offline_fee', 'retained_fee', 'fee_reversal'].includes(e.type) ? -e.amount_minor : null
const amount = e => view.value === 'bookboll' ? bookbollAmount(e) : e.amount_minor
const bookbollLabel = e => e.type === 'online_payment' ? 'Provider earnings liability' : ['platform_fee', 'offline_fee', 'retained_fee', 'fee_reversal'].includes(e.type) ? 'Bookboll fee' : 'See provider ledger'
function setFilter(key, value) { emit('update:filters', { ...props.filters, [key]: value, page: 1 }) }
function clearFilters() { clearTimeout(searchTimer); search.value = ''; emit('update:filters', { from: '', to: '', channel: '', type: '', state: '', search: '', booking_id: '', page: 1 }) }
function searchChanged() { clearTimeout(searchTimer); searchTimer = setTimeout(() => setFilter('search', search.value.trim()), 300) }
watch(() => props.filters.search, value => { if (value !== search.value.trim()) search.value = value || '' })
watch(() => props.wallet.id, () => { clearTimeout(searchTimer); selected.value = null; bookingId.value = null })
function related(e) { clearTimeout(searchTimer); search.value = ''; emit('update:filters', { from: '', to: '', channel: '', type: '', state: '', search: '', booking_id: e.booking_id, page: 1 }); selected.value = null }
function openBooking(e) { bookingId.value = String(e.booking_id) }
function closeBooking() { bookingId.value = null; emit('updated') }
function open(e) { selected.value = e; copied.value = false; copyError.value = '' }
async function copyReference() {
  try { await navigator.clipboard.writeText(selected.value.booking?.booking_id || selected.value.payment?.payment_id || String(selected.value.id)); copied.value = true }
  catch { copyError.value = 'Could not copy. Select the reference below to copy it.' }
}
function period(value) {
  const d = new Date(), zone = props.wallet.timezone || undefined
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(d)
  const get = key => parts.find(p => p.type === key).value
  const end = `${get('year')}-${get('month')}-${get('day')}`
  let from = end
  if (value === 'month') from = end.slice(0, 7) + '-01'
  if (value === 'last30') { const start = new Date(end + 'T12:00:00Z'); start.setUTCDate(start.getUTCDate() - 29); from = start.toISOString().slice(0, 10) }
  emit('update:filters', { ...props.filters, from: value === 'all' ? '' : from, to: value === 'all' ? '' : end, page: 1 })
}
</script>

<template>
  <section class="wa" aria-label="Wallet transactions">
    <div class="wa-toolbar">
      <label class="wa-search"><Search :size="17"/><input v-model="search" @input="searchChanged" aria-label="Search wallet transactions" placeholder="Search booking, listing or payment reference" maxlength="100"/><button v-if="search" class="wa-icon" aria-label="Clear search" @click="search='';setFilter('search','')"><X :size="15"/></button></label>
      <button class="btn" :aria-expanded="moreFilters" @click="moreFilters=!moreFilters"><SlidersHorizontal :size="16"/> Filters <span v-if="filterCount" class="wa-count">{{filterCount}}</span></button>
      <div v-if="admin" class="wa-switch" role="group" aria-label="Amount view"><button :aria-pressed="view==='provider'" @click="view='provider'">Provider</button><button :aria-pressed="view==='bookboll'" @click="view='bookboll'">Bookboll</button></div>
    </div>
    <div v-if="moreFilters" class="wa-filter-panel">
      <div class="wa-periods"><span>Transaction dates</span><button @click="period('all')">All time</button><button @click="period('month')">This month</button><button @click="period('last30')">Last 30 days</button></div>
      <div class="wa-filters">
        <label>From<input :value="filters.from" @change="setFilter('from',$event.target.value)" type="date"/></label>
        <label>To<input :value="filters.to" @change="setFilter('to',$event.target.value)" type="date"/></label>
        <label>Source<select :value="filters.channel" @change="setFilter('channel',$event.target.value)"><option value="">All sources</option><option v-for="(label,key) in sources" :key="key" :value="key">{{label}}</option></select></label>
        <label>Activity<select :value="filters.type" @change="setFilter('type',$event.target.value)"><option value="">All activity</option><option v-for="(label,key) in types" :key="key" :value="key">{{label}}</option></select></label>
        <label>Availability<select :value="filters.state" @change="setFilter('state',$event.target.value)"><option value="">All funds</option><option value="held">On hold</option><option value="available">Available / posted</option></select></label>
      </div>
      <p v-if="invalidDates" class="wa-error" role="alert">Choose an end date on or after the start date.</p>
    </div>
    <div class="wa-result-bar">
      <span role="status">{{loading?'Updating…':`${pagination.total||0} ${pagination.total===1?'transaction':'transactions'}`}}<span v-if="!loading && pagination.total"> · {{wallet.currency}}</span></span>
      <span v-if="filters.booking_id" class="wa-filter-chip">One booking <button class="wa-icon" aria-label="Show all bookings" @click="setFilter('booking_id','')"><X :size="13"/></button></span>
      <button v-if="filtered" class="wa-text-button" @click="clearFilters">Clear filters</button>
      <span class="wa-view-note">{{view==='bookboll'?'Fees are income; provider earnings are a liability.':'Amounts show each change to the provider wallet.'}}</span>
    </div>
    <div class="wa-table-wrap" :aria-busy="loading">
      <table class="wa-table"><thead><tr><th>Transaction</th><th>Booking</th><th>Source</th><th>Availability</th><th class="wa-number">{{view==='bookboll'?'Bookboll view':'Wallet change'}}</th><th><span class="wa-sr">Details</span></th></tr></thead>
        <tbody><tr v-for="e in entries" :key="e.id">
          <td class="wa-activity-cell"><button class="wa-activity" @click="open(e)">{{typeLabel(e)}}</button><small>{{date(e.created_at)}} <span class="wa-time">{{time(e.created_at)}}</span></small></td>
          <td class="wa-booking-cell"><button v-if="e.booking && mayOpen(e)" class="wa-booking-link" @click="openBooking(e)">{{e.booking.booking_id}}<ArrowUpRight :size="13"/></button><span v-else>{{e.booking?.booking_id || e.payment?.payment_id || '—'}}</span><small class="wa-truncate" :title="e.booking?.listing?.name">{{e.booking?.listing?.name || e.description}}</small></td>
          <td class="wa-source-cell"><span v-if="e.channel" class="wa-source" :class="e.channel">{{sources[e.channel] || e.channel}}</span><span v-else class="wa-muted">—</span></td>
          <td class="wa-state-cell"><span class="wa-state" :class="{held:held(e)}"><span/>{{held(e)?'On hold':e.amount_minor>0?'Available':'Posted'}}</span><small v-if="held(e)">{{date(e.available_at)}}</small></td>
          <td class="wa-number"><strong :class="{ 'wa-credit': amount(e)>0 }">{{amount(e)===null?'—':signed(amount(e))}}</strong><small v-if="view==='bookboll'">{{bookbollLabel(e)}}</small></td>
          <td class="wa-details-cell"><button class="wa-details" :aria-label="`Details for ${typeLabel(e)} ${e.booking?.booking_id || e.id}`" @click="open(e)"><ChevronRight :size="18"/></button></td>
        </tr></tbody>
      </table>
      <div v-if="!entries.length" class="wa-empty"><Search :size="26"/><h3>{{loading?'Loading transactions…':filtered?'No matching transactions':'No wallet transactions yet'}}</h3><p>{{filtered?'Try another booking reference or clear the filters.':'Online earnings and booking fees will appear here.'}}</p><button v-if="filtered" class="btn" @click="clearFilters">Clear filters</button></div>
    </div>
    <footer class="wa-pagination"><span>{{pagination.total?`${pagination.from}–${pagination.to} of ${pagination.total}`:'0 transactions'}}</span><div><button class="btn btn-sm" :disabled="loading||filters.page<=1" @click="emit('update:filters',{...filters,page:filters.page-1})">Previous</button><span>{{pagination.current_page||1}} / {{pagination.last_page||1}}</span><button class="btn btn-sm" :disabled="loading||filters.page>=(pagination.last_page||1)" @click="emit('update:filters',{...filters,page:filters.page+1})">Next</button></div></footer>
  </section>

  <Teleport to="body"><div v-if="selected&&!bookingId" class="wa-backdrop" @click.self="selected=null"><section class="wa-drawer" v-dialog-focus="()=>selected=null" aria-label="Wallet transaction details">
    <header><div><span class="wa-muted">Transaction details</span><h2>{{typeLabel(selected)}}</h2></div><button class="wa-icon" aria-label="Close transaction details" @click="selected=null"><X :size="21"/></button></header>
    <div class="wa-drawer-body">
      <div class="wa-transaction-amount"><strong :class="{'wa-credit':selected.amount_minor>0}">{{signed(selected.amount_minor)}}</strong><span>Provider wallet change · {{wallet.currency}}</span><span class="wa-state" :class="{held:held(selected)}"><span/>{{held(selected)?`On hold until ${date(selected.available_at)}`:'Posted to wallet'}}</span></div>
      <section v-if="selected.booking" class="wa-booking-card"><div class="wa-card-heading"><CalendarDays :size="18"/><h3>Booking</h3><span class="wa-booking-status">{{selected.booking.status}}</span></div><strong>{{selected.booking.listing?.name || 'Venue booking'}}</strong><p>{{selected.booking.venue?.name}}</p><p>{{bookingDate(selected.booking.date)}} · {{selected.booking.start_time?.slice(0,5)}}–{{selected.booking.end_time?.slice(0,5)}}</p><div class="wa-reference"><span>{{selected.booking.booking_id}}</span><button class="wa-icon" :aria-label="copied?'Reference copied':'Copy booking reference'" @click="copyReference"><Check v-if="copied" :size="15"/><Copy v-else :size="15"/></button></div><p v-if="copyError" role="status">{{copyError}}</p><div class="wa-card-actions"><button v-if="mayOpen(selected)" class="btn btn-primary" @click="openBooking(selected)">Open booking <ArrowUpRight :size="15"/></button><button class="btn" @click="related(selected)">All wallet activity</button></div><p v-if="!mayOpen(selected)" class="wa-muted">Booking details are outside your current booking access.</p></section>
      <section v-if="selected.type==='online_payment'" class="wa-breakdown"><h3>Payment breakdown</h3><div><span>Payment received</span><strong>{{money(selected.amount_minor)}}</strong></div><div><span>Bookboll fee</span><strong>−{{money(selected.metadata?.fee_minor)}}</strong></div><div><span>Stripe processing</span><strong>{{selected.payment?.processing_cost?.status==='confirmed'?'−'+money(processing(selected)):selected.payment?.financial_context?.processing_fee_policy?'Awaiting confirmation':'Original terms apply'}}</strong></div><div v-if="selected.payment?.processing_cost?.status==='confirmed'" class="wa-net"><span>Provider earnings</span><strong>{{money(net(selected))}}</strong></div><p>Original payment allocation. Later refunds and adjustments appear as separate wallet activity.</p></section>
      <section class="wa-entry-facts"><h3>Record details</h3><dl><dt>Recorded</dt><dd>{{date(selected.created_at)}} at {{time(selected.created_at)}}</dd><dt>Source</dt><dd>{{sources[selected.channel]||'Wallet adjustment'}}</dd><dt>Available from</dt><dd>{{date(selected.available_at)}} at {{time(selected.available_at)}}</dd><template v-if="selected.metadata?.original_currency"><dt>{{selected.type==='offline_fee'?'Original fee':'Original payment'}}</dt><dd>{{original(selected)}}</dd><dt>Settlement currency</dt><dd>{{wallet.currency}}</dd></template><template v-if="admin&&bookbollAmount(selected)!==null"><dt>{{bookbollLabel(selected)}}</dt><dd>{{signed(bookbollAmount(selected))}}</dd></template><template v-if="selected.payment?.payment_id"><dt>Payment reference</dt><dd>{{selected.payment.payment_id}}</dd></template><dt>Description</dt><dd>{{selected.description}}</dd><template v-if="selected.metadata?.notes"><dt>Notes</dt><dd>{{selected.metadata.notes}}</dd></template></dl><p v-if="selected.type==='offline_fee'&&selected.metadata?.original_currency" class="wa-muted">Converted once using the next actual Stripe settlement rate. Cancellation does not reverse this fee.</p></section>
      <details v-if="selected.payment?.processing_cost" class="wa-proof"><summary><ReceiptText :size="18"/> Stripe fee evidence <ChevronRight :size="16"/></summary><StripeProcessingCost :payment-id="selected.payment_id"/></details>
      <details v-if="selected.metadata?.balance_transaction_id" class="wa-proof"><summary>Settlement reference <ChevronRight :size="16"/></summary><dl><dt>Stripe balance transaction</dt><dd>{{selected.metadata.balance_transaction_id}}</dd><dt>Stripe charge</dt><dd>{{selected.metadata.charge_id}}</dd><dt>Recorded exchange rate</dt><dd>{{selected.metadata.exchange_rate??'Same currency'}}</dd></dl></details>
    </div>
  </section></div></Teleport>
  <BookingDetailModal v-if="bookingId" :booking-id="bookingId" @close="closeBooking" @view-booking="bookingId=String($event)" @updated="emit('updated')"/>
</template>

<style scoped>
.wa{background:var(--surface);border:1px solid var(--border);border-radius:0 0 12px 12px;overflow:hidden}.wa-toolbar{display:flex;gap:12px;align-items:center;padding:18px 20px 12px}.wa-search{display:flex;align-items:center;gap:9px;border:1px solid var(--border);border-radius:8px;padding:0 12px;flex:1;min-width:180px;max-width:560px;color:var(--text-muted)}.wa-search input{border:0!important;background:transparent!important;box-shadow:none!important;min-width:0;width:100%;padding:11px 0;font-size:13px}.wa-search:focus-within{outline:2px solid var(--primary);outline-offset:2px}.wa-icon{display:inline-flex;align-items:center;justify-content:center;border:0;background:transparent;color:var(--text-muted);border-radius:6px;padding:6px;cursor:pointer;flex-shrink:0}.wa-switch{display:flex;padding:3px;border:1px solid var(--border);border-radius:8px;margin-left:auto}.wa-switch button{border:0;border-radius:5px;padding:8px 12px;background:transparent;color:var(--text-muted);font-size:12px;font-weight:600;cursor:pointer}.wa-switch [aria-pressed=true]{background:var(--primary-soft);color:var(--primary)}.wa-count{background:var(--primary-soft);color:var(--primary);padding:2px 6px;border-radius:4px;font-size:11px}.wa-filter-panel{padding:0 20px 18px;border-bottom:1px solid var(--border)}.wa-periods{display:flex;align-items:center;gap:12px;margin:10px 0 14px;font-size:12px;color:var(--text-muted)}.wa-periods button,.wa-text-button{border:0;padding:3px 0;background:transparent;color:var(--primary);font-size:12px;cursor:pointer}.wa-filters{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px}.wa-filters label{display:flex;flex-direction:column;gap:6px;font-size:12px;color:var(--text-secondary)}.wa-filters :is(input,select){width:100%;min-width:0}.wa-error{color:var(--danger-ink);font-size:12px;margin-bottom:0}.wa-result-bar{display:flex;align-items:center;gap:12px;padding:4px 20px 14px;font-size:12px;color:var(--text-muted);min-height:38px}.wa-view-note{margin-left:auto;font-size:11px}.wa-filter-chip{display:flex;align-items:center;gap:5px;background:var(--primary-soft);color:var(--primary);border-radius:5px;padding:1px 6px}.wa-filter-chip .wa-icon{color:inherit}.wa-table-wrap{overflow-x:auto}.wa-table{border-collapse:collapse;width:100%;font-size:12px}.wa-table th{background:var(--bg);color:var(--text-muted);font-weight:500;text-align:left;white-space:nowrap}.wa-table th,.wa-table td{padding:12px 16px;border-bottom:1px solid var(--border);vertical-align:middle}.wa-table th:first-child,.wa-table td:first-child{padding-left:20px}.wa-table th:last-child,.wa-table td:last-child{padding-right:12px;width:40px}.wa-table tbody tr:last-child td{border-bottom:0}.wa-table small{display:block;font-size:11px;color:var(--text-muted);margin-top:5px;line-height:1.45}.wa-time{margin-left:5px}.wa-activity{display:block;text-align:left;color:var(--text);font-weight:650;border:0;background:transparent;padding:0;cursor:pointer;font-size:13px;white-space:nowrap}.wa-activity:hover,.wa-booking-link:hover{text-decoration:underline;text-underline-offset:3px}.wa-booking-link{display:inline-flex;align-items:center;gap:5px;color:var(--primary);border:0;background:transparent;padding:0;font-weight:550;font-size:12px;cursor:pointer}.wa-truncate{max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.wa-number{text-align:right!important;font-variant-numeric:tabular-nums;white-space:nowrap}.wa-number strong{font-size:14px;font-weight:650}.wa-number small{font-size:10px;white-space:normal;max-width:180px;margin-left:auto}.wa-credit{color:var(--positive-ink)}.wa-source{font-size:11px;padding:4px 7px;border-radius:5px;background:var(--bg);color:var(--text-secondary);white-space:nowrap}.wa-source.marketplace{color:var(--info-ink);background:var(--info-bg)}.wa-source.site{color:var(--positive-ink);background:var(--positive-bg)}.wa-state{display:inline-flex;align-items:center;gap:6px;font-size:11px;color:var(--text-muted);white-space:nowrap}.wa-state>span{width:5px;height:5px;border-radius:50%;background:var(--text-muted)}.wa-state.held{color:var(--warning-ink)}.wa-state.held>span{background:var(--warning-ink)}.wa-details{display:flex;align-items:center;justify-content:center;width:32px;height:32px;border:1px solid var(--border);border-radius:7px;color:var(--text-muted);background:var(--surface);cursor:pointer}.wa-details:hover{color:var(--primary);border-color:var(--primary)}.wa-pagination{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 20px;border-top:1px solid var(--border);font-size:12px;color:var(--text-muted)}.wa-pagination>div{display:flex;gap:12px;align-items:center}.wa-empty{text-align:center;padding:50px 20px;color:var(--text-muted)}.wa-empty h3{font-size:16px;color:var(--text)}.wa-empty p{font-size:13px}.wa-empty .btn{margin-top:10px}.wa-muted{color:var(--text-muted)}.wa-sr{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap}
.wa-backdrop{position:fixed;inset:0;z-index:980;background:#0b182952;display:flex;justify-content:flex-end}.wa-drawer{display:flex;flex-direction:column;width:min(560px,100vw);height:100dvh;background:var(--surface);color:var(--text);box-shadow:-12px 0 50px #0002;outline:none}.wa-drawer>header{display:flex;align-items:center;justify-content:space-between;padding:24px 28px;border-bottom:1px solid var(--border);gap:20px}.wa-drawer>header span{font-size:12px}.wa-drawer h2{font-size:21px;line-height:1.4;margin:5px 0 0;letter-spacing:-.4px}.wa-drawer h3{font-size:14px;margin:0 0 16px}.wa-drawer-body{padding:26px 28px;overflow:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:26px}.wa-transaction-amount{display:flex;flex-direction:column;gap:9px}.wa-transaction-amount>strong{font-size:34px;letter-spacing:-1px;font-variant-numeric:tabular-nums}.wa-transaction-amount>span:not(.wa-state){color:var(--text-muted);font-size:12px}.wa-booking-card{padding:20px;border:1px solid var(--border);border-radius:10px;background:var(--bg)}.wa-card-heading{display:flex;align-items:center;gap:8px;margin-bottom:18px;color:var(--text-secondary)}.wa-card-heading h3{margin:0}.wa-booking-status{margin-left:auto;font-size:11px;text-transform:capitalize;color:var(--text-muted)}.wa-booking-card>strong{font-size:14px;line-height:1.5}.wa-booking-card p{font-size:12px;color:var(--text-muted);line-height:1.6;margin:6px 0}.wa-reference{display:flex;align-items:center;gap:8px;font-size:12px;margin:10px 0;color:var(--text-secondary)}.wa-card-actions{display:flex;gap:8px;margin-top:16px;flex-wrap:wrap}.wa-card-actions .btn{font-size:12px}.wa-breakdown>div{display:flex;justify-content:space-between;gap:20px;padding:9px 0;font-size:13px}.wa-breakdown strong{font-variant-numeric:tabular-nums}.wa-net{border-top:1px solid var(--border);margin-top:8px;padding-top:16px!important;font-weight:650}.wa-breakdown p,.wa-entry-facts>p{font-size:12px;color:var(--text-muted);line-height:1.65;margin-bottom:0}.wa-drawer dl{display:grid;grid-template-columns:1fr 1.3fr;gap:13px 20px;font-size:12px;line-height:1.6;margin:0}.wa-drawer dt{color:var(--text-muted)}.wa-drawer dd{margin:0;text-align:right;overflow-wrap:anywhere}.wa-proof{border-top:1px solid var(--border);padding-top:18px}.wa-proof summary{display:flex;align-items:center;gap:9px;cursor:pointer;list-style:none;font-size:13px;font-weight:600}.wa-proof summary::-webkit-details-marker{display:none}.wa-proof summary>svg:last-child{margin-left:auto}.wa-proof[open] summary>svg:last-child{transform:rotate(90deg)}.wa-proof[open] summary{margin-bottom:18px}.wa-proof :deep(.stripe-processing-cost){border:0;padding:0}.wa :is(button,input,select):focus-visible,.wa-drawer :is(button,summary):focus-visible{outline:2px solid var(--primary);outline-offset:3px}
@media(max-width:1100px){.wa-view-note{display:none}.wa-table th,.wa-table td{padding-inline:12px}.wa-truncate{max-width:175px}.wa-time{display:none}.wa-filters{grid-template-columns:repeat(3,minmax(0,1fr))}}
.wa{min-width:0;max-width:100%}.wa-search input:focus-visible{outline:none!important}
@media(max-width:700px){
  .wa-toolbar{flex-wrap:wrap;padding:16px 14px 10px;gap:8px}
  .wa-search{max-width:none;flex-basis:100%;min-width:0}
  .wa-switch{margin-left:auto}.wa-result-bar{padding-inline:14px;flex-wrap:wrap}
  .wa-table{display:block;min-width:0}.wa-table thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}
  .wa-table tbody{display:block}
  .wa-table tbody tr{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:'activity amount' 'booking details' 'source state';align-items:center;gap:12px 8px;padding:18px 14px;border-top:1px solid var(--border)}
  .wa-table tbody td,.wa-table tbody td:first-child,.wa-table tbody td:last-child{padding:0;border:0;width:auto;min-width:0}
  .wa-activity-cell{grid-area:activity}.wa-table .wa-number{grid-area:amount;align-self:start}
  .wa-booking-cell{grid-area:booking}.wa-details-cell{grid-area:details;justify-self:end}
  .wa-source-cell{grid-area:source}.wa-state-cell{grid-area:state;text-align:right}
  .wa-table .wa-activity{white-space:normal;line-height:1.4}.wa-table .wa-truncate{max-width:none;white-space:normal;overflow-wrap:anywhere}
  .wa-table .wa-number small{max-width:120px}.wa-details{width:40px;height:40px}.wa-time{display:inline}
  .wa-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.wa-filter-panel{padding-inline:14px}
  .wa-periods{flex-wrap:wrap}.wa-periods>span{width:100%}.wa-pagination{padding:12px 14px;flex-wrap:wrap}.wa-pagination>div{gap:8px}
  .wa-drawer>header{padding:20px}.wa-drawer-body{padding:22px 20px}.wa-booking-card{padding:16px}.wa-drawer dl{grid-template-columns:1fr 1.2fr;gap:12px}
}
</style>
