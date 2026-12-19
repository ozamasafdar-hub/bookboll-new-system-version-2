<script setup>
import {computed,onMounted,onUnmounted,ref,watch} from 'vue'
import {useRoute} from 'vue-router'
import {Building2,MapPin,ClipboardCheck,GraduationCap,Landmark,TriangleAlert,RefreshCw,ChevronDown,ArrowUpRight,CheckCircle2} from 'lucide-vue-next'
import {local, tr} from '../lib/noticeLanguage.js'
import {appLang} from '../lib/autoTranslate.js'
import {apiFetch} from '../lib/api.js'

const props=defineProps({compact:Boolean,counts:Object})
defineEmits(['close'])
const route=useRoute()
const categories={
  transfer:['Transfers to review',TriangleAlert],payout:['Payout requests',Landmark],
  business:['Business applications',Building2],venue:['Venues awaiting approval',MapPin],
  listing:['Listings awaiting approval',ClipboardCheck],program:['Programs awaiting approval',GraduationCap]
}
const data=ref(null), loading=ref(false), failed=ref(false)
const counts=computed(()=>props.compact?props.counts:data.value?.counts||{})
const total=computed(()=>Object.values(counts.value).reduce((n,v)=>n+v,0))
const groups=computed(()=>Object.keys(categories).filter(k=>counts.value[k]).map(key=>{
  const items=data.value?.items.filter(row=>row.type===key)||[]
  return {key,label:local(categories[key][0]),icon:categories[key][1],count:counts.value[key],items,
    late:items.filter(row=>row.overdue).length}
}))
const selected=ref(''),limit=ref(10)
function expand(key){selected.value=key;limit.value=10}
function choose(){expand(groups.value.find(g=>g.key===route.query.queue)?.key||groups.value[0]?.key||'')}
watch(()=>route.query.queue,choose)
function age(ts){
  if(!ts)return ''
  const seconds=Math.max(0,(Date.now()-Date.parse(ts))/1000)
  const unit=seconds<3600?'minute':seconds<86400?'hour':'day'
  if(seconds<60)return tr('Just now','الآن')
  return new Intl.RelativeTimeFormat(appLang.value==='ar'?'ar':'en',{style:'short'}).format(-Math.floor(seconds/({minute:60,hour:3600,day:86400})[unit]),unit)
}
async function refresh(){
  if(loading.value||document.hidden)return
  loading.value=true
  try{
    const res=await apiFetch('/admin/notifications/actions')
    if(!res.success)throw Error()
    const first=!data.value||!total.value
    data.value=res.data
    if(first || (selected.value&&!counts.value[selected.value]))choose()
    failed.value=false
    window.dispatchEvent(new CustomEvent('bb-review-counts',{detail:res.data.counts}))
  }catch{data.value=null;failed.value=true}
  finally{loading.value=false}
}
let timer
onMounted(()=>{
  if(props.compact)return
  refresh()
  timer=setInterval(refresh,30000)
  document.addEventListener('visibilitychange',refresh)
})
onUnmounted(()=>{clearInterval(timer);document.removeEventListener('visibilitychange',refresh)})
</script>
<template>
  <router-link v-if="compact" class="action-shortcut" to="/notifications?tab=operations" @click="$emit('close')">
    <ClipboardCheck :size="18"/><strong>{{local('Needs attention')}}</strong><b>{{total}}</b><ArrowUpRight :size="16"/>
  </router-link>
  <section v-else class="action-queue" :aria-label="local('Needs attention')">
    <div class="queue-head">
      <h2>{{local('Needs attention')}} <b v-if="data">{{total}}</b></h2>
      <button type="button" :disabled="loading" @click="refresh"><RefreshCw :size="15"/>{{local('Refresh')}}</button>
    </div>
    <div v-if="failed" role="alert" class="state">{{tr('Could not load requests. Try refreshing.','تعذر تحميل الطلبات. حاول التحديث.')}}</div>
    <div v-else-if="!data" class="state">{{tr('Loading requests…','جارٍ تحميل الطلبات…')}}</div>
    <div v-else-if="!total" class="state"><CheckCircle2 :size="18"/>{{tr('No outstanding reviews','لا توجد مراجعات معلّقة')}}</div>
    <div v-for="g in groups" :key="g.key" class="queue-group">
      <button class="queue-toggle" type="button" :aria-expanded="selected===g.key" @click="expand(selected===g.key?'':g.key)">
        <component :is="g.icon" :size="19" class="symbol"/>
        <span>{{g.label}} <small v-if="g.late">{{g.late===g.count?tr('Over 48 hours','منذ أكثر من ٤٨ ساعة'):g.late+' '+tr('over 48 hours','منذ أكثر من ٤٨ ساعة')}}</small></span>
        <strong>{{g.count}}</strong><ChevronDown class="caret" :size="16"/>
      </button>
      <template v-if="selected===g.key">
        <router-link class="request" v-for="item in g.items.slice(0,limit)" :key="item.id" :to="item.to">
          <span><strong>{{item.name||item.business}}</strong>
            <small><template v-if="item.name && item.name!==item.business">{{item.business}} · </template><time :datetime="item.since">{{age(item.since)}}</time></small>
          </span>
          <b>{{tr('Review','مراجعة')}}<ArrowUpRight :size="15"/></b>
        </router-link>
        <button type="button" class="more" v-if="limit<g.count" @click="limit+=10">{{tr('Show more','عرض المزيد')}}</button>
      </template>
    </div>
  </section>
