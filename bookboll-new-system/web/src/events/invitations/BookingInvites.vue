<script setup>
import { computed,ref } from 'vue'
import { Share2,TicketPlus,Info } from 'lucide-vue-next'
import { isPreviewEnvironment } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
import { canShareBooking,venueTime,venueDay } from '../../lib/bookingOrder.js'
import { t,arabic } from '../account/labels.js'
import LinkComposer from './LinkComposer.vue'
defineEmits(['close'])
const props=defineProps({bookings:Array})
const enabled=isPreviewEnvironment(location.hostname) && !isEmbedded()
const rows=computed(()=>props.bookings.filter(b=>b.period!=='past' && canShareBooking(b)))
const selected=ref(null)
</script>
<template>
  <section v-if="enabled && rows.length" class="invite-actions">
    <p><Info :size="17"/>{{t('Share this link so your players can add the booking to their accounts. Without it, they may have trouble entering the venue.','شارك الرابط ليضيف اللاعبون الحجز إلى حساباتهم. قد يواجهون صعوبة في دخول الملعب بدونه.')}}</p>
    <div v-for="row in rows" :key="row.id" class="invite-unit">
      <span v-if="bookings.length>1"><bdi>{{row.bookingRef}}</bdi> · {{venueDay(row.booking_date,arabic)}} · <bdi dir="ltr">{{venueTime(row,arabic)}}</bdi></span>
      <div>
        <button class="action solid" aria-haspopup="dialog" @click="selected={id:row.id,paid:false}"><Share2 :size="16"/>{{t('Share free link','مشاركة الرابط المجاني')}}</button>
        <button class="action secondary-link" aria-haspopup="dialog" @click="selected={id:row.id,paid:true}"><TicketPlus :size="16"/>{{t('Create a pay-to-join link','إنشاء رابط انضمام مدفوع')}}</button>
      </div>
    </div>
    <LinkComposer v-if="selected && rows.some(b=>b.id===selected.id)" :anchor="selected.id" :paid="selected.paid" @close="selected=null"/>
  </section>
</template>
<style scoped>
.invite-actions{grid-column:1/-1;position:relative;padding:14px;border:1px solid var(--ev-border);border-radius:15px;background:color-mix(in srgb,var(--ev-blue) 5%,var(--ev-paper));display:grid;gap:12px;text-align:start;min-width:0}
.invite-actions p{font-size:.85rem;color:var(--ev-ink);display:flex;align-items:flex-start;line-height:1.5;gap:9px;margin:0}
.invite-actions p svg{color:var(--ev-blue);flex:none;margin-top:2px}
.invite-unit{display:flex;flex-wrap:wrap;align-items:center;gap:9px;justify-content:space-between;font-size:.8rem}
.invite-unit span{font-weight:600;overflow-wrap:anywhere}
.invite-unit>div{display:grid;gap:3px;min-width:0;flex:auto;max-width:310px}
.invite-unit+.invite-unit{border-top:1px solid var(--ev-border);padding-top:12px}
.invite-unit .action{justify-content:center;width:100%;min-height:42px}
.invite-unit .secondary-link{font-size:.82rem;color:var(--ev-blue);background:transparent;border:0}
@media(min-width:850px){.activity-card .invite-actions:has(>.invite-unit:only-of-type){grid-template-columns:minmax(0,1fr) 246px;align-items:center}}
@media(max-width:740px){.invite-unit>div{max-width:none}}
</style>
