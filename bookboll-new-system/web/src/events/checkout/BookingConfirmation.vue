<script setup>
import { computed, ref, watch } from 'vue'
import {
  ArrowRight, CalendarCheck, CalendarDays, CircleAlert, CircleCheck, Clock3, CreditCard, Home, KeyRound,
  ListChecks, LoaderCircle, MapPin, Plus, RefreshCw, Share2, TicketCheck, Trophy, Wallet,
} from 'lucide-vue-next'
import { recoverBookingOrder, groupBookingTimes, venueDay, venueTime, canShareBooking } from '../../lib/bookingOrder.js'
import { apiFetch } from '../../lib/api.js'
import { trackBookingConversion } from '../../lib/bookingConversions.js'
import { checkoutSession as heldCheckout, endCheckoutSession } from '../../customer/bookingSession.js'
import { customer, isCustomer } from '../../lib/customerSession.js'
import { ensureSignedIn } from '../../lib/authGate.js'
import { appLang } from '../../lib/autoTranslate.js'
import { activeBrand, isWhiteLabel, isPreviewEnvironment } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
import { useBookingRewards } from '../../customer/providerRewards.js'
import { appPromptContext } from '../../lib/mobileApps.js'
import AppDownloadCard from '../../components/AppDownloadCard.vue'
import CheckoutArt from './CheckoutArt.vue'
import BookingInvites from '../invitations/BookingInvites.vue'
import InvitationEntry from '../invitations/InvitationEntry.vue'

const props = defineProps({
  bookingIds: [Array, Number, String],
  checkoutSession: [String, Array],
  listingId: [String, Number],
})
defineEmits(['book-more'])

const arabic = computed(() => appLang.value === 'ar')
const t = (en, ar) => arabic.value ? ar : en
const order = ref({ status: 'checking' })
const retry = ref(0)
const choosing = ref(false)
const rows = computed(() => order.value.rows || [])
const groups = computed(() => groupBookingTimes(rows.value))
const ready = computed(() => order.value.status === 'confirmed')
const awaitingVenue = computed(() => order.value.status === 'pending' && rows.value.length > 0 &&
  rows.value.every(row => row.paymentMethod === 'cash_on_arrival'))
const eventInvites = typeof location !== 'undefined' && isPreviewEnvironment(location.hostname) && !isEmbedded()
const shareable = computed(() => (ready.value || order.value.status === 'changed') && rows.value.some(canShareBooking))
const rewardLabel = useBookingRewards(() => rows.value.length > 0)
const appContext = computed(() => ready.value ? appPromptContext({
  audience: 'customer', signedIn: isCustomer.value, completed: true, whiteLabel: isWhiteLabel.value, embedded: isEmbedded(),
}) : null)

watch([() => customer.value?.id, () => activeBrand.value?.ownerUserId, () => props.bookingIds,
  () => props.checkoutSession, () => props.listingId, retry],
async ([account, brandOwner, bookingIds, sessionId, listingId], previous, invalidate) => {
  let stale = false
  invalidate(() => { stale = true })
  choosing.value = false
  order.value = { status: account ? 'checking' : 'signin' }
  if (!account) return
  try {
    const result = await recoverBookingOrder({
      sessionId, bookingIds, listingId, brandOwner, apiFetch, trackBookingConversion,
      isCurrent: () => !stale,
      onSettled: id => {
        // A separate tab might already be holding a different checkout.
        if (heldCheckout.value?.paymentSessionId === id) void endCheckoutSession()
      },
    })
    if (!stale) order.value = result
  } catch {
    if (!stale) order.value = { status: 'unknown' }
  }
}, { immediate: true })

