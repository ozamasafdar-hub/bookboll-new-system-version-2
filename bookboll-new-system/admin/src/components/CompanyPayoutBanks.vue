<script setup>
import { computed, onMounted, ref } from 'vue'
import PayoutRecipient from './PayoutRecipient.vue'
import PayoutBankDrawer from './PayoutBankDrawer.vue'
import { Check, Landmark, Plus, ChevronRight, Link2, ArrowRight, ShieldCheck, Trash2 } from 'lucide-vue-next'

const props = defineProps({ request: { type: Function, required: true }, sandbox: Boolean, wallet: Boolean, canTransfer: Boolean })
const emit = defineEmits(['close', 'changed', 'transfer'])
const directory=ref(null), nextPage=ref(null), candidate=ref(null), ownership=ref(false)
const browsing=ref(false)
async function wiseRequest(query, accept) {
  if (busy.value || !props.sandbox) return
  busy.value=true
  error.value=''
  notice.value=''
  try { accept(await props.request('/sandbox-recipients',{query})) }
  catch(e) { error.value=e.message }
  finally { busy.value=false }
}
function browse(more=false) {
  if (!props.sandbox || busy.value) return
  browsing.value=true
  candidate.value=null
  ownership.value=false
  return wiseRequest(more ? {seek:nextPage.value} : {}, page=>{
    directory.value=[...(more ? directory.value : []), ...page.recipients]
    nextPage.value=page.next
  })
}
function inspect(bank) {
  if(bank.linked || busy.value)return
  ownership.value=false
  return wiseRequest({recipient_id:bank.id}, result=>{candidate.value=result})
}
async function linkRecipient() {
  if(!props.sandbox || !candidate.value || !ownership.value || busy.value)return
  const {id,review}=candidate.value
  await refresh('',{method:'POST',body:{recipient_id:id,review,confirmed:true}},'Wise recipient linked.')
  ownership.value=false
  candidate.value=null
  if(!error.value){ browsing.value=false;directory.value=null }
}
function backToBanks(){
  if(busy.value)return
  if(reviewing.value){reviewing.value=false;ownership.value=false}
  else if(removing.value) removing.value=null
  else if(candidate.value){candidate.value=null;ownership.value=false}
  else {browsing.value=false;directory.value=null;nextPage.value=null;cancelAdd()}
  error.value=''
}
const banks = ref(null)
const defaultId = ref(null)
const adding = ref(false), reviewing=ref(false), removing=ref(null)
const loadingCountries=ref(false)
const title=computed(()=>removing.value?'Remove bank account?':candidate.value?'Review Wise recipient':reviewing.value?'Review bank details':adding.value?'Add bank account':browsing.value?'Wise recipients':'Payout banks')
const reviewingBank=computed(()=>{
  const info=answers.value
  const key=Object.keys(info).find(k=>info[k] && /(iban|accountNumber|clabe|bban|bankAccount|bankAccountNumber)$/i.test(k))
  return {bank_name:form.value.bank_name,country:bankCountry.value,currency:currency.value,
    holder:domestic.value?form.value.holder:info.accountHolderName,
    last4:String(domestic.value?form.value.account:info[key]||'').replace(/\s/g,'').slice(-4)}
})
const busy = ref(false)
const error = ref('')
const notice = ref('')
const emptyBank = () => ({ bank_name: '', holder: '', legal_type: 'PRIVATE', routing: '', account: '' })
const form = ref(emptyBank())

const countries = ref([])
const bankCountry = ref('')
const currency = ref('')
const useLocalBsb = ref(true)
const supportedCountries = computed(()=>props.sandbox ? countries.value : countries.value.filter(c=>c.code==='AU'))
const domestic = computed(() => currency.value === 'AUD' && useLocalBsb.value)
const currencyNames = new Intl.DisplayNames(['en'], { type: 'currency' })
const routes = ref([])
const routeType = ref('')
const answers = ref({})
const gettingFields = ref(false)
const routeError = ref('')
let requestNumber = 0
const routeFields = computed(() => routes.value.find(route => route.type === routeType.value)?.fields?.flatMap(group => group.group) || [])

