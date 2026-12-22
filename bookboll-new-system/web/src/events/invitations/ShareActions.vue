<script setup>
import { ref, computed, watch } from 'vue'
import { Share2, Copy, Check, Mail, MessageCircle } from 'lucide-vue-next'
import { t, arabic, money } from '../account/labels.js'
import { webBaseUrl } from '../../lib/appBase.js'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { shareUrl } from './schedule.js'
const props=defineProps({link:Object,trial:Boolean})
const url=computed(()=>{
  if(!props.trial)return shareUrl(webBaseUrl(),props.link.token,arabic.value)
  const offer=props.link.test_checkout?.offer
  return /^[1-9][0-9]{0,17}\.[a-f0-9]{64}$/.test(offer) ? webBaseUrl()+(arabic.value?'/ar':'')+'/invitation#trial='+offer : ''
})
const message=computed(()=>{
  const w=props.link.windows[0]
  const headline=props.trial
    ? t('Bookboll test payment','دفع تجريبي على بوكبول')+' · '+money(props.link.test_checkout.price_minor/100,props.link.test_checkout.currency)
    : t('Join my booking for free on Bookboll','انضم إلى حجزي مجاناً على بوكبول')
  const hours=props.link.windows.map(slot=>venueTime(slot,arabic.value)+(slot.units>1?' × '+slot.units:''))
  return [headline,w.venue+' · '+w.listing,venueDay(w.date,arabic.value),...hours,url.value].join('\n')
})
const result=ref('')
const manual=ref(null)
const sharing=ref(false)
watch(url,()=>{result.value=''})
function draft(channel) {
  const body = encodeURIComponent(message.value)
  if (channel === 'whatsapp') window.open('https://wa.me/?text='+body, '_blank', 'noopener,noreferrer')
  else window.location.href='mailto:?subject='+encodeURIComponent(t('Bookboll invitation','دعوة بوكبول'))+'&body='+body
}
async function share(mode) {
  if(sharing.value || !url.value) return
  sharing.value=true
  result.value=''
  try {
    if(mode==='share' && navigator.share) await navigator.share({text:message.value})
    else {
      await navigator.clipboard.writeText(mode==='share'?message.value:url.value)
      result.value=mode
    }
  } catch(e) {
    if(e.name!=='AbortError') result.value=mode==='share'?'manualMessage':'manualLink'
  } finally { sharing.value=false }
}
</script>
<template>
  <div v-if="url" class="inv-stack">
    <div class="inv-share">
      <button class="iv-btn solid" :disabled="sharing" @click="share('share')"><Share2 :size="16"/>{{t('Share','مشاركة')}}</button>
      <button class="iv-btn" :disabled="sharing" @click="share('copy')"><component :is="result==='copy'?Check:Copy" :size="16"/>{{t('Copy link','نسخ الرابط')}}</button>
      <button class="iv-btn" @click="draft('whatsapp')"><MessageCircle :size="16"/>{{t('WhatsApp','واتساب')}}</button>
      <button class="iv-btn" @click="draft('email')"><Mail :size="16"/>{{t('Email','بريد إلكتروني')}}</button>
    </div>
    <p role="status" v-if="result==='copy' || result==='share'">{{result==='copy'?props.trial?t('Test payment link copied.','تم نسخ رابط الدفع التجريبي.'):t('Private link copied.','تم نسخ الرابط الخاص.'):t('Invitation message copied. Paste it into your chat.','تم نسخ الدعوة. الصقها في المحادثة.')}}</p>
    <label v-if="result.startsWith('manual')" class="inv-field">{{t('Select and copy to share','حدّد النص وانسخه للمشاركة')}}
      <textarea ref="manual" dir="auto" rows="4" readonly @focus="manual.select()" :value="result==='manualLink'?url:message"/>
    </label>
  </div>
</template>