const status = computed(() => {
  switch (order.value.status) {
    case 'confirmed': return {
      icon: CircleCheck, tone: 'good', label: t('Confirmed', 'تم التأكيد'),
      title: rows.value.length === 1 ? t('You’re booked!', 'تم حجزك!') : t('Your bookings are confirmed', 'تم تأكيد حجوزاتك'),
      note: t('Keep your booking details handy for arrival.', 'احتفظ بتفاصيل حجزك لتظهرها عند الوصول.'),
    }
    case 'signin': return {
      icon: KeyRound, label: t('Private booking', 'حجز خاص'),
      title: t('Sign in to view this booking', 'سجّل الدخول لعرض هذا الحجز'),
      note: t('Use the account you booked with.', 'استخدم الحساب الذي أجريت الحجز من خلاله.'),
    }
    case 'checking': return {
      icon: LoaderCircle, label: t('Checking status', 'جارٍ التحقق'),
      title: t('Checking your booking…', 'جارٍ التحقق من حجزك…'),
      note: t('Please wait before trying another payment.', 'يُرجى الانتظار قبل محاولة الدفع مرة أخرى.'),
    }
    case 'pending': return awaitingVenue.value ? {
      icon: Clock3, tone: 'warn', label: t('Booking requested', 'تم طلب الحجز'),
      title: t('Waiting for the venue', 'بانتظار موافقة الموقع'),
      note: t('The venue still needs to confirm your request. You’ll pay on arrival.', 'ما زال طلبك بانتظار التأكيد. يمكنك الدفع عند الوصول.'),
    } : {
      icon: Clock3, tone: 'warn', label: t('Pending', 'قيد الانتظار'),
      title: t('Waiting for confirmation', 'بانتظار التأكيد'),
      note: t('Check again in a moment. Please don’t pay again.', 'تحقق مرة أخرى بعد قليل. يُرجى عدم الدفع مرة أخرى.'),
    }
    case 'changed': return {
      icon: CircleAlert, tone: 'warn', label: t('Updated', 'تم التحديث'),
      title: t('Your bookings have changed', 'تغيّرت حجوزاتك'),
      note: t('Check the current status of each booking below.', 'تحقق من الحالة الحالية لكل حجز أدناه.'),
    }
    case 'expired':
    case 'cancelled': return {
      icon: CircleAlert, tone: 'bad', label: t('Closed', 'مغلق'),
      title: order.value.status === 'expired' ? t('This checkout expired', 'انتهت مهلة الدفع') : t('Booking cancelled', 'أُلغي الحجز'),
      note: t('Check My bookings for your latest reservations.', 'راجع حجوزاتي لمعرفة آخر حجوزاتك.'),
    }
    default: return {
      icon: CircleAlert, tone: 'warn', label: t('Status unavailable', 'الحالة غير متاحة'),
      title: t('We couldn’t verify this booking', 'تعذّر التحقق من هذا الحجز'),
      note: t('Check My bookings before making another payment.', 'راجع حجوزاتي قبل إجراء أي دفعة أخرى.'),
    }
  }
})

function bookingLabel(row) {
  switch (row.booking_status) {
    case 'confirmed': return t('Confirmed', 'مؤكد')
    case 'completed': return t('Completed', 'مكتمل')
    case 'cancelled': case 'canceled': return t('Cancelled', 'ملغى')
    case 'refunded': return t('Refunded', 'مسترد')
    default: return t('Pending', 'قيد الانتظار')
  }
}
function paymentLabel(row) {
  switch (row.payment_status) {
    case 'paid': return t('Paid', 'مدفوع')
    case 'partial': return t('Deposit paid', 'تم دفع العربون')
    case 'refunded': return t('Refunded', 'مسترد')
    case 'cancelled': return t('Cancelled', 'ملغى')
    default: return row.paymentMethod === 'cash_on_arrival' || (row.due > 0 && row.booking_status === 'confirmed')
      ? t('Pay at venue', 'الدفع في الموقع') : t('Payment pending', 'بانتظار الدفع')
  }
}

const entryRules = computed(() => Array.from(new Set(rows.value.map(row => row.entryRule).filter(Boolean))))
const totals = computed(() => {
  const currencies = new Set(rows.value.map(row => row.currency))
  return Array.from(currencies, currency => {
    const bookings = rows.value.filter(row => row.currency === currency)
    const sum = key => bookings.every(row => Number.isFinite(row[key]))
      ? bookings.reduce((total, row) => total + row[key], 0) : null
    return { currency, total: sum('total'), paid: sum('paid'), due: sum('due'), credit: sum('credit') }
  })
})
function money(amount, currency) {
  const units = Number(amount).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 3 })
  return [currency, units].filter(Boolean).join(' ')
}
</script>

