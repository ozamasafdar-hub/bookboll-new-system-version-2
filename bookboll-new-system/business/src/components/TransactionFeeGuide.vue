<script setup>
import { publicFeeTypes, formatFee } from '../lib/publicFeeTypes.js'
defineProps({ rates: { type: Object, required: true } })
</script>

<template>
  <section class="fee-guide" aria-label="Transaction fees">
    <h2>Transaction fees</h2>
    <p>These are the global defaults on Free and Premium. Your dashboard shows the rate agreed for each listing.</p>
    <dl class="fee-rates">
      <div v-for="fee in publicFeeTypes" :key="fee.key">
        <dt>{{ fee.label }}</dt><dd><strong>{{ formatFee(rates[fee.key]) }}</strong><span>{{ fee.basis }}</span></dd>
      </div>
    </dl>
    <dl class="fee-rules">
      <div><dt>Full online payments</dt><dd>Your online wallet shows the customer’s payment, Bookboll’s fee, the actual Stripe fee and your net earnings. The same calculation applies to each online membership payment, including renewals and payments by link or QR code.</dd></div>
      <div><dt>Deposit and pay on arrival</dt><dd>Choose a percentage or fixed deposit for the listing. Bookboll takes the agreed fee and covers Stripe’s deposit charge. The rest goes to your online wallet. Collect the balance on arrival or online. Stripe charges apply to an online balance payment.</dd></div>
      <div><dt>Staff-created offline bookings</dt><dd>Your wallet is charged when your team creates the booking, even if the customer pays later. Cancelling a booking keeps the original fee. Use the venue or listing schedule to block time for free.</dd></div>
      <div><dt>Offline membership payments</dt><dd>Record the amount you collect in person. The wallet fee applies to that amount each time, including a payment against a renewal. Adding an unpaid member is free.</dd></div>
      <div><dt>Approved cash-on-arrival bookings</dt><dd>When Bookboll enables full payment on arrival at customer checkout, the customer pays you directly and the booking carries no platform fee.</dd></div>
    </dl>
  </section>
</template>

<style scoped>
.fee-guide { color:#173a32; margin:32px 0; }
.fee-guide h2 { font-size:clamp(22px,3vw,30px); margin:0 0 8px; }
.fee-guide p, .fee-guide dd { font-size:14px; line-height:1.55; }
.fee-guide p { margin:0 0 20px; color:#476359; }
.fee-rates { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); border-block:1px solid #bccdc4; margin:0; }
.fee-rates div { padding:16px 12px; background:#f3f7f3; }
.fee-rates dt, .fee-rules dt { font-weight:700; }
.fee-rates dd, .fee-rules dd { margin:4px 0 0; }
.fee-rates strong { display:block; font-size:26px; line-height:1.25; font-variant-numeric:tabular-nums; color:#075e54; }
.fee-rates span { display:block; font-size:12px; margin-top:4px; }
.fee-rules { margin:18px 0 0; }
.fee-rules div { display:grid; grid-template-columns:minmax(130px,1fr) 3fr; gap:16px; padding:10px 0; border-bottom:1px solid #dbe6df; }
.fee-rules dd { margin:0; }
@media(max-width:700px) { .fee-rates { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media(max-width:560px) { .fee-rules div { grid-template-columns:1fr; gap:3px; } }
</style>
