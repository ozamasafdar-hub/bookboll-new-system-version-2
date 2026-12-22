<script setup>
import { computed } from 'vue'
import { appLang } from '../../lib/autoTranslate.js'
import { CalendarDays, Pencil, ChevronDown, TicketCheck, ArrowRight, Timer, Clock, Plus, ShieldCheck, ReceiptText } from 'lucide-vue-next'
import { durationLabel, fmt12 } from '../../lib/slots.js'
import { reviewDays } from './review.js'

const props = defineProps({ quote: Object, currency: String, busy: Boolean, remaining: String, timeZone: String })
defineEmits(['edit', 'continue'])
const days = computed(() => reviewDays(props.quote))
const arabic = computed(() => appLang.value === 'ar')
const t = (en, ar) => arabic.value ? ar : en
const timeLabel = time => arabic.value ? fmt12(time).replace('AM', 'ص').replace('PM', 'م') : fmt12(time)
function gapLabel(minutes) {
  if (!arabic.value) return durationLabel(minutes) + ' break'
  const hours = Math.floor(minutes / 60)
  const rest = minutes % 60
  const label = (amount, unit) => new Intl.NumberFormat('ar', { style: 'unit', unit, unitDisplay: 'long' }).format(amount)
  return 'استراحة لمدة ' + [hours && label(hours, 'hour'), rest && label(rest, 'minute')].filter(Boolean).join(' و')
}
const dateLabel = day => new Date(day + 'T12:00:00').toLocaleDateString(t(undefined, 'ar'), { weekday:'short', day:'numeric', month:'short', year:'numeric' })
const money = amount => [props.currency, Number(amount).toLocaleString(undefined, { maximumFractionDigits:3 })].filter(Boolean).join(' ')
</script>

<template>
  <div class="review-layout" :dir="arabic ? 'rtl' : undefined" :data-no-translate="arabic ? '' : undefined">
    <section aria-labelledby="schedule">
      <h2 id="schedule"><CalendarDays :size="20" /> {{ t('Your schedule', 'جدول حجوزاتك') }}</h2>
      <p>{{ t('Times are local to the venue', 'المواعيد حسب التوقيت المحلي للمكان') }}<template v-if="timeZone"> · <bdi>{{ timeZone }}</bdi></template>. {{ t('Open a time to see each booking.', 'اضغط على الموعد لعرض تفاصيل كل حجز.') }}</p>
      <article v-for="day in days" :key="day.date">
        <header>
          <h3>{{ dateLabel(day.date) }}</h3>
          <button :disabled="busy" type="button" :aria-label="t('Edit times for ', 'تعديل مواعيد يوم ') + dateLabel(day.date)" @click="$emit('edit', day.date)"><Pencil :size="15"/> {{ t('Edit times', 'تعديل المواعيد') }}</button>
        </header>
        <template v-for="line in day.lines" :key="line.start + line.end">
          <div v-if="line.gap" class="gap"><Clock :size="14" /> {{ gapLabel(line.gap) }}</div>
          <details :open="(line.count > 1 || line.savings?.some(Boolean)) && quote.totalBookings <= 8">
            <summary>
              <span class="time">
                <strong>
                  <bdi dir="ltr"><bdi dir="ltr">{{ timeLabel(line.start) }}</bdi> – <bdi dir="ltr">{{ timeLabel(line.end) }}</bdi></bdi>
                  <small v-if="line.overnight">{{ t('Next day', 'اليوم التالي') }}</small>
                </strong>
                <span v-if="arabic">عدد الحجوزات في هذا الموعد {{ line.count }}<template v-if="quote.playersPerSlot > 1"> · عدد اللاعبين لكل حجز {{ quote.playersPerSlot }}</template></span>
                <span v-else>{{ line.count }} {{ line.count === 1 ? 'booking' : 'bookings' }}<template v-if="quote.playersPerSlot > 1"> · {{ quote.playersPerSlot }} players per slot</template></span>
              </span>
              <strong><bdi>{{ money(line.total) }}</bdi></strong><ChevronDown class="chevron" :size="17"/>
            </summary>
            <div class="units">
              <div v-for="unit in line.units" :key="unit.number" class="row">
                <span><TicketCheck :size="16"/> {{ t('Booking', 'الحجز') }} {{ unit.number }} <small v-if="unit.saved">{{t('Saved','وفّرت')}} {{money(unit.saved)}}</small></span><bdi>{{ money(unit.amount) }}</bdi>
              </div>
            </div>
          </details>
        </template>
        <div class="row subtotal"><span>{{ t('Day subtotal', 'إجمالي اليوم') }}</span><bdi>{{ money(day.subtotal) }}</bdi></div>
      </article>
      <button type="button" :disabled="busy" @click="$emit('edit')"><Plus :size="17" /> {{ t('Add another time or date', 'إضافة موعد أو تاريخ آخر') }}</button>
    </section>

    <aside>
      <h2><ReceiptText :size="21" /> {{ t('Order summary', 'ملخص الحجز') }}</h2>
      <div v-if="remaining" class="timer"><Timer :size="16" /> {{ t('Held for', 'الوقت المتبقي لتأكيد الحجز') }} <bdi dir="ltr">{{ remaining }}</bdi></div>
      <div class="row"><span v-if="arabic">عدد الحجوزات {{ quote.totalBookings }}</span><span v-else>{{ quote.totalBookings }} {{ quote.totalBookings === 1 ? 'booking' : 'bookings' }}</span><bdi>{{ money(quote.slotsTotal) }}</bdi></div>
      <div v-if="quote.savings > 0" class="saving"><bdi>{{ money(quote.savings) }}</bdi> {{ t('saved on extensions', 'توفير عند تمديد الحجز') }}</div>
      <div v-for="extra in quote.pricedAddons" :key="extra.id" class="row"><span><bdi>{{ extra.name }}</bdi> × {{ extra.qty }}</span><bdi>{{ money(extra.amount) }}</bdi></div>
      <div class="row total"><span>{{ t('Subtotal', 'المجموع الفرعي') }}</span><bdi>{{ money(quote.total) }}</bdi></div>
      <p>{{ t('Review taxes, discounts and the amount due before you confirm.', 'راجع الضرائب والخصومات والمبلغ المستحق قبل تأكيد الحجز.') }}</p>
      <button type="button" class="continue" :disabled="busy" @click="$emit('continue')">{{ busy ? t('Checking times…', 'جارٍ التحقق من المواعيد…') : t('Continue to payment', 'المتابعة إلى الدفع') }} <ArrowRight :size="17"/></button>
      <div class="note"><ShieldCheck :size="15" /> {{ t('No charge at this step', 'لن يُخصم أي مبلغ في هذه الخطوة') }}</div>
    </aside>
  </div>
