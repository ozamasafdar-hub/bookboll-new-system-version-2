<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Download, X, Search, CalendarDays, CreditCard, MapPin, Users, Wallet, Tag, Ticket, ChevronDown, RotateCcw, Table2, LoaderCircle, LockKeyhole } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import { tr } from '../lib/noticeLanguage.js'
import { pushToast } from '../lib/toast.js'
import * as api from '../lib/api.js'
import { downloadReport, matchingGroups, reportFields } from '../lib/reportExport.js'

const props = defineProps({ path: String, layouts:Object, title: String, filters: Object, rows: {type:Array, default:()=>[]} })
const emit = defineEmits(['close'])
const primary = Object.keys(props.layouts || {})[0]
const layout = ref(primary)
const endpoint = computed(()=>props.path+(layout.value ? '/'+layout.value : ''))
const scope = ref('filtered'), ids = ref([]), format = ref('csv'), search = ref('')
const options = ref(null), fields = ref([]), busy = ref(false), loading = ref(false)
const error = ref(''), ready = ref(0), expanded = ref(['Booking'])
const icons = {Membership:Users,Billing:Wallet,Collections:CreditCard,'Dates and attendance':CalendarDays,
  'Related records':Ticket,Amounts:Wallet,Refunds:RotateCcw,Allocation:Table2,Booking:Ticket,'Date and time':CalendarDays,'Location and extras':MapPin,Customer:Users,
  'Price and discounts':Tag,Payment:CreditCard,Wallets:Wallet}
