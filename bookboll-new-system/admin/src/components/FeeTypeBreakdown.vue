<script setup>
import { computed } from 'vue'
import { money } from '../lib/paymentReport.js'
const props = defineProps({ groups:{type:Array,default:()=>[]}, types:{type:Array,required:true}, currency:String })
const rows = computed(() => props.types.map(type => ({...type,
  totals:props.groups.find(group => group.key === type.value)?.summary.find(row => row.currency === props.currency),
})).filter(row => row.totals))
</script>

<template>
  <section v-if="currency && rows.length" class="fee-types-panel">
    <header><h3>Bookboll fees by type</h3><span>{{currency}}</span></header>
    <p>Includes commissions on online payments and deposits. Customer credit is excluded.</p>
    <div class="fee-types-scroll"><table>
      <thead><tr><th>Fee type</th><th>Earned</th><th>Pending</th><th>Reversed</th></tr></thead>
      <tbody><tr v-for="row in rows" :key="row.value"><th scope="row">{{row.label}}</th>
        <td data-label="Earned">{{money(row.totals?.earned_fees || 0,currency)}}</td><td data-label="Pending">{{money(row.totals?.pending_fees || 0,currency)}}</td><td data-label="Reversed">{{money(row.totals?.refunded || 0,currency)}}</td>
      </tr></tbody>
    </table></div>
  </section>
</template>

<style scoped>
.fee-types-panel{min-width:0;background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden}
header{display:flex;justify-content:space-between;align-items:center;padding:18px 20px 6px;gap:12px}h3{margin:0;font-size:16px}header span{color:var(--primary-ink);background:var(--primary-soft);padding:4px 8px;border-radius:6px;font-size:12px}
p{margin:0;padding:0 20px 14px;font-size:12px;color:var(--muted);line-height:1.5}.fee-types-scroll{overflow:auto}table{width:100%;border-collapse:collapse;font-size:13px;font-variant-numeric:tabular-nums}th,td{text-align:right;padding:12px 20px;border-top:1px solid var(--border);white-space:nowrap}th:first-child{text-align:left;white-space:normal;min-width:180px}thead{background:var(--bg);font-size:12px}tbody th{font-weight:500}td:nth-child(2){color:var(--primary-ink);font-weight:650}
@media(max-width:700px){header{padding:14px 12px 6px}p{padding:0 12px 12px}th,td{padding:10px 12px}}
@media(max-width:600px){
 table,tbody{display:block}
 thead{position:absolute;width:1px;height:1px;clip-path:inset(50%);overflow:hidden}
 tbody tr{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));padding:12px 14px;gap:8px;border-top:1px solid var(--border)}
 tbody th,tbody td{padding:0;border:0;text-align:start;white-space:normal;overflow-wrap:anywhere}
 tbody th{grid-column:1/-1}
 tbody td::before{content:attr(data-label);display:block;font-size:11px;font-weight:500;color:var(--text-muted)}
}
</style>
