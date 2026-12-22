<script setup>
import { computed, ref, watch } from 'vue'
import { CalendarDays, CircleAlert, Clock3, MapPin, RefreshCw, Search, Share2, ShieldCheck, TicketCheck, UserRoundPlus, Users } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic,t } from '../account/labels.js'
import { findPlayers } from './ownerRoster.js'

const props=defineProps({ roster:Object, busy:Boolean, error:[Boolean,Number] })
defineEmits(['refresh','share'])
const slot=computed(()=>props.roster?.slot)
const counts=computed(()=>props.roster?.counts)
const showSearch=computed(()=>counts.value?.total>8)
const filter=ref('total'), query=ref(''), limit=ref(30)
const choices=computed(()=>[
  ['total', Users, t('Joined','انضموا')],
  ['free', TicketCheck, t('Free','مجاني')],
  ['paid', ShieldCheck, t('Paid','مدفوع')],
])
const results=computed(()=>findPlayers(props.roster?.players || [], filter.value, query.value))
watch([filter,query],()=>{ limit.value=30 })
watch(showSearch,value=>{ if(!value)query.value='' })

const formatter=computed(()=>{
  try {
    return new Intl.DateTimeFormat(arabic.value?'ar':'en-GB',{
      timeZone:slot.value.timezone,month:'short',day:'numeric',hour:'numeric',minute:'2-digit',hour12:true,
    })
  } catch { return null }
})
function joinedAt(value){
  return formatter.value && value && Number.isFinite(Date.parse(value)) ? formatter.value.format(new Date(value)) : ''
}
const unavailable=computed(()=>[401,403,404,409].includes(props.error))
</script>

<template>
  <div class="inv-scroll roster-body">
    <span v-if="roster" class="announce" role="status">{{busy?t('Updating…','جارٍ التحديث…'):t('Players shown','عدد اللاعبين المعروضين')+' '+Math.min(results.length,limit)}}</span>
    <div v-if="error" class="roster-feedback">
      <CircleAlert :size="30"/>
      <p role="alert">{{unavailable
        ?t('This roster is only available to the owner of a confirmed, upcoming booking.','قائمة اللاعبين متاحة فقط لصاحب حجز قادم ومؤكد.')
        :t('Couldn’t load the players. Check your connection and try again.','تعذّر تحميل اللاعبين. تحقّق من الاتصال وأعد المحاولة.')}}</p>
      <button class="iv-btn" @click="$emit('refresh')"><RefreshCw :size="16"/>{{t('Try again','إعادة المحاولة')}}</button>
    </div>
    <p v-else-if="!roster" class="roster-feedback" role="status">{{t('Checking who joined…','جارٍ تحميل المشاركين…')}}</p>
    <template v-else>
      <section class="roster-visit">
        <h3><bdi>{{slot.listing}}</bdi></h3>
        <span><MapPin :size="15"/><bdi>{{slot.venue}}</bdi></span>
        <p>
          <span><CalendarDays :size="15"/>{{venueDay(slot.date,arabic)}}</span>
          <span v-for="(w,i) in roster.times" :key="i"><Clock3 :size="15"/><bdi dir="ltr">{{venueTime(w,arabic)}}{{w.units>1?' × '+w.units:''}}</bdi></span>
          <bdi>{{slot.timezone}}</bdi>
        </p>
      </section>
      <div class="roster-tabs" role="group" :aria-label="t('Filter players','تصفية اللاعبين')">
        <button v-for="[id,icon,label] of choices" :key="id" :aria-pressed="id===filter" @click="filter=id">
          <component :is="icon" :size="16"/>{{label}}<strong>{{counts[id]}}</strong>
        </button>
      </div>
      <label v-if="showSearch" class="inv-search">
        <Search :size="18"/>
        <input v-model="query" type="search" :placeholder="t('Search players','بحث عن لاعب')" :aria-label="t('Search players','بحث عن لاعب')"/>
      </label>
      <p v-if="counts.paid" class="protection"><ShieldCheck :size="17"/>{{t('Paid players have a confirmed place and can’t be removed.','أماكن اللاعبين الذين دفعوا مؤكدة ولا يمكن إزالتهم.')}}</p>
      <ul v-if="results.length" class="players" :aria-label="t('Joined players','اللاعبون المنضمون')">
        <li v-for="(player,i) in results.slice(0,limit)" :key="i">
          <span class="bib" aria-hidden="true">{{Array.from(player.name)[0]?.toUpperCase() || '•'}}</span>
          <div>
            <strong><bdi>{{player.name || t('Player ','لاعب ')+player.number}}</bdi></strong>
            <small v-if="joinedAt(player.joined_at)">{{t('Joined','انضم في')}} <bdi>{{joinedAt(player.joined_at)}}</bdi></small>
          </div>
          <span v-if="player.admission==='paid'" class="inv-tag"><ShieldCheck :size="15"/>{{t('Paid','مدفوع')}}</span>
          <span v-else class="inv-tag free"><TicketCheck :size="15"/>{{t('Free','مجاني')}}</span>
        </li>
      </ul>
      <button v-if="results.length>limit" class="iv-btn" @click="limit+=30">{{t('Show more players','عرض المزيد من اللاعبين')}}</button>
      <div v-if="!results.length" class="roster-feedback" role="status">
        <UserRoundPlus :size="30"/>
        <template v-if="!counts.total">
          <h3>{{t('No one has joined yet','لم ينضم أحد بعد')}}</h3>
          <p>{{t('Share the private link with your group. Players appear here when they join.','شارك الرابط الخاص مع مجموعتك. سيظهر اللاعبون هنا عند انضمامهم.')}}</p>
        </template>
        <template v-else>
          <p>{{t('No players match this view.','لا يوجد لاعبون مطابقون.')}}</p>
          <button class="iv-btn plain" @click="query='';filter='total'">{{t('Show all players','عرض كل اللاعبين')}}</button>
        </template>
      </div>
    </template>
  </div>
  <footer v-if="roster" class="inv-footer roster-actions">
    <button class="iv-btn" :disabled="busy" @click="$emit('refresh')"><RefreshCw :size="16"/>{{busy?t('Updating…','جارٍ التحديث…'):t('Refresh','تحديث')}}</button>
    <button class="iv-btn solid" :disabled="busy" @click="$emit('share')"><Share2 :size="16"/>{{t('Share free link','مشاركة الرابط المجاني')}}</button>
  </footer>
