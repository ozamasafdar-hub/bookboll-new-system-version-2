<script setup>
import { computed, ref } from 'vue'
import InfoTip from './InfoTip.vue'
import { payoutHelp, walletDirectoryRows, walletCurrencyTotals, walletMoney, sortWalletDirectory } from '../lib/walletDirectory.js'
import { ArrowUpDown, ArrowUp, ArrowDown } from 'lucide-vue-next'
const props = defineProps({ data: { type: Object, required: true } })
const emit = defineEmits(['open'])
const search = ref('')
const sort = ref('business'), direction = ref('asc')
const columns = [{key:'business',label:'Business'}, {key:'month_end_minor',label:'Available for payout'}, {key:'under_process_minor',label:'Under process'}, {key:'awaiting_payout_minor',label:'Payouts in progress'}]
function setSort(key) { direction.value = sort.value === key ? (direction.value === 'asc' ? 'desc' : 'asc') : (key === 'business' ? 'asc' : 'desc'); sort.value = key }
const rows = computed(() => sortWalletDirectory(walletDirectoryRows(props.data).filter(row => row.business.name.toLowerCase().includes(search.value.trim().toLowerCase())), sort.value, direction.value))
const totals = computed(() => walletCurrencyTotals(rows.value))
const count = computed(() => new Set(rows.value.map(row => row.business.id)).size)
const money = walletMoney
const amount = (row, key) => row.wallet ? money(row.wallet.balances?.[key], row.wallet.currency, row.wallet.minor_factor) : '—'
</script>

<template>
  <section class="wallet-directory" aria-label="All business wallets">
    <header class="directory-heading">
      <div><h2>All business wallets</h2><p>{{count}} businesses · Open a wallet to see transactions and payout history.</p></div>
      <label>Find a business<input v-model="search" type="search" placeholder="Search business name"/></label>
    </header>
    <div v-if="totals.length" class="directory-totals" aria-label="Balances by currency">
      <article v-for="total in totals" :key="total.key">
        <h3>{{total.currency}}</h3>
        <dl>
          <div><dt>Available for payout <InfoTip label="About available funds" :text="payoutHelp.current"/></dt><dd>{{money(total.monthEnd,total.currency,total.factor)}}</dd></div>
          <div><dt>Under process <InfoTip label="About funds under process" :text="payoutHelp.next"/></dt><dd>{{money(total.nextMonth,total.currency,total.factor)}}</dd></div>
          <div><dt>Payouts in progress <InfoTip label="About payouts in progress" :text="payoutHelp.pending"/></dt><dd>{{money(total.inProgress,total.currency,total.factor)}}</dd></div>
        </dl>
      </article>
    </div>
    <p v-if="totals.length" class="directory-note">Totals for the businesses shown.</p>
    <div class="directory-mobile-sort">
      <label>Sort by<select aria-label="Sort business wallets" :value="sort" @change="setSort($event.target.value)"><option v-for="column in columns" :key="column.key" :value="column.key">{{column.label}}</option></select></label>
      <button type="button" class="btn btn-secondary" @click="direction=direction==='asc'?'desc':'asc'" :aria-label="direction==='asc'?'Sort descending':'Sort ascending'"><component :is="direction==='asc'?ArrowUp:ArrowDown" :size="16"/>{{direction==='asc'?'Ascending':'Descending'}}</button>
    </div>
    <div class="directory-table" tabindex="0" role="region" aria-label="Business wallet balances">
      <table>
        <thead><tr><th v-for="column in columns" :key="column.key" :class="{number:column.key!=='business'}" :aria-sort="sort===column.key ? (direction==='asc'?'ascending':'descending') : 'none'"><button class="directory-sort" @click="setSort(column.key)">{{column.label}} <component :is="sort===column.key ? (direction==='asc'?ArrowUp:ArrowDown) : ArrowUpDown" :size="14"/></button></th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="`${row.business.id}:${row.wallet?.id || 'unsettled'}`">
            <td><strong>{{row.business.name}}</strong><small v-if="!row.wallet">No AUD settlements yet</small><small v-if="row.pendingSettlements">{{row.pendingSettlements}} payments settling</small><small v-if="row.pendingFees">{{row.pendingFees}} offline fees awaiting conversion</small></td>
            <td class="number" data-label="Available for payout">{{amount(row,'month_end_minor')}}</td>
            <td class="number" data-label="Under process">{{amount(row,'under_process_minor')}}</td>
            <td class="number" data-label="Payouts in progress">{{amount(row,'awaiting_payout_minor')}}</td>
            <td><button class="btn btn-secondary" :aria-label="`Open wallet for ${row.business.name}${row.wallet?' in '+row.wallet.currency:''}`" @click="emit('open',row)">Open wallet</button></td>
          </tr>
          <tr v-if="!rows.length"><td colspan="5" class="directory-empty">{{search?'No businesses match your search.':'No businesses yet.'}}</td></tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
