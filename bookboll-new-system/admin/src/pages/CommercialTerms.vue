<script setup>
import { computed, onMounted, ref } from 'vue'
import {
  ArrowRight, Banknote, CalendarDays, Check, CircleHelp, Globe, GraduationCap, Link2,
  LockKeyhole, MapPin, RefreshCw, Search, Store, Ticket, Trophy, UsersRound,
} from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { catalogue, exceptions, rateRows } from '../lib/commercialTerms.js'

const terms = ref(null), loading = ref(true), failed = ref(false)
const venueId = ref(null), moduleKey = ref('bookings'), itemId = ref(null)
const modules = [
  { key: 'bookings', name: 'Bookings', icon: CalendarDays },
  { key: 'memberships', name: 'Memberships', icon: GraduationCap },
  { key: 'events', name: 'Events', icon: Trophy },
]
const icons = { marketplace: Store, website: Globe, collection: Link2, offline: Banknote, event: UsersRound }
const venue = computed(() => terms.value?.venues.find(v => v.id === venueId.value))
const available = computed(() => modules.filter(m => venue.value?.[m.key === 'events' ? 'event' : m.key]))
const catalog = computed(() => catalogue(venue.value, moduleKey.value))
const item = computed(() => catalog.value.items.find(i => i.id === itemId.value))
const overrides = computed(() => exceptions(venue.value, moduleKey.value))
const overrideIds = computed(() => new Set(overrides.value.map(i => i.id)))
const ordinary = computed(() => catalog.value.items.filter(i => !overrideIds.value.has(i.id)))
const rows = computed(() => rateRows(venue.value, moduleKey.value, item.value))
const isEvent = computed(() => moduleKey.value === 'events')
const itemType = computed(() => moduleKey.value === 'memberships' ? 'Membership' : 'Listing')
const defaultsLabel = computed(() => venue.value.id ? 'Venue defaults' : 'Business defaults')
const filter = ref(''), sheet = ref(null)
const filtered = computed(() => overrides.value.filter(i => (i.name || '').toLowerCase().includes(filter.value.trim().toLowerCase())))

