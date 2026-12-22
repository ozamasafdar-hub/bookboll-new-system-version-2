<script setup>
import { computed, ref, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowRight, RefreshCw, MapPin, ShieldCheck } from 'lucide-vue-next'
import { checkoutSession, endCheckoutSession, setCheckoutSession } from '../bookingSession.js'
import { apiFetch } from '../../lib/api.js'
import { activeBrand } from '../../lib/brand.js'
import { useSeo } from '../../lib/seo.js'
import { appLang } from '../../lib/autoTranslate.js'
import { fmt12 } from '../../lib/slots.js'
import { paymentOutcome } from '../../events/checkout/attempt.js'
import CheckoutArt from '../../events/checkout/CheckoutArt.vue'

useSeo({ title: 'Payment status', description: 'Review your booking payment.', path: '/payment/cancel' })
const router = useRouter()
const route = useRoute()
const id = String(route.query.checkout_session || '')
const draft = computed(() => id && checkoutSession.value?.paymentSessionId === id ? checkoutSession.value : null)
const outcome = ref(id ? 'checking' : 'missing')
const listing = ref(null)
const arabic = computed(() => appLang.value === 'ar')
const t = (en, ar) => arabic.value ? ar : en
const title = computed(() => ({
  checking: t('Checking your payment', 'جارٍ التحقق من الدفع'),
  unknown: t('Payment status unavailable', 'تعذّر التحقق من حالة الدفع'),
  missing: t('Checkout closed', 'أُغلقت صفحة الدفع'),
  retry: t('Payment cancelled', 'أُلغي الدفع'),
  open: t('Checkout is still open', 'لا تزال جلسة الدفع مفتوحة'),
})[outcome.value])

// Older drafts store an English summary. Use the venue-local selection
// directly for Arabic, keeping the same first time and day count.
const whenLabel = computed(() => {
  const saved = draft.value
  if (!saved || !arabic.value) return saved?.whenLabel
  const dates = Object.keys(saved.selectionByDate || {}).filter(date => saved.selectionByDate[date]?.length).sort()
  if (!dates.length) return saved.whenLabel
  const first = new Date(dates[0] + 'T12:00:00').toLocaleDateString('ar', { weekday: 'short', day: 'numeric', month: 'short' })
  const start = saved.selectionByDate[dates[0]].map(slot => slot.start_time).sort()[0]
  const time = fmt12(start).replace('AM', 'ص').replace('PM', 'م')
  return [first, time, dates.length > 1 && 'عدد الأيام ' + dates.length].filter(Boolean).join(' · ')
})

async function check(abandon = false) {
  if (!id) return
  outcome.value = 'checking'
  try {
    const result = await apiFetch('/customer/payments/checkout-session/' + encodeURIComponent(id) + (abandon ? '/abandon' : ''),
      { method: abandon ? 'POST' : 'GET', query: { brand_owner: activeBrand.value?.ownerUserId }, timeout: 20000 })
    const data = result.success && result.data
    const state = paymentOutcome(data)
    if (state === 'verify') return router.replace({ path: '/thank-you', query: { checkout_session: id } })
    listing.value = data?.listing_id
    outcome.value = state
    if (state === 'retry' && abandon) retry()
  } catch { outcome.value = 'unknown' }
}

function retry() {
  if (outcome.value !== 'retry') return
  const saved = draft.value
  if (saved) {
    setCheckoutSession({ ...saved, paymentSessionId: null, attempt: null, recheck: true })
    return router.replace('/listings/' + encodeURIComponent(saved.listingId))
  }
  router.replace(listing.value ? '/listings/' + encodeURIComponent(listing.value) : '/venues')
}

async function release() {
  if (draft.value && outcome.value === 'retry') await endCheckoutSession()
  router.replace('/venues')
}
onMounted(() => check())
</script>

