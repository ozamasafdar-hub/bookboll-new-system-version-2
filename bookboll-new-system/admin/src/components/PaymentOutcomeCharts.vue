<script setup>
import { computed, ref } from 'vue'
import TrendChart from './viz/TrendChart.vue'
import HBarChart from './viz/HBarChart.vue'
import { metricValue } from '../lib/paymentMetrics.js'
import { labelFor, methodOptions, money } from '../lib/paymentReport.js'

const props = defineProps({ analytics: { type: Object, required: true }, currency: { type: String, required: true } })
const series = [
  { label: 'Paid', metric: 'collected_sales', color: 'var(--positive-ink)' },
  { label: 'Pending', metric: 'customer_pending', color: 'var(--warning-ink)' },
  { label: 'Refunded', metric: 'customer_refunded', color: 'var(--purple-ink)' },
]
const active = ref(series[0])
const period = computed(() => props.analytics.grain === 'month' ? 'month' : 'day')
const value = row => metricValue(row.summary, props.currency, active.value.metric)
const format = amount => money(amount, props.currency)
const timeline = computed(() => props.analytics.timeline.map(row => ({ label: row.key, value: value(row) })))
const methods = computed(() => props.analytics.methods
  .map(row => ({ label: labelFor(methodOptions, row.key), value: value(row) }))
  .filter(row => row.value > 0)
  .sort((a, b) => b.value - a.value))
</script>

<template>
  <section class="outcome-charts" aria-label="Payment outcome charts" :style="{ '--series-color': active.color }">
    <header>
      <div>
        <h3>Payment outcomes</h3>
        <p>Amounts follow the original payment date · {{ currency }}</p>
      </div>
      <div class="chart-selector" role="group" aria-label="Chart payment status">
        <button v-for="item in series" :key="item.metric" type="button" :aria-pressed="active.metric === item.metric"
          :style="{ '--option-color': item.color }" @click="active = item">{{ item.label }}</button>
      </div>
    </header>
    <div class="charts">
      <section>
        <h4>{{ active.label }} by payment {{ period }}</h4>
        <template v-if="timeline.some(point => point.value > 0)">
          <TrendChart :key="active.metric + currency" :points="timeline" :color="active.color" :value-formatter="format" :height="170" />
          <details>
            <summary>View chart values</summary>
            <div class="chart-data"><table><thead><tr><th scope="col">Payment {{ period }}</th><th scope="col">{{ active.label }} · {{ currency }}</th></tr></thead>
              <tbody><tr v-for="point in timeline" :key="point.label"><th scope="row">{{ point.label }}</th><td>{{ format(point.value) }}</td></tr></tbody>
            </table></div>
          </details>
        </template>
        <p v-else class="empty">No dated {{ active.label.toLowerCase() }} amounts in this period.</p>
      </section>
      <section>
        <h4>{{ active.label }} by payment method</h4>
        <HBarChart v-if="methods.length" :rows="methods" :color="active.color" :value-formatter="format" />
        <p v-else class="empty">No {{ active.label.toLowerCase() }} amounts for these filters.</p>
      </section>
    </div>
  </section>
</template>

<style scoped>
.outcome-charts { padding: 20px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); }
header, .chart-selector { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
header { justify-content: space-between; gap: 12px; margin-bottom: 20px; }
h3, h4 { margin: 0; } h4 { font-size: 13px; margin-bottom: 14px; }
p { color: var(--muted); font-size: 12px; margin: 4px 0 0; }
.chart-selector button { border: 1px solid var(--border); background: var(--surface); color: var(--text); font: inherit; font-size: 12px; padding: 7px 11px; border-radius: 6px; cursor: pointer; }
.chart-selector button::before { content: ''; display: inline-block; background: var(--option-color); border-radius: 50%; width: 7px; height: 7px; margin-inline-end: 6px; }
.chart-selector button[aria-pressed=true] { color: var(--option-color); border-color: currentColor; background: color-mix(in srgb, var(--option-color) 8%, var(--surface)); font-weight: 650; }
.charts { display: grid; grid-template-columns: minmax(0,1.4fr) minmax(0,1fr); gap: 24px; }
.charts section + section { border-inline-start: 1px solid var(--border); padding-inline-start: 24px; }
.empty { padding: 28px 0; }
details { margin-top: 10px; font-size: 12px; }
summary { color: var(--primary); cursor: pointer; }
.chart-data { max-height: 200px; overflow: auto; margin-top: 8px; }
table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
td, th { padding: 6px; text-align: end; border-bottom: 1px solid var(--border); }
th:first-child { text-align: start; } tbody th { font-weight: 400; }
@media(max-width: 760px) {
  .charts { grid-template-columns: minmax(0,1fr); gap: 16px; }
  .charts section + section { border-inline-start: 0; border-top: 1px solid var(--border); padding: 16px 0 0; }
}
</style>