</template>
<style scoped>
.action-queue,.action-shortcut{font-size:14px;background:var(--surface);color:var(--text)}
.action-queue{border-radius:14px;border:1px solid var(--border);margin-bottom:22px;overflow:hidden}
.action-shortcut,.queue-head,.queue-head h2,.action-queue button,.request,.request b,.state{display:flex;align-items:center;gap:10px}
.action-shortcut,.queue-toggle,.request,.state{padding:14px 18px;border-top:1px solid var(--border)}
.action-shortcut,.queue-head h2 b,.request b,.action-queue button,.symbol{color:var(--primary-ink)}
.action-shortcut strong,.queue-toggle span,.request span{flex:1;min-width:0;overflow-wrap:anywhere}
.action-shortcut,.queue-head h2 b,.queue-toggle[aria-expanded=true]{background:color-mix(in srgb,var(--primary) 7%,var(--surface))}
.queue-head{justify-content:space-between;padding:10px 18px;flex-wrap:wrap}
.queue-head h2{font-size:17px;margin:0}
.queue-head h2 b,.action-shortcut b{border-radius:7px;padding:3px 8px;font-size:14px}
.action-queue button,.request b{font-weight:600;font-size:13px;min-height:40px}
.action-queue .queue-toggle{width:100%;text-align:start;font-size:14px;color:var(--text);min-height:54px;border-top:1px solid var(--border)}
.queue-toggle[aria-expanded=true] .caret{transform:rotate(180deg)}
.queue-toggle small,.request small{display:block;font-size:12px;font-weight:500;margin-top:4px;line-height:1.5}
.queue-toggle small{color:var(--warning-ink)}
.request{color:var(--text);padding-block:10px;padding-inline-start:47px}
.state,.request small{color:var(--text-muted)}
.request:hover,.queue-toggle:hover{background:color-mix(in srgb,var(--primary) 5%,var(--surface))}
.request b{gap:4px}
.more{margin:auto}
.action-queue :focus-visible,.action-shortcut:focus-visible{outline:2px solid var(--primary);outline-offset:-3px}
@media(max-width:540px){.request,.queue-toggle,.queue-head{padding-inline:12px}.request{font-size:13px}.queue-head h2{font-size:15px}}
</style>
