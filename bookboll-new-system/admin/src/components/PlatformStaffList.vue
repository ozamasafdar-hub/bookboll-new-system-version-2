<script setup>
import { ref } from 'vue'
import { CalendarDays, ChevronDown, Clock3, Globe, KeyRound, Mail, MapPin, Shield, Trash2, UserCog } from 'lucide-vue-next'
import { roleLabel } from '../lib/permissions.js'

const props = defineProps({
  accounts: Array, icons: Object, actorId: [Number, String],
  superadmin: Boolean, canEdit: Function, assignableRoles: Array,
})
defineEmits(['edit','security','remove'])
const expanded = ref(null)
const self = u => String(u.id) === String(props.actorId)
const removable = u => !self(u) && String(u.id) !== '1' && props.canEdit(u) && props.assignableRoles.includes(u.role)
const initials = u => (u.full_name || u.email || '?').trim().split(/\s+/).slice(0,2).map(word => word[0]).join('').toUpperCase()
const status = value => ({active:'Active',inactive:'Inactive',pending:'Pending',blocked:'Blocked'}[value] || 'Unknown')
const date = value => value ? new Date(value).toLocaleDateString('en-GB', {day:'numeric',month:'short',year:'numeric'}) : '—'
const time = value => new Date(value).toLocaleTimeString('en-US', {hour:'numeric',minute:'2-digit'})
</script>

<template>
  <div class="staff-list">
    <div class="staff-columns" aria-hidden="true">
      <span>Account</span><span>Role</span><span>Venue access</span><span>Status</span><span>Last sign-in</span><span>Actions</span>
    </div>
    <article v-for="u in accounts" :key="u.id" class="staff-row" :class="[u.role,{open:expanded===u.id}]" :aria-label="u.full_name || u.email" @keydown.esc="expanded=null">
      <div class="staff-summary">
        <button class="person" :aria-expanded="expanded===u.id" :aria-controls="'staff-'+u.id" @click="expanded=expanded===u.id?null:u.id">
          <span class="initials" aria-hidden="true">{{ initials(u) }}</span>
          <span class="identity">
            <strong>{{ u.full_name || 'Unnamed account' }} <small v-if="self(u)">You</small></strong>
            <span class="email" :title="u.email">{{ u.email }}</span>
          </span>
        </button>
        <span class="role"><component :is="icons[u.role] || Shield" :size="15" aria-hidden="true"/>{{ roleLabel(u.role) }}</span>
        <div class="scope">
          <component :is="u.access.global ? Globe : MapPin" :size="15" aria-hidden="true"/>
          <div>{{ u.access.label }}<small v-if="u.access.detail">{{ u.access.detail }}</small></div>
        </div>
        <span class="status" :class="u.status">{{ status(u.status) }}</span>
        <div class="last-seen">
          <Clock3 :size="14" aria-hidden="true"/>
          <span class="mobile">Last sign-in</span>
          <time v-if="u.last_login" :datetime="u.last_login">{{ date(u.last_login) }} <small>{{ time(u.last_login) }}</small></time>
          <span v-else class="never">Never</span>
        </div>
        <div class="staff-actions">
          <button v-if="canEdit(u)" class="access" :aria-label="'Edit access for '+u.full_name" @click="$emit('edit',u)">
            <UserCog :size="16"/> Edit access
          </button>
          <button v-if="superadmin && !self(u) && canEdit(u)" class="security" title="Account security" :aria-label="'Account security for '+u.full_name" @click="$emit('security',u)">
            <KeyRound :size="16"/><span class="mobile">Security</span>
          </button>
          <button class="more" :aria-label="'Account details for '+u.full_name" title="Account details" :aria-expanded="expanded===u.id"
            :aria-controls="'staff-'+u.id" @click="expanded=expanded===u.id?null:u.id"><ChevronDown :size="17"/></button>
        </div>
      </div>
      <div v-if="expanded===u.id" :id="'staff-'+u.id" class="staff-details">
        <span><Mail :size="15"/>{{ u.email }}</span>
        <span><CalendarDays :size="15"/>Joined {{ date(u.created_at) }}</span>
        <button v-if="removable(u)" class="remove" :aria-label="'Delete account for '+u.full_name" @click="$emit('remove',u)">
          <Trash2 :size="15"/> Delete account
        </button>
        <div v-if="u.access.venues?.length>1" class="venues"><MapPin :size="15"/>{{ u.access.venues.map(v=>v.name).join(' · ') }}</div>
      </div>
    </article>
  </div>
</template>

