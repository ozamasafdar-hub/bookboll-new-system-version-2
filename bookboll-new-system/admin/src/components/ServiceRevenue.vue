<script setup>
import { computed } from 'vue'
import { ChartNoAxesCombined, CalendarDays, IdCard, Trophy, CircleEllipsis } from 'lucide-vue-next'
import { revenueFigures, serviceRevenue, share } from '../lib/serviceAnalytics.js'
import { money } from '../lib/paymentReport.js'

const props = defineProps({
  groups: {type:Array, required:true},
  summary: {type:Array, required:true},
  currency: {type:String, required:true},
  platform: Boolean,
})
defineEmits(['update:currency'])
const icons = {venue:CalendarDays, subscription:IdCard, event:Trophy}
const rows = computed(() => serviceRevenue(props.groups, props.currency, props.platform))
const totals = computed(() => props.summary.find(s => s.currency === props.currency))
const total = computed(() => revenueFigures(totals.value,props.platform))
const columns = computed(() => [
  ['sales','Sales'], ['refunds','Refunds'], ['fees','Bookboll fees'], ['bank','Bank charges'],
  ...(rows.value.some(r=>r.host) ? [['host','Host credit']] : []),
  ['net','Net revenue'],
])
const format = amount => money(amount,props.currency).replace(props.currency,'').trim()
</script>

<template>
  <section v-if="totals" class="revenue" aria-label="Revenue by service">
    <header>
      <h2><ChartNoAxesCombined :size="18" aria-hidden="true"/> Revenue by service</h2>
      <label>Report currency
        <select :value="currency" aria-label="Payment chart currency" @change="$emit('update:currency',$event.target.value)">
          <option v-for="s in summary" :key="s.currency" :value="s.currency">{{ s.currency }}</option>
        </select>
      </label>
    </header>
    <div class="service-scroll">
      <table>
        <thead><tr><th scope="col">Service · {{ currency }}</th><th v-for="[key,label] in columns" :key="key" scope="col">{{ label }}</th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="row.key" :style="{'--tone':row.color}">
            <th scope="row">
              <div class="service-label"><component :is="icons[row.key] || CircleEllipsis" :size="16" aria-hidden="true" />{{ row.label }}</div>
              <div v-if="total.sales > 0" class="service-share">
                <i aria-hidden="true"><i :style="{width:100*row.sales/total.sales+'%'}" /></i>
                {{ share(row.sales,total.sales) }}
              </div>
            </th>
            <td v-for="[key,label] in columns" :key="key" :data-label="label" :class="{negative:row[key]<0}">
              {{ format(row[key]) }}<small v-if="key==='net' && row.provisional">Provisional</small>
            </td>
          </tr>
        </tbody>
        <tfoot><tr><th scope="row">Total · {{ currency }}</th>
          <td v-for="[key,label] in columns" :key="key" :data-label="label">{{ format(total[key]) }}</td>
        </tr></tfoot>
      </table>
    </div>
    <footer>Sales already exclude refunds. Net revenue is sales less Bookboll fees{{ total.host ? ', bank charges and host credit' : ' and bank charges' }}.
      <span v-if="total.provisional">Some costs or fees are still unconfirmed.</span>
    </footer>
  </section>
</template>

<style scoped>
.revenue{border-radius:12px;background:var(--surface);border:1px solid var(--border);min-width:0;overflow:hidden}
header,h2,label,.service-label,.service-share{display:flex;align-items:center;gap:9px}
header{padding:16px 20px;justify-content:space-between;flex-wrap:wrap}
.revenue h2{margin:0;font-size:16px}
h2 svg{color:var(--primary-ink)}
label,small,footer,.service-share{font-size:12px;color:var(--text-muted)}
header select{width:auto;font-weight:600;font-size:13px;padding:8px 12px}
.service-scroll{overflow:auto}
table{width:100%;font-size:13px;border-collapse:collapse;font-variant-numeric:tabular-nums}
th,td{padding:14px 16px;text-align:end;white-space:nowrap;border-top:1px solid var(--border)}
th{font-weight:600}
th:first-child{text-align:start;padding-inline-start:20px}
thead th{background:var(--bg-subtle);font-size:12px;color:var(--text-muted);padding-block:10px}
.service-label svg{color:color-mix(in srgb,var(--tone) 80%,var(--text))}
.service-share{font-size:11px;font-weight:500;margin:6px 0 0 25px}
.service-share i{display:block;background:var(--border);width:82px;height:5px;border-radius:4px}
.service-share i i{background:var(--tone)}
td:nth-child(2),td:last-child,tfoot{font-weight:650}
tfoot{background:var(--primary-soft);color:var(--text)}
.negative{color:var(--danger-ink)}
small{display:block;font-size:11px;font-weight:500}
footer{padding:14px 20px;line-height:1.5}
@media(max-width:850px){
  header{padding:14px 16px}
  table,tbody,tfoot{display:block}
  thead{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
  tbody tr,tfoot tr{border-top:1px solid var(--border);display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 16px;padding:16px}
  td,th:first-child{border:none;padding:0;text-align:start;white-space:normal;overflow-wrap:anywhere}
  tbody th,tfoot th,td:last-child{grid-column:1/-1}
  tbody th{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px}
  .service-share{margin:0}
  .service-share i{width:52px}
  td::before{display:block;content:attr(data-label);color:var(--text-muted);font-size:11px;font-weight:500}
  td:last-child{display:flex;align-items:baseline;justify-content:space-between;flex-wrap:wrap;gap:4px;border-top:1px solid var(--border);padding-top:8px;font-size:16px}
  td:last-child::before{font-size:13px;font-weight:600;color:var(--text)}
  footer{padding:12px 16px}
}
</style>
