<script setup>
import { computed, ref } from 'vue'
import { ChevronDown } from 'lucide-vue-next'
import { share } from '../../lib/serviceAnalytics.js'
import { money } from '../../lib/paymentReport.js'

const props = defineProps({
  title: { type:String, required:true },
  slices: { type:Array, required:true },
  icon: [Object,Function],
  currency: String,
  provisional: Boolean,
})
const colors = ['#3978e9','#0da58c','#9662dc','#e69a28','#db6083','#647f9a']
const selected = ref(null)
const ranked = computed(() => props.slices.filter(row => row.assigned !== false && row.value > 0)
  .sort((a,b) => b.value - a.value || a.label.localeCompare(b.label)))
const excluded = computed(() => props.slices.filter(row => row.assigned === false || row.value == null || row.value < 0))
const sum = rows => rows.reduce((total, row) => total + row.value, 0)
const total = computed(() => sum(ranked.value))
const segments = computed(() => {
  const rows = ranked.value.slice(0, 5)
  if (ranked.value.length > 5) {
    rows.push({ label:'Other (' + (ranked.value.length - 5) + ')', value:sum(ranked.value.slice(5)), other:true })
  }
  let start = 0
  return rows.map((row,i) => {
    const length = 100 * row.value / total.value
    const gap = rows.length > 1 ? Math.min(.65,length / 5) : 0
    const segment = { ...row, color:row.color || colors[i], percent:share(row.value,total.value),
      dash:(length-gap)+' '+(100-length+gap), offset:-start-gap/2 }
    start += length
    return segment
  })
})
const active = computed(() => segments.value[selected.value])
const format = value => props.currency ? money(value,props.currency).replace(props.currency,'').trim() : value.toLocaleString()
</script>

<template>
  <section class="distribution" :aria-label="title">
    <header>
      <component :is="icon" v-if="icon" :size="18" aria-hidden="true" />
      <h3>{{ title }}</h3>
      <span v-if="currency">{{ currency }}</span>
    </header>
    <div v-if="segments.length" class="dc">
      <div class="plot" aria-hidden="true">
        <svg viewBox="0 0 124 124">
          <circle v-for="(row,i) in segments" :key="i" cx="62" cy="62" r="50" pathLength="100"
            fill="none" :stroke="row.color" :stroke-width="selected === i ? 21 : 16"
            :stroke-dasharray="row.dash" :stroke-dashoffset="row.offset" transform="rotate(-90 62 62)"
            @pointerenter="selected=i" @pointerleave="selected=null">
            <title>{{ row.label }} · {{ format(row.value) }} · {{ row.percent }}</title>
          </circle>
        </svg>
        <div class="center">
          <b>{{ active?.percent || (currency ? segments[0].percent : format(total)) }}</b>
          <span>{{ active ? 'Share' : currency ? 'Top share' : 'Bookings' }}</span>
        </div>
      </div>
      <ol>
        <li v-for="(row,i) in segments" :key="i" :class="{highlight:selected===i}"
          @pointerenter="selected=i" @pointerleave="selected=null">
          <i aria-hidden="true" :style="{background:row.color}"></i>
          <span>{{ row.label }}<small v-if="row.detail">{{ row.detail }}</small></span>
          <b dir="ltr">{{ format(row.value) }}</b>
          <span class="percent" dir="ltr">{{ row.percent }}</span>
        </li>
      </ol>
    </div>
    <p v-else class="empty">{{ currency ? 'No positive venue amounts for these filters.' : 'No customer bookings for these filters.' }}</p>
    <p v-if="provisional" class="note">Provisional · Some fees are unconfirmed.</p>
    <p v-if="excluded.length" class="note">Shares cover positive venue amounts only.</p>
    <details v-if="ranked.length > 5 || excluded.length" :key="currency">
      <summary>View full breakdown <ChevronDown :size="15" aria-hidden="true"/></summary>
      <ul>
        <li v-for="(row,i) in [...ranked,...excluded]" :key="i">
          <span>{{ row.label }}<small v-if="row.detail">{{ row.detail }}</small></span>
          <b dir="ltr">{{ row.value == null ? 'Unavailable' : format(row.value) }}</b>
        </li>
      </ul>
    </details>
  </section>
</template>

<style scoped>
.distribution { min-width:0; container-type:inline-size; padding:18px 20px; border-radius:13px; background:var(--surface); border:1px solid var(--border); font-variant-numeric:tabular-nums; }
header,summary { display:flex; gap:9px; align-items:center; }
header svg,summary { color:var(--primary-ink); }
header h3 { margin:0; font-size:16px; letter-spacing:-.02em; }
header span { margin-inline-start:auto; padding:4px 7px; font-size:11px; color:var(--text-secondary); background:var(--bg-subtle); border-radius:6px; font-weight:650; }
.dc { display:grid; align-items:center; grid-template-columns:clamp(116px,28cqi,156px) minmax(0,1fr); gap:14px; margin-top:14px; }
.plot { display:grid; place-items:center; position:relative; }
.plot svg { width:100%; display:block; }
circle { transition:stroke-width .12s; }
.center { position:absolute; display:grid; text-align:center; pointer-events:none; gap:2px; }
.center b { font-size:clamp(17px,4cqi,21px); letter-spacing:-.04em; }
.center span { font-size:11px; color:var(--text-muted); }
ol,ul { list-style:none; padding:0; margin:0; }
li { display:grid; grid-template-columns:10px 1fr auto 45px; gap:8px; align-items:center; border-radius:7px; font-size:13px; line-height:1.45; padding:7px 4px; }
li.highlight { background:var(--bg-subtle); }
li i { height:10px; border-radius:3px; }
li span { min-width:0; overflow-wrap:anywhere; }
li small { display:block; color:var(--text-muted); }
li b { font-weight:650; }
.percent { font-size:12px; color:var(--text-muted); text-align:right; }
.note,.empty { margin:12px 0 0; color:var(--text-muted); font-size:12px; }
.empty { text-align:center; padding:24px 0; }
details { margin-top:12px; border-top:1px solid var(--border); }
summary { cursor:pointer; list-style:none; padding-top:13px; font-size:13px; font-weight:600; justify-content:space-between; }
summary::-webkit-details-marker { display:none; }
details[open] svg { transform:rotate(180deg); }
ul { margin-top:12px; max-height:295px; overflow:auto; }
ul li { grid-template-columns:1fr auto; border-radius:0; border-top:1px solid var(--border); }
@container (max-width:425px) {
  .dc { grid-template-columns:minmax(0,1fr); gap:8px; }
  .plot { width:132px; justify-self:center; }
  li { padding-inline:0; }
}
@media(max-width:600px) { .distribution { padding:16px; } }
</style>