</template>

<style scoped>
.review-layout { display:grid; grid-template-columns:minmax(0,1fr) minmax(285px,32%); gap:clamp(20px,3vw,42px); align-items:start; color:var(--text); padding-bottom:100px; font-size:14px; line-height:1.45; overflow-wrap:anywhere; }
h2,h3 { font-weight:780; letter-spacing:-.02em; margin:0; }
h2,h3,.note,.row span,.timer,button,.gap { display:flex; gap:8px; align-items:center; }
h2 { font-size:20px; }
h3 { font-size:16px; }
p,.note,.time>span { color:var(--text-secondary); margin:5px 0 18px; font-size:13px; }
svg { flex:none; }
h2 svg,.row span svg,button,.saving { color:var(--brand-ink); }
article,aside { --pad:clamp(14px,2vw,24px); border:1px solid var(--border); background:var(--surface); border-radius:18px; box-shadow:0 5px 18px #10294206; }
article { margin-bottom:14px; overflow:hidden; }
aside { padding:var(--pad); position:sticky; top:90px; }
aside h2 { margin-bottom:18px; }
header,.row { display:flex; justify-content:space-between; gap:12px; align-items:center; flex-wrap:wrap; }
header { padding:6px var(--pad); background:color-mix(in srgb,var(--brand) 7%,var(--surface)); }
button { font:inherit; background:none; border:none; cursor:pointer; min-height:44px; padding:0; font-weight:720; }
button:hover { text-decoration:underline; }
button:disabled { cursor:wait; opacity:.65; }
details+details { border-top:1px solid var(--border); }
summary { list-style:none; display:grid; grid-template-columns:minmax(0,1fr) auto auto; align-items:center; cursor:pointer; gap:10px; padding:15px var(--pad); }
summary::-webkit-details-marker { display:none; }
details[open] .chevron { transform:rotate(180deg); }
summary:hover { background:var(--bg); }
summary:focus-visible { outline-offset:-3px; }
.time { display:grid; gap:3px; }
.time>span { margin:0; }
.units { border-inline-start:2px solid var(--brand); margin:0 var(--pad) 14px; padding-inline-start:14px; color:var(--text-secondary); }
.row { padding:6px 0; font-variant-numeric:tabular-nums; }
.subtotal { border-top:1px dashed var(--border); padding:14px var(--pad); font-weight:700; }
small { margin-inline-start:4px; }
small,.gap { color:var(--warning-ink); background:var(--warning-bg); font-size:12px; font-weight:650; }
.gap { padding:7px var(--pad); }
.timer { color:var(--success-ink); background:var(--success-bg); border-radius:10px; padding:10px 12px; font-weight:700; margin-bottom:10px; }
.timer bdi { margin-inline-start:auto; font-variant-numeric:tabular-nums; }
.saving { font-size:13px; }
.total { font-size:18px; font-weight:800; padding-top:16px; margin-top:16px; border-top:1px dashed var(--border); }
.continue { width:100%; border-radius:12px; padding:12px; background:var(--brand); color:var(--brand-on,#fff); min-height:50px; justify-content:center; }
.review-layout[dir=rtl] .continue svg { transform:scaleX(-1); }
.review-layout[dir=rtl] :is(h2,h3) { letter-spacing:normal; }
.note { justify-content:center; margin:12px 0 0; }
@media (max-width:820px) { .review-layout { grid-template-columns:1fr; } aside { position:static; } }
@media (max-width:500px) { .review-layout { font-size:13px; } h3 { font-size:14px; } header { gap:6px; } summary { gap:5px; } .time>span { font-size:12px; } }
@media (max-width:380px) { summary { grid-template-columns:minmax(0,1fr) auto; } summary>strong { grid-row:2; } }
</style>