<template>
  <section class="receipt" :data-no-translate="arabic ? '' : undefined" :dir="arabic ? 'rtl' : undefined">
    <header class="receipt-hero" :class="status.tone">
      <div class="hero-copy">
        <div role="status" aria-atomic="true">
          <span class="tag"><component :is="status.icon" :size="16" aria-hidden="true" />{{ status.label }}</span>
          <h1>{{ status.title }}</h1>
          <p>{{ status.note }}</p>
        </div>
        <p v-if="shareable && eventInvites">{{arabic?'يمكن للاعبين الانضمام أدناه وعرض الحجز عند الدخول.':'Players can join below and show this booking at the venue.'}}</p>
        <div class="actions">
          <button v-if="shareable && !eventInvites" type="button" class="action primary" aria-haspopup="dialog" @click="choosing = true">
            <Share2 :size="17" />{{ eventInvites ? t('Share free link','مشاركة الرابط المجاني') : t('Share link', 'مشاركة الرابط') }}
          </button>
          <button v-else-if="order.status === 'signin'" type="button" class="action primary" @click="ensureSignedIn()">
            <KeyRound :size="17" />{{ t('Sign in', 'تسجيل الدخول') }}
          </button>
          <button v-else-if="['unknown', 'pending'].includes(order.status)" type="button" class="action primary" @click="retry++">
            <RefreshCw :size="17" />{{ t('Check status', 'تحقق من الحالة') }}
          </button>
          <router-link v-if="order.status === 'expired' && heldCheckout?.paymentSessionId === props.checkoutSession"
            class="action primary" :to="{ path: '/payment/cancel', query: { checkout_session: props.checkoutSession } }">
            <RefreshCw :size="17" />{{ t('Review times', 'مراجعة المواعيد') }}
          </router-link>
          <router-link v-if="!['checking', 'signin'].includes(order.status)" class="action" :to="{path:arabic?'/ar/my-bookings':'/my-bookings',query:order.rows?.[0]?.id ? {order:order.rows[0].id} : {}}">
            <CalendarCheck :size="17" />{{ t('My bookings', 'حجوزاتي') }}
          </router-link>
        </div>
      </div>
      <CheckoutArt v-if="ready || awaitingVenue" class="ticket-art" :scene="ready ? '02D' : '02A'" aria-hidden="true" />
    </header>

    <div v-if="rows.length" class="order-grid">
      <section class="panel">
        <h2><span class="icon"><TicketCheck :size="20" /></span>{{ t('Your bookings', 'حجوزاتك') }} <span class="count">{{ rows.length }}</span></h2>
        <article v-for="{ first, key, units } in groups" :key="key" class="window">
          <div class="when">
            <CalendarDays :size="16" /><time :datetime="first.booking_date">{{ venueDay(first.booking_date, arabic) }}</time>
            <bdi dir="ltr">{{ venueTime(first, arabic) }}</bdi>
            <span v-if="units.length > 1" dir="ltr" class="count">× {{ units.length }}</span>
          </div>
          <h3 data-no-translate>{{ first.listingName }}</h3>
          <p class="venue"><MapPin :size="15" /><bdi data-no-translate>{{ first.locationName }}</bdi><bdi v-if="first.timezone" data-no-translate>{{ first.timezone }}</bdi></p>
          <details :open="!eventInvites && units.length <= 2">
            <summary><ListChecks :size="15" />{{ t('Booking references', 'أرقام الحجوزات') }} ({{ units.length }})</summary>
            <div v-for="row in units" :key="row.id" class="unit">
              <strong data-no-translate dir="ltr">{{ row.bookingRef }}</strong>
              <bdi dir="ltr">{{ money(row.total, row.currency) }}</bdi>
              <span class="unit-info">
                <span :class="canShareBooking(row) ? 'good' : 'warn'">{{ bookingLabel(row) }}</span>
                <span>{{ paymentLabel(row) }}</span>
                <span v-if="row.due > 0 && canShareBooking(row)">{{ t('Due', 'المتبقي') }} <bdi dir="ltr">{{ money(row.due, row.currency) }}</bdi></span>
              </span>
              <router-link v-if="rewardLabel(row.id)" class="reward" to="/my-wallet/rewards">
                <Trophy :size="14" />{{ rewardLabel(row.id) }}<ArrowRight :size="14" />
              </router-link>
            </div>
          </details>
          <BookingInvites v-if="eventInvites && shareable && !first.gameSize" :bookings="units"/>
        </article>
        <div v-if="eventInvites && shareable && rows[0].gameSize" class="game-share"><BookingInvites :bookings="rows"/></div>
      </section>
      <aside>
        <section v-if="ready || awaitingVenue" class="panel">
          <h2><span class="icon"><CreditCard :size="19" /></span>{{ t('Payment summary', 'ملخص الدفع') }}</h2>
          <dl v-for="sum in totals" :key="sum.currency">
            <div><dt>{{ t('Booking total', 'إجمالي الحجز') }}</dt><dd>{{ money(sum.total, sum.currency) }}</dd></div>
            <div v-if="sum.paid !== null"><dt>{{ t('Paid', 'المدفوع') }}</dt><dd>{{ money(sum.paid, sum.currency) }}</dd></div>
            <div v-if="sum.credit > 0"><dt><Wallet :size="14" />{{ t('Includes booking credit', 'منها رصيد حجز') }}</dt><dd>{{ money(sum.credit, sum.currency) }}</dd></div>
            <div v-if="sum.due !== null" class="balance" :class="sum.due > 0 ? 'warn' : 'good'">
              <dt>{{ t('Due at venue', 'المتبقي عند الوصول') }}</dt><dd>{{ money(sum.due, sum.currency) }}</dd>
            </div>
          </dl>
        </section>
        <section v-if="ready" class="panel entry">
          <h2><span class="icon"><KeyRound :size="18" /></span>{{ t('Venue entry', 'دخول الموقع') }}</h2>
          <p v-for="rule in entryRules" :key="rule">{{ rule }}</p>
          <p v-if="!entryRules.length">{{ t('Show your booking reference to staff if asked. Sharing the schedule does not give a player an entry pass.', 'أظهر رقم الحجز للموظفين عند الطلب. مشاركة المواعيد لا تمنح اللاعب تصريح دخول.') }}</p>
        </section>
        <div class="actions">
          <button v-if="ready" type="button" class="action" @click="$emit('book-more')">
            <Plus :size="16" />{{ t('Book another', 'حجز آخر') }}
          </button>
          <router-link class="action" to="/"><Home :size="16" />{{ t('Home', 'الرئيسية') }}</router-link>
        </div>
      </aside>
    </div>
    <AppDownloadCard v-if="appContext" :account-id="customer?.id" audience="customer" :context="appContext" />
    <InvitationEntry v-if="choosing && shareable" :bookings="rows" @close="choosing = false" />
  </section>
