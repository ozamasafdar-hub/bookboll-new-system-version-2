<script setup>
import { computed, ref } from 'vue'
import { ArrowUpRight, Download, Share2 } from 'lucide-vue-next'
import { API_BASE, getAdminToken } from '../lib/api.js'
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
const working = ref(false),
  status = ref(''),
  shareOptions = ref(false)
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
async function copyDetails() {
  try {
    await navigator.clipboard.writeText(receiptText.value)
    status.value = 'Receipt details copied.'
  } catch {
    status.value = 'Select and copy the receipt details below.'
  }
}
const wallet = computed(() => props.receipt.wallet_record)
const payment = computed(() =>
  props.receipt.payment_id
    ? { payment: props.receipt.payment_id }
    : { memberReceipt: props.receipt.id, member: props.member.id },
)
async function documentAction(share) {
  if (working.value) return
  working.value = true
  status.value = ''
  try {
    const result = await fetch(
      API_BASE + '/admin/provider-members/' + props.member.id + '/payments/' + props.receipt.id + '/receipt',
      {
        headers: { Authorization: 'Bearer ' + getAdminToken(), from: 'admin-web', Accept: 'application/pdf' },
      },
    )
    if (!result.ok || !result.headers.get('Content-Type')?.includes('application/pdf'))
      throw Error('The receipt could not be downloaded. Try again.')
    const file = new File([await result.blob()], 'membership-receipt-' + props.receipt.id + '.pdf', {
      type: 'application/pdf',
    })
    if (share && navigator.canShare?.({ files: [file] })) {
      try {
        await navigator.share({ files: [file], title: 'Membership payment receipt' })
        return
      } catch (e) {
        if (e.name === 'AbortError') return
        if (e.name !== 'NotAllowedError') throw e
      }
    }
    if (share) {
      shareOptions.value = true
      return
    }
    const url = URL.createObjectURL(file),
      link = document.createElement('a')
    link.href = url
    link.download = file.name
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 30000)
    status.value = 'Receipt downloaded.'
  } catch (e) {
    status.value = e.message || 'The receipt is unavailable.'
  } finally {
    working.value = false
  }
}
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
      v-if="wallet && (can(CAP.VIEW_WALLET) || can(CAP.MANAGE_PAYOUTS))"
      :to="{
        path: '/payment-setup',
        query: { business: wallet.business, wallet: wallet.wallet, entry: wallet.id },
      }"
      >Wallet entry #{{ wallet.id }}<ArrowUpRight
    /></router-link>
    <template v-if="documents"
      ><button type="button" :disabled="working" @click="documentAction(false)">
        <Download />Download receipt</button
      ><button type="button" :disabled="working" @click="documentAction(true)">
        <Share2 />Share receipt
      </button>
      <div v-if="shareOptions" class="receipt-share">
        <span>{{ receiptText }}</span
        ><button type="button" @click="copyDetails">Copy receipt details</button
        ><button type="button" @click="documentAction(false)">Save PDF to share</button
        ><button type="button" @click="shareOptions = false">Close</button>
      </div>
      <small v-if="status" role="status">{{ status }}</small></template
    >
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
.receipt-tools > a,
.receipt-tools > button {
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
.receipt-tools small {
  flex-basis: 100%;
}
.receipt-tools :is(a, button):focus-visible {
  outline: 2px solid var(--primary);
}
.receipt-share {
  flex-basis: 100%;
  border-inline-start: 2px solid var(--primary);
  padding: 8px 12px;
  background: var(--bg);
  font-size: 12px;
}
.receipt-share span {
  display: block;
  user-select: all;
}
.receipt-share button {
  color: var(--primary);
  border: 0;
  background: transparent;
  padding: 7px 12px 3px 0;
  cursor: pointer;
}
</style>