function clearRoute() {
  requestNumber++
  routes.value = []
  routeType.value = ''
  answers.value = {}
  routeError.value = ''
  gettingFields.value = false
}
async function loadRoutes(conditional = false) {
  const current = ++requestNumber
  gettingFields.value = true
  routeError.value = ''
  try {
    const body = { currency: currency.value }
    if (conditional) Object.assign(body, { type: routeType.value, fields: answers.value })
    const result = await props.request('/recipient-requirements', { method: 'POST', body })
    if (current !== requestNumber) return
    if (conditional) {
      const updated = result.routes.find(route => route.type === routeType.value)
      if (!updated) throw Error('Wise no longer offers this bank route.')
      routes.value = routes.value.map(route => route.type === updated.type ? updated : route)
    } else {
      routes.value = result.routes
      routeType.value = result.routes[0]?.type || ''
    }
    const keys = new Set(routeFields.value.map(field => field.key))
    answers.value = Object.fromEntries(Object.entries(answers.value).filter(([key]) => keys.has(key)))
    if (!routes.value.length) routeError.value = 'Wise has no bank route for this currency on the connected profile.'
    return !routeError.value
  } catch (e) {
    if (current === requestNumber) routeError.value = e.message
  } finally {
    if (current === requestNumber) gettingFields.value = false
  }
}
function changeCurrency() {
  clearRoute()
  if (!domestic.value) retryRoutes()
}
async function changeCountry() {
  currency.value = countries.value.find(c=>c.code===bankCountry.value)?.currency || ''
  form.value = emptyBank()
  useLocalBsb.value = bankCountry.value==='AU'
  clearRoute()
  if (!currency.value || domestic.value) return
  if(await loadRoutes()) await resetAnswers()
}
async function resetAnswers(){
  answers.value={}
  for (const field of routeFields.value) {
    if (['country','bankCountry','bankCountryCode'].includes(field.key)) answers.value[field.key]=bankCountry.value
  }
  if (routeFields.value.some(f=>['country','bankCountry','bankCountryCode'].includes(f.key) && f.refreshRequirementsOnChange)) await loadRoutes(true)
}
async function retryRoutes(){
  if(routeType.value) return loadRoutes(true)
  if(await loadRoutes()) await resetAnswers()
}
function updateField(field, value) {
  answers.value[field.key] = value
  if (field.refreshRequirementsOnChange) loadRoutes(true)
}

