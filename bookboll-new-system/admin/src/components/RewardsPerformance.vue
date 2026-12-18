<script setup>
import {onMounted,ref} from 'vue'
import {Download, ChartNoAxesCombined} from 'lucide-vue-next'
import {apiFetch,API_BASE,getAdminToken} from '../lib/api.js'
const props=defineProps({currency:String,factor:Number,access:Object})
const m=ref(null),error=ref(''),busy=ref(false)
const money=n=>props.currency+' '+(n/props.factor).toFixed(Math.log10(props.factor))
async function download(){
  busy.value=true
  error.value=''
  try {
    const r=await fetch(API_BASE+'/admin/provider-rewards/export?currency='+encodeURIComponent(props.currency),
      {headers:{from:'admin-web',Authorization:'Bearer '+getAdminToken(),Accept:'text/csv'}})
    if(!r.ok || !r.headers.get('content-type')?.includes('text/csv')) throw Error()
    const a=document.createElement('a')
    a.href=URL.createObjectURL(await r.blob())
    a.download='rewards-'+props.currency+'.csv'
    a.click()
    setTimeout(()=>URL.revokeObjectURL(a.href),5000)
  } catch { error.value='Unable to export points. Check your export permission.' }
  finally { busy.value=false }
}
onMounted(async()=>{
  const r=await apiFetch('/admin/provider-rewards/analytics',{query:{currency:props.currency}})
  if(r.success)m.value=r.data
  else error.value='Could not load rewards performance.'
})
</script>
<template>
  <p v-if="error" role="alert">{{ error }}</p>
  <section v-if="m">
    <header><h2><ChartNoAxesCombined :size="19"/> Rewards performance</h2>
      <button class="btn" v-if="access.export" :disabled="busy" @click="download"><Download :size="16"/> Export CSV</button>
    </header>
    <p v-if="access.scoped">Assigned services only. Full balances are hidden.</p>
    <dl>
      <div><dt>Customers</dt><dd>{{ m.customers }}</dd></div>
      <div><dt>Active repeat buyers</dt><dd>{{ m.returning }} · {{ Math.round(100*m.returning/(m.customers||1)) }}%</dd></div>
      <div><dt>Sales after rewards</dt><dd>{{ money(m.sales_minor) }}</dd></div>
      <div><dt>Customer savings</dt><dd>{{ money(m.discount_minor) }}</dd></div>
    </dl>
    <details><summary>Points and monthly sales</summary>
      <p>Active repeat buyers have at least two purchases and one in the last 90 days. Sales exclude refunded amounts.</p>
      <dl>
        <div v-for="[key,label] in [['earned','Net earned'],['redeemed','Redeemed'],['restored','Restored'],['reversed','Earnings reversed'],['outstanding','Available'],['expiring','Expire in 30 days'],['adjustments','Corrections']]" :key="key" v-show="m[key]!=null"><dt>{{ label }}</dt><dd>{{ m[key] }}</dd></div>
        <div><dt>Discounted sales</dt><dd>{{ m.discounted_sales }} / {{ m.sales }}</dd></div>
        <div><dt>Average purchase</dt><dd>{{ money(m.sales_minor/(m.sales||1)) }}</dd></div>
      </dl>
      <p v-for="row in m.months" :key="row.month"><strong>{{ row.month }}</strong> · {{ row.sales }} sales · {{ money(row.sales_minor) }} net · {{ money(row.discount_minor) }} saved</p>
    </details>
  </section>
</template>
<style scoped>
section{border-bottom:1px solid var(--border);margin-bottom:22px;padding-bottom:18px}
header,h2{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
header{justify-content:space-between}
h2{font-size:18px;margin:0}
dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(145px,100%),1fr));gap:16px}
dt,p{font-size:13px;color:var(--muted)}
dd{font-size:18px;font-weight:700;margin:4px 0}
summary{color:var(--primary-ink);cursor:pointer;font-weight:600}
</style>
