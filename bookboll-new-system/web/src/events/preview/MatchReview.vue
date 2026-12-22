<script setup>
import { computed, inject, nextTick, ref } from 'vue'
import { ArrowRight, ArrowLeft, Check, CircleCheck, Clock3, Users, Eye, LockKeyhole, CalendarDays, Info, TicketCheck, CreditCard, Plus, Minus } from 'lucide-vue-next'
import { courts, game } from './fixtures.js'
import QuantityControl from '../components/QuantityControl.vue'
import StatusTag from '../components/StatusTag.vue'
import SpotArt from './SpotArt.vue'

const t = inject('t')
defineProps({ host: Boolean })
const emit = defineEmits(['navigate'])
const limit = defineModel('limit', { type: Number, required: true })
const extra = defineModel('extra', { type: Boolean, required: true })
const joined = defineModel('joined', { type: Boolean, required: true })
const accepted = ref(false)
const result = ref(null)
const consent = ref(null)
const reviewing = ref(false)
function readTerms() {
  reviewing.value = true
  consent.value?.focus({ preventScroll: true })
  consent.value?.closest('.ticket')?.scrollIntoView({ block: 'start' })
}
const parallel = courts.find(unit => unit.id === 'B')
const amount = game.currency + ' ' + game.price / 100
const warning = computed(() => t('Non-refundable if you cancel', 'لا يُسترد المبلغ إذا ألغيت'))
const exception = computed(() => t(
  'If you leave, you won’t get a refund. If the host, venue or Bookboll cancels your place, you’ll get the full amount back as Bookboll credit.',
  'إذا انسحبت فلن تسترد المبلغ. إذا ألغى المنظّم أو الملعب أو بوكبول مشاركتك، فستسترد المبلغ بالكامل كرصيد بوكبول.',
))
function simulate() {
  if (!accepted.value || joined.value) return
  joined.value = true
  nextTick(() => result.value?.focus())
}
</script>

