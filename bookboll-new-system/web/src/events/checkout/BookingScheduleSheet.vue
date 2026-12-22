<script setup>
import { computed, ref, watch } from 'vue'
import { Check, Copy, Info, Share2 } from 'lucide-vue-next'
import EventSheet from '../components/EventSheet.vue'
import { activeBrand } from '../../lib/brand.js'
import { webBaseUrl } from '../../lib/appBase.js'
import { groupBookingTimes, venueDay, venueTime, scheduleMessage, canShareBooking } from '../../lib/bookingOrder.js'

const props = defineProps({ bookings: { type: Array, required: true }, arabic: Boolean })
defineEmits(['close'])
const t = (en, ar) => props.arabic ? ar : en
const page = ref(1)
const pageSize = 12
const pageCount = computed(() => Math.ceil(props.bookings.length / pageSize))
const choices = ref(null)
const groups = computed(() => {
  const start = (page.value - 1) * pageSize
  return groupBookingTimes(props.bookings.slice(start, start + pageSize))
})
function changePage(next) {
  if (next < 1 || next > pageCount.value) return
  page.value = next
  if (choices.value) choices.value.scrollTop = 0
}
function reason(row) {
  if (row.payment_status === 'refunded') return t('Refunded', 'مسترد')
  if (row.booking_status === 'pending') return t('Pending', 'قيد الانتظار')
  if (['cancelled', 'canceled'].includes(row.booking_status)) return t('Cancelled', 'ملغى')
  if (row.booking_status === 'completed') return t('Completed', 'مكتمل')
  return t('Unavailable', 'غير متاح')
}
const eligible = computed(() => props.bookings.filter(canShareBooking))
const selected = ref(eligible.value.length === 1 ? [eligible.value[0].id] : [])
const all = computed(() => selected.value.length === eligible.value.length)
const message = computed(() => scheduleMessage(eligible.value.filter(row => selected.value.includes(row.id)), {
  base: webBaseUrl(), slug: activeBrand.value?.slug, arabic: props.arabic,
}))
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function'
const feedback = ref('')
const busy = ref(false)
watch(message, () => { feedback.value = '' })