function selectModule(key) {
  moduleKey.value = key
  itemId.value = null
  filter.value = ''
}
function selectVenue(id) {
  venueId.value = id
  selectModule(available.value.find(m => m.key === moduleKey.value)?.key || available.value[0].key)
}
function inspect(id) {
  itemId.value = id === itemId.value ? null : id
  sheet.value?.focus()
  sheet.value?.scrollIntoView({block:'nearest'})
}
async function load() {
  loading.value = true
  failed.value = false
  try {
    const result = await apiFetch('/admin/commercial-terms')
    if (!result.success || !result.data?.venues?.length) throw new Error()
    const oldItem = itemId.value
    terms.value = result.data
    selectVenue(venue.value?.id ?? terms.value.venues[0].id)
    if (catalog.value.items.some(i => i.id === oldItem)) itemId.value = oldItem
  } catch {
    terms.value = null
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
</script>

<template>
  <div class="page commercial" aria-labelledby="terms-title">
    <header>
      <div>
        <h1 id="terms-title">Commercial terms</h1>
        <p v-if="terms">{{ terms.business }} · Current rates for new sales</p>
      </div>
      <div class="tools">
        <span><LockKeyhole :size="14"/>Read only</span>
        <button type="button" class="btn btn-secondary" aria-label="Refresh rates" title="Refresh rates" :disabled="loading" @click="load"><RefreshCw :size="16"/></button>
      </div>
    </header>
    <p v-if="loading" role="status">Loading rates…</p>
    <div v-else-if="failed" role="alert">
      Couldn’t load your rates. Check your connection or payment access.
      <button class="btn btn-secondary" @click="load">Try again</button>
    </div>
    <template v-else>
      <div v-if="available.length > 1" class="service-tabs" role="group" aria-label="Service">
        <button v-for="m in available" :key="m.key" type="button" :aria-pressed="moduleKey===m.key" @click="selectModule(m.key)">
          <component :is="m.icon" :size="18"/>{{ m.name }}
        </button>
      </div>
      <div class="selects">
        <label>
          <span><MapPin :size="15"/>Venue</span>
          <select :value="venueId" :disabled="terms.venues.length===1" @change="selectVenue(Number($event.target.value))">
            <option v-for="v in terms.venues" :key="v.id" :value="v.id">{{ v.name || (terms.venues.length > 1 ? 'No venue assigned' : 'Business defaults') }}</option>
          </select>
        </label>
        <label>
          <span><Ticket :size="15"/>{{ itemType }}</span>
          <select v-model="itemId" :disabled="!catalog.items.length">
            <option :value="null">{{ defaultsLabel }}</option>
            <optgroup v-if="overrides.length" label="Exceptions">
              <option v-for="i in overrides" :key="i.id" :value="i.id">{{ i.name }}</option>
            </optgroup>
            <optgroup v-if="ordinary.length" :label="'Using ' + defaultsLabel.toLowerCase()">
              <option v-for="i in ordinary" :key="i.id" :value="i.id">{{ i.name }}</option>
            </optgroup>
          </select>
        </label>
      </div>
      <section class="rate-sheet" ref="sheet" tabindex="-1" aria-labelledby="sheet-title" aria-live="polite">
        <div class="sheet-head">
          <h2 id="sheet-title">{{ item?.name || defaultsLabel }}</h2>
          <span v-if="venue.city || venue.country">{{ [venue.city,venue.country].filter(Boolean).join(', ') }}</span>
        </div>
        <div v-for="row in rows" :key="row.key" class="rate-line" :data-channel="row.key">
          <div class="channel">
            <component :is="isEvent && row.key==='marketplace' ? CalendarDays : icons[row.key]" :size="18"/>
            <strong>{{ row.label }}</strong>
          </div>
          <div class="origin" :class="{special:row.exception}">
            <span>{{ row.source }}</span>
            <small v-if="row.inherited">Normally {{ row.inherited }}</small>
          </div>
          <strong class="rate" :class="{zero:row.rate==='0%'}">{{ row.rate }}</strong>
        </div>
        <div class="basis">
          <p v-if="isEvent">Your venue earns the booking price less the applicable fees. Bookboll takes the spot fee from the host’s player payments. Your venue share stays the same.</p>
          <template v-else>
            <p>Marketplace and website rates apply after discounts and loyalty redemptions, excluding provider tax.</p>
            <p>Online collection applies when you collect an outstanding balance by card, such as through a payment link.</p>
          </template>
        </div>
      </section>
      <section v-if="overrides.length" class="exceptions" aria-labelledby="exception-title">
        <h2 id="exception-title">{{ itemType }} exceptions · {{ overrides.length }}</h2>
        <label v-if="overrides.length > 6" class="find"><Search :size="16"/><input v-model="filter" type="search" aria-label="Search exceptions" placeholder="Search exceptions"></label>
        <div class="choices">
          <button v-for="i in filtered" :key="i.id" type="button" :aria-pressed="itemId===i.id" @click="inspect(i.id)">
            <span>{{ i.name }}</span>
            <span class="selection">{{ itemId===i.id ? 'Selected' : 'View rates' }} <component :is="itemId===i.id ? Check : ArrowRight" :size="15"/></span>
          </button>
          <p v-if="!filtered.length">No matches. Try a different name.</p>
        </div>
      </section>
      <p class="same" v-else-if="catalog.items.length"><Check :size="17"/>All {{ itemType.toLowerCase() }}s here use these rates.</p>
      <p class="same" v-else>No {{ itemType.toLowerCase() }}s here yet. These defaults apply to new {{ itemType.toLowerCase() }}s.</p>
      <details class="explain">
        <summary><CircleHelp :size="17"/>How these rates work</summary>
        <p>Bookboll sets a rate for each channel. The first rate set for the {{ itemType.toLowerCase() }}, venue, business, city or country applies. Otherwise the platform default applies.</p>
        <p v-if="isEvent">The paid spot rate follows the event location. It applies to the full spot price, even if the player pays a deposit.</p>
        <p v-else-if="moduleKey==='bookings'">A customer deposit is part of the booking price. It can be larger than Bookboll’s commission.</p>
        <p v-else>Existing membership agreements can keep their original rates.</p>
        <p>Payment processing costs are separate. Check payment records for the actual deductions on previous sales.</p>
        <router-link to="/service-rules">View service rules <ArrowRight :size="14"/></router-link>
      </details>
    </template>
  </div>
</template>

<style scoped>
.commercial { max-width:1040px; margin-inline:auto; color:var(--text); font-size:14px; line-height:1.5 }
.commercial :where(header,.tools,.tools span,.service-tabs,.service-tabs button,.selects span,.channel,.sheet-head,.choices button,.selection,.same,.explain a,.find) {
  display:flex; align-items:center; gap:8px;
}
.commercial :is(header,.sheet-head,.choices button) { justify-content:space-between }
.commercial :is(header,.sheet-head) { flex-wrap:wrap }
.commercial header { margin-bottom:14px }
.commercial h1 { font-size:clamp(23px,3vw,28px); letter-spacing:-.03em; line-height:1.3; margin:0 }
.commercial h2 { font-size:17px; line-height:1.4; letter-spacing:-.015em; margin:0 }
.commercial header p { margin-top:4px; color:var(--text-secondary) }
.commercial :is(h1,h2,p,.origin,.choices span) { overflow-wrap:anywhere }
.tools span,.sheet-head span { font-size:13px; color:var(--text-secondary) }
.tools button { width:40px; height:40px; padding:0; justify-content:center }
.commercial :is(button,select,input,summary,a,.rate-sheet):focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px }
.commercial .service-tabs { border-bottom:1px solid var(--border); gap:24px }
.service-tabs button { color:var(--text-secondary); padding:12px 5px; min-height:48px; justify-content:center; font-weight:600; border-bottom:3px solid transparent }
.service-tabs button[aria-pressed=true] { border-color:var(--primary); color:var(--primary-ink) }
.selects { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; margin:20px 0 }
.selects span { font-weight:600; margin-bottom:6px; font-size:13px }
.selects select,.find { width:100%; min-width:0; border:1px solid var(--border-strong); background:var(--card); color:var(--text); padding:0 12px; font:inherit; min-height:44px; border-radius:9px }
.selects select:disabled { opacity:1; color:var(--text-secondary); background:var(--bg-subtle) }
.find { margin-top:12px }
.find input { background:none; border:0; flex:1; min-width:0; color:var(--text); padding:8px 0 }
.commercial svg { flex-shrink:0 }
.rate-sheet,.choices { background:var(--card); border:1px solid var(--border); border-radius:14px; scroll-margin:110px }
.sheet-head { padding:16px 20px; border-bottom:1px solid var(--border) }
.rate-line { margin-inline:20px; display:grid; grid-template-columns:minmax(0,1.15fr) minmax(0,1fr) minmax(74px,auto); align-items:center; gap:12px; padding-block:16px }
.rate-line + .rate-line,.choices button + button { border-top:1px solid var(--border) }
.commercial .channel { gap:11px; font-weight:600 }
.channel svg,.selects svg,.explain a,.explain svg { color:var(--primary-ink) }
.origin { font-size:13px; color:var(--text-secondary) }
.origin.special span { font-weight:600; color:var(--purple-ink) }
.origin small { display:block; font-size:12px; margin-top:3px }
.rate { text-align:end; font-variant-numeric:tabular-nums; font-size:20px; letter-spacing:-.02em }
.rate.zero,.same svg { color:var(--positive-ink) }
.basis { background:var(--bg-subtle); margin:0 8px 8px; padding:12px; border-radius:9px; color:var(--text-secondary); font-size:13px }
.basis p + p { margin-top:4px }
.exceptions { margin-top:24px }
.choices { margin-top:10px; overflow:auto; max-height:288px }
.choices button { width:100%; text-align:start; padding:14px 18px; min-height:48px; color:var(--text) }
.choices button:hover,.choices button[aria-pressed=true] { background:var(--primary-soft) }
.choices button:focus-visible { outline-offset:-3px }
.selection { color:var(--primary-ink); font-weight:600; font-size:13px; flex-shrink:0 }
.same,.choices p { color:var(--text-secondary); font-size:13px; padding:16px 4px }
.explain { margin-top:10px; color:var(--text-secondary); font-size:14px }
.explain summary { color:var(--text); font-weight:600; padding:12px 0; cursor:pointer; min-height:44px }
.explain svg { vertical-align:middle; margin-inline-end:7px }
.explain p { margin-bottom:8px; max-width:78ch }
.explain a { width:fit-content; min-height:44px; font-weight:600 }
@media (max-width:660px) {
  .commercial header { position:relative; display:block }
  .commercial h1 { padding-inline-end:48px }
  .commercial .tools { position:absolute; top:0; inset-inline-end:0 }
  .commercial .tools span { position:absolute; top:48px; inset-inline-end:0; font-size:12px; white-space:nowrap }
  .commercial header { min-height:72px }
  .commercial header p { max-width:calc(100% - 58px) }
  .commercial header p { padding-inline-end:36px; font-size:13px }
  .commercial .service-tabs { display:grid; grid-template-columns:1fr 1.25fr 1fr; gap:0 }
  .commercial .service-tabs button { flex-direction:column; gap:5px; font-size:clamp(11px,3.25vw,13px); padding:10px 0 }
  .selects { grid-template-columns:minmax(0,1fr); gap:12px; margin:16px 0 }
  .selects select,.find input { font-size:16px }
  .sheet-head { padding:14px; gap:3px }
  .commercial h2 { font-size:16px }
  .rate-line { grid-template-columns:minmax(0,1fr) auto; gap:2px 8px; margin-inline:14px; padding-block:13px }
  .rate { grid-area:1/2/3/3; font-size:18px }
  .commercial .channel { font-size:13px; gap:7px }
  .origin { padding-inline-start:25px; font-size:12px }
  .choices button { padding:12px; font-size:13px }
}
</style>
