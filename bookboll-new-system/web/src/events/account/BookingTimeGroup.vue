<script setup>
import { CalendarDays, MapPin, ListChecks, ChevronRight } from 'lucide-vue-next'
import { venueDay, venueTime } from '../../lib/bookingOrder.js'
import { arabic, t, label, statusTone, money } from './labels.js'
import BookingInvites from '../invitations/BookingInvites.vue'
defineProps({slot:{type:Object,required:true},compact:Boolean})
defineEmits(['open'])
</script>
<template>
  <section class="time-group">
    <div class="time-stamp">
      <CalendarDays :size="16"/>{{venueDay(slot.first.booking_date,arabic)}}
      <bdi dir="ltr">{{venueTime(slot.first,arabic)}}</bdi>
      <span v-if="slot.units.length>1" class="multiplicity" dir="ltr">× {{slot.units.length}}</span>
    </div>
    <template v-if="!compact">
      <h3><bdi>{{slot.first.listingName}}</bdi></h3>
      <p><MapPin :size="15"/><bdi>{{slot.first.locationName}}</bdi><bdi>{{slot.first.timezone}}</bdi></p>
    </template>
    <details class="group-refs">
      <summary><ListChecks :size="16"/>{{t('Booking references','أرقام الحجوزات')}} ({{slot.units.length}})</summary>
      <button v-for="r in slot.units" :key="r.id" class="visit-row" :data-focus="'booking'+r.id" @click="$emit('open',{booking:r.id})">
        <span><bdi dir="ltr">{{r.bookingRef}}</bdi><small :class="statusTone(r.booking_status)">{{label(r.booking_status)}}</small></span>
        <bdi dir="ltr">{{money(r.total,r.currency)}}</bdi><ChevronRight class="flip" :size="17"/>
      </button>
    </details>
    <BookingInvites v-if="!slot.first.gameSize" :key="slot.units.map(r=>r.id).join('-')" :bookings="slot.units"/>
  </section>
</template>
<style scoped>
.time-group{display:grid;min-width:0;gap:5px;border-top:1px dashed var(--ev-border);padding-block:17px}
.time-group h3{font-size:1rem;color:var(--ev-ink)}
.time-group p,.time-stamp{display:flex;align-items:center;gap:6px 10px;flex-wrap:wrap}
.time-stamp,.time-group .group-refs summary{color:var(--ev-blue);font-size:.84rem;font-weight:700}
.time-group p{color:var(--ev-secondary)}
.multiplicity{border-radius:14px;padding:3px 9px;background:color-mix(in srgb,var(--ev-blue) 10%,var(--ev-paper))}
.account-stage .time-group .group-refs summary{display:flex;align-items:center;gap:6px;cursor:pointer;list-style:none;min-height:36px;font-size:.8rem;font-weight:600}
.group-refs summary::-webkit-details-marker{display:none}
.group-refs summary:before{content:'';height:6px;width:6px;border-inline-end:2px solid;border-bottom:2px solid;transform:rotate(-45deg);margin-inline:1px 4px}
[dir=rtl] .group-refs summary:before{transform:rotate(135deg)}
.group-refs[open] summary:before{transform:rotate(45deg)}
.time-group .visit-row{width:100%}
.time-group :deep(.invite-actions){margin-top:0}
</style>