</template>

<style scoped>
.announce{position:absolute;clip-path:inset(50%);height:1px;width:1px;overflow:hidden}
.roster-body{padding:18px var(--iv-gutter) 6px;container-type:inline-size}
.roster-visit{padding:15px 18px;border-radius:16px;background:#073648;color:#fff;overflow-wrap:anywhere}
.ev-root .roster-visit h3{color:inherit;font-size:1.1rem;line-height:1.3;margin-bottom:4px}
.roster-visit p,.roster-visit span,.roster-body .protection{display:flex;align-items:center;gap:7px}
.roster-visit span,.roster-visit p{color:#e1f5f6;font-size:.83rem}
.roster-visit svg{color:#dff658}
.roster-visit p{border-top:1px dashed #5c8d9d;margin-top:10px;padding-top:10px;flex-wrap:wrap;column-gap:14px}
.roster-visit p>bdi{font-size:.75rem;color:#bde5ea}
.roster-tabs{display:flex;align-items:stretch;gap:5px;padding-block:15px 9px}
.roster-tabs button{flex:1 1 auto;flex-wrap:wrap;gap:6px;border:1px solid transparent;background:var(--ev-cloud);color:var(--ev-secondary);border-radius:11px;padding:7px;font-size:.86rem}
.roster-tabs strong{color:var(--ev-ink);overflow-wrap:anywhere}
.roster-tabs button[aria-pressed=true]{color:var(--ev-accent);background:var(--iv-mint);border-color:var(--ev-accent)}
.roster-tabs button:hover{color:var(--ev-ink);border-color:var(--ev-border)}
.roster-body .inv-search{margin-block:6px 12px}
.roster-body .inv-search input::placeholder{color:var(--ev-secondary);opacity:1}
.roster-body .protection{align-items:start;margin:6px 0;color:var(--ev-green);font-size:.82rem}
.protection svg{margin-top:2px}
.players{padding:0;list-style:none;margin:0}
.players li{display:flex;align-items:center;gap:12px;padding:14px 0}
.players li+li{border-block-start:1px solid var(--ev-border)}
.players li>div{flex:1;overflow-wrap:anywhere;font-size:.95rem}
.players li small{font-size:.82rem}
.players .bib{display:grid;place-items:center;width:38px;aspect-ratio:1;border-radius:50%;font-weight:750;background:var(--iv-tint);color:var(--iv-accent)}
.players li:nth-child(3n+2) .bib{color:var(--ev-accent);background:var(--iv-mint)}
.players li:nth-child(3n+3) .bib{color:var(--ev-amber);background:color-mix(in srgb,var(--ev-amber) 10%,var(--ev-paper))}
.players .free{background:var(--iv-tint);color:var(--iv-accent)}
.roster-feedback{display:grid;justify-items:center;gap:8px;text-align:center;padding:24px 6px 28px}
.roster-feedback h3{font-size:1.1rem}
.roster-feedback p{max-width:36ch}
.roster-feedback>svg{color:var(--ev-accent)}
.roster-feedback:has([role=alert])>svg{color:var(--ev-amber)}
.roster-actions{flex-wrap:wrap}
@container(max-width:325px){
  .roster-tabs button{flex:1 1 0;font-size:.81rem;padding-inline:2px;gap:4px}
  .roster-tabs button svg{display:none}
  .players li{gap:8px}
  .players .bib{width:30px}
}
@container (max-width:16rem){
  .roster-tabs,.roster-actions,.players li{flex-wrap:wrap}
  .roster-tabs button{flex:1 1 4.5rem}
  .roster-actions .iv-btn{flex:1 1 100%}
  .players li>div{flex:1 1 7rem}
  .players .inv-tag{margin-inline-start:auto}
}
@media (max-width:340px){
  .roster-actions .iv-btn{padding-inline:7px}
}
</style>
