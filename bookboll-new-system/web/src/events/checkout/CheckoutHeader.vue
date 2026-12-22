<script setup>
import { computed } from 'vue'
import { appLang } from '../../lib/autoTranslate.js'
import { Check, Layers, CreditCard, MapPin, CalendarDays } from 'lucide-vue-next'
import CheckoutArt from './CheckoutArt.vue'

defineProps({ stage: Number, count: Number, listing: String, venue: String, payment: String, busy: Boolean })
defineEmits(['back'])
const arabic = computed(() => appLang.value === 'ar')
const t = (en, ar) => arabic.value ? ar : en
const steps = computed(() => [
  { name: t('Times', 'المواعيد'), title: t('Choose your times', 'اختر مواعيدك'), scene: '02A' },
  { name: t('Review', 'المراجعة'), title: t('Order review', 'مراجعة الحجز'), scene: '02B' },
  { name: t('Payment', 'الدفع'), title: t('Venue payment', 'دفع قيمة الحجز'), scene: '02C' },
])
const paymentNames = {
  'Deposit selected': 'اخترت دفع عربون',
  'Pay on arrival': 'الدفع عند الوصول',
  'Pay online': 'الدفع الإلكتروني',
}
</script>

<template>
  <header class="court-banner" :dir="arabic ? 'rtl' : undefined" :data-no-translate="arabic ? '' : undefined">
    <div class="court-heading">
      <div class="court-tag" aria-live="polite">
        <template v-if="payment"><CreditCard :size="15" /> {{ t(payment, paymentNames[payment] || payment) }}</template>
        <template v-else-if="count"><Layers :size="15" /> <template v-if="arabic">عدد الحجوزات {{ count }}</template><template v-else>{{ count }} {{ count === 1 ? 'booking' : 'bookings' }}</template></template>
        <template v-else><CalendarDays :size="15" /> {{ t('Venue booking', 'حجز المكان') }}</template>
      </div>
      <h1 id="court-title" tabindex="-1">{{ steps[stage].title }}</h1>
      <div class="court-location"><MapPin :size="16" /><span><bdi>{{ listing }}</bdi><template v-if="venue && venue !== listing"> · <bdi>{{ venue }}</bdi></template></span></div>
    </div>
    <CheckoutArt :scene="steps[stage].scene" class="court-picture" />
    <nav :aria-label="t('Booking steps', 'خطوات الحجز')">
      <template v-for="(item, i) in steps" :key="item.scene">
        <i v-if="i" :class="{ complete: i <= stage }" />
        <button type="button" :class="{ reached: i <= stage }" :aria-current="i === stage ? 'step' : undefined"
          :disabled="i >= stage || busy" @click="$emit('back', i)">
          <b><Check v-if="stage > i" :size="15" :stroke-width="3" /><template v-else>{{ i + 1 }}</template></b>
          {{ item.name }}
        </button>
      </template>
    </nav>
  </header>
</template>

<style scoped>
.court-banner {
  position: relative; isolation: isolate; display: grid; align-items: center;
  grid-template-columns: minmax(0, 1fr) clamp(160px,21vw,240px);
  margin: 4px 0 24px; padding: 0 3%; border-radius: 22px; overflow: hidden;
  color: var(--text); border: 1px solid var(--border);
  background: linear-gradient(108deg, var(--surface) 12%, color-mix(in srgb,#0cb9aa 10%,var(--surface)) 65%, color-mix(in srgb,#1ec6b2 24%,var(--surface)));
}
.court-banner::before { content:''; position:absolute; z-index:-1; inset-inline-end:-5%; top:-24%; width:36%; aspect-ratio:1.6; border:2px solid color-mix(in srgb,#3cb9a4 21%,transparent); border-radius:20%; transform:rotate(-22deg); box-shadow:0 0 0 20px #10b9810c,0 0 0 42px #10b98109; }
.court-heading { padding-block: 22px 16px; overflow-wrap:anywhere; }
.court-tag { display:inline-flex; align-items:center; gap:7px; color:var(--brand-ink); font-size:13px; font-weight:750; }
.court-picture { width:100%; mask-image:linear-gradient(90deg,transparent,#000 14%,#000 90%,transparent); }
h1 { font-size:clamp(24px,3vw,34px); letter-spacing:-.035em; line-height:1.1; margin:9px 0; font-weight:750; scroll-margin-top:100px; outline:none; }
.court-banner[dir=rtl] h1 { letter-spacing:normal; line-height:1.35; }
.court-location { display:flex; align-items: center; gap:6px; font-size:14px; color:var(--text-secondary); }
svg { flex-shrink:0; }
nav { grid-column:1/-1; display:flex; align-items:center; gap:14px; padding:6px 3%; margin-inline:-3.3%; background:var(--surface); border-top:1px solid var(--border); }
nav i { flex:1; max-width:84px; height:2px; background:var(--border); }
nav i.complete { background:var(--brand); }
button { display:flex; align-items:center; justify-content:center; gap:7px; padding:0; min-height:44px; border:none; color:var(--text-secondary); background:transparent; font:inherit; font-size:14px; font-weight:650; opacity:1; }
button:enabled { cursor:pointer; }
button:enabled:hover { text-decoration:underline; }
button.reached { color:var(--brand-ink); }
b { background:var(--bg); border:1px solid var(--border); display:grid; place-items:center; border-radius:50%; width:25px; height:25px; font-size:12px; }
.reached b { background:var(--brand); color:var(--brand-on,white); border-color:transparent; }
button[aria-current] { color:var(--text); font-weight:800; }
@media(max-width:640px) {
  .court-banner { grid-template-columns:minmax(0,1fr) 28%; border-radius:16px; margin-bottom:16px; }
  .court-heading { padding:16px 0; }
  h1 { font-size:clamp(20px,5.6vw,26px); }
  .court-location { font-size:12px; align-items:flex-start; }
  nav { gap:5px; padding-block:2px; }
  button { font-size:12px; gap:4px; }
  b { width:20px; height:20px; font-size:11px; }
}
@media(max-width:365px) { nav { justify-content:space-between; } nav i { display:none; } button { font-size:11px; } }
</style>