const ar = {
  'Export members':'تصدير الأعضاء','Export payments':'تصدير المدفوعات','Export fees':'تصدير الرسوم',
  'One row per member':'صف لكل عضوية','One row per collection':'صف لكل عملية تحصيل','One row per payment':'صف لكل دفعة',
  'One row per allocation':'صف لكل حصة','One row per refund':'صف لكل استرداد',
  Membership:'العضوية','Member ID':'رقم العضو','Membership ID':'رقم العضوية',Plan:'الخطة','Plan ID':'رقم الخطة',
  'Member status':'حالة العضو','Member name':'اسم العضو',Collections:'التحصيل','Receipt reference':'مرجع الإيصال',
  'Payment reference':'مرجع الدفع','Period start':'بداية الفترة','Charge ID':'رقم الاستحقاق','Payment date':'تاريخ الدفع',
  'Collection method':'طريقة التحصيل','Amount collected':'المبلغ المحصّل','Amount reversed':'المبلغ المعكوس','Payment created (UTC)':'إنشاء الدفعة (UTC)',
  'Dates and attendance':'التواريخ والحضور','Start date':'تاريخ البدء','Expiry date':'تاريخ الانتهاء',Paused:'متوقف مؤقتاً',
  'Billing interval':'دورة الفوترة','Automatic renewal':'التجديد التلقائي','Session allowance':'عدد الجلسات','Sessions used':'الجلسات المستخدمة',
  'Sessions remaining':'الجلسات المتبقية','Created by (user ID)':'رقم مستخدم المنشئ','Enrolled (UTC)':'وقت التسجيل (UTC)',
  Billing:'الفوترة','Agreed fee':'السعر المتفق عليه','Amount paid':'المبلغ المدفوع','Outstanding balance':'الرصيد المستحق',
  'Next due date':'الاستحقاق التالي','Recorded discount':'الخصم المسجل','Collection methods':'طرق التحصيل','Receipt references':'مراجع الإيصالات',
  'Checkout reference':'مرجع الطلب','Record created (UTC)':'إنشاء السجل (UTC)','Sales channel':'قناة البيع','Created by':'أنشأها',
  'Payment for':'غرض الدفعة','Collection type':'نوع التحصيل',Seller:'البائع','Gateway charge ID':'رقم عملية الدفع','Payment intent ID':'معرّف نية الدفع',
  Refunds:'الاستردادات','Refund ID':'رقم الاسترداد','Refund route':'طريقة الاسترداد','Refund portion':'جزء الاسترداد','Refund recorded (UTC)':'تسجيل الاسترداد (UTC)',
  Allocation:'توزيع الدفعة','Allocation ID':'رقم الحصة','Allocation record':'سجل الحصة','Allocation type':'نوع الحصة',Recipient:'المستلم',
  'Fee rate (%)':'نسبة الرسوم (%)','Fee rule':'قاعدة الرسوم','Allocation amount':'قيمة الحصة',Amounts:'المبالغ','Payment amount':'مبلغ الدفعة',
  'Collected after refunds':'المحصل بعد الاستردادات','Card payment':'الدفع بالبطاقة','Bookboll credit used':'رصيد بوكبول المستخدم',
  'Provider share':'حصة مقدم الخدمة','Provider pending':'المعلق لمقدم الخدمة','Bookboll fees':'رسوم بوكبول','Gateway cost':'تكلفة بوابة الدفع',
  'Gateway fee payer':'دافع رسوم البوابة','Exchange adjustment (settlement currency)':'فرق الصرف بعملة التسوية','Refund fee (settlement currency)':'رسوم الاسترداد بعملة التسوية','Settlement currency':'عملة التسوية',
  'Bookboll net earnings':'صافي أرباح بوكبول','Returned to card':'المعاد للبطاقة','Remaining refund credit':'رصيد الاسترداد المتبقي',
  'Awaiting customer choice':'بانتظار قرار العميل','Total refunded':'إجمالي المسترد','Refund origin':'مصدر الاسترداد',
  'Discounted sale reference':'مرجع البيع المخفض','Original price per sale':'السعر الأصلي لكل عملية','Promotion per sale':'الخصم لكل عملية',
  'Loyalty discount per sale':'خصم الولاء لكل عملية','Discounted total per sale':'الإجمالي بعد الخصم لكل عملية','Excluding tax':'قبل الضريبة',
  'Provider tax collected':'ضريبة مقدم الخدمة المحصلة','Provider tax refunded':'ضريبة مقدم الخدمة المستردة','Net provider tax':'صافي ضريبة مقدم الخدمة',
  'Related records':'السجلات المرتبطة','Booking references':'مراجع الحجوزات','Booking IDs':'أرقام الحجوزات','Subscription ID':'رقم الاشتراك',
  'Event IDs':'أرقام الفعاليات','Service date and time':'تاريخ ووقت الخدمة',
  'Export bookings':'تصدير الحجوزات', Booking:'الحجز', 'Date and time':'التاريخ والوقت','Location and extras':'الموقع والإضافات',
  Customer:'العميل','Price and discounts':'السعر والخصومات',Payment:'الدفع',Wallets:'المحافظ',
  'Booking reference':'مرجع الحجز','Booking ID':'رقم الحجز','Booking status':'حالة الحجز','Booking type':'نوع الحجز','Record purpose':'غرض السجل','Booked by':'أنشأ الحجز',
  'Creation channel':'قناة الإنشاء',Players:'اللاعبون','Booking date':'تاريخ الحجز','Start time':'وقت البدء','End time':'وقت الانتهاء',
  'Time zone':'المنطقة الزمنية','Creation date':'تاريخ الإنشاء','Creation time':'وقت الإنشاء',Business:'النشاط التجاري','Business ID':'رقم النشاط التجاري',
  Venue:'المكان','Venue ID':'رقم المكان',Listing:'العرض','Listing ID':'رقم العرض',Resources:'الموارد','Add-ons':'الإضافات',
  'Customer name':'اسم العميل','Customer ID':'رقم العميل',Email:'البريد الإلكتروني',Phone:'الهاتف',Subtotal:'المجموع الفرعي',
  'Add-ons total':'مجموع الإضافات','Discount type':'نوع الخصم','Discount amount':'مبلغ الخصم','Promo code':'رمز الخصم',
  'Loyalty discount':'خصم الولاء',Tax:'الضريبة','Booking total':'إجمالي الحجز',Currency:'العملة','Payment status':'حالة الدفع',
  'Payment method':'طريقة الدفع','Total paid':'إجمالي المدفوع','Refund amount':'مبلغ الاسترداد','Payment IDs':'أرقام المدفوعات',
  'Payment references':'مراجع المدفوعات','Payer account IDs':'أرقام حسابات الدافعين','Provider wallet IDs':'أرقام محافظ مقدم الخدمة',
  'Provider wallet entry IDs':'أرقام قيود محافظ مقدم الخدمة','Bookboll balance IDs':'أرقام أرصدة بوكبول','Bookboll balance entry IDs':'أرقام قيود رصيد بوكبول','Bookboll transaction references':'مراجع معاملات بوكبول'
}
const label = value => tr(value,ar[value] || value)
const groups = computed(()=>matchingGroups(options.value?.groups || {},search.value,label))
const labels = computed(()=>Object.assign({},...Object.values(options.value?.groups || {})))
const columns = computed(()=>Object.keys(labels.value).filter(key=>fields.value.includes(key)))
const chips = computed(()=>Object.entries(props.filters).filter(([k,v])=>
  v!==undefined && v!==null && v!=='' && !['report_version','presentation','sort','sort_dir'].includes(k) && !(k==='scope' && v==='all') && !(k==='date_basis' && v==='booking') && !(k==='record_view' && v==='latest')
).map(([k,v])=>[k.replaceAll('_',' '),String(v).replaceAll('_',' ').replaceAll(',',', ')]))
const count = computed(()=>scope.value==='selected' ? ids.value.length : options.value?.count || 0)
const preference = computed(()=>'bb.report.'+options.value.identity)
const controller = new AbortController()
onBeforeUnmount(()=>controller.abort())
function close(){ emit('close') }
function restore(){ fields.value = [...options.value.defaults]; search.value='' }
function toggle(name){
  expanded.value = expanded.value.includes(name) ? expanded.value.filter(v=>v!==name) : [...expanded.value,name]
}
function setGroup(group,enabled){
  const keys = group.fields.map(([key])=>key)
  fields.value = enabled ? [...new Set([...fields.value,...keys])] : fields.value.filter(key=>!keys.includes(key))
}
function payload(mode) {
  return {scope:mode,filters:mode==='all'?{}:props.filters,ids:mode==='selected'?ids.value:[]}
}
let version=0
async function load() {
  const request = ++version
  error.value=''; loading.value=true
  // Page selection is always a subset of the current filters. The server verifies every ID on prepare.
  const mode = scope.value==='selected' ? 'filtered' : scope.value
  const result = await api.apiFetch(endpoint.value+'/options',{method:'POST',body:payload(mode),signal:controller.signal})
  if (request!==version) return
  loading.value=false
  if (!result.success) { error.value=result.message || tr('Could not load fields.','تعذر تحميل الحقول.'); options.value=null; return }
  const first = !options.value
  options.value=result.data
  if (first) {
    expanded.value=Object.keys(result.data.groups).slice(0,1)
    let stored
    try { stored=localStorage.getItem(preference.value) } catch {}
    fields.value=reportFields(result.data.groups,result.data.defaults,stored)
  } else fields.value=columns.value
}
watch(layout,()=>{
  options.value=null; fields.value=[]; ids.value=[]; search.value=''
  if (scope.value==='selected') scope.value='filtered'
})
watch([layout,scope],load,{immediate:true})
async function save(){
  if (busy.value || !count.value || !columns.value.length) return
  busy.value=true; ready.value=0; error.value=''
  try {
    await downloadReport(api,endpoint.value,{...payload(scope.value),expected:count.value,columns:columns.value,format:format.value},
      controller.signal,n=>{ ready.value=n })
    if (controller.signal.aborted) return
    try { localStorage.setItem(preference.value,JSON.stringify(columns.value)) } catch {}
    pushToast(tr('Download started','بدأ التنزيل'),'success')
    close()
  } catch(e) { if (!controller.signal.aborted) error.value=e.message }
  finally { busy.value=false }
}
</script>

