<script setup>
import {ref,onMounted} from 'vue'
import {BarChart3,CalendarDays,Users,Ticket,RefreshCw} from 'lucide-vue-next'
import {apiFetch} from '../lib/api.js'
const data=ref(null),error=ref(''),loading=ref(false),from=ref(''),to=ref('')
async function load(){loading.value=true;error.value='';try{const params=new URLSearchParams();if(from.value)params.set('from',from.value);if(to.value)params.set('to',to.value);const r=await apiFetch('/admin/data-room/analytics?'+params);if(!r.success)throw new Error(r.message||'Could not load analytics');data.value=r.data}catch(e){error.value=e.message}finally{loading.value=false}}
onMounted(load)
</script>
<template>
 <main class="page"><header class="page-header"><div><h1 class="page-title"><BarChart3 :size="24"/> Analytics</h1><p class="page-subtitle">Aggregate activity within your assigned scope.</p></div></header>
 <form class="card data-filters" @submit.prevent="load"><label>Record date from<input v-model="from" type="date" /></label><label>To<input v-model="to" type="date" :min="from" /></label><button class="btn btn-primary" :disabled="loading"><RefreshCw :size="16"/> {{loading?'Loading…':'Apply'}}</button></form>
 <p v-if="error" role="alert">{{error}}</p>
 <template v-if="data"><div class="data-metrics"><article v-for="m in [{key:'bookings',label:'Bookings',icon:CalendarDays},{key:'memberships',label:'Memberships',icon:Users},{key:'events',label:'Events',icon:Ticket}]" :key="m.key" class="card"><component :is="m.icon" :size="22"/><span>{{m.label}}</span><strong>{{Number(data[m.key]).toLocaleString()}}</strong></article></div>
 <section class="card data-results"><h2>Booking status</h2><dl><template v-for="s in data.booking_statuses" :key="s.status"><dt>{{s.status||'Unspecified'}}</dt><dd>{{Number(s.count).toLocaleString()}}</dd></template></dl><p v-if="!data.booking_statuses.length">No activity in this period.</p></section>
 <section class="card data-results"><h2>Paid payment records</h2><dl><template v-for="s in data.payment_records_by_currency" :key="s.currency"><dt>{{s.currency}}</dt><dd>{{Number(s.count).toLocaleString()}}</dd></template></dl><p v-if="!data.payment_records_by_currency.length">No paid payment records in this period.</p></section></template>
 </main>
</template>
<style scoped>
.page-title{display:flex;align-items:center;gap:10px}.data-filters{padding:20px;display:flex;align-items:end;gap:14px;flex-wrap:wrap}.data-filters label{display:grid;gap:8px;font-size:13px}.data-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:20px 0}.data-metrics article{padding:22px;display:grid;gap:12px}.data-metrics strong{font-size:30px}.data-results{padding:22px;margin:16px 0}.data-results h2{font-size:16px}.data-results dl{display:grid;grid-template-columns:1fr auto;gap:12px}.data-results dd{margin:0}@media(max-width:600px){.data-metrics{grid-template-columns:1fr}.data-filters label{width:100%}.data-filters button{width:100%}}
</style>
