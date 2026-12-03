<script setup>
import { computed, ref } from 'vue'
import InfoTip from './InfoTip.vue'
import { payoutHelp, walletDirectoryRows, walletCurrencyTotals } from '../lib/walletDirectory.js'
const props = defineProps({ data: { type: Object, required: true } })
const emit = defineEmits(['open'])
const search = ref('')
const rows = computed(() => walletDirectoryRows(props.data).filter(row => row.business.name.toLowerCase().includes(search.value.trim().toLowerCase())))
const totals = computed(() => walletCurrencyTotals(rows.value))
const count = computed(() => new Set(rows.value.map(row => row.business.id)).size)
const money = (amount, currency, factor = 100) => new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(Number(amount || 0) / factor)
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
          <div><dt>Estimated this month <InfoTip label="About this month’s estimate" :text="payoutHelp.current"/></dt><dd>{{money(total.monthEnd,total.currency,total.factor)}}</dd></div>
          <div><dt>Available for next month <InfoTip label="About next month’s funds" :text="payoutHelp.next"/></dt><dd>{{money(total.nextMonth,total.currency,total.factor)}}</dd></div>
          <div><dt>Payouts in progress <InfoTip label="About payouts in progress" :text="payoutHelp.pending"/></dt><dd>{{money(total.inProgress,total.currency,total.factor)}}</dd></div>
        </dl>
      </article>
    </div>
    <p v-if="totals.length" class="directory-note">Totals for the businesses shown. Each currency uses its own total. Pending settlements and unconverted fees are excluded.</p>
    <div class="directory-table" tabindex="0" role="region" aria-label="Business wallet balances">
      <table>
        <thead><tr><th>Business</th><th>Currency</th><th class="number">Estimated month-end</th><th class="number">Available next month</th><th class="number">Payouts in progress</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="`${row.business.id}:${row.wallet?.id || 'unsettled'}`">
            <td><strong>{{row.business.name}}</strong><small v-if="!row.wallet">No settled funds yet</small><small v-if="row.pendingSettlements">{{row.pendingSettlements}} payments settling</small><small v-if="row.pendingFees">{{row.pendingFees}} offline fees awaiting conversion</small><small v-if="row.wallet?.balances?.available_minor<0" class="directory-debt">{{money(-row.wallet.balances.available_minor,row.wallet.currency,row.wallet.minor_factor)}} balance owed</small></td>
            <td>{{row.wallet?.currency || 'Not assigned'}}</td>
            <td class="number">{{amount(row,'month_end_minor')}}</td>
            <td class="number">{{amount(row,'next_month_minor')}}</td>
            <td class="number">{{amount(row,'awaiting_payout_minor')}}</td>
            <td><button class="btn btn-secondary" :aria-label="`Open wallet for ${row.business.name}${row.wallet?' in '+row.wallet.currency:''}`" @click="emit('open',row)">Open wallet</button></td>
          </tr>
          <tr v-if="!rows.length"><td colspan="6" class="directory-empty">{{search?'No businesses match your search.':'No businesses yet.'}}</td></tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
.wallet-directory{background:var(--surface);border:1px solid var(--border);border-radius:12px;overflow:hidden}.directory-heading{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:22px}.directory-heading h2{font-size:18px;margin:0}.directory-heading p,.directory-note{font-size:12px;color:var(--text-muted);line-height:1.6}.directory-heading p{margin:7px 0 0}.directory-heading label{display:grid;gap:7px;font-size:12px;color:var(--text-secondary);min-width:220px}.directory-totals{padding:0 22px;display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}.directory-totals article{padding:18px;background:var(--bg);border:1px solid var(--border);border-radius:8px}.directory-totals h3{font-size:12px;margin:0 0 14px;color:var(--primary)}.directory-totals dl{display:grid;gap:12px;margin:0}.directory-totals dl>div{display:flex;align-items:baseline;justify-content:space-between;gap:16px}.directory-totals dt{font-size:12px;color:var(--text-secondary)}.directory-totals dd{margin:0;font-size:17px;font-weight:650;white-space:nowrap;font-variant-numeric:tabular-nums}.directory-note{margin:14px 22px 20px}.directory-table{overflow:auto}.directory-table table{width:100%;border-collapse:collapse;font-size:12px}.directory-table th,.directory-table td{text-align:left;padding:16px 20px;border-top:1px solid var(--border);vertical-align:middle}.directory-table th{font-weight:500;color:var(--text-muted);background:var(--bg);white-space:nowrap}.directory-table strong{font-weight:600}.directory-table small{display:block;margin-top:6px;color:var(--text-muted);font-size:11px;line-height:1.5}.directory-table .number{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.directory-table .btn{white-space:nowrap}.directory-table .directory-debt{color:var(--warning-ink)}.directory-empty{text-align:center!important;padding:32px!important;color:var(--text-muted)}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}@media(max-width:650px){.directory-heading{align-items:stretch;flex-direction:column}.directory-totals{grid-template-columns:1fr}.directory-heading label{min-width:0}.directory-table table{min-width:800px}}
.directory-totals dt :deep(.infotip){width:26px;height:26px}
</style>
