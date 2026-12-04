<script setup>
import { computed } from 'vue'
import { ArrowUpRight } from 'lucide-vue-next'
import ReceiptDocumentActions from './ReceiptDocumentActions.vue'
import { shortPaymentRef } from '../lib/paymentReport.js'
import { CAP } from '../lib/permissions.js'
import { useCurrentUser } from '../lib/currentUser.js'
const props = defineProps({
  receipt: { type: Object, required: true },
  member: { type: Object, required: true },
  documents: Boolean,
  currentPayment: Boolean,
})
const { can } = useCurrentUser()
const receiptText = computed(() =>
  [
    'Membership receipt #' + props.receipt.id,
    props.member.name,
    props.member.program_name,
    props.receipt.paid_on,
    props.member.currency + ' ' + Number(props.receipt.amount).toFixed(2),
    props.receipt.voided_at ? 'Voided' : null,
  ]
    .filter(Boolean)
    .join(' · '),
)
const wallet = computed(() => props.receipt.wallet_record)
const payment = computed(() =>
  props.receipt.payment_id
    ? { payment: props.receipt.payment_id }
    : { memberReceipt: props.receipt.id, member: props.member.id },
)
</script>
<template>
  <div class="receipt-tools">
    <router-link
      v-if="!currentPayment && can(CAP.ACCEPT_PAYMENTS)"
      :to="{ path: '/payments', query: payment }"
      >{{ receipt.payment_id ? shortPaymentRef({ id: receipt.payment_id }) : 'Offline receipt #' + receipt.id
      }}<ArrowUpRight
    /></router-link>
    <router-link
      v-if="wallet?.currency === 'AUD' && (can(CAP.VIEW_WALLET) || can(CAP.MANAGE_PAYOUTS))"
      :to="{
        path: '/payment-setup',
        query: { business: wallet.business, wallet: wallet.wallet, entry: wallet.id },
      }"
      >Wallet entry #{{ wallet.id }}<ArrowUpRight
    /></router-link>
    <ReceiptDocumentActions
      v-if="documents"
      :path="'/admin/provider-members/' + member.id + '/payments/' + receipt.id + '/receipt'"
      :filename="'membership-receipt-' + receipt.id + '.pdf'"
      title="Membership payment receipt"
      :description="receiptText"
    />
  </div>
</template>
<style scoped>
.receipt-tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 14px;
  margin-top: 5px;
}
.receipt-tools > a {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 30px;
  background: none;
  border: 0;
  padding: 0;
  color: var(--primary);
  line-height: 1.4;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  text-decoration: none;
}
.receipt-tools svg {
  width: 14px;
  height: 14px;
}
.receipt-tools :is(a, button):focus-visible {
  outline: 2px solid var(--primary);
}
</style>