<style scoped>
.staff-list { background:var(--surface); border:1px solid var(--border); border-radius:14px; color:var(--text); font-size:13px; line-height:1.45; }
.staff-columns,.staff-summary {
  display:grid; align-items:center; gap:14px;
  grid-template-columns:minmax(190px,2.3fr) 145px minmax(115px,1.3fr) 89px 106px 196px;
  padding:16px 18px;
}
.staff-columns { color:var(--text-secondary); font-size:12px; font-weight:600; padding-block:13px; background:var(--bg-subtle); border-radius:14px 14px 0 0; }
.staff-columns span:last-child { text-align:end; }
.staff-row { border-top:1px solid var(--border); --ink:var(--text-secondary); --tint:var(--surface-hover); }
.staff-row:last-child { border-radius:0 0 14px 14px; }
.staff-row:hover { background:color-mix(in srgb,var(--surface-hover) 50%,var(--surface)); }
.staff-row.open { background:color-mix(in srgb,var(--primary-soft) 50%,var(--surface)); }
.super_admin { --ink:var(--purple-ink); --tint:var(--purple-bg); }
.admin,.country_admin { --ink:var(--info-ink); --tint:var(--info-bg); }
.platform_staff { --ink:var(--positive-ink); --tint:var(--positive-bg); }
.data_room { --ink:var(--warning-ink); --tint:var(--warning-bg); }
button { display:inline-flex; align-items:center; justify-content:center; gap:7px; color:inherit; background:none; border:none; padding:0; cursor:pointer; border-radius:8px; font:inherit; }
svg { flex:none; }
.person { text-align:start; gap:12px; min-width:0; justify-content:flex-start; }
.person:hover strong { color:var(--primary-ink); }
.initials { display:grid; place-items:center; flex:none; width:40px; height:40px; border-radius:50%; font-size:14px; font-weight:650; background:var(--tint); color:var(--ink); }
.identity { min-width:0; }
.identity strong { font-size:14px; font-weight:650; overflow-wrap:anywhere; }
.identity strong small { color:var(--primary-ink); font-weight:500; padding-inline-start:3px; }
.email,.scope small,.last-seen small { display:block; margin-top:3px; color:var(--text-muted); font-size:12px; }
.email { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.role,.status { display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; width:fit-content; }
.role { color:var(--ink); }
.scope { display:flex; align-items:baseline; gap:7px; overflow-wrap:anywhere; color:var(--text-secondary); }
.scope svg { align-self:flex-start; margin-top:2px; color:var(--text-muted); }
.status { font-size:11.5px; border-radius:7px; padding:4px 8px; background:var(--surface-hover); color:var(--text-secondary); }
.status:before { content:''; width:6px; height:6px; border-radius:50%; background:currentColor; }
.active { color:var(--positive-ink); background:var(--positive-bg); }
.blocked { color:var(--danger-ink); background:var(--danger-bg); }
.pending { color:var(--warning-ink); background:var(--warning-bg); }
.mobile,.last-seen svg { display:none; }
.never { color:var(--text-muted); }
.staff-actions { display:flex; align-items:center; justify-content:flex-end; gap:6px; }
.staff-actions button,.remove { min-height:36px; min-width:35px; font-size:12px; font-weight:600; color:var(--text-secondary); }
.staff-actions .access { padding:0 10px; background:var(--primary-soft); color:var(--primary-ink); }
.staff-actions button:hover,.staff-actions .more[aria-expanded=true] { background:var(--surface-hover); color:var(--primary-ink); }
.staff-actions .access:hover { background:var(--primary); color:white; }
.more[aria-expanded=true] svg { transform:rotate(180deg); }
.staff-details { display:flex; gap:10px 24px; flex-wrap:wrap; align-items:center; padding:14px 18px; border-top:1px dashed var(--border-strong); font-size:12px; color:var(--text-secondary); }
.staff-details span,.venues { display:flex; align-items:center; gap:7px; overflow-wrap:anywhere; }
.venues { flex-basis:100%; align-items:flex-start; }
.remove { color:var(--danger-ink); margin-inline-start:auto; padding:0 9px; }
.remove:hover { background:var(--danger-bg); }
@container directory (max-width:965px) {
  .staff-list { display:grid; gap:12px; background:transparent; border:none; }
  .staff-columns { display:none; }
  .staff-row { border:1px solid var(--border); border-radius:12px; background:var(--surface); min-width:0; }
  .staff-summary {
    grid-template-columns:minmax(0,1fr) auto auto;
    grid-template-areas:"account role status" "scope actions actions" "date actions actions";
    gap:10px 18px;
  }
  .person { grid-area:account; }
  .role { grid-area:role; }
  .status { grid-area:status; justify-self:end; }
  .scope { grid-area:scope; }
  .scope small,.last-seen small { display:inline; }
  .scope small:before { content:' · '; }
  .last-seen { grid-area:date; display:flex; align-items:center; gap:6px; flex-wrap:wrap; color:var(--text-muted); font-size:12px; }
  .mobile,.last-seen svg { display:inline; }
  .staff-actions { grid-area:actions; gap:10px; }
  .staff-actions button,.remove { min-height:42px; min-width:40px; }
  .security { padding-inline:6px; }
}
@container directory (max-width:650px) {
  .staff-summary { padding:15px; grid-template-columns:minmax(0,1fr) auto; grid-template-areas:"account account" "role status" "scope scope" "date date" "actions actions"; gap:10px; }
  .person { gap:9px; align-items:center; }
  .identity { flex:1; }
  .status { align-self:start; }
  .scope { font-size:12px; }
  .staff-actions { border-top:1px solid var(--border); padding-top:10px; }
  .staff-actions .access { margin-inline-end:auto; }
  .staff-details { padding:12px 15px; display:grid; }
  .remove { margin:0; justify-self:start; padding:0; }
}
@container directory (max-width:340px) {
  .staff-actions { gap:5px; }
  .staff-actions .access { padding:0 6px; }
  .staff-summary { padding:12px; }
  .initials { width:30px; height:30px; font-size:12px; }
}
</style>