<template>
  <section class="payment-return" aria-live="polite" :dir="arabic ? 'rtl' : undefined" :data-no-translate="arabic ? '' : undefined">
    <CheckoutArt scene="02C" class="card-art" />
    <h1>{{ title }}</h1>
    <p v-if="outcome === 'checking'">{{ t('Please wait while we check the original checkout.', 'يُرجى الانتظار ريثما نتحقق من عملية الدفع الأصلية.') }}</p>
    <p v-else-if="outcome === 'open'">{{ t('Close the original payment session before changing your times. We’ll verify its status first.', 'أغلق جلسة الدفع الأصلية قبل تعديل المواعيد. سنتحقق من حالتها أولاً.') }}</p>
    <p v-else-if="outcome === 'retry'">{{ draft ? t('We saved your times and quantities. We’ll check availability again before you continue.', 'حفظنا مواعيدك وعدد الحجوزات. سنتحقق من توفرها مجددًا قبل المتابعة.') : t('This payment session has expired.', 'انتهت مهلة جلسة الدفع هذه.') }}</p>
    <p v-else>{{ t('Check your bookings before starting another payment.', 'راجع حجوزاتك قبل بدء عملية دفع أخرى.') }}</p>
    <div v-if="draft" class="draft">
      <strong><bdi>{{ draft.listingName }}</bdi></strong>
      <span><MapPin :size="15" /> <bdi>{{ draft.locationName }}</bdi></span>
      <span>{{ whenLabel }}</span>
      <strong><template v-if="arabic">عدد الحجوزات {{ draft.slotCount }}</template><template v-else>{{ draft.slotCount }} {{ draft.slotCount === 1 ? 'slot' : 'slots' }}</template> · <bdi dir="ltr">{{ draft.currency }} {{ draft.total.toLocaleString() }}</bdi></strong>
    </div>
    <button v-if="outcome === 'open'" @click="check(true)"><ShieldCheck :size="18" /> {{ t('Close checkout and review times', 'إغلاق جلسة الدفع ومراجعة المواعيد') }}</button>
    <button v-else-if="outcome === 'retry'" @click="retry">{{ draft ? t('Recheck my times', 'التحقق من مواعيدي مجددًا') : t('Choose times', 'اختيار المواعيد') }} <ArrowRight class="next" :size="18" /></button>
    <button v-if="['open', 'unknown'].includes(outcome)" :class="{ quiet: outcome === 'open' }" @click="check()"><RefreshCw :size="17" /> {{ t('Check status', 'تحقق من الحالة') }}</button>
    <button v-if="outcome === 'retry' && draft" class="quiet" @click="release">{{ t('Release my slots', 'التخلي عن مواعيدي المحجوزة مؤقتًا') }}</button>
    <router-link v-if="outcome !== 'checking'" to="/my-bookings">{{ t('My bookings', 'حجوزاتي') }}</router-link>
  </section>
</template>

<style scoped>
.payment-return { width:100%; max-width:500px; margin:24px auto 120px; border:1px solid var(--border); border-radius:24px; padding:24px; background:linear-gradient(var(--brand-tint),var(--surface) 44%); color:var(--text); text-align:center; }
.payment-return[dir=rtl] h1 { letter-spacing:normal; }
.payment-return[dir=rtl] .next { transform:scaleX(-1); }
.card-art { width:154px; margin:auto; }
h1 { margin:14px 0 8px; font-size:25px; letter-spacing:-.04em; }
p,.draft { font-size:14px; color:var(--text-secondary); line-height:1.55; margin:0 0 18px; }
.draft { display:grid; text-align:start; gap:6px; padding:16px; background:var(--bg); border:1px solid var(--border); border-radius:14px; overflow-wrap:anywhere; }
strong { color:var(--text); }
span,button,a { display:flex; gap:8px; align-items:center; }
button,a { width:100%; justify-content:center; min-height:46px; margin-top:10px; border:none; cursor:pointer; font:inherit; font-size:14px; font-weight:700; border-radius:12px; padding:10px; }
button { background:var(--brand); color:var(--brand-on,#fff); }
.quiet { color:var(--brand-ink); background:var(--brand-tint); }
a { color:var(--brand-ink); }
</style>
