<script setup>
import { onMounted,ref,computed } from 'vue'
import { TicketCheck } from 'lucide-vue-next'
import { apiFetch,getCustomerToken } from '../../lib/api.js'
import { isPreviewEnvironment } from '../../lib/brand.js'
import { venueTime,venueDay } from '../../lib/bookingOrder.js'
import { t,arabic } from '../account/labels.js'
const props=defineProps({query:String})
const rows=ref([])
const visible=computed(()=>rows.value.filter(w=>[w.listing,w.venue,w.date].join(' ').toLowerCase().includes((props.query||'').toLowerCase())))
onMounted(async()=>{
  if(!isPreviewEnvironment(location.hostname))return
  const identity=getCustomerToken()
  const result=await apiFetch('/customer/booking-invitations/joined')
  if(identity===getCustomerToken() && result.success) rows.value=result.data.visits.flatMap(v=>v.windows)
})
</script>
<template>
  <section class="panel joined-visits" v-if="visible.length">
    <h2><TicketCheck :size="19"/>{{t('Bookings you joined','حجوزات انضممت إليها')}}</h2>
    <div v-for="(w,i) in visible" :key="i" class="slot-line">
      <span class="tag green">{{t('Joined','تم الانضمام')}}</span>
      <strong><bdi>{{w.listing}}</bdi> · <bdi>{{w.venue}}</bdi></strong>
      <p>{{venueDay(w.date,arabic)}} · <bdi dir="ltr">{{venueTime(w,arabic)}}</bdi></p>
    </div>
  </section>
</template>
<style scoped>.joined-visits{margin-bottom:16px}.joined-visits+.vacant{display:none}.tag{margin-inline-end:8px}</style>
