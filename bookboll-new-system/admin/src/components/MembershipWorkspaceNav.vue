<script setup>
import { computed } from 'vue'
import { GraduationCap } from 'lucide-vue-next'
import { NAV_GROUPS } from '../lib/navGroups.js'
import { canAccessPage } from '../lib/permissions.js'
import { useCurrentUser } from '../lib/currentUser.js'

const { role, currentOverrides } = useCurrentUser()
const workspace = NAV_GROUPS.find(group => group.key === 'memberships')
const links = computed(() => [
  ...workspace.items,
  { path: '/listings', to: '/listings?type=membership', label: 'Membership listings', icon: GraduationCap },
].filter(item => canAccessPage(item.path, role.value, currentOverrides.value)))
</script>
<template>
  <nav class="membership-workspace" aria-label="Membership workspace">
    <router-link v-for="item in links" :key="item.path" :to="item.to || item.path">
      <component :is="item.icon" :size="16" aria-hidden="true" />{{ item.label }}
    </router-link>
  </nav>
</template>
<style scoped>
.membership-workspace { display:flex; gap:6px; margin:20px 0; border-bottom:1px solid var(--border); }
.membership-workspace a { display:flex; align-items:center; justify-content:center; gap:7px; min-height:44px; padding:0 12px; color:var(--text-secondary); font-weight:600; font-size:13px; text-decoration:none; text-align:center; border-bottom:3px solid transparent; }
.membership-workspace a[aria-current=page] { color:var(--info-ink); border-color:currentColor; }
.membership-workspace a:hover { background:var(--bg); }
@media(max-width:560px) { .membership-workspace { gap:0; } .membership-workspace a { flex:1; padding:5px; font-size:12px; } .membership-workspace svg { display:none; } }
</style>