<template>
  <Teleport to="body">
    <div class="report-shade" @click.self="close">
      <section class="report-drawer" v-dialog-focus="close" role="dialog" aria-modal="true" :aria-busy="busy">
        <header><span class="symbol"><Download :size="20"/></span><h2>{{ label(title) }}</h2>
          <button type="button" class="close" @click="close" :aria-label="tr('Close','إغلاق')"><X :size="19"/></button>
        </header>
        <div class="body" :inert="busy">
          <label class="layout" v-if="layouts && Object.keys(layouts).length>1">{{ tr('Report layout','تخطيط التقرير') }}
            <select v-model="layout"><option v-for="(name,key) in layouts" :key="key" :value="key">{{ label(name) }}</option></select>
          </label>
          <div class="scope">
            <label>{{ tr('Records','السجلات') }}
              <select v-model="scope">
                <option value="filtered">{{ tr('Current filters','عوامل التصفية الحالية') }}</option>
                <option value="all">{{ tr('All accessible records','كل السجلات المتاحة') }}</option>
                <option v-if="rows.length && layout===primary" value="selected">{{ tr('Selected rows','صفوف محددة') }}</option>
              </select>
            </label>
            <label>{{ tr('File type','نوع الملف') }}
              <select v-model="format"><option value="csv">CSV</option><option value="xlsx">Excel (.xlsx)</option></select>
            </label>
          </div>
          <div v-if="scope==='selected'" class="pick">
            <div class="line"><b>{{ tr('This page','هذه الصفحة') }}</b>
              <button @click="ids=rows.map(row=>row.id)">{{ tr('Select page','تحديد الصفحة') }}</button>
              <button @click="ids=[]">{{ tr('Clear','مسح') }}</button>
            </div>
            <div class="pick-list"><label v-for="row in rows" :key="row.id">
              <input type="checkbox" v-model="ids" :value="row.id"><span>{{ row.label }}</span><small>{{ row.detail }}</small>
            </label></div>
          </div>
          <div v-else-if="scope==='filtered' && chips.length" class="chips">
            <span v-for="[key,value] in chips" :key="key">{{ key }} · {{ value }}</span>
          </div>
          <p class="matches" aria-live="polite"><Table2 :size="15"/>
            {{ loading ? tr('Counting records…','جارٍ عدّ السجلات…') : count.toLocaleString()+' '+(scope==='selected'?tr('selected','محدد'):tr(count===1?'record across all pages':'records across all pages','سجل في جميع الصفحات')) }}
          </p>
          <template v-if="options">
            <details v-if="scope!=='selected' && !loading && Object.keys(options.totals || {}).length" class="sample">
              <summary><Wallet :size="15"/>{{ tr('Amounts by currency','المبالغ حسب العملة') }}<ChevronDown :size="15"/></summary>
              <dl><div v-for="(total,currency) in options.totals" :key="currency"><dt>{{ currency }}</dt><dd>{{ total.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:3}) }}</dd></div></dl>
            </details>
            <div class="line"><h3>{{ tr('Fields','الحقول') }} <small>{{ columns.length }} / {{ Object.keys(labels).length }}</small></h3>
              <button @click="restore"><RotateCcw :size="13"/>{{ tr('Restore defaults','استعادة الافتراضي') }}</button>
              <button @click="fields=[]">{{ tr('Clear','مسح') }}</button>
            </div>
            <label class="search"><Search :size="17"/><input v-model="search" type="search" :placeholder="tr('Find a field','البحث عن حقل')" :aria-label="tr('Find a field','البحث عن حقل')"></label>
            <div class="groups">
              <article v-for="group in groups" :key="group.name">
                <button class="group" @click="toggle(group.name)" :aria-expanded="!!search.trim() || expanded.includes(group.name)">
                  <component :is="icons[group.name] || Table2" :size="17"/>{{ label(group.name) }}
                  <small>{{ group.fields.filter(([key])=>fields.includes(key)).length }} / {{ group.fields.length }}</small>
                  <ChevronDown v-if="!search.trim()" :size="16" class="chevron"/>
                </button>
                <div v-if="search.trim() || expanded.includes(group.name)" class="fields">
                  <label v-for="[key,name] in group.fields" :key="key"><input v-model="fields" type="checkbox" :value="key">{{ label(name) }}</label>
                  <div class="line">
                    <button @click="setGroup(group,true)">{{ search.trim()?tr('Select matches','تحديد النتائج'):tr('Select group','تحديد المجموعة') }}</button>
                    <button @click="setGroup(group,false)">{{ tr('Clear','مسح') }}</button>
                  </div>
                </div>
              </article>
              <p v-if="!groups.length">{{ tr('No fields match your search.','لا توجد نتائج.') }}</p>
            </div>
            <details v-if="columns.length && count && scope!=='selected'" class="sample">
              <summary><LockKeyhole :size="14"/>{{ tr('Masked preview','معاينة مخفية البيانات') }}<ChevronDown :size="15"/></summary>
              <dl><div v-for="key in columns" :key="key"><dt>{{ label(labels[key]) }}</dt><dd>{{ options.preview[key] }}</dd></div></dl>
            </details>
          </template>
        </div>
        <footer>
          <div v-if="error" role="alert">{{ error }} <button @click="load">{{ tr('Refresh','تحديث') }}</button></div>
          <div class="line"><span aria-live="polite">{{ busy ? tr('Preparing…','جارٍ التحضير…')+' '+ready.toLocaleString()+' / '+count.toLocaleString() :
            columns.length ? count.toLocaleString()+' '+tr(count===1?'row':'rows','صفوف')+' · '+columns.length+' '+tr(columns.length===1?'field':'fields','حقول') : tr('Select a field','حدد حقلاً') }}</span>
            <button class="save" :disabled="!options || busy || loading || !columns.length || !count" @click="save">
              <LoaderCircle v-if="busy" :size="17"/><Download v-else :size="17"/>{{ tr('Download','تنزيل') }} {{ format.toUpperCase() }}
            </button>
          </div>
        </footer>
      </section>
    </div>
  </Teleport>
