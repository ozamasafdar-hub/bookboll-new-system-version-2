<script setup>
import { ref, computed, nextTick, watch } from 'vue'
import { Wallet, CreditCard, RotateCcw, ChevronRight, CheckCircle2, CircleAlert, X, Clock3 } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { walletMoney, paymentRef } from '../../lib/myWallet.js'
import { customer } from '../../lib/customerSession.js'

const props = defineProps({ requests: { type:Array, required:true }, target:String, loading:Boolean })
const emit = defineEmits(['saved','reload'])
const dialog = ref(null), reviewed = ref(null), selected = ref(''), busy = ref(false), error = ref('')
const receipt = ref(null), expanded = ref(false)
const offers = computed(() => expanded.value ? props.requests : props.requests.slice(0,2))
const amount = item => walletMoney(item.amount_minor,item.currency)
const reference = item => item.payment_ids.map(paymentRef).join(', ')
const deadline = item => new Date(item.auto_card_at * 1000).toLocaleString(undefined, {
  month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit', timeZoneName:'short'
})
const options = [
  { key:'credit', icon:Wallet, title:'Bookboll credit', text:'Spend on Bookboll. You can’t move this credit back to a card.' },
  { key:'card', icon:CreditCard, title:'Original card', text:'Send the refund to the card you paid with.' }
]
let openedTarget
async function review(item) {
  if (item.deadline_passed || busy.value || dialog.value?.open) return
  selected.value = ''; error.value = ''; receipt.value = null; reviewed.value = item
  await nextTick()
  dialog.value?.showModal()
}
watch(() => [props.target,props.requests,props.loading], () => {
  if (!props.target) { openedTarget = null; return }
  const item = props.requests.find(r => String(r.id) === props.target)
  if (item && !props.loading && openedTarget !== props.target && !dialog.value?.open) {
    openedTarget = props.target
    review(item)
  }
}, { immediate:true })

async function confirm() {
  if (busy.value || !selected.value || !reviewed.value || error.value) return
  const { id,amount_minor,currency } = reviewed.value
  const payer = customer.value?.id
  busy.value = true
  try {
    const result = await apiFetch('/customer/booking-credits/refunds/'+id+'/choice',{
      method:'POST', body:{ amount_minor, currency, destination:selected.value, confirmed:true }
    })
    if (payer !== customer.value?.id) return
    if (!result.success) throw new Error(result.message || 'We couldn’t confirm your choice.')
    receipt.value = result.data
    dialog.value.close()
    emit('saved',result.data)
  } catch (e) {
    error.value = e.message || 'We couldn’t confirm your choice.'
  } finally { busy.value = false }
}
function refresh() {
  dialog.value.close()
  emit('reload')
}
</script>

<template>
  <section v-if="requests.length" class="requests" aria-labelledby="refund-prompt">
    <h2 id="refund-prompt"><RotateCcw :size="19"/> {{ requests.length===1 ? 'Your refund is ready' : requests.length+' refunds ready' }}</h2>
    <p>Choose Bookboll credit or your original card.</p>
    <button v-for="item in offers" :key="item.id" class="offer" :disabled="item.deadline_passed || loading || busy" @click="review(item)">
      <span><strong>{{ amount(item) }}</strong><small>{{ reference(item) }}</small>
        <small v-if="item.deadline_passed">Due back to your original card</small>
        <small v-else-if="item.auto_card_at">If unanswered, back to card on {{ deadline(item) }}</small>
      </span>
      <Clock3 v-if="item.deadline_passed" :size="18"/>
      <b v-else>Choose <ChevronRight :size="16"/></b>
    </button>
    <button v-if="!expanded && requests.length>2" class="link" @click="expanded=true">Show all {{ requests.length }} refunds</button>
  </section>
  <div v-if="receipt" class="receipt" role="status">
    <CheckCircle2 v-if="receipt.state==='credit_accepted'" :size="21"/><Clock3 v-else :size="21"/>
    <div v-if="receipt.state==='credit_accepted'"><strong>{{ amount(receipt) }} added to your wallet</strong><p>Your credit is ready to spend.</p></div>
    <div v-else><strong>Card refund requested · {{ amount(receipt) }}</strong><p>We’ll send it to your original card automatically. Follow its progress in Wallet activity.</p></div>
    <button aria-label="Dismiss update" @click="receipt=null"><X :size="18"/></button>
  </div>
  <dialog ref="dialog" aria-labelledby="refund-title" :aria-busy="busy" @cancel="busy && $event.preventDefault()" @close="reviewed=null">
    <form v-if="reviewed" @submit.prevent="confirm">
      <header><h2 id="refund-title">Choose your refund</h2><button type="button" aria-label="Close" :disabled="busy" @click="dialog.close()"><X :size="20"/></button></header>
      <strong class="sum">{{ amount(reviewed) }}</strong>
      <p class="reference">{{ reference(reviewed) }}</p>
      <p v-if="reviewed.auto_card_at" class="reference">If you don’t choose by {{ deadline(reviewed) }}, we’ll refund your original card.</p>
      <fieldset :disabled="busy || !!error">
        <legend>Where should this refund go?</legend>
        <label v-for="option in options" :key="option.key" :class="{selected:selected===option.key}">
          <component :is="option.icon" :size="21"/>
          <span><strong>{{ option.title }}</strong><small>{{ option.text }}</small></span>
          <input v-model="selected" type="radio" name="destination" :value="option.key" required/>
        </label>
      </fieldset>
      <p v-if="error" class="problem" role="alert"><CircleAlert :size="18"/>{{ error }}</p>
      <p v-else class="final">Your choice is final once confirmed.</p>
      <button v-if="error" class="confirm" type="button" @click="refresh">Refresh wallet</button>
      <button v-else class="confirm" type="submit" :disabled="!selected || busy">
        {{ busy ? 'Saving…' : selected==='card' ? 'Request card refund' : selected==='credit' ? 'Accept Bookboll credit' : 'Confirm choice' }}
      </button>
    </form>
  </dialog>
