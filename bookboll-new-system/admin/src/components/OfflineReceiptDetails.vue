<script setup>
import { computed, ref, watch } from 'vue'
import { X } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { money, paymentCreationTime } from '../lib/paymentReport.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import TransactionCustomer from './TransactionCustomer.vue'
import ReceiptReview from './ReceiptReview.vue'
import MemberReceiptLinks from './MemberReceiptLinks.vue'

const props = defineProps({ memberId:String, receiptId:String, canReview:Boolean })
const emit = defineEmits(['close','saved'])
const data = ref(null), loading = ref(true), error = ref('')
const methods = {account_credit:'Bookboll credit',cash:'Cash', card_terminal:'Card terminal', bank_transfer:'Bank transfer', other:'Other offline method'}
const receipt = computed(() => data.value?.payments.find(p => String(p.id) === props.receiptId && p.method !== 'stripe'))
const period = computed(() => data.value?.member.charges?.find(c => String(c.id) === String(receipt.value?.charge_id)))
watch(() => [props.memberId,props.receiptId], async ([id], _, cleanup) => {
  let active = true
  cleanup(() => { active = false })
  loading.value = true
  error.value = ''
  data.value = null
  try {
    const result = await apiFetch('/admin/provider-members/' + id)
    if (!active) return
    if (!result.success) throw new Error(result.message || 'Receipt unavailable.')
    data.value = result.data
    if (!receipt.value) error.value = 'This receipt is unavailable.'
  } catch (e) {
    if (active) error.value = e.message
  } finally {
    if (active) loading.value = false
  }
}, {immediate:true})
</script>

<template>
  <Teleport to="body">
    <div class="offline-receipt-backdrop" @click.self="emit('close')">
      <section class="offline-receipt" role="dialog" aria-modal="true" aria-labelledby="offline-receipt-title" v-dialog-focus="()=>emit('close')">
        <header><div><h2 id="offline-receipt-title">{{receipt?.method==='account_credit' ? 'Membership · Bookboll credit' : 'Offline membership payment'}}</h2><small>MR-{{receiptId.padStart(6,'0')}}</small></div>
          <button class="btn" aria-label="Close receipt" @click="emit('close')"><X :size="17"/></button></header>
        <p v-if="loading" role="status">Loading receipt…</p><p v-else-if="error" role="alert">{{error}}</p>
        <template v-else-if="receipt">
          <section><div class="offline-amount"><strong>{{money(receipt.amount,data.member.currency)}}</strong>
            <span class="pay-status" :class="receipt.voided_at?'pay-status-cancelled':'pay-status-paid'">{{receipt.voided_at?'Voided':receipt.method==='account_credit'?'Paid with credit':'Collected offline'}}</span></div>
            <p>{{methods[receipt.method] || receipt.method}} · {{receipt.paid_on}}</p>
            <dl><div><dt>Record created</dt><dd><time v-if="paymentCreationTime(receipt.created_at)" :datetime="receipt.created_at">{{paymentCreationTime(receipt.created_at)}}</time><span v-else>Time unavailable</span></dd></div><div><dt>Membership</dt><dd>{{data.member.program_name}}</dd></div>
              <div v-if="period"><dt>Billing period</dt><dd>{{period.period_start}}<template v-if="period.period_end"> – {{period.period_end}}</template></dd></div>
              <div v-if="receipt.recorded_by_name"><dt>Recorded by</dt><dd>{{receipt.recorded_by_name}}</dd></div>
              <div v-if="receipt.reference"><dt>Reference</dt><dd>{{receipt.reference}}</dd></div>
              <div v-if="receipt.void_reason"><dt>Reason for void</dt><dd>{{receipt.void_reason}}</dd></div></dl>
          </section>
          <ReceiptReview v-if="canReview" :key="receiptId" :id="receiptId" @saved="emit('saved')" />
          <section v-if="receipt.method!=='account_credit'"><h3>Payment breakdown</h3><dl>
              <div><dt>Collected by the business</dt><dd>{{money(receipt.amount,data.member.currency)}}</dd></div>
              <div v-if="Number(receipt.platform_fee)"><dt>Historical offline fee <span v-if="receipt.platform_fee_rate!=null">({{Number(receipt.platform_fee_rate)}}%)</span></dt>
                <dd>{{receipt.platform_fee==null?'No fee recorded':money(receipt.platform_fee,data.member.currency)}}</dd></div>
              <div v-if="receipt.platform_fee!=null && !receipt.voided_at"><dt>Business earnings after fee</dt><dd>{{money(receipt.amount-receipt.platform_fee,data.member.currency)}}</dd></div>
            </dl></section>
          <TransactionCustomer :record="data.contact" />
          <MemberReceiptLinks :member="data.member" :receipt="receipt" current-payment documents />
        </template>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.offline-receipt-backdrop{position:fixed;inset:0;z-index:1200;background:#10233366;display:flex;justify-content:flex-end}
.offline-receipt{width:min(540px,100%);overflow:auto;box-sizing:border-box;background:var(--surface);color:var(--text);padding:clamp(16px,4vw,28px)}
.offline-receipt header,.offline-amount,.offline-receipt dl>div{display:flex;align-items:baseline;justify-content:space-between;gap:16px}
.offline-receipt header{align-items:center}.offline-receipt h2{font-size:20px;margin:0}.offline-receipt h3{font-size:15px;margin:0}
.offline-receipt section{border-top:1px solid var(--border);margin-top:20px;padding-top:20px}.offline-amount strong{font-size:28px}
.offline-receipt dl{margin:12px 0}.offline-receipt dl>div{padding:6px 0;font-size:14px}.offline-receipt dd{margin:0;text-align:end;overflow-wrap:anywhere}
.offline-receipt dt,.offline-receipt small,.offline-receipt p{color:var(--text-muted)}.offline-receipt p{font-size:13px}
</style>