</template>
<style scoped>
.report-shade{position:fixed;inset:0;display:flex;justify-content:flex-end;background:#06132866;z-index:1100}
.report-drawer{display:flex;flex-direction:column;background:var(--surface);color:var(--text);width:min(100%,540px);height:100%;max-height:100dvh;box-shadow:0 0 36px #07173225;outline:none;font-size:14px;line-height:1.45;overflow-wrap:anywhere;--pad:clamp(16px,4vw,24px)}
header,footer{padding:16px var(--pad);flex:none}
header,.line,.search,.matches,.group,summary,button,.symbol,.fields label,.pick-list label{display:flex;align-items:center;gap:9px}
header{border-bottom:1px solid var(--border);gap:12px}
h2,h3,p,dl,dd{margin:0}
h2{font-size:19px;font-weight:700}
h3{font-size:15px}
.symbol,.close{width:38px;height:38px;background:var(--info-bg);color:var(--info-ink);border-radius:10px;justify-content:center}
button{border:0;padding:0;background:transparent;cursor:pointer;color:var(--info-ink);font:inherit;font-weight:600;font-size:13px;min-height:36px;gap:5px}
button:hover:not(:disabled){text-decoration:underline}
button:disabled{cursor:default;opacity:.56}
.close{margin-inline-start:auto;background:var(--bg);color:var(--text-secondary)}
.body{padding:20px var(--pad);overflow:auto;overscroll-behavior:contain;flex:1;min-height:0}
.scope{display:grid;grid-template-columns:1.45fr 1fr;gap:12px;font-weight:600;font-size:13px}
.scope label{min-width:0}
select,.search{width:100%;border:1px solid var(--border);border-radius:9px;color:var(--text);background:var(--surface);padding:0 10px;font:inherit;font-weight:500;height:42px;margin-top:6px}
select{cursor:pointer}
.layout{display:block;margin-bottom:14px;font-weight:600;font-size:13px}
.search{color:var(--text-secondary);margin:6px 0 12px;box-sizing:border-box}
.search input{flex:1;width:0;color:var(--text);padding:0;min-height:38px;background:none;border:none;outline:none;font:inherit}
.search:focus-within,button:focus-visible,summary:focus-visible{outline:2px solid var(--info-ink);outline-offset:2px}
.matches{color:var(--text-secondary);font-size:13px;padding:12px 0 18px;border-bottom:1px solid var(--border);margin-bottom:12px}
.matches svg,.group svg:first-child{color:var(--info-ink)}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.chips span,.group small,h3 small{font-weight:600;font-size:12px;padding:3px 7px;border-radius:6px;background:var(--info-bg);color:var(--info-ink)}
.chips span:first-letter{text-transform:uppercase}
.line{gap:14px;flex-wrap:wrap}
.line>:first-child{margin-inline-end:auto}
.groups,.pick-list{border:1px solid var(--border);border-radius:12px;overflow:hidden}
article+article,.pick-list label+label{border-top:1px solid var(--border)}
.group{gap:10px;min-height:49px;font-size:14px;width:100%;text-align:start;color:var(--text);padding:7px 13px}
.group small,.pick-list small{margin-inline-start:auto;white-space:nowrap;background:var(--bg);color:var(--text-secondary)}
.group[aria-expanded=true] .chevron{transform:rotate(180deg)}
.group[aria-expanded=true]{background:var(--info-bg)}
.fields{display:grid;grid-template-columns:1fr 1fr;gap:0 10px;padding:6px 14px}
.fields .line{grid-column:1/-1;justify-content:flex-end}
.fields .line button{margin:0}
.fields label,.pick-list label{min-height:39px;font-size:13px;cursor:pointer}
input[type=checkbox]{margin:0;accent-color:#215cec;width:17px;height:17px;flex:none}
.pick{margin-top:10px}
.pick-list{max-height:175px;overflow:auto}
.pick-list label,.groups>p{padding:5px 12px}
summary{cursor:pointer;min-height:46px;font-weight:600;font-size:13px;color:var(--text-secondary);list-style:none}
.sample dl>div{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px solid var(--border);font-size:13px}
dd{font-weight:600}
footer{border-top:1px solid var(--border);padding-bottom:calc(16px + env(safe-area-inset-bottom));font-size:13px;font-weight:600}
.save{border-radius:10px;background:#2057dc;color:white;padding:0 16px;min-height:45px;justify-content:center;gap:8px;font-size:14px}
.save:hover:not(:disabled){background:#1646bd;text-decoration:none}
[role=alert]{color:var(--danger-ink,var(--text));margin-bottom:8px;max-height:100px;overflow:auto}
@media(max-width:540px){
  .scope{gap:8px}
  .fields label,.line button{min-height:44px}
  .fields{padding-inline:11px}
  .group{min-height:51px}
  .line{gap:10px}
  .save{padding:0 12px}
  .search input{font-size:16px}
}
@media(max-width:365px){.fields,.scope{grid-template-columns:1fr}.save{width:100%}}
</style>
