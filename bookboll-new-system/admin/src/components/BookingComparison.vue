<script setup>
import { computed, ref } from 'vue'
import { Building2, Layers, Trophy } from 'lucide-vue-next'
import DonutChart from './viz/DonutChart.vue'

const props = defineProps({ data: Object, customers: Boolean, listings: Array, venues: Array, search: String })
defineEmits(['listing','venue'])
const level = ref(props.customers ? 'venue' : 'listing')
const number = value => Number(value || 0).toLocaleString()
const venueNames = computed(() => new Map(props.venues.map(v => [String(v.id), v.name])))
const listingInfo = computed(() => new Map(props.listings.map(l => [String(l.id), l])))
const byListing = computed(() => (props.data.listings || []).map(row => {
  const listing = listingInfo.value.get(String(row.id))
  return { ...row, label: listing?.name || (row.id ? 'Listing #' + row.id : 'No listing'), venue: venueNames.value.get(String(row.venue_id)), sport: listing?.sport_category || 'Unspecified' }
}))
const byVenue = computed(() => (props.data.venues || []).map(row => ({
  ...row, label:venueNames.value.get(String(row.id)) || (row.id ? 'Venue #' + row.id : 'No venue')
})))
function distribution(rows) {
  const counts = new Map()
  for (const row of rows) counts.set(row.label, (counts.get(row.label) || 0) + 1)
  return rows.map(row => ({
    label:row.label, value:Number(row.bookings),
    detail:counts.get(row.label) > 1 ? (row.venue || '#' + row.id) : ''
  }))
}
const listingShares = computed(() => distribution(byListing.value))
const venueShares = computed(() => distribution(byVenue.value))
const includeEmpty = ref(true)
const sports = computed(() => {
  const counts = new Map()
  for (const row of byListing.value) counts.set(row.sport, (counts.get(row.sport) || 0) + row.bookings)
  return [...counts].map(([label,value]) => ({label,value}))
})
const metric = computed(() => props.customers ? 'customers' : 'bookings')
const rows = computed(() => {
  const groups = level.value === 'listing' ? [...byListing.value] : [...byVenue.value]
  if (includeEmpty.value) {
    const existing = new Set(groups.map(row => String(row.id)))
    const query = (props.search || '').trim().toLowerCase()
    const catalog = level.value === 'listing' ? props.listings : props.venues
    for (const item of catalog) {
      const venue = venueNames.value.get(item.location_id)
      if (existing.has(String(item.id)) || (query && ![item.name,venue].join(' ').toLowerCase().includes(query))) continue
      groups.push({ id: item.id, label: item.name, venue, bookings: 0, customers: 0 })
    }
  }
  return [...groups].sort((a,b) => b[metric.value] - a[metric.value] || a.label.localeCompare(b.label))
})
</script>
<template>
  <section class="comparison">
    <div v-if="customers" class="customer-counts">
      <div v-if="!data.customer_activity && data.directory_customers != null"><span>Total customers</span><strong>{{ number(data.directory_customers) }}</strong><small>Customer directory · all time</small></div>
      <div><span>Venue bookers</span><strong>{{ number(data.customers) }}</strong><small>One or more bookings</small></div>
      <div><span>Repeat bookers</span><strong>{{ number(data.repeat_customers) }}</strong><small>Two or more bookings</small></div>
      <div><span>One-time bookers</span><strong>{{ number(data.customers-data.repeat_customers) }}</strong><small>One booking</small></div>
    </div>
    <div v-else class="booking-shares">
      <DonutChart title="Bookings by venue" :icon="Building2" :slices="venueShares" />
      <DonutChart title="Bookings by listing" :icon="Layers" :slices="listingShares" />
    </div>
    <div class="compare-grid" :class="{single:customers}">
      <section class="card"><header><h2>{{ customers ? 'Customers by ' + level : 'Booking details' }}</h2><select v-model="level" aria-label="Compare by"><option value="listing">By listing</option><option value="venue">By venue</option></select></header>
        <p v-if="customers">A customer counts once in each group they booked.</p>
        <label class="empty-filter"><input type="checkbox" v-model="includeEmpty"/> Include {{ level === 'listing' ? 'listings' : 'venues' }} with zero bookings</label>
        <div class="compare-table"><table><thead><tr><th>{{ level==='listing' ? 'Listing' : 'Venue' }}</th><th>Bookings</th><th>Customers</th></tr></thead><tbody>
          <tr v-for="r in rows" :key="[r.venue_id,r.id].join('-')"><td><button type="button" :disabled="!r.id" @click="$emit(level,r.id)">{{ r.label }}</button><small v-if="r.venue">{{ r.venue }}</small><meter :value="r[metric]" :max="rows[0][metric] || 1" :aria-label="metric" /></td><td>{{ number(r.bookings) }}</td><td>{{ number(r.customers) }}</td></tr>
          <tr v-if="!rows.length"><td colspan="3">No customer bookings match these filters.</td></tr>
        </tbody></table></div>
      </section>
      <DonutChart v-if="!customers" title="Bookings by sport" :icon="Trophy" :slices="sports" />
    </div>
  </section>
</template>
<style scoped>
.booking-shares { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px; margin-bottom:18px; }
@media(max-width:850px) { .booking-shares { grid-template-columns:minmax(0,1fr); } }
.comparison{margin:18px 0}.compare-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:18px}.compare-grid.single{grid-template-columns:minmax(0,1fr)}.compare-grid .card{min-width:0;padding:20px}.compare-grid header{display:flex;align-items:center;justify-content:space-between;gap:8px}.compare-grid select{width:auto}.compare-grid h2{margin:0;font-size:16px}.comparison p,.comparison small{color:var(--text-muted);font-size:12px}.empty-filter{display:flex;align-items:center;gap:6px;margin-top:10px;font-size:12px;color:var(--text-muted)}.empty-filter input{width:auto}.compare-table{max-height:375px;overflow:auto;margin-top:12px}.compare-table th{position:sticky;top:0;background:var(--surface);z-index:1}.compare-table td:not(:first-child),.compare-table th:not(:first-child){text-align:right;font-variant-numeric:tabular-nums}.compare-table button{border:0;background:none;color:var(--primary-ink);font:inherit;text-align:start;padding:0;cursor:pointer}.compare-table small,.compare-table meter{display:block}.compare-table meter{height:6px;width:85%;margin-top:5px;accent-color:#13816f}.customer-counts{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:1px;border:1px solid var(--border);background:var(--border);border-radius:10px;overflow:hidden;margin-bottom:16px}.customer-counts>div{padding:16px;background:var(--surface)}.customer-counts span,.customer-counts small{display:block}.customer-counts strong{display:block;font-size:26px;margin:7px 0}@media(max-width:850px){.compare-grid{grid-template-columns:minmax(0,1fr)}}
@media(max-width:560px){.customer-counts{grid-template-columns:repeat(3,minmax(0,1fr))}.customer-counts>div{padding:11px 8px}.customer-counts span{font-size:12px;min-height:36px}.customer-counts small{display:none}.customer-counts strong{font-size:20px}.compare-grid .card{padding:14px}.compare-grid header{flex-wrap:wrap}.compare-grid th,.compare-grid td{padding:12px 6px;font-size:12px}.compare-table button{overflow-wrap:anywhere}}
</style>
