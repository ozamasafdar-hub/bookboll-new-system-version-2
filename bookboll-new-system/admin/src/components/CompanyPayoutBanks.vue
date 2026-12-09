<script setup>
import { computed, onMounted, ref } from 'vue'
import { Check, Landmark, Plus, X } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'

const props = defineProps({ request: { type: Function, required: true }, sandbox: Boolean, wallet: Boolean })
const emit = defineEmits(['close', 'changed', 'transfer'])
const banks = ref(null)
const defaultId = ref(null)
const adding = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const emptyBank = () => ({ bank_name: '', holder: '', legal_type: 'PRIVATE', routing: '', account: '' })
const form = ref(emptyBank())

const countries = ref([])
const bankCountry = ref('')
const currency = ref('')
const useLocalBsb = ref(true)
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
  } catch (e) {
    if (current === requestNumber) routeError.value = e.message
  } finally {
    if (current === requestNumber) gettingFields.value = false
  }
}
function changeCurrency() {
  clearRoute()
  if (!domestic.value) loadRoutes()
}
async function changeCountry() {
  currency.value = countries.value.find(c=>c.code===bankCountry.value)?.currency || ''
  form.value = emptyBank()
  useLocalBsb.value = bankCountry.value==='AU'
  clearRoute()
  if (!currency.value || domestic.value) return
  await loadRoutes()
  for (const field of routeFields.value) {
    if (['country','bankCountry','bankCountryCode'].includes(field.key)) answers.value[field.key]=bankCountry.value
  }
  if (routeFields.value.some(f=>['country','bankCountry','bankCountryCode'].includes(f.key) && f.refreshRequirementsOnChange)) await loadRoutes(true)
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
    adding.value = !result.banks.length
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

function save() {
  if (!bankCountry.value || !currency.value || gettingFields.value || routeError.value) return
  const body = domestic.value ? { ...form.value, bank_country: bankCountry.value } : { bank_name: form.value.bank_name, bank_country: bankCountry.value, currency: currency.value, type: routeType.value, fields: answers.value }
  refresh('', { method: 'POST', body }, 'Bank account saved.')
}
function remove(bank) {
  if (window.confirm('Remove '+bank.holder+'’s saved account ending '+bank.last4+'?')) {
    refresh('/' + bank.id, { method: 'DELETE' }, 'Payout bank removed.')
  }
}
function selectBank(bank) {
  refresh('/' + bank.id + '/default', { method: 'PUT' }, bank.bank_name + ' is now the default payout bank.')
}
async function prepare(bank) {
  if (busy.value) return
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
onMounted(async () => {
  await refresh()
  try { countries.value = (await props.request('/bank-countries')).countries }
  catch (e) { error.value=e.message }
})
</script>

<template>
  <div class="modal-backdrop" @click.self="close">
    <section class="modal company-banks" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="company-banks-title">
      <header class="modal-header">
        <div><h2 id="company-banks-title">Payout recipients</h2><p>Start with the country where the bank account is held.</p></div>
        <button class="btn" type="button" aria-label="Close payout bank settings" :disabled="busy" @click="close"><X :size="18"/></button>
      </header>
      <div class="modal-body">
        <p v-if="error" role="alert">{{error}} <button v-if="!banks" type="button" class="btn" @click="refresh()">Retry</button></p>
        <p v-if="notice" role="status">{{notice}}</p>
        <p v-if="!banks && busy" role="status">Loading payout banks…</p>
        <ul v-if="banks?.length">
          <li v-for="bank in banks" :key="bank.id">
            <Landmark :size="19" aria-hidden="true"/>
            <div><strong>{{bank.bank_name}}</strong><small>{{bank.holder}} · {{bank.currency}}<template v-if="bank.last4"> · ending {{bank.last4}}</template></small></div>
            <button v-if="sandbox" type="button" class="btn btn-primary" :disabled="busy" @click="prepare(bank)">{{wallet ? "Pay out" : "Test transfer"}}</button>
            <span v-if="bank.id===defaultId" class="selected"><Check :size="14"/> Default</span>
            <button v-else type="button" class="btn" :disabled="busy" :aria-label="'Make '+bank.bank_name+' ending '+bank.last4+' the default'" @click="selectBank(bank)">Make default</button>
            <button type="button" class="btn" :disabled="busy" :aria-label="'Remove account ending '+bank.last4" @click="remove(bank)">Remove</button>
          </li>
        </ul>
        <button v-if="banks && !adding" type="button" class="btn btn-primary" :disabled="busy" @click="adding=true;notice=''"><Plus :size="16"/> Add bank account</button>
        <form v-if="adding" @submit.prevent="save" autocomplete="off">
          <h3>{{banks?.length?'Add another bank':'Add your first payout bank'}}</h3>
          <label>Bank account country<select v-model="bankCountry" required @change="changeCountry"><option value="" disabled>Select bank account country</option><option v-for="country in countries" :key="country.code" :value="country.code">{{country.name}}</option></select></label>
          <p v-if="currency" class="bank-currency"><Landmark :size="17"/><span>Receiving currency <strong>{{currency}} · {{currencyNames.of(currency)}}</strong></span></p>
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
            <p v-if="routeError" role="alert">{{routeError}} <button type="button" class="btn" @click="loadRoutes(!!routeType)">Retry</button></p>
            <label v-if="routes.length">Bank transfer route<select v-model="routeType" :disabled="gettingFields" @change="answers={}"><option v-for="route in routes" :key="route.type" :value="route.type">{{route.title || route.type}}</option></select></label>
            <label v-for="field in routeFields" :key="routeType + field.key">{{field.name}}{{field.required || /optional/i.test(field.name) ? '' : ' (optional)'}}
              <select v-if="field.valuesAllowed?.length" :required="field.required" :disabled="gettingFields" :value="answers[field.key] || ''" @change="updateField(field, $event.target.value)">
                <option value="">Select…</option><option v-for="choice in field.valuesAllowed" :key="choice.key" :value="choice.key">{{choice.name}}</option>
              </select>
              <input v-else :type="field.key === 'email' ? 'email' : 'text'" :required="field.required" :value="answers[field.key] || ''" :maxlength="field.maxLength || 512" :minlength="field.minLength || undefined" :placeholder="field.example || ''" @input="answers[field.key]=$event.target.value" @change="field.refreshRequirementsOnChange && loadRoutes(true)"/>
            </label>
          </template>
          <small v-if="!banks?.length">Your first bank account becomes the default.</small>
          <div class="bank-actions"><button class="btn btn-primary" :disabled="busy || gettingFields || (!domestic && (!routeType || !!routeError))">{{busy?'Saving…':'Save bank account'}}</button>
            <button v-if="banks?.length" type="button" class="btn" :disabled="busy" @click="cancelAdd">Cancel</button></div>
          </template>
        </form>
      </div>
    </section>
  </div>
</template>

<style scoped>
.company-banks { width:min(530px,96vw); max-height:90dvh; overflow:auto; }
.company-banks .modal-body,.company-banks form,.company-banks label { display:grid; gap:12px; }
.company-banks label { gap:5px; font-weight:600; }
.company-banks input { width:100%; min-width:0; }
.company-banks .bank-currency { display:flex;align-items:center;gap:10px;padding:12px;background:var(--surface-alt,#eff6ff);border-radius:8px;color:var(--text-secondary);font-size:13px; }
.bank-currency strong { display:block;color:var(--text);margin-top:3px; }
.company-banks h3,.company-banks p { margin:0; }
.company-banks .numbers { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.company-banks ul { list-style:none; padding:0; margin:0; }
.company-banks li { display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding:10px 0; border-bottom:1px solid var(--border); }
.company-banks li div { flex:1 1 160px; min-width:0; overflow-wrap:anywhere; }
.company-banks small { display:block; color:var(--text-secondary); }
.company-banks .selected,.bank-actions { display:flex; align-items:center; gap:6px; }
.company-banks .selected,.company-banks [role=status] { color:var(--positive-ink); }
.company-banks [role=alert] { color:var(--danger-ink); }
.company-banks .modal-body > button { justify-self:start; }
@media(max-width:420px) { .company-banks .numbers { grid-template-columns:1fr; } }
</style>
