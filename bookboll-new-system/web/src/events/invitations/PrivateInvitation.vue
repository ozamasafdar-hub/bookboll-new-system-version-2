<script setup>
import { onMounted, ref, onBeforeUnmount } from 'vue'
import { ensureSignedIn } from '../../lib/authGate.js'
import { MailOpen, ShieldAlert, RefreshCw, Info } from 'lucide-vue-next'
import { apiFetch } from '../../lib/api.js'
import { customerTheme } from '../../lib/customerSession.js'
import { useSeo } from '../../lib/seo.js'
import { t, arabic } from '../account/labels.js'
import CheckoutArt from '../checkout/CheckoutArt.vue'
import OfferTicket from './OfferTicket.vue'
import '../components/events.css'
import './invitations.css'

useSeo({title:t('Private invitation','دعوة خاصة'), noindex:true, path:'/invitation'})
const offer = ref(null)
const status = ref('loading')
const joining=ref(false), joined=ref(false), failed=ref(false)
async function join(){
  if(joining.value)return
  joining.value=true
  failed.value=false
  try {
    if(!await ensureSignedIn()) return
    const token=history.state?.invitation
    const r=await apiFetch('/customer/booking-invitations/join',{method:'POST',body:{token},timeout:15000})
    if(r.success)joined.value=true
    else failed.value=true
  } finally {joining.value=false}
}
let request = 0
async function inspect() {
  const serial = ++request
  offer.value = null
  const token = history.state?.invitation
  if (!token) { status.value = 'closed'; return }
  status.value = 'loading'
  const r = await apiFetch('/customer/booking-invitations/inspect', { method:'POST', token:'', body:{token}, timeout:12000 })
  if (request !== serial) return
  if (r.success && r.data?.windows?.length) {
    offer.value = r.data
    status.value = 'ready'
  } else status.value = [403,404,410,422].includes(r.status) ? 'closed' : 'error'
}
function recheck() {
  if (!document.hidden) inspect()
}
onMounted(() => {
  inspect()
  document.addEventListener('visibilitychange',recheck)
})
onBeforeUnmount(() => document.removeEventListener('visibilitychange',recheck))
</script>

<template>
  <div class="ev-root invites inv-recipient" :class="{'ev-dark':customerTheme==='dark'}" :dir="arabic?'rtl':'ltr'" data-no-translate>
    <header class="inv-hero">
      <div>
        <span class="inv-tag"><MailOpen :size="15"/>Bookboll</span>
        <h1>{{t('Private invitation','دعوة خاصة')}}</h1>
      </div>
      <CheckoutArt scene="04C"/>
    </header>
    <div class="inv-body" aria-live="polite">
      <template v-if="offer">
        <OfferTicket :link="offer"/>
        <router-link v-if="joined" class="iv-btn solid" :to="arabic?'/ar/my-bookings':'/my-bookings'">{{t('Joined · View my bookings','تم الانضمام · عرض حجوزاتي')}}</router-link>
        <button v-else class="iv-btn solid" :disabled="joining" @click="join">{{t('Join free','انضم مجاناً')}}</button>
        <p v-if="failed" class="inv-note" role="alert"><Info :size="18"/>{{t('Couldn’t join. Check your booking or ask the host for a current link.','تعذّر الانضمام. راجع حجوزاتك أو اطلب رابطاً جديداً من المضيف.')}}</p>
      </template>
      <p v-else-if="status==='loading'">{{t('Checking invitation…','جارٍ التحقق من الدعوة…')}}</p>
      <p v-else-if="status==='closed'" class="inv-note"><ShieldAlert :size="19"/>{{t('This invitation is unavailable. Ask the host for a current link.','هذه الدعوة غير متاحة. اطلب رابطاً جديداً من المضيف.')}}</p>
      <template v-else>
        <p>{{t('Couldn’t check this link. Check your connection and try again.','تعذّر التحقق من الرابط. تحقق من اتصالك وحاول مجدداً.')}}</p>
        <button class="iv-btn" @click="inspect"><RefreshCw :size="16"/>{{t('Retry','إعادة المحاولة')}}</button>
      </template>
    </div>
  </div>
</template>