<template>
  <div class="spread">
    <section class="ev-card schedule">
      <header class="row">
        <h2><CalendarDays :size="21" aria-hidden="true"/>{{ host ? t('Your bookings','حجوزاتك') : t('Match schedule','جدول المباراة') }}</h2>
        <StatusTag v-if="host" kind="confirmed">{{ t('Confirmed','مؤكد') }}</StatusTag>
        <StatusTag v-else kind="private">{{ t('Private invite','دعوة خاصة') }}</StatusTag>
      </header>
      <p class="description">{{ host ? t('Choose which courts to include in this match.', 'حدّد الملاعب التي تريد تضمينها في هذه المباراة.') : t('Omar invited you to play for both hours.', 'دعاك عمر للعب لمدة ساعتين.') }}</p>

      <div class="times">
        <div v-for="(booking,i) in game.bookings" :key="booking.id" class="slot">
          <div class="slot-info">
            <div class="pitch-mini" aria-hidden="true">
              <svg viewBox="0 0 70 48" fill="none" stroke="currentColor" stroke-width="1.6">
                <rect x="1" y="1" width="68" height="46" rx="2"/>
                <circle cx="35" cy="24" r="9"/><path d="M35 1v46M1 11h13v26H1m68 0H56V11h13M1 17h6v14H1m68 0h-6V17h6"/>
              </svg>
            </div>
            <div class="slot-title">
              <bdi dir="ltr">{{ booking.hour - 12 }}:00 – {{ booking.hour - 11 }}:00 {{ t('PM','م') }}</bdi>
              <span v-if="host">{{ t('Court 1','الملعب 1') }} <span aria-hidden="true">·</span> <bdi>{{ booking.id }}</bdi></span>
              <span v-else>{{ i === 0 && extra ? t('2 courts available','ملعبان متاحان') : t('Court 1','الملعب 1') }}</span>
            </div>
            <span class="included"><Check :size="16" aria-hidden="true" />{{ t('Included','مشمول') }}</span>
          </div>
          <button v-if="i === 0 && host" id="extra" class="extra" :aria-pressed="extra"
            @click="extra = !extra">
            <component :is="extra ? Minus : Plus" :size="17" aria-hidden="true"/>
            {{ extra ? t('Remove court 2','استبعاد الملعب 2') : t('Add court 2','إضافة الملعب 2') }}
            <bdi>{{ parallel.reference }}</bdi>
          </button>
        </div>
      </div>
      <div class="guidance">
        <Info :size="18" aria-hidden="true"/>
        <p v-if="host">{{ t('Adding a court uses another booking you already own. It doesn’t add players or change the price.', 'إضافة ملعب تستخدم حجزًا آخر تملكه بالفعل، ولا تزيد عدد اللاعبين أو تغيّر السعر.') }}</p>
        <p v-else>{{ t('One place covers the whole match. Times are local to Doha.', 'مكان واحد يشمل المباراة كاملة. جميع المواعيد بتوقيت الدوحة.') }}</p>
      </div>
    </section>

    <section v-if="host" class="ev-card ticket">
      <div class="row ticket-head">
        <div>
          <h2>{{ t('Player invitation','دعوة اللاعبين') }}</h2>
          <StatusTag kind="private">{{ t('Private paid','خاصة ومدفوعة') }}</StatusTag>
        </div>
        <SpotArt scene="04C" />
      </div>
      <div class="row counter">
        <span>{{ t('Player limit','عدد اللاعبين') }}</span>
        <QuantityControl id="limit" v-model="limit" :max="game.capacity" :label="t('Player limit','عدد اللاعبين')"
          :decrease="t('One fewer player','إنقاص لاعب')" :increase="t('One more player','إضافة لاعب')" />
      </div>
      <p class="capacity">{{ t('Up to 12 players for the full match.', 'حتى 12 لاعبًا للمباراة كاملة.') }}</p>
      <div class="row price"><span>{{ t('Price per player','السعر لكل لاعب') }}</span><strong><bdi>{{ amount }}</bdi></strong></div>
      <div class="perforation"></div>
      <div class="summary" aria-live="polite" aria-atomic="true">
        <span><CalendarDays :size="17" aria-hidden="true"/>{{ extra ? t('3 bookings','٣ حجوزات') : t('2 bookings','حجزان') }}</span>
        <span><Clock3 :size="17" aria-hidden="true"/>{{ t('2 hours','ساعتان') }}</span>
        <span><Users :size="17" aria-hidden="true"/>{{ t(limit + (limit === 1 ? ' player' : ' players'), limit === 1 ? 'لاعب واحد' : limit === 2 ? 'لاعبان' : limit + (limit > 10 ? ' لاعبًا' : ' لاعبين')) }}</span>
      </div>
      <div class="actions">
        <button id="preview-invite" class="ev-btn primary" @click="emit('navigate','player')">
          <Eye :size="19" aria-hidden="true"/>{{ t('Preview invitation','معاينة الدعوة') }}<ArrowRight :size="18" class="flip" aria-hidden="true"/>
        </button>
      </div>
      <p class="caption"><LockKeyhole :size="15" aria-hidden="true"/>{{ t('Only people with your link can join.', 'فقط من لديه رابطك يمكنه الانضمام.') }}</p>
    </section>
    <section v-else-if="!joined" class="ev-card ticket">
      <header class="row ticket-head">
        <div><h2>{{ t('Your place','مكانك في المباراة') }}</h2>
          <p>{{ t('1 player · 2 hours','لاعب واحد · ساعتان') }}</p>
        </div>
        <SpotArt scene="09C"/>
      </header>
      <div class="row price"><span>{{ t('Total due now','المبلغ المستحق الآن') }}</span><strong><bdi>{{ amount }}</bdi></strong></div>
      <StatusTag kind="warning">{{ warning }}</StatusTag>
      <p class="terms">{{ exception }}</p>
      <label class="accept">
        <input id="consent" ref="consent" v-model="accepted" type="checkbox" />
        <span>{{ t('I understand that if I cancel my place, I won’t get a refund.', 'أفهم أنني لن أسترد المبلغ إذا ألغيت مشاركتي.') }}</span>
      </label>
      <div class="actions">
        <button v-if="!accepted && !reviewing" id="review-terms" class="ev-btn primary" @click="readTerms">
          {{ t('Review terms','مراجعة الشروط') }} · <bdi>{{ amount }}</bdi><ArrowRight :size="17" class="flip" aria-hidden="true"/>
        </button>
        <button class="ev-btn primary" id="pay" aria-describedby="condition" :disabled="!accepted" @click="simulate">
          <CreditCard :size="19" aria-hidden="true"/>{{ t('Pay & join for','ادفع وانضم مقابل') }} <bdi>{{ amount }}</bdi>
        </button>
        <span class="caption" id="condition">{{ accepted ? t('Preview only. No charge.', 'للمعاينة فقط. لن يتم خصم أي مبلغ.') : t('Accept the cancellation terms to continue.', 'وافق على شروط الإلغاء للمتابعة.') }}</span>
      </div>
      <button class="text-btn return" @click="emit('navigate','host')"><ArrowLeft :size="17" class="flip" aria-hidden="true"/>{{ t('Back to host view','العودة إلى عرض المنظّم') }}</button>
    </section>
    <section v-else class="ev-card ticket" role="status">
      <header class="row ticket-head">
        <div>
          <h2 ref="result" tabindex="-1"><CircleCheck :size="21" aria-hidden="true"/>{{ t('Place confirmed','تم تأكيد مكانك') }}</h2>
          <p>{{ t('Preview only. No charge.', 'للمعاينة فقط. لن يتم خصم أي مبلغ.') }}</p>
        </div>
        <SpotArt scene="09D"/>
      </header>
      <div class="row price"><StatusTag kind="paid">{{ t('Paid','مدفوع') }}</StatusTag><strong><bdi>{{ amount }}</bdi></strong></div>
      <p class="summary"><TicketCheck :size="18" aria-hidden="true"/>{{ t('1 player · Both hours included','لاعب واحد · الساعتان مشمولتان') }}</p>
      <StatusTag kind="warning">{{ warning }}</StatusTag>
      <p class="terms">{{ exception }}</p>
      <div class="actions"><button class="ev-btn primary" @click="emit('navigate','host')"><ArrowLeft :size="17" class="flip" aria-hidden="true"/>{{ t('Back to host view','العودة إلى عرض المنظّم') }}</button></div>
    </section>
  </div>
</template>
