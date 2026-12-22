<script setup>
import { computed, inject, nextTick, ref } from 'vue'
import { ArrowRight, ArrowLeft, CalendarDays, ChevronRight, LockKeyhole, Landmark, Wallet, Users, Search, ScanLine, CircleCheck, Info } from 'lucide-vue-next'
import { game, providerPayment as payment, staffRoles } from './fixtures.js'
import EventSheet from '../components/EventSheet.vue'
import StatusTag from '../components/StatusTag.vue'
import SpotArt from './SpotArt.vue'

const props = defineProps({ staff: String })
defineEmits(['settings'])
const t = inject('t')
const selected = ref(1)
const wallet = ref(false)
const roster = ref(false)
const search = ref('')
const arrived = ref([])
const scan = ref(false)
const walletButton = ref(null)
const title = ref(null)
const participants = computed(() => [
  t('Ali Hassan', 'علي حسن'), t('Laila Khalid', 'ليلى خالد'), t('Khaled Ahmed', 'خالد أحمد'),
  t('Noor Saleh', 'نور صالح'), t('Yousef Omar', 'يوسف عمر'), t('Mariam Ali', 'مريم علي'),
  t('Lina Tariq', 'لينا طارق'), t('Hamad Fahad', 'حمد فهد'), t('Dana Zaid', 'دانا زيد'),
].map((name, i) => ({ name, id: selected.value + '-' + i })))
const filtered = computed(() => participants.value.filter(person => person.name.toLowerCase().includes(search.value.trim().toLowerCase())))
const can = permission => staffRoles[props.staff]?.providerId === payment.providerId
  && staffRoles[props.staff].permissions.includes(permission)
const line = computed(() => payment.lines[selected.value])
const money = minor => payment.currency + ' ' + minor / 100
function showWallet(open, i) {
  if (i !== undefined) selected.value = i
  wallet.value = open
  nextTick(() => {
    // The phone action bar stays fixed. Bring the actual destination above it.
    if (matchMedia('(max-width: 740px)').matches) {
      title.value?.focus({ preventScroll: true })
      title.value?.closest('.ticket')?.scrollIntoView({ block: 'start' })
    } else {
      (open || i !== undefined ? title.value : walletButton.value)?.focus()
    }
  })
}
</script>

