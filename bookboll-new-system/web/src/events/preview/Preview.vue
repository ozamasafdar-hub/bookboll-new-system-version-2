<script setup>
import { computed, nextTick, onBeforeUnmount, provide, ref, watch } from 'vue'
import {
  CalendarDays, Moon, Sun, MapPin, Languages, UserRound, Building2, SlidersHorizontal,
  ArrowRight, RotateCcw, Clock3, WifiOff, LockKeyhole, LoaderCircle, UserRoundCog,
  CalendarX2, Users, TimerOff, Check, FlaskConical,
} from 'lucide-vue-next'
import { game } from './fixtures.js'
import MatchScene from './MatchScene.vue'
import SpotArt from './SpotArt.vue'
import MatchReview from './MatchReview.vue'
import VenueView from './VenueView.vue'
import EventSheet from '../components/EventSheet.vue'
import '../components/events.css'
import './preview.css'

const params = new URLSearchParams(location.search)
const arabic = ref(params.get('lang') === 'ar')
const dark = ref(params.has('theme') ? params.get('theme') === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches)
const t = (en, ar) => arabic.value ? ar : en
const roles = computed(() => [
  ['host', t('Host', 'المنظّم'), UserRoundCog], ['player', t('Player', 'اللاعب'), UserRound],
  ['venue', t('Venue', 'الملعب'), Building2],
])
const validRole = () => roles.value.find(([key]) => key === location.hash.slice(1))?.[0] || 'host'
const role = ref(validRole())
const staff = ref('owner')
const venue = computed(() => role.value === 'venue')
const options = ref(false)
const state = ref('ready')
const heading = ref(null)
const extra = ref(false)
const limit = ref(10)
const joined = ref(false)
// Once the host edits the offer, the next rehearsal starts with a fresh checkout.
watch([limit, extra], () => { joined.value = false })
const states = computed(() => ({
  ready: [Check, t('Ready', 'جاهز')],
  loading: [LoaderCircle, t('Loading', 'جارٍ التحميل'), t('Checking the match schedule…', 'نتحقق من جدول المباراة…')],
  empty: [CalendarX2, t('No bookings', 'لا توجد حجوزات'), t('There are no confirmed courts for this date.', 'لا توجد ملاعب مؤكدة لهذا التاريخ.')],
  full: [Users, t('Match full', 'اكتمل العدد'), t('All places are taken. No payment was made.', 'جميع الأماكن محجوزة. لم يتم الدفع.')],
  expired: [TimerOff, t('Invitation expired', 'انتهت صلاحية الدعوة'), t('Ask Omar for a new invitation before joining.', 'اطلب من عمر دعوة جديدة قبل الانضمام.')],
  offline: [WifiOff, t('Offline', 'لا يوجد اتصال'), t('We couldn’t refresh the schedule. Your choices are still here.', 'تعذّر تحديث الجدول. احتفظنا باختياراتك.')],
}))
const sample = computed(() => states.value[state.value])
const isPlayerState = key => ['expired', 'full'].includes(key)
provide('dark', dark)
provide('t', t)
watch([arabic, dark], () => {
  document.documentElement.dir = arabic.value ? 'rtl' : 'ltr'
  document.documentElement.lang = arabic.value ? 'ar' : 'en'
  document.documentElement.style.colorScheme = dark.value ? 'dark' : 'light'
  document.title = t('Bookings & events preview', 'معاينة الحجوزات والفعاليات') + ' · Bookboll'
}, { immediate: true })
function focusTop() {
  nextTick(() => {
    heading.value?.focus({ preventScroll: true })
    window.scrollTo(0, 0)
  })
}
function show(key) {
  state.value = 'ready'
  role.value = key
  focusTop()
}
function changeRole(key) {
  if (location.hash !== '#' + key) history.pushState(null, '', '#' + key)
  show(key)
}
const restore = () => show(validRole())
window.addEventListener('popstate', restore)
onBeforeUnmount(() => window.removeEventListener('popstate', restore))
function setState(key) {
  options.value = false
  if (isPlayerState(key)) changeRole('player')
  if (key === 'empty') changeRole('host')
  state.value = key
  focusTop()
}
function reset() {
  limit.value = 10
  extra.value = joined.value = options.value = false
  staff.value = 'owner'
  changeRole('host')
}
</script>

