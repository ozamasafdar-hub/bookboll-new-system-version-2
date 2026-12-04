<script setup>
import { computed } from 'vue'
import { ArrowUpRight, ClipboardCheck, History, Mail, Phone, UserRound } from 'lucide-vue-next'
import WhatsappIcon from './WhatsappIcon.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
const { can } = useCurrentUser()
const props = defineProps({ record: Object, memberProfile: Boolean, bookingProfile: Boolean })
defineEmits(['navigate'])
const phone = computed(() => String(props.record?.phone || '').trim())
const dial = computed(() =>
  /^\+?[\d\s().-]{6,32}$/.test(phone.value) ? phone.value.replace(/[^\d+]/g, '') : '',
)
const international = computed(() =>
  /^\+[1-9]\d{6,14}$/.test(dial.value)
    ? dial.value.slice(1)
    : /^00[1-9]\d{6,14}$/.test(dial.value)
      ? dial.value.slice(2)
      : '',
)
const email = computed(() => (/^[^\s@]+@[^\s@]+$/.test(props.record?.email || '') ? props.record.email : ''))
const memberTab = (tab) => ({
  path: '/subscriptions',
  query: { member: String(props.record.member_id), program: String(props.record.program_id), tab },
})
</script>
<template>
  <section
    v-if="record && (record.name || record.program_name || record.member_id || email || dial)"
    class="transaction-customer"
  >
    <div class="tc-identity">
      <span class="tc-avatar"><UserRound :size="21" aria-hidden="true"/></span>
      <div>
        <h3>{{ memberProfile ? 'Member contact' : bookingProfile ? 'Booking customer' : 'Customer and service' }}</h3>
        <strong v-if="record.name">{{ record.name }}</strong>
        <p v-if="record.program_name || record.listing_name || record.venue_name">{{ [record.program_name || record.listing_name,record.venue_name].filter(Boolean).join(' · ') }}</p>
      </div>
    </div>
    <p v-if="phone || email" class="tc-contact"><span v-if="phone">{{ phone }}</span><span v-if="email">{{ email }}</span></p>
    <p v-if="(memberProfile || record.booking_customer_id) && !phone" class="tc-contact">No phone number on file.</p>
    <div v-if="dial || email" class="tc-actions tc-channels">
      <a class="tc-call" v-if="dial" :href="'tel:' + dial"><Phone />Call</a>
      <a
        class="tc-whatsapp" v-if="international"
        :href="'https://wa.me/' + international"
        target="_blank"
        rel="noopener noreferrer"
        ><WhatsappIcon />WhatsApp</a
      >
      <a class="tc-email" v-if="email" :href="'mailto:' + email"><Mail />Email</a>
    </div>
    <div class="tc-actions tc-records">
      <router-link
        v-if="record.customer_id"
        :to="{ path: '/customers', query: { customer: String(record.customer_id), view: 'history' } }"
        @click="$emit('navigate')"
        ><History />Customer history</router-link
      >
      <router-link
        v-if="record.booking_customer_id && !record.customer_id"
        :to="{path:'/bookings', query:{customer_id:String(record.booking_customer_id), customer:record.name}}"
        title="View this customer’s booking history"
        @click="$emit('navigate')"
        ><History />Customer history</router-link>
      <router-link
        v-if="bookingProfile && record.customer_id && record.booking_customer_id"
        :to="{path:'/bookings', query:{customer_id:String(record.booking_customer_id), customer:record.name}}"
        @click="$emit('navigate')"
        >View all bookings</router-link>
      <router-link
        v-if="!record.customer_id && record.member_id"
        :to="memberTab('activity')"
        @click="$emit('navigate')"
        ><History />Member history</router-link
      >
      <router-link
        v-if="record.member_id && !memberProfile"
        :to="memberTab('profile')"
        @click="$emit('navigate')"
        >Member #{{ record.member_id }}<ArrowUpRight
      /></router-link>
      <router-link
        v-if="record.member_id && !memberProfile"
        :to="memberTab('attendance')"
        @click="$emit('navigate')"
        ><ClipboardCheck />Attendance</router-link
      >
      <router-link
        v-if="record.program_id && (can(CAP.MANAGE_LISTINGS) || can(CAP.MANAGE_PLATFORM_CATALOG))"
        :to="{ path: '/memberships', query: { listing: record.program_id } }"
        @click="$emit('navigate')"
        >Listing #{{ record.program_id }}<ArrowUpRight
      /></router-link>
      <router-link
        v-if="record.receipt_id && can(CAP.ACCEPT_PAYMENTS)"
        :to="{ path: '/payments', query: { member: record.member_id, memberReceipt: record.receipt_id } }"
        @click="$emit('navigate')"
        >Payment receipt #{{ record.receipt_id }}<ArrowUpRight
      /></router-link>
      <router-link
        v-else-if="record.receipt_id"
        :to="{
          path: '/subscriptions',
          query: { member: record.member_id, tab: 'payments', receipt: record.receipt_id },
        }"
        @click="$emit('navigate')"
        >Receipt #{{ record.receipt_id }}<ArrowUpRight
      /></router-link>
    </div>
  </section>
</template>
<style scoped>
.transaction-customer { border:1px solid var(--border); background:var(--surface); border-radius:12px; padding:17px; min-width:0; }
.tc-identity { display:flex; align-items:flex-start; gap:12px; }
.tc-identity > div { min-width:0; overflow-wrap:anywhere; }
.tc-avatar { flex:none; width:38px; height:38px; display:grid; place-items:center; background:#e9efff; color:#214ec5; border-radius:10px; }
.tc-identity h3 { margin:0 0 4px; font-size:12px; font-weight:600; color:var(--text-secondary); }
.tc-identity strong { display:block; font-size:17px; line-height:1.3; }
.transaction-customer p { font-size:13px; line-height:1.5; margin:4px 0 0; color:var(--text-secondary); }
.transaction-customer .tc-contact { display:flex; flex-wrap:wrap; gap:2px 14px; margin:12px 0 0; overflow-wrap:anywhere; }
.tc-actions { display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin-top:12px; }
.tc-actions:empty { display:none; }
.tc-actions a { display:inline-flex; align-items:center; justify-content:center; gap:6px; min-height:36px; padding:5px 11px; border-radius:7px; font-size:13px; font-weight:600; text-decoration:none; }
.tc-actions svg { width:15px; height:15px; flex:none; }
.tc-channels .tc-call { background:#2355cb; color:white; }
.tc-channels .tc-whatsapp { background:#087143; color:white; }
.tc-channels .tc-email { color:#243c87; background:#e8edff; }
.tc-records { border-top:1px solid var(--border); padding-top:9px; }
.tc-records a { color:var(--info-ink); background:var(--info-bg); }
.tc-actions a:hover { filter:brightness(.91); text-decoration:underline; }
.tc-actions a:focus-visible { outline:2px solid var(--primary); outline-offset:3px; }
@media(max-width:600px) { .tc-actions a { min-height:44px; } }
</style>