async function send(native) {
  const text = message.value
  if (busy.value || !text) return
  busy.value = true
  feedback.value = ''
  try {
    if (native) await navigator.share({ text })
    else {
      await navigator.clipboard.writeText(text)
      feedback.value = 'copied'
    }
  } catch (error) {
    if (error?.name !== 'AbortError') feedback.value = 'manual'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <EventSheet class="schedule" :title="t('Choose bookings', 'اختر الحجوزات')" :close-label="t('Close', 'إغلاق')" @close="$emit('close')">
    <p class="notice"><Info :size="18" />{{ t('Share times and a public listing link. This message doesn’t register players or give them entry.', 'شارك المواعيد ورابط صفحة الحجز العامة. لا تسجّل هذه الرسالة اللاعبين ولا تمنحهم حق الدخول.') }}</p>
    <div class="bar">
      <strong>{{ t('Selected', 'المحددة') }} {{ selected.length }} / {{ eligible.length }}</strong>
      <button v-if="eligible.length > 1" type="button" class="pick" :disabled="busy"
        @click="selected = all ? [] : eligible.map(row => row.id)">
        {{ all ? t('Clear all', 'إلغاء الكل') : t('Select all', 'تحديد الكل') }}
      </button>
    </div>
    <div ref="choices" class="choices">
      <fieldset v-for="{ key, first, units } in groups" :key="key" :disabled="busy">
        <legend>
          <b data-no-translate>{{ first.listingName }}</b>
          <span>{{ venueDay(first.booking_date, arabic) }} · <bdi dir="ltr">{{ venueTime(first, arabic) }}</bdi></span>
        </legend>
        <label v-for="row in units" :key="row.id" :class="{ chosen: selected.includes(row.id) }">
          <input v-model="selected" type="checkbox" :value="row.id" :disabled="!canShareBooking(row)" />
          <bdi dir="ltr" data-no-translate>{{ row.bookingRef }}</bdi>
          <small v-if="!canShareBooking(row)">{{ reason(row) }}</small>
        </label>
      </fieldset>
    </div>
    <nav v-if="pageCount > 1" class="bar" :aria-label="t('Booking pages', 'صفحات الحجوزات')">
      <button type="button" :disabled="page === 1 || busy" @click="changePage(page - 1)">{{ t('Previous', 'السابق') }}</button>
      <span aria-live="polite">{{ t('Page', 'صفحة') }} {{ page }} / {{ pageCount }}</span>
      <button type="button" :disabled="page === pageCount || busy" @click="changePage(page + 1)">{{ t('Next', 'التالي') }}</button>
    </nav>
    <div class="send">
      <details v-if="message" :open="feedback === 'manual'">
        <summary>{{ t('Message preview', 'معاينة الرسالة') }}</summary>
        <textarea data-no-translate readonly :aria-label="t('Schedule message', 'رسالة المواعيد')" :value="message" rows="4" @focus="$event.target.select()" />
      </details>
      <p v-if="feedback === 'manual'" role="status">{{ t('Select and copy the message above.', 'حدّد الرسالة أعلاه وانسخها.') }}</p>
      <div class="bar" aria-live="polite">
        <button v-if="canShare" type="button" class="primary" :disabled="busy || !message" @click="send(true)">
          <Share2 :size="16" />{{ t('Share schedule', 'مشاركة المواعيد') }}
        </button>
        <button type="button" :class="{ primary: !canShare }" :disabled="busy || !message" @click="send(false)">
          <Check v-if="feedback === 'copied'" :size="16" /><Copy v-else :size="16" />
          {{ feedback === 'copied' ? t('Copied', 'تم النسخ') : t('Copy message', 'نسخ الرسالة') }}
        </button>
      </div>
    </div>
  </EventSheet>
</template>

<style scoped>
.schedule { --ev-paper: var(--surface); --ev-border: var(--border); color: var(--text); font-size: 14px; }
.schedule :deep(.ev-icon) { display: grid; place-items: center; color: var(--text); background: var(--canvas); border: 0; border-radius: 12px; width: 44px; height: 44px; cursor: pointer; }
.schedule :deep(h2) { margin: 0; line-height: 1.2; font-size: 19px; }
.schedule :deep(.sheet-body) { gap: 12px; }
.schedule :is(p,fieldset,legend) { margin: 0; }
.notice { display: flex; align-items: flex-start; gap: 8px; padding: 12px; font-size: 13px; line-height: 1.5; color: var(--info-ink); background: var(--info-bg); border-radius: 12px; }
.notice svg, button svg { flex: none; }
.bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
.bar button {
  min-height: 44px; border-radius: 12px; gap: 7px; display: flex; align-items: center; justify-content: center;
  padding: 8px 10px; font: inherit; font-weight: 650; color: var(--brand-ink); background: var(--brand-tint); border: 0; cursor: pointer;
}
.bar button.primary { color: var(--brand-on); background: var(--brand); }
.bar button.pick { background: none; }
.bar button:disabled { opacity: .55; cursor: default; }
.bar button:hover:not(:disabled) { box-shadow: var(--shadow); }
.choices { overflow-y: auto; overscroll-behavior: contain; max-height: min(38dvh, 380px); padding: 0 3px; }
fieldset { padding: 0; border: 0; min-width: 0; }
.choices fieldset + fieldset { margin-top: 16px; }
legend { padding: 0; font-size: 13px; color: var(--text-secondary); overflow-wrap: anywhere; }
legend b { display: block; font-size: 14px; color: var(--text); }
label { display: flex; gap: 10px; padding: 9px 11px; align-items: center; min-height: 44px; margin-top: 6px; border: 1px solid var(--border); border-radius: 10px; font-weight: 600; cursor: pointer; overflow-wrap: anywhere; }
label.chosen { color: var(--brand-ink); background: var(--brand-tint); border-color: var(--brand); }
label small { color: var(--text-muted); }
input[type=checkbox] { width: 18px; height: 18px; margin: 0; accent-color: var(--brand); }
.send .bar button { flex: 1 1 auto; font-size: 13px; }
summary { padding-block: 8px; color: var(--brand-ink); font-weight: 650; font-size: 13px; cursor: pointer; }
textarea { resize: vertical; width: 100%; box-sizing: border-box; font: inherit; color: var(--text); background: var(--canvas); border-radius: 10px; padding: 10px; border: 1px solid var(--border); }
</style>