<template>
  <div class="ev-root" :class="{ 'ev-dark': dark, 'ev-admin': venue }">
    <header class="top">
      <div class="frame top-inner">
        <div class="brand"><img src="/logo.svg" width="35" height="35" alt="" />Bookboll</div>
        <nav :aria-label="t('Preview as', 'المعاينة بصفة')">
          <button v-for="[key,label,icon] of roles" :key="key" type="button" :data-role="key"
            :aria-pressed="role === key" @click="changeRole(key)">
            <component :is="icon" :size="18" aria-hidden="true" />{{ label }}
          </button>
        </nav>
        <div class="preferences">
          <button id="preview-settings" type="button" class="settings-link" aria-haspopup="dialog"
            :aria-label="t('Preview settings', 'إعدادات المعاينة')" @click="options = true">
            <FlaskConical :size="16" aria-hidden="true"/>{{ t('Preview', 'معاينة') }}<SlidersHorizontal :size="14" aria-hidden="true" />
          </button>
          <button id="language" type="button" class="ev-icon" :aria-label="t('العربية', 'English')" @click="arabic = !arabic"><Languages aria-hidden="true" :size="20" /></button>
          <button id="theme" type="button" class="ev-icon" :aria-label="t('Dark mode', 'الوضع الداكن')" :aria-pressed="dark" @click="dark = !dark">
            <component :is="dark ? Sun : Moon" :size="20" aria-hidden="true"/>
          </button>
        </div>
      </div>
    </header>

    <main class="frame">
      <div class="hero">
        <MatchScene :dark="dark" :venue="venue"/>
        <div class="hero-copy">
          <span class="hero-chip">
            <component :is="venue ? Building2 : LockKeyhole" :size="15" aria-hidden="true"/>
            {{ venue ? t('Venue booking', 'حجز الملعب') : t('Private match','مباراة خاصة') }}
          </span>
          <h1 tabindex="-1" ref="heading">{{ t(game.name,'كرة قدم الجمعة') }}</h1>
          <div class="metadata">
            <span><CalendarDays :size="17" aria-hidden="true"/>{{ t('Fri, 8 Jan 2027','الجمعة، 8 يناير 2027') }}</span>
            <span><Clock3 :size="17" aria-hidden="true"/><bdi>{{ t('6:00 – 8:00 PM','٦ – ٨ مساءً') }}</bdi></span>
            <span><MapPin :size="17" aria-hidden="true"/>{{ t('Al Sadd, Doha', 'السد، الدوحة') }}</span>
          </div>
        </div>
      </div>

      <div v-if="state !== 'ready'" class="ev-card interruption" role="status">
        <SpotArt scene="09B" />
        <h2><component :is="sample[0]" :class="{ spin: state === 'loading' }" :size="20" aria-hidden="true"/>{{ sample[1] }}</h2>
        <p>{{ sample[2] }}</p>
        <button class="ev-btn primary" @click="setState('ready')">
          <RotateCcw :size="18" aria-hidden="true"/>{{ state === 'offline' ? t('Try again','حاول مجددًا') : t('Return to preview','العودة للمعاينة') }}
        </button>
      </div>
      <VenueView v-else-if="venue" :staff="staff" @settings="options = true" />
      <MatchReview v-else :key="role" :host="role === 'host'" v-model:limit="limit" v-model:extra="extra"
        v-model:joined="joined" @navigate="changeRole" />

      <footer class="note">
        <span>{{ t('Sample match. No bookings, invitations or payments are made.', 'مباراة تجريبية. لا يتم إنشاء حجوزات أو إرسال دعوات أو تحصيل مدفوعات.') }}</span>
        <button class="text-btn" id="reset" @click="reset"><RotateCcw :size="16" aria-hidden="true"/>{{ t('Reset preview','إعادة ضبط المعاينة') }}</button>
      </footer>
    </main>
    <EventSheet v-if="options" :title="t('Preview settings','إعدادات المعاينة')" :close-label="t('Close','إغلاق')" @close="options = false">
      <p>{{ t('Try the match with sample data. Nothing here affects your account.', 'جرّب المباراة ببيانات افتراضية. لن يؤثر ذلك على حسابك.') }}</p>
      <label class="role-select">{{ t('Venue staff access','صلاحيات موظف الملعب') }}
        <select v-model="staff" id="staff">
          <option value="owner">{{ t('Venue owner','مالك الملعب') }}</option>
          <option value="reception">{{ t('Front desk','الاستقبال') }}</option>
          <option value="finance">{{ t('Finance','المالية') }}</option>
          <option value="support">{{ t('Support','الدعم') }}</option>
          <option value="unrelated">{{ t('Another venue','ملعب آخر') }}</option>
        </select>
      </label>
      <button class="ev-btn primary" id="staff-view" @click="options = false; changeRole('venue')">{{ t('View as staff','عرض كموظف') }}<ArrowRight class="flip" :size="18" aria-hidden="true"/></button>
      <h3>{{ t('Sample states','حالات تجريبية') }}</h3>
      <div class="states">
        <button v-for="([icon,label],key) in states" :key="key" class="ev-btn secondary" :data-state="key"
          :aria-pressed="state === key" @click="setState(key)"><component :is="icon" :size="16" aria-hidden="true"/>{{ label }}</button>
      </div>
    </EventSheet>
  </div>
</template>