</template>

<style scoped>
.requests,.receipt,dialog { background:var(--surface); color:var(--text); border:1px solid var(--border); border-radius:16px; font-size:14px; line-height:1.45; overflow-wrap:anywhere }
.requests,.receipt { padding:18px 22px; margin-bottom:16px }
.requests { border-color:var(--info-border) }
h2,.offer,.offer b,header,.receipt,.problem,button { display:flex; align-items:center; gap:10px }
h2,p,fieldset { margin:0; padding:0 }
h2 { font-size:18px; line-height:1.3; letter-spacing:-.02em }
.requests h2 svg,.offer b,.link,label svg { color:var(--brand-ink) }
.requests p,.reference,small,.final { color:var(--text-secondary); font-size:13px }
.requests p { margin:4px 0 13px }
button { padding:0; border:0; background:none; color:inherit; font:inherit; cursor:pointer; min-height:44px; justify-content:center }
button:disabled { opacity:.6; cursor:default }
button:focus-visible,label:focus-within { outline:2px solid var(--brand-ink); outline-offset:2px }
.offer,header { justify-content:space-between }
.offer { width:100%; background:var(--brand-tint); border-radius:10px; text-align:start; padding:12px 14px; margin-top:6px }
.offer:hover { box-shadow:inset 0 0 0 1px var(--brand-ink) }
.offer strong { font-size:17px }
.offer span { min-width:0 }
.offer b { gap:4px }
small { display:block; line-height:1.45; margin-top:2px }
.link { font-weight:600; margin:8px 0 -6px }
.receipt { background:var(--success-bg); color:var(--success-ink); border-color:var(--success-border) }
.receipt p { margin-top:3px; font-size:13px }
.receipt button,header button { min-width:44px; margin-inline-start:auto; margin-inline-end:-8px }
svg { flex:none }
dialog { width:min(440px,calc(100vw - 24px)); max-height:calc(100dvh - 32px); padding:0; box-sizing:border-box; margin:auto; overscroll-behavior:contain }
dialog::backdrop { background:rgb(4 13 28 / .68) }
form { padding:14px 22px 22px }
.sum { font-size:30px; letter-spacing:-.035em; display:block; margin-top:8px; font-variant-numeric:tabular-nums }
fieldset { min-width:0; border:0; margin:18px 0 12px }
legend { font-size:14px; font-weight:600; padding:0 }
label { display:grid; grid-template-columns:auto 1fr auto; align-items:start; gap:11px; border:1px solid var(--border); border-radius:12px; margin-top:10px; padding:15px; cursor:pointer }
label.selected { border-color:var(--brand-ink); background:var(--brand-tint) }
input[type=radio] { width:18px; height:18px; padding:0; margin:2px 0; accent-color:var(--brand) }
.problem { font-size:13px; color:var(--danger-ink) }
.final { text-align:center }
.confirm { margin-top:14px; width:100%; font-weight:650; background:#1d50d3; color:white; border-radius:10px; min-height:48px }
@media(max-width:520px) {
  .requests,.receipt { padding:15px }
  .requests h2 { font-size:16px }
  form { padding:10px 16px 18px }
  label { padding:13px; gap:9px }
}
</style>
