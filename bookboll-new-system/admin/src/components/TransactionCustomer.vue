<script setup>
import { computed } from 'vue'
import { ArrowUpRight, ClipboardCheck, History, Mail, Phone, UserRound } from 'lucide-vue-next'
import WhatsappIcon from './WhatsappIcon.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
const { can } = useCurrentUser()
const props = defineProps({ record: Object, memberProfile: Boolean })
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
    <header>
      <UserRound :size="17" />
      <h3>{{ memberProfile ? 'Member contact' : 'Customer and service' }}</h3>
    </header>
    <strong v-if="record.name">{{ record.name }}</strong>
    <p v-if="record.program_name">
      {{ record.program_name }}<template v-if="record.venue_name"> · {{ record.venue_name }}</template>
    </p>
    <p v-if="phone || email" class="tc-contact">{{ [phone, email].filter(Boolean).join(' · ') }}</p>
    <p v-if="memberProfile && !phone" class="tc-contact">No phone number on file.</p>
    <div class="tc-actions">
      <a v-if="dial" :href="'tel:' + dial"><Phone />Call</a>
      <a
        v-if="international"
        :href="'https://wa.me/' + international"
        target="_blank"
        rel="noopener noreferrer"
        ><WhatsappIcon />WhatsApp</a
      >
      <a v-if="email" :href="'mailto:' + email"><Mail />Email</a>
      <router-link
        v-if="record.customer_id"
        :to="{ path: '/customers', query: { customer: String(record.customer_id), view: 'history' } }"
        @click="$emit('navigate')"
        ><History />Customer history</router-link
      >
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
.transaction-customer {
  border-block: 1px solid var(--border);
  padding: 16px 0;
  min-width: 0;
}
.transaction-customer header,
.tc-actions,
.tc-actions > a {
  display: flex;
  align-items: center;
}
.transaction-customer header {
  gap: 7px;
  color: var(--text-secondary);
  margin-bottom: 9px;
}
.transaction-customer header h3 {
  margin: 0;
  font-size: 13px;
}
.transaction-customer > strong {
  font-size: 15px;
  color: var(--text);
}
.transaction-customer p {
  margin: 5px 0;
  color: var(--text-secondary);
  line-height: 1.5;
  font-size: 13px;
  overflow-wrap: anywhere;
}
.tc-actions {
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 12px;
}
.tc-actions:empty {
  display: none;
}
.tc-actions > a {
  gap: 6px;
  min-height: 34px;
  padding: 4px 10px;
  border: 1px solid var(--border);
  border-radius: 6px;
  background: var(--surface);
  color: var(--primary);
  font-size: 12px;
  font-weight: 600;
  text-decoration: none;
}
.tc-actions svg {
  width: 15px;
  height: 15px;
}
.tc-actions > a:hover {
  background: var(--bg);
}
.tc-actions > a:focus-visible {
  outline: 2px solid var(--primary);
  outline-offset: 2px;
}
</style>
