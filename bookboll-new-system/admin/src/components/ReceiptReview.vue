<script setup>
import { ref, onMounted } from 'vue'
import { CircleAlert, CircleCheck, FileSearch } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { money } from '../lib/paymentReport.js'

const props = defineProps({id:{type:String,required:true}})
const emit = defineEmits(['saved'])
const review = ref(null), busy = ref(false), error = ref(''), reason = ref('')
async function check(save = false) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const response = await apiFetch('/admin/payments/member-receipts/'+props.id+'/review', save
      ? {method:'POST',body:{proof:review.value.proof,reason:reason.value.trim()}} : {})
    if (!response.data?.state) throw new Error(response.message || 'Review unavailable.')
    review.value = response.data
    if (save) emit('saved')
  } catch (e) {
    error.value = e.message || 'Review unavailable.'
    review.value = null
  } finally { busy.value = false }
}
onMounted(() => check())
</script>

<template>
  <section v-if="error || busy || review" class="receipt-review" :class="review?.state" aria-live="polite">
    <template v-if="error"><p role="alert">{{error}}</p><button class="btn" @click="check()">Reload review</button></template>
    <p v-else-if="!review">Checking receipt…</p>
    <template v-else>
      <h3><CircleCheck v-if="review.state==='resolved'" :size="17"/><FileSearch v-else-if="review.state==='action'" :size="17"/><CircleAlert v-else :size="17"/>
        {{review.state==='resolved' ? 'Resolved' : review.state==='action' ? 'Confirm seller' : 'Evidence needed'}}
      </h3>
      <p>{{review.message}}</p>
      <router-link v-if="review.reference" class="pay-link" :to="{path:'/payments',query:{search:'MR-'+id.padStart(6,'0')}}">View payment · {{review.reference}}</router-link>
      <form v-if="review.state==='action'" @submit.prevent="check(true)">
        <strong>{{review.business_name}}</strong>
        <small>Contract #{{review.contract_id}} · version {{review.version}} at collection</small>
        <dl>
          <div><dt>Sale</dt><dd>{{money(review.gross,review.currency)}}</dd></div>
          <div v-if="review.fee"><dt>Recorded fee</dt><dd>{{money(review.fee,review.currency)}}</dd></div>
          <div><dt>Seller earnings</dt><dd>{{money(review.net,review.currency)}}</dd></div>
        </dl>
        <p>Updates the report only. No payment or wallet movement.</p>
        <label>Reason for confirmation<textarea v-model="reason" rows="2" required minlength="8" maxlength="500" placeholder="Which records did you check?"></textarea></label>
        <button class="btn btn-primary" :disabled="busy || reason.trim().length < 8">{{busy?'Saving…':'Confirm seller and update report'}}</button>
      </form>
    </template>
  </section>
</template>

<style scoped>
.receipt-review {background:var(--warning-bg);border:1px solid var(--warning-border);border-radius:12px;padding:16px;font-size:14px;overflow-wrap:anywhere}
.receipt-review.resolved {background:var(--positive-bg);border-color:var(--positive-border)}
h3 {display:flex;gap:7px;align-items:center;margin:0;color:var(--warning-ink);font-size:15px}
.resolved h3 {color:var(--positive-ink)}
p,small {display:block;margin:6px 0;color:var(--text-secondary);line-height:1.5}
dl div {display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
dd {margin:0;font-weight:600}
form {margin-top:12px}
textarea {margin:6px 0 10px;padding:10px;width:100%;box-sizing:border-box;resize:vertical;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font:inherit}
button {min-height:42px;white-space:normal}
</style>