<template>
  <section v-if="!can('booking')" class="ev-card interruption">
    <LockKeyhole :size="32" aria-hidden="true"/>
    <h2>{{ t('Booking unavailable','الحجز غير متاح') }}</h2>
    <p>{{ t('Switch to the venue that owns this booking.', 'انتقل إلى الملعب صاحب الحجز.') }}</p>
    <button class="ev-btn primary" @click="$emit('settings')">{{ t('Change staff access','تغيير صلاحيات الموظف') }}</button>
  </section>
  <div v-else class="spread venue-view">
    <section class="ev-card schedule">
      <header class="row">
        <h2><CalendarDays :size="21" aria-hidden="true"/>{{ t('Booking records','سجل الحجوزات') }}</h2>
        <StatusTag kind="confirmed">{{ t('Confirmed','مؤكد') }}</StatusTag>
      </header>
      <p class="description">{{ t('Select a booking to see its payment and participants.', 'اختر حجزًا لمعرفة تفاصيل الدفع والمشاركين.') }}</p>
      <button v-for="(booking,i) in game.bookings" :key="booking.id" class="venue-booking"
        :aria-pressed="selected === i && !wallet" :data-booking="booking.id" @click="showWallet(false, i)">
        <span class="slot-title"><bdi>{{ booking.id }}</bdi>
          <bdi dir="ltr">{{ booking.hour - 12 }}:00 – {{ booking.hour - 11 }}:00 {{ t('PM','م') }}</bdi>
        </span>
        <StatusTag kind="paid">{{ t('Paid','مدفوع') }}</StatusTag><ChevronRight class="flip" :size="18" aria-hidden="true"/>
      </button>
      <div class="guidance"><Info :size="18" aria-hidden="true"/><p>{{ t('Both bookings are paid in full. There’s nothing to collect at the venue.', 'تم دفع قيمة الحجزين بالكامل. لا يوجد مبلغ للتحصيل في الملعب.') }}</p></div>
    </section>
    <section v-if="!wallet" class="ev-card ticket">
      <header class="row ticket-head">
        <div><h2 tabindex="-1" ref="title"><bdi>{{ line.id }}</bdi></h2>
          <p>{{ t('Court 1 · Al Sadd','الملعب 1 · السد') }}</p></div>
        <SpotArt scene="06B"/>
      </header>
      <div class="row price"><span>{{ t('To collect','المتبقي للتحصيل') }}</span><strong><bdi>{{ money(line.after) }}</bdi></strong></div>
      <div class="row pay-row"><span>{{ t('Booking payment','دفعة الحجز') }} <bdi>{{ payment.id }}</bdi></span><bdi>+{{ money(line.applied) }}</bdi></div>
      <p class="capacity">{{ t('Funded by event participants','دفعها المشاركون في الفعالية') }}</p>
      <div v-if="can('wallet')" class="row pay-row"><span>{{ t('Payout','التحويل') }}</span><StatusTag kind="pending">{{ t('Under process','قيد المعالجة') }}</StatusTag></div>
      <div v-if="can('attendance')" class="roster">
        <div class="row"><h3><Users :size="18" aria-hidden="true"/>{{ t('Participants','المشاركون') }} ({{ participants.length }})</h3>
          <button class="text-btn" id="roster" @click="roster = true">{{ t('View all','عرض الكل') }}<ChevronRight :size="16" class="flip" aria-hidden="true"/></button></div>
        <div class="avatars"><span v-for="person in participants.slice(0,4)" :key="person.id">{{ person.name[0] }}</span><span>+5</span></div>
      </div>
      <div v-if="can('wallet') || can('attendance')" class="actions">
        <button v-if="can('wallet')" ref="walletButton" class="ev-btn primary" id="wallet" @click="showWallet(true)">
          <Wallet :size="18" aria-hidden="true"/>{{ t('View wallet entry','عرض حركة المحفظة') }}<ArrowRight :size="18" class="flip" aria-hidden="true"/>
        </button>
        <button v-else class="ev-btn primary" @click="roster = true"><Users :size="18" aria-hidden="true"/>{{ t('Find a player','البحث عن لاعب') }}</button>
      </div>
    </section>
    <section v-else-if="can('wallet')" class="ev-card ticket">
      <header class="row ticket-head">
        <div><h2 ref="title" tabindex="-1">{{ t('Wallet activity','حركة المحفظة') }}</h2><p><bdi>{{ payment.id }}</bdi></p></div>
        <SpotArt scene="08C"/>
      </header>
      <div class="row price"><span>{{ t('Total applied','إجمالي المبلغ المطبّق') }}</span><strong><bdi>{{ money(payment.total) }}</bdi></strong></div>
      <p>{{ t('Booking payments from participants','دفعات الحجوزات من المشاركين') }}</p>
      <button v-for="(item,i) in payment.lines" :key="item.id" class="allocation" :data-line="item.id" @click="showWallet(false,i)">
        <bdi>{{ item.id }}</bdi><bdi>+{{ money(item.applied) }}</bdi><ChevronRight class="flip" :size="16" aria-hidden="true"/>
      </button>
      <div class="row pay-row"><span>{{ t('New fees','رسوم جديدة') }}</span><bdi>{{ money(payment.fees) }}</bdi></div>
      <div class="perforation"></div>
      <div class="row"><h3><Landmark :size="18" aria-hidden="true"/>{{ t('Payout','التحويل') }}</h3><StatusTag kind="pending">{{ t('Under process','قيد المعالجة') }}</StatusTag></div>
      <p class="terms">{{ t('Awaiting settlement. Funds aren’t available for payout yet.', 'بانتظار التسوية. الأموال غير متاحة للتحويل بعد.') }}</p>
      <div class="actions"><button id="back-booking" class="ev-btn primary" @click="showWallet(false)"><ArrowLeft class="flip" :size="18" aria-hidden="true"/>{{ t('Back to','العودة إلى') }} <bdi>{{ line.id }}</bdi></button></div>
    </section>

    <EventSheet v-if="roster && can('attendance')" :title="t('Match participants','المشاركون في المباراة')" :close-label="t('Close','إغلاق')" @close="roster = scan = false; search = ''">
      <p><bdi>{{ line.id }}</bdi> · {{ t('Sample arrivals only','تسجيل حضور تجريبي فقط') }}</p>
      <div class="search"><Search :size="18" aria-hidden="true"/><input type="search" v-model="search" :aria-label="t('Find a player','ابحث عن لاعب')" :placeholder="t('Find a player','ابحث عن لاعب')"/></div>
      <button class="ev-btn secondary" id="scan" @click="scan = true; search = participants[0].name"><ScanLine :size="19" aria-hidden="true"/>{{ t('Scan a sample pass','مسح تصريح تجريبي') }}</button>
      <div aria-live="polite">
        <p v-if="!filtered.length">{{ t('No matches. Try another name.', 'لا توجد نتائج. جرّب اسمًا آخر.') }}</p>
        <p v-if="scan && search === participants[0].name">{{ t('Sample pass matched','تمت مطابقة التصريح التجريبي') }}</p>
        <div v-for="person in filtered" :key="person.id" class="row person">
          <span>{{ person.name }}</span>
          <StatusTag v-if="arrived.includes(person.id)" kind="admission">{{ t('Checked in','تم الحضور') }}</StatusTag>
          <button v-else class="text-btn" @click="arrived.push(person.id)"><CircleCheck :size="17" aria-hidden="true"/>{{ t('Check in','تسجيل الحضور') }}</button>
        </div>
      </div>
    </EventSheet>
  </div>
</template>
