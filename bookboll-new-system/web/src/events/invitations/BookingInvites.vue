<script setup>
import { computed,ref } from 'vue'
import { Share2,TicketPlus,Info,Users } from 'lucide-vue-next'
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
function open(row, view) {
  selected.value={id:row.id,reference:row.bookingRef,view}
}
</script>
<template>
  <section v-if="enabled && rows.length" class="invite-actions">
    <p><Info :size="17"/>{{t('Share privately so players can add the booking to their accounts and show it at the entrance. Without it, entry may be delayed.','شارك الرابط ليضيف اللاعبون الحجز إلى حساباتهم. قد يواجهون صعوبة في دخول الملعب بدونه.')}}</p>
    <div v-for="row in rows" :key="row.id" class="invite-unit">
      <span v-if="bookings.length>1" class="invite-when">
        <strong>{{venueDay(row.booking_date,arabic)}} <bdi dir="ltr">{{venueTime(row,arabic)}}</bdi></strong>
        <bdi dir="ltr">{{row.bookingRef}}</bdi>
      </span>
      <div class="invite-tools" role="group" :aria-label="row.bookingRef">
        <button class="action solid" aria-haspopup="dialog" @click="open(row,'free')"><Share2 :size="16"/>{{t('Share free link','مشاركة الرابط المجاني')}}</button>
        <button class="action secondary-link" aria-haspopup="dialog" @click="open(row,'paid')"><TicketPlus :size="16"/>{{t('Create a pay-to-join link','إنشاء رابط انضمام مدفوع')}}</button>
        <button class="action roster-action" aria-haspopup="dialog" @click="open(row,'players')"><Users :size="17"/>{{t('View players','عرض اللاعبين')}}</button>
      </div>
    </div>
    <LinkComposer v-if="selected && rows.some(b=>b.id===selected.id)" :anchor="selected.id" :reference="selected.reference" :paid="selected.view==='paid'" :players="selected.view==='players'" @close="selected=null"/>
  </section>
</template>
<style scoped>
.invite-actions{container-type:inline-size;grid-column:1/-1;position:relative;padding:14px;border:1px solid var(--ev-border);border-radius:15px;background:color-mix(in srgb,var(--ev-blue) 5%,var(--ev-paper));display:grid;gap:12px;text-align:start;min-width:0}
.invite-actions p{font-size:.85rem;color:var(--ev-ink);display:flex;align-items:flex-start;line-height:1.5;gap:9px;margin:0}
.invite-actions p svg{color:var(--ev-blue);flex:none;margin-top:2px}
.invite-unit{display:flex;flex-wrap:wrap;align-items:center;gap:9px;justify-content:space-between;font-size:.8rem}
.invite-when{display:grid;gap:3px;color:var(--ev-muted);font-size:.77rem;overflow-wrap:anywhere}
.invite-when strong{display:flex;flex-wrap:wrap;column-gap:8px;color:var(--ev-ink);font-size:.88rem}
.invite-when strong bdi{white-space:nowrap}
.invite-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;min-width:0}
.invite-unit+.invite-unit{border-top:1px solid var(--ev-border);padding-top:12px}
.invite-unit .action{justify-content:center;min-height:44px}
.invite-unit .secondary-link{color:var(--ev-blue);background:transparent;border:0}
.invite-unit .roster-action{color:var(--ev-accent);margin-inline-start:auto}
@container (min-width:715px){.invite-tools{flex:auto}}
@container (max-width:714px){
  .invite-tools{display:grid;width:100%;grid-template-columns:minmax(0,1.16fr) minmax(0,1fr);gap:4px 8px}
  .invite-tools .action{width:100%;padding-inline:7px}
  .invite-tools .secondary-link{grid-area:2/1/3/-1}
}
@container (max-width:292px){
  .invite-tools{grid-template-columns:minmax(0,1fr)}
}
</style>
