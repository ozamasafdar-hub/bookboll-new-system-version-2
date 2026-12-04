<script setup>
import { onMounted, ref } from 'vue'
import { Check, Landmark, Plus, X } from 'lucide-vue-next'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'

const props = defineProps({ request: { type: Function, required: true } })
const emit = defineEmits(['close', 'changed'])
const banks = ref(null)
const defaultId = ref(null)
const adding = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const emptyBank = () => ({ bank_name: '', holder: '', routing: '', account: '' })
const form = ref(emptyBank())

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
  refresh('', { method: 'POST', body: form.value }, 'Bank account saved.')
}
function selectBank(bank) {
  refresh('/' + bank.id + '/default', { method: 'PUT' }, bank.bank_name + ' is now the default payout bank.')
}
function cancelAdd() {
  form.value = emptyBank()
  adding.value = false
  error.value = ''
}
function close() {
  if (!busy.value) emit('close')
}
onMounted(() => refresh())
</script>

<template>
  <div class="modal-backdrop" @click.self="close">
    <section class="modal company-banks" v-dialog-focus="close" role="dialog" aria-modal="true" aria-labelledby="company-banks-title">
      <header class="modal-header">
        <div><h2 id="company-banks-title">Company payout banks</h2><p>Australian bank accounts for Bookboll’s AUD transfers.</p></div>
        <button class="btn" type="button" aria-label="Close payout bank settings" :disabled="busy" @click="close"><X :size="18"/></button>
      </header>
      <div class="modal-body">
        <p v-if="error" role="alert">{{error}} <button v-if="!banks" type="button" class="btn" @click="refresh()">Retry</button></p>
        <p v-if="notice" role="status">{{notice}}</p>
        <p v-if="!banks && busy" role="status">Loading payout banks…</p>
        <ul v-if="banks?.length">
          <li v-for="bank in banks" :key="bank.id">
            <Landmark :size="19" aria-hidden="true"/>
            <div><strong>{{bank.bank_name}}</strong><small>{{bank.holder}} · ending {{bank.last4}}</small></div>
            <span v-if="bank.id===defaultId" class="selected"><Check :size="14"/> Default</span>
            <button v-else type="button" class="btn" :disabled="busy" :aria-label="'Make '+bank.bank_name+' ending '+bank.last4+' the default'" @click="selectBank(bank)">Make default</button>
          </li>
        </ul>
        <button v-if="banks && !adding" type="button" class="btn btn-primary" :disabled="busy" @click="adding=true;notice=''"><Plus :size="16"/> Add bank account</button>
        <form v-if="adding" @submit.prevent="save" autocomplete="off">
          <h3>{{banks?.length?'Add another bank':'Add your first payout bank'}}</h3>
          <label>Account holder<input v-model.trim="form.holder" required maxlength="150" placeholder="Legal name on the account"/></label>
          <label>Bank name<input v-model.trim="form.bank_name" required maxlength="150"/></label>
          <div class="numbers">
            <label>BSB<input v-model.trim="form.routing" required inputmode="numeric" pattern="[0-9]{3}-?[0-9]{3}" maxlength="7" placeholder="000-000"/></label>
            <label>Account number<input v-model.trim="form.account" required inputmode="numeric" pattern="[0-9]{5,9}" maxlength="9" placeholder="5 to 9 digits"/></label>
          </div>
          <small v-if="!banks?.length">Your first bank account becomes the default.</small>
          <div class="bank-actions"><button class="btn btn-primary" :disabled="busy">{{busy?'Saving…':'Save bank account'}}</button>
            <button v-if="banks?.length" type="button" class="btn" :disabled="busy" @click="cancelAdd">Cancel</button></div>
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
