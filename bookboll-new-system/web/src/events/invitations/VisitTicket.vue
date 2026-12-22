<script setup>
import { computed } from 'vue'
import { CalendarDays, Clock3, MapPin, Navigation, Users, LockKeyhole, Check, KeyRound, Ticket } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic,t } from '../account/labels.js'
import GuestScene from './GuestScene.vue'
const props=defineProps({visit:Object, scene:String, title:String, paid:Boolean, joined:Boolean})
const directions=computed(()=>{
  if (!props.joined || !props.visit?.windows?.length) return ''
  const url=props.visit.directions_url
  if (url?.startsWith('https://www.google.com/maps/')) return url
  const venue=props.visit.windows[0].venue
  return venue ? 'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent(venue) : ''
})
</script>
<template>
  <section class="player-ticket">
    <header>
      <div>
        <span class="ticket-label">
          <component :is="joined?Check:scene==='key'?KeyRound:paid?Ticket:LockKeyhole" :size="15"/>
          {{joined?(paid?t('Paid · Joined','مدفوع · تم الانضمام'):t('Joined','تم الانضمام')):scene==='key'?t('Sign in required','يلزم تسجيل الدخول'):paid?t('Test payment','دفع تجريبي'):t('Private · Free','خاصة · مجانية')}}
        </span>
        <h1 tabindex="-1">{{title}}</h1>
      </div>
      <GuestScene :scene="scene"/>
    </header>
    <div v-if="visit?.windows?.length" class="player-schedule">
      <section v-for="(w,i) in visit.windows" :key="i" class="player-window">
        <div v-if="i===0" class="player-day"><CalendarDays :size="18"/>{{venueDay(w.date,arabic)}}</div>
        <strong><Clock3 :size="19"/><bdi dir="ltr">{{venueTime(w,arabic)}}{{w.units>1?' × '+w.units:''}}</bdi></strong>
        <small v-if="i===visit.windows.length-1"><bdi>{{w.timezone}}</bdi></small>
        <h2 v-if="i===visit.windows.length-1"><MapPin :size="19"/><bdi>{{w.venue}}</bdi></h2>
        <p v-if="i===visit.windows.length-1"><bdi>{{w.listing}}</bdi></p>
      </section>
      <div v-if="visit.host" class="player-host"><Users :size="17"/><span>{{t('Hosted by','المستضيف')}} <bdi>{{visit.host}}</bdi></span></div>
      <a v-if="directions" :href="directions" class="player-action soft" target="_blank" rel="noopener noreferrer"><Navigation :size="17"/>{{visit.directions_url?t('Get directions','الاتجاهات'):t('Find venue on map','البحث عن الملعب على الخريطة')}}</a>
    </div>
    <div class="player-stub">
      <slot/>
    </div>
  </section>
</template>
<style>
.ev-root .player-ticket{--gutter:clamp(16px,4vw,28px);overflow:hidden;text-align:start;background:var(--ev-paper);container-type:inline-size;border-radius:22px;border:1px solid var(--ev-border);box-shadow:0 16px 48px #0c354212;overflow-wrap:anywhere}
.ev-root .player-ticket header{position:relative;isolation:isolate;background:linear-gradient(115deg,#072d47 10%,#075465 90%);color:#fff;display:grid;grid-template-columns:1fr 42%;align-items:center;min-height:145px}
.ev-root .player-ticket header>div{padding:22px 0;padding-inline-start:var(--gutter);min-width:0}
.ev-root .player-ticket .guest-art{align-self:end;width:100%;height:auto}
.ev-root .player-ticket .ticket-label{display:inline-flex;align-items:center;gap:5px;color:#e4ff7a;font-weight:650;font-size:.82rem}
.ev-root .player-ticket h1{margin:8px 0 0;color:white;font-size:clamp(1.45rem,4.6vw,2rem);letter-spacing:-.035em;line-height:1.13}
.ev-root .player-ticket:dir(rtl) h1{line-height:1.42;letter-spacing:0}
.ev-root .player-schedule,.ev-root .player-stub{padding:20px var(--gutter);display:grid;grid-template-columns:minmax(0,1fr);gap:14px}
.ev-root .player-window>*{display:flex;gap:10px;align-items:center}
.ev-root .player-window .player-day{font-size:.95rem;font-weight:600;color:var(--ev-secondary)}
.ev-root .player-window strong{font-size:clamp(1.12rem,4.8vw,1.5rem);margin:4px 0;font-weight:760;line-height:1.35}
.ev-root .player-window h2{font-size:1.04rem;margin:16px 0 2px;align-items:baseline}
.ev-root .player-window small,.ev-root .player-window p{padding-inline-start:29px;color:var(--ev-secondary)}
.ev-root .player-window svg,.ev-root .player-host svg{color:var(--ev-accent);flex:none;align-self:start;margin-top:3px}
.ev-root .player-ticket .player-host{display:flex;color:var(--ev-secondary);gap:11px;align-items:start}
.ev-root .player-stub{position:relative;border-top:2px dashed var(--ev-border);background:color-mix(in srgb,var(--ev-accent) 3%,var(--ev-paper));gap:10px}
.ev-root .player-stub:before,.ev-root .player-stub:after{content:'';position:absolute;top:-11px;width:11px;height:22px;background:var(--ev-cloud);border:1px solid var(--ev-border)}
.ev-root .player-stub:before{left:0;border-radius:0 11px 11px 0;border-left:0}.ev-root .player-stub:after{right:0;border-radius:11px 0 0 11px;border-right:0}
.ev-root .player-action{font:inherit;min-height:46px;min-width:0;font-weight:650;text-decoration:none;display:flex;align-items:center;justify-content:center;gap:8px;padding:9px 12px;border-radius:12px;border:1px solid var(--ev-border);background:var(--ev-paper);color:var(--ev-blue);cursor:pointer;text-align:center;white-space:normal}
.ev-root .player-action.solid{background:#1e53d0;color:#fff;border-color:#1e53d0}
.ev-root .player-action.soft{background:var(--ev-tint);color:var(--ev-accent)}
.ev-root .player-action.danger{color:var(--ev-red)}
.ev-root .player-action:disabled{cursor:default;opacity:.65}
.ev-root .player-action:hover:not(:disabled){box-shadow:inset 0 0 0 1px currentColor}
.ev-root .player-ticket :is(button,a,input):focus-visible{outline:3px solid var(--ev-blue);outline-offset:2px}
.ev-root .player-ticket svg:not(.guest-art){flex:none}
@media(max-width:460px){.ev-root .player-ticket header{grid-template-columns:60% 40%;min-height:118px}.ev-root .player-ticket .guest-art{width:115%;margin-inline-start:-15%}.ev-root .player-schedule,.ev-root .player-stub{padding-block:16px}}
@container (max-width:15rem){
  .ev-root .player-ticket header{display:flex;flex-direction:column;align-items:stretch}
  .ev-root .player-ticket header>div{padding:16px var(--gutter) 2px}
  .ev-root .player-ticket .guest-art{width:115px;margin-inline-start:auto}
  .ev-root .player-ticket h1{font-size:1.15rem}
  .ev-root .player-ticket .ticket-label{font-size:.75rem}
  .ev-root .player-window strong{display:block}
  .ev-root .player-window strong svg{display:none}
  .ev-root .player-window small{padding-inline-start:0}
}
</style>