.wallet-directory{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden}.directory-heading{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:22px}.directory-heading h2{font-size:18px;margin:0}.directory-heading p,.directory-note{font-size:12px;color:var(--text-muted);line-height:1.6}.directory-heading p{margin:7px 0 0}.directory-heading label{display:grid;gap:7px;font-size:12px;color:var(--text-secondary);min-width:220px}.directory-totals{padding:0 22px;display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}.directory-totals article{padding:18px;background:var(--bg);border:1px solid var(--border);border-radius:8px}.directory-totals h3{font-size:12px;margin:0 0 14px;color:var(--primary)}.directory-totals dl{display:grid;gap:12px;margin:0}.directory-totals dl>div{display:flex;align-items:baseline;justify-content:space-between;gap:16px}.directory-totals dt{font-size:12px;color:var(--text-secondary)}.directory-totals dd{margin:0;font-size:17px;font-weight:650;white-space:nowrap;font-variant-numeric:tabular-nums}.directory-note{margin:14px 22px 20px}.directory-table{overflow:auto}.directory-table table{width:100%;border-collapse:collapse;font-size:12px}.directory-table th,.directory-table td{text-align:left;padding:16px 20px;border-top:1px solid var(--border);vertical-align:middle}.directory-table th{font-weight:500;color:var(--text-muted);background:var(--bg);white-space:nowrap}.directory-table strong{font-weight:600}.directory-table small{display:block;margin-top:6px;color:var(--text-muted);font-size:11px;line-height:1.5}.directory-table .number{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.directory-table .btn{white-space:nowrap}.directory-table .directory-debt{color:var(--warning-ink)}.directory-empty{text-align:center!important;padding:32px!important;color:var(--text-muted)}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}@media(max-width:650px){.directory-heading{align-items:stretch;flex-direction:column}.directory-totals{grid-template-columns:1fr}.directory-heading label{min-width:0}.directory-table table{min-width:800px}}
.directory-totals dt :deep(.infotip){width:26px;height:26px}
.directory-sort{display:inline-flex;align-items:center;gap:7px;background:none;border:0;padding:6px 0;color:inherit;font:inherit;cursor:pointer}.directory-sort:focus-visible{outline:2px solid var(--primary);outline-offset:4px}th[aria-sort=ascending],th[aria-sort=descending]{color:var(--primary)}
.directory-table{position:relative}.directory-mobile-sort{display:none}
@media(max-width:650px){
 .directory-heading{padding:18px 16px}.directory-totals{padding-inline:16px}.directory-totals article{padding:14px}
 .directory-totals dl>div{gap:12px;flex-wrap:wrap}.directory-totals dd{margin-inline-start:auto}
 .directory-mobile-sort{display:flex;align-items:flex-end;gap:10px;padding:0 16px 16px}
 .directory-mobile-sort label{display:grid;gap:6px;font-size:12px;flex:1;min-width:0;color:var(--text-secondary)}
 .directory-mobile-sort select{width:100%;min-width:0;font-size:16px}
 .directory-mobile-sort .btn{padding-inline:10px;min-height:44px;font-size:12px}
 .directory-table table,.directory-table tbody{display:block;min-width:0;width:100%}
 .directory-table thead{display:none}
 .directory-table tbody tr{display:grid;gap:12px;padding:18px 16px;border-top:1px solid var(--border)}
 .directory-table tbody td{display:block;padding:0!important;border:0;min-width:0}
 .directory-table tbody td:first-child{font-size:14px;overflow-wrap:anywhere}
 .directory-table tbody td[data-label]{display:flex;justify-content:space-between;gap:14px;font-size:13px}
 .directory-table td[data-label]::before{content:attr(data-label);text-align:start;white-space:normal;color:var(--text-muted);font-weight:400}
 .directory-table .btn{width:100%;min-height:44px;margin-top:2px}
}
</style>