</template>

<style scoped>
.receipt {
  grid-column: 1 / -1; width: 100%; max-width: 960px; margin-inline: auto; padding-bottom: 32px;
  color: var(--text); container-type: inline-size; line-height: 1.55; font-size: 14px; text-align: start;
}
.receipt :is(h1,h2,h3,p,dd,dl) { margin: 0; }
.receipt :is(h1,h2,h3,bdi,dd,strong,p) { overflow-wrap: anywhere; }
.receipt :deep(svg) { flex-shrink: 0; }
.receipt-hero, .panel { border: 1px solid var(--border); border-radius: 20px; background: var(--surface); box-shadow: var(--shadow-sm); }
.receipt-hero {
  --tone: var(--brand-ink); --wash: var(--brand-tint); position: relative; display: flex; align-items: center;
  justify-content: space-between; gap: 20px; padding: 28px 32px;
  background: linear-gradient(110deg, var(--surface) 10%, var(--wash));
}
.good { --tone: var(--success-ink); --wash: var(--success-bg); }
.warn { --tone: var(--warning-ink); --wash: var(--warning-bg); }
.bad { --tone: var(--danger-ink); --wash: var(--danger-bg); }
.ticket-art { flex: none; width: min(30%, 244px); margin-inline-end: 3%; }
.hero-copy { min-width: 0; }
.receipt h1 { font-size: clamp(23px, 4.1cqi, 32px); line-height: 1.18; letter-spacing: -.03em; text-wrap: balance; margin: 10px 0 6px; }
.receipt p { color: var(--text-secondary); }
.actions, .action, h2, .tag, .icon, .when, .venue, .unit-info, .reward, dt { display: flex; align-items: center; gap: 8px; }
.actions, .when, .venue, .unit-info { flex-wrap: wrap; }
.receipt-hero .actions:not(:empty) { margin-top: 18px; }
.action {
  min-height: 44px; gap: 8px; padding: 9px 15px; font: inherit; font-weight: 650; justify-content: center;
  background: var(--surface); color: var(--text); border: 1px solid var(--border); border-radius: 12px; text-decoration: none; cursor: pointer;
}
.action.primary { color: var(--brand-on); background: var(--brand); border-color: var(--brand); }
.action:hover { border-color: var(--brand-ink); box-shadow: var(--shadow); }
.tag, .count { border-radius: 30px; font-size: 13px; font-weight: 700; padding: 4px 10px; }
.tag { width: fit-content; color: var(--tone); background: var(--wash); border: 1px solid color-mix(in srgb, var(--tone) 22%, transparent); }
.count { font-variant-numeric: tabular-nums; padding-block: 2px; background: var(--brand-tint); color: var(--brand-ink); }
.order-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(265px, 1fr); gap: 16px; align-items: start; margin-top: 16px; }
aside { display: grid; gap: 16px; }
.receipt h2 { font-size: 17px; font-weight: 700; gap: 10px; padding: 16px 20px; border-bottom: 1px solid var(--border); }
.icon { width: 36px; height: 36px; border-radius: 11px; justify-content: center; background: var(--brand-tint); color: var(--brand-ink); }
.entry p, .window { padding: 18px 20px; }
.game-share {padding:6px 20px 18px;border-top:1px dashed var(--border-strong)}
.window + .window { border-top: 1px dashed var(--border-strong); }
.when { color: var(--brand-ink); font-size: 13px; font-weight: 700; gap: 6px 10px; }
.receipt h3 { margin-block: 6px 3px; font-size: 16px; line-height: 1.4; }
.venue { font-size: 13px; gap: 2px 6px; }
.venue bdi + bdi { color: var(--text-muted); }
summary { font-weight: 600; font-size: 13px; color: var(--brand-ink); padding-block: 11px; cursor: pointer; }
summary svg { vertical-align: text-bottom; margin-inline-end: 5px; }
.unit {
  padding: 10px 12px; display: grid; grid-template-columns: 1fr auto; gap: 6px;
  background: var(--canvas); font-size: 13px; border-radius: 10px; font-variant-numeric: tabular-nums;
}
.unit + .unit { margin-top: 5px; }
.unit-info, .reward { grid-column: 1 / -1; font-size: 12px; }
.unit-info { gap: 4px 9px; color: var(--text-secondary); }
.unit-info span:first-child { font-weight: 700; color: var(--tone); }
.reward { color: var(--brand-ink); font-weight: 650; }
.receipt dl { padding: 18px 20px; }
dl > div { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
dl > div + div { margin-top: 10px; }
dt { color: var(--text-secondary); }
dd { font-weight: 700; font-variant-numeric: tabular-nums; direction: ltr; }
dl > .balance { background: var(--wash); color: var(--tone); margin: 14px -6px -4px; padding: 12px; border-radius: 12px; }
.balance dt { color: inherit; font-weight: 650; }
@container (max-width: 690px) {
  .order-grid { grid-template-columns: 1fr; gap: 12px; margin-top: 12px; }
  .receipt-hero { padding: 20px; }
  .ticket-art { width: 25%; margin: 0; }
  .receipt h2, .window, .entry p, .receipt dl { padding: 14px 16px; }
}
@container (max-width: 510px) {
  .ticket-art { position: absolute; top: 4px; inset-inline-end: 15px; width: min(30%, 98px); }
  .receipt-hero:has(.ticket-art) h1 { margin-top: 22px; }
  .receipt-hero:has(.ticket-art) .tag { max-width:66%; }
  .action { flex: 1 1 auto; padding-inline: 9px; font-size: 13px; }
  .receipt-hero { padding: 18px 16px; }
  .unit { grid-template-columns: 1fr; }
}
</style>
