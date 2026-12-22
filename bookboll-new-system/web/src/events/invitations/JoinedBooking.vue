<script setup>
import { ref,computed } from 'vue'
import { LogOut, ShieldCheck, ArrowLeft } from 'lucide-vue-next'
import { apiFetch, getCustomerToken } from '../../lib/api.js'
import { t,local } from '../account/labels.js'
import VisitTicket from './VisitTicket.vue'

const props=defineProps({visit:{type:Object,required:true}})
const emit=defineEmits(['left'])
const paid=computed(()=>props.visit.admission==='paid')
const confirming=ref(false),pending=ref(false),failed=ref(false)
const account=getCustomerToken()
async function leave(){
  if(pending.value || !confirming.value || !props.visit.can_leave || paid.value || !account || getCustomerToken()!==account)return
  pending.value=true
  failed.value=false
  const reply=await apiFetch('/customer/booking-invitations/leave',{method:'POST',body:{visit_id:props.visit.visit_id},token:account,timeout:20000})
  pending.value=false
  if(account!==getCustomerToken())return
  if(reply.success && reply.data?.left)emit('left')
  else failed.value=true
}
</script>
<template>
  <div class="my-visit">
    <VisitTicket :visit="visit" joined :paid="paid" scene="joined" :title="t('Your booking','حجزك')">
      <p v-if="paid" class="protected"><ShieldCheck :size="19"/>{{t('Your paid place is confirmed. The host can’t remove you.','مكانك المدفوع مؤكد. لا يمكن للمضيف إزالتك.')}}</p>
      <router-link class="player-action solid" :to="local('/my-bookings?role=joined')"><ArrowLeft class="flip" :size="17"/>{{t('My joined bookings','الحجوزات التي انضممت إليها')}}</router-link>
      <template v-if="!paid && visit.can_leave">
        <template v-if="confirming">
          <h2>{{t('Leave this booking?','هل تريد مغادرة الحجز؟')}}</h2>
          <p>{{t('You’ll leave the player list. Everyone else keeps their place.','سيُزال اسمك من قائمة اللاعبين. سيحتفظ الآخرون بأماكنهم.')}}</p>
          <button class="player-action" :disabled="pending" @click="confirming=false;failed=false">{{t('Keep my place','الاحتفاظ بمكاني')}}</button>
          <button class="player-action danger" :disabled="pending" @click="leave">{{t('Yes, leave booking','نعم، غادر الحجز')}}</button>
          <p v-if="failed" role="alert">{{t('Couldn’t confirm the change. Refresh My bookings or try again.','تعذّر تأكيد التغيير. حدّث حجوزاتي أو أعد المحاولة.')}}</p>
        </template>
        <button v-else class="player-action danger" @click="confirming=true"><LogOut :size="16"/>{{t('Leave booking','مغادرة الحجز')}}</button>
      </template>
    </VisitTicket>
  </div>
</template>
<style scoped>
.my-visit{width:min(100%,524px);margin-inline:auto}
.protected{display:flex;align-items:center;gap:8px;color:var(--ev-green)}
</style>