async function refresh(path = '', options, successMessage = '') {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await props.request('/payout-banks' + path, options)
    banks.value = result.banks
    defaultId.value = result.default_id
    adding.value = false
    removing.value=null
    reviewing.value=false
    ownership.value=false
    if (successMessage) {
      form.value = emptyBank()
      currency.value = ''; bankCountry.value = ''
      useLocalBsb.value = true
      clearRoute()
      notice.value = successMessage
      emit('changed')
    }
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

function showReview(){
  if(!bankCountry.value || !currency.value || gettingFields.value || routeError.value || busy.value || (!domestic.value && !routeType.value))return
  error.value=''
  ownership.value=false
  reviewing.value=true
}
async function save() {
  if (!reviewing.value || !ownership.value || busy.value) return
  if (!bankCountry.value || !currency.value || gettingFields.value || routeError.value) return
  const body = domestic.value ? { ...form.value, bank_country: bankCountry.value } : { bank_name: form.value.bank_name, bank_country: bankCountry.value, currency: currency.value, type: routeType.value, fields: answers.value }
  await refresh('', { method: 'POST', body }, 'Bank account saved.')
  if(error.value){reviewing.value=false;ownership.value=false}
}
function remove(){
  if(removing.value)refresh('/' + removing.value.id, { method: 'DELETE' }, 'Payout bank removed.')
}
function selectBank(bank) {
  refresh('/' + bank.id + '/default', { method: 'PUT' }, bank.bank_name + ' is now the default payout bank.')
}
async function prepare(bank) {
  if (busy.value || !props.sandbox || !props.canTransfer) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await props.request(props.wallet ? '/prepare-payout' : '/sandbox', { method: 'POST', body: { bank_id: bank.id } })
    emit('transfer', bank.id)
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
function cancelAdd() {
  currency.value = ''; bankCountry.value = ''
  useLocalBsb.value = true
  clearRoute()
  form.value = emptyBank()
  adding.value = false
  error.value = ''
}
function close() {
  if (!busy.value) emit('close')
}
async function loadCountries(){
  loadingCountries.value=true
  error.value=''
  try { countries.value=(await props.request('/bank-countries')).countries }
  catch(e){error.value=e.message}
  finally{loadingCountries.value=false}
}
function addBank(){
  notice.value=error.value=''
  adding.value=true
  if(!countries.value.length && !loadingCountries.value)loadCountries()
}
onMounted(()=>refresh())
</script>

<template>
  <PayoutBankDrawer :title="title" wallet="Bookboll balance" :sandbox="sandbox" :busy="busy" :error="error"
    :back="adding || browsing || removing ? 'Back' : ''" @close="close" @back="backToBanks">
    <p v-if="notice" class="success" role="status"><Check :size="16"/>{{notice}}</p>
    <p v-if="!banks && busy" role="status">Loading payout banks…</p>
    <button v-if="error && !banks" type="button" class="btn" @click="refresh()">Retry</button>

    <template v-if="removing">
      <PayoutRecipient :bank="removing"/>
      <p v-if="removing.id===defaultId">{{banks.length>1?'The next saved account will become the default.':'You’ll need to add another bank before paying out.'}}</p>
      <p>This only removes the account from Bookboll.</p>
    </template>
    <template v-else-if="banks && !adding && !browsing">
      <h3>{{banks.length?'Saved banks':'Choose a payout destination'}}</h3>
      <article v-for="bank in banks" :key="bank.id">
        <PayoutRecipient :bank="bank" :label="bank.linked?'Linked from Wise':''">
          <span v-if="bank.id===defaultId" class="selected"><Check :size="14"/> Default</span>
        </PayoutRecipient>
        <div class="recipient-actions">
          <button v-if="sandbox && canTransfer" type="button" class="btn btn-primary" :disabled="busy" @click="prepare(bank)">{{wallet?'Review payout':'Test transfer'}}</button>
          <button v-if="bank.id!==defaultId" type="button" class="btn" :disabled="busy" @click="selectBank(bank)">Make default</button>
          <button type="button" class="btn remove-bank" :disabled="busy" :aria-label="'Remove account ending '+bank.last4" @click="removing=bank;notice='';error=''"><Trash2 :size="15"/>Remove</button>
        </div>
      </article>
      <h3 v-if="banks.length">Add a destination</h3>
      <button v-if="sandbox" type="button" class="recipient-option wise" :disabled="busy" @click="browse()">
        <i><Link2 :size="21"/></i><span>Use saved Wise recipient<small>Australian accounts in AUD</small></span><ChevronRight :size="18"/>
      </button>
      <button type="button" class="recipient-option" :disabled="busy" @click="addBank">
        <i><Plus :size="21"/></i><span>Add bank account<small>Choose a country and enter bank details</small></span><ChevronRight :size="18"/>
      </button>
    </template>
    <template v-else-if="browsing && !candidate">
      <p v-if="busy" role="status">Checking Wise…</p>
      <button v-if="error" type="button" class="btn" :disabled="busy" @click="browse()">Check again</button>
      <p v-if="!busy && !error && !directory?.length">{{nextPage?'No eligible recipients on this page.':'No eligible external AUD accounts found.'}}</p>
      <PayoutRecipient v-for="item in directory" :key="item.id" :bank="item">
        <span v-if="item.linked" class="selected"><Check :size="14"/>Already linked</span>
        <button v-else type="button" class="btn" :disabled="busy" @click="inspect(item)">Review <ChevronRight :size="15"/></button>
      </PayoutRecipient>
      <button v-if="nextPage" type="button" class="btn" :disabled="busy" @click="browse(true)">Load more</button>
    </template>
    <template v-else-if="candidate || reviewing">
      <PayoutRecipient :bank="candidate || reviewingBank" :label="candidate?'Wise recipient':domestic?'Australian bank · BSB':routes.find(r=>r.type===routeType)?.title"/>
      <p>{{banks.length?'Your default bank stays the same.':'This becomes the default bank.'}} No money will be sent.</p>
      <label class="bank-check"><input type="checkbox" v-model="ownership" :disabled="busy"/>I confirm this account is for Bookboll payouts.</label>
    </template>
    <form v-else-if="adding" id="company-bank-form" autocomplete="off" @submit.prevent="showReview">
      <p v-if="loadingCountries" role="status">Loading countries…</p>
      <button type="button" class="btn" v-else-if="!supportedCountries.length" @click="loadCountries">Retry countries</button>
          <label>Bank account country<select v-model="bankCountry" required @change="changeCountry"><option value="" disabled>Select bank account country</option><option v-for="country in supportedCountries" :key="country.code" :value="country.code">{{country.name}}</option></select></label>
          <p v-if="currency" class="bank-summary"><Landmark :size="17"/><span><strong>{{currency}} · {{currencyNames.of(currency)}}</strong></span></p>
          <template v-if="bankCountry && currency">
          <label v-if="currency === 'AUD' && sandbox">Bank details<select v-model="useLocalBsb" @change="changeCurrency"><option :value="true">Australian bank · BSB</option><option :value="false">Choose another Wise bank route</option></select></label>
          <label>Bank name<input v-model.trim="form.bank_name" required maxlength="150"/></label>
          <template v-if="domestic">
          <label>Recipient type<select v-model="form.legal_type"><option value="PRIVATE">Individual</option><option value="BUSINESS">Business or organisation</option></select></label>
          <label>Account holder<input v-model.trim="form.holder" required maxlength="150" placeholder="Legal name on the account"/></label>
          <div class="numbers">
            <label>BSB<input v-model.trim="form.routing" required inputmode="numeric" pattern="[0-9]{3}-?[0-9]{3}" maxlength="7" placeholder="000-000"/></label>
            <label>Account number<input v-model.trim="form.account" required inputmode="numeric" pattern="[0-9]{5,10}" maxlength="10" placeholder="5 to 10 digits"/></label>
          </div>
          </template>
          <template v-else>
            <p v-if="gettingFields" role="status">Checking Wise’s bank requirements…</p>
            <p v-if="routeError" role="alert">{{routeError}} <button type="button" class="btn" @click="retryRoutes">Retry</button></p>
            <label v-if="routes.length && !routeError">Bank transfer route<select v-model="routeType" :disabled="gettingFields" @change="resetAnswers"><option v-for="route in routes" :key="route.type" :value="route.type">{{route.title || route.type}}</option></select></label>
            <label v-for="field in (routeError ? [] : routeFields)" :key="routeType + field.key">{{field.name}}{{field.required || /optional/i.test(field.name) ? '' : ' (optional)'}}
              <select v-if="field.valuesAllowed?.length" :required="field.required" :disabled="gettingFields" :value="answers[field.key] || ''" @change="updateField(field, $event.target.value)">
                <option value="">Select…</option><option v-for="choice in field.valuesAllowed" :key="choice.key" :value="choice.key">{{choice.name}}</option>
              </select>
              <input v-else :type="field.key === 'email' ? 'email' : 'text'" :required="field.required" :value="answers[field.key] || ''" :maxlength="field.maxLength || 512" :minlength="field.minLength || undefined" :placeholder="field.example || ''" @input="answers[field.key]=$event.target.value" @change="field.refreshRequirementsOnChange && loadRoutes(true)"/>
            </label>
          </template>
          </template>
    </form>
    <template #actions>
      <button v-if="removing" type="button" class="btn remove-bank" :disabled="busy" @click="remove">Remove account</button>
      <button v-else-if="candidate || reviewing" type="button" class="btn btn-primary" :disabled="!ownership || busy" @click="candidate?linkRecipient():save()">
        <ShieldCheck :size="16"/>{{busy?'Saving…':candidate?'Link recipient':'Save bank account'}}
      </button>
      <button v-else-if="adding" type="submit" class="btn btn-primary" form="company-bank-form" :disabled="busy || !currency || gettingFields || (!domestic && (!routeType || !!routeError))">Review details <ArrowRight :size="16"/></button>
    </template>
  </PayoutBankDrawer>
</template>

<style scoped>
.recipient-option{display:flex;align-items:center;gap:14px;cursor:pointer;text-align:start;padding:16px;background:var(--surface);color:var(--text);font-size:15px;font-weight:650;line-height:1.45;border-radius:14px;border:1px solid var(--border)}
.recipient-option:hover{background:var(--info-bg);border-color:var(--info-ink)}
.recipient-option i{display:grid;place-items:center;width:42px;height:42px;background:var(--info-bg);color:var(--info-ink);border-radius:12px;flex:none}
.recipient-option.wise i,.selected{background:var(--positive-bg);color:var(--positive-ink)}
.recipient-option small{display:block;font-size:13px;margin-top:3px;color:var(--text-secondary);font-weight:400}
.recipient-option>svg{margin-inline-start:auto;flex:none;color:var(--text-muted)}
.recipient-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:6px}
.btn.remove-bank{color:var(--danger-ink);margin-inline-start:auto}
.selected,.bank-body .success{display:flex;align-items:center;gap:5px;color:var(--positive-ink);font-weight:600}
.selected{font-size:12px;border-radius:7px;padding:5px 8px}
.numbers{display:grid;gap:12px;grid-template-columns:1fr 1fr}
@media(max-width:420px){.numbers{grid-template-columns:1fr}.recipient-option{padding:13px;gap:10px}}
</style>
