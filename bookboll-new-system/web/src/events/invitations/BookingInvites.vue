<script setup>
import { computed,ref } from 'vue'
import { Share2,TicketPlus,Users } from 'lucide-vue-next'
import { isPreviewEnvironment } from '../../lib/brand.js'
import { isEmbedded } from '../../lib/embed.js'
import { canShareBooking,venueTime } from '../../lib/bookingOrder.js'
import { customerTheme } from '../../lib/customerSession.js'
import { t,arabic } from '../account/labels.js'
import LinkComposer from './LinkComposer.vue'

const props=defineProps({ bookings:{type:Array,required:true} })
const enabled=isPreviewEnvironment(location.hostname) && !isEmbedded()
const selected=ref(null)
const game=computed(()=>props.bookings[0]?.gameSize>0)
const groups=computed(()=>{
  const rows=props.bookings.filter(b=>b.period!=='past' && canShareBooking(b))
  if(!game.value)return rows.map(first=>({key:first.id,first,units:[first]}))
  if(rows.length!==props.bookings[0].gameSize || rows.length!==props.bookings.length)return []
  return [{key:rows.map(r=>r.id).join('-'),first:rows[0],units:rows}]
})
function open({units,first,key},view){
  const anchor=Math.min(...units.map(r=>r.id))
  const reference=units.length===1?first.bookingRef:t('All times and courts','كل المواعيد والملاعب')
  selected.value={anchor,reference,view,key}
}
</script>
<template>
  <section v-if="enabled && groups.length" class="invite-actions ev-root" :class="{'ev-dark':customerTheme==='dark'}" data-no-translate>
    <p v-if="game" class="game-note"><Share2 :size="17"/><span><strong>{{t('Invite players','دعوة اللاعبين')}}</strong> {{t('One game includes all times and courts. Share privately so players can show the booking at entry.','تشمل المباراة كل المواعيد والملاعب. شارك الرابط الخاص ليتمكن اللاعبون من عرض الحجز عند الدخول.')}}</span></p>
    <div v-for="group in groups" :key="group.key" class="invite-unit">
      <bdi v-if="!game && bookings.length>1" dir="ltr">{{group.first.bookingRef}}</bdi>
      <div class="invite-tools" role="group" :aria-label="venueTime(group.first,arabic)+' · '+group.first.listingName">
        <button class="free-link" aria-haspopup="dialog" @click="open(group,'free')"><Share2 :size="16"/>{{t('Share free link','مشاركة الرابط المجاني')}}</button>
        <button class="secondary-link" aria-haspopup="dialog" @click="open(group,'paid')"><TicketPlus :size="17"/>{{t('Create pay-to-join link','إنشاء رابط انضمام مدفوع')}}</button>
        <button class="roster-action" aria-haspopup="dialog" @click="open(group,'players')"><Users :size="16"/>{{t('View players','عرض اللاعبين')}}</button>
      </div>
    </div>
    <LinkComposer v-if="selected && groups.some(g=>g.key===selected.key)" :anchor="selected.anchor" :reference="selected.reference"
      :paid="selected.view==='paid'" :players="selected.view==='players'" @close="selected=null"/>
  </section>
</template>
<style scoped>
.invite-actions .game-note{display:flex;gap:9px;align-items:flex-start;color:var(--ev-secondary);font-size:.82rem;margin:0;line-height:1.5}
.game-note strong{display:block;color:var(--ev-ink);font-size:.92rem}
.game-note svg{color:var(--ev-accent);flex:none;margin-top:2px}
.invite-actions.ev-root{container-type:inline-size;grid-column:1/-1;display:grid;gap:10px;min-width:0;text-align:start;background:transparent;margin-block-start:10px}
.invite-unit{display:grid;gap:6px;min-width:0}
.invite-unit>bdi{font-weight:700;color:var(--ev-blue);font-size:.8rem}
.invite-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.invite-tools button{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:44px;padding:8px 12px;border-radius:11px;border:1px solid var(--ev-border);background:var(--ev-paper);color:var(--ev-ink);font-size:.8125rem;line-height:1.3;font-weight:650;cursor:pointer;text-align:center;transition:box-shadow .15s}
.invite-tools .free-link{background:var(--ev-action);color:var(--ev-on);border-color:transparent}
.invite-tools .secondary-link{color:var(--ev-blue);background:color-mix(in srgb,var(--ev-blue) 7%,var(--ev-paper));border-color:color-mix(in srgb,var(--ev-blue) 21%,var(--ev-paper))}
.invite-tools button:hover,.invite-tools button:focus-visible{box-shadow:0 0 0 2px var(--ev-paper),0 0 0 4px var(--ev-blue)}
.invite-tools svg{flex:none}
@container(max-width:510px){
 .invite-tools{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr)}
 .invite-tools button{width:100%;padding-inline:6px}
 .secondary-link{grid-column:1/-1;grid-row:2}
}
@container(max-width:282px){.invite-tools{grid-template-columns:minmax(0,1fr)}}
</style>
