<script setup>
import { appLang } from '../lib/autoTranslate.js'
import { local, tr } from '../lib/noticeLanguage.js'
/**
 * AdminBell — the dashboard header's notification bell (providers + staff).
 * Notifications are stored server-side and written when things happen; unread
 * state is the notification's own read_at. Subscribes to Laravel Echo / Pusher
 * (private-refresh.{userId}) for live updates; falls back to a slow poll.
 */
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { visibleNotices, groupNotices } from '../lib/notificationCenter.js'
import { apiFetch } from '../lib/api.js'
import { supportSession } from '../lib/businessSupport.js'
import { Settings2, CreditCard } from 'lucide-vue-next'
import { useRoute } from 'vue-router'
import { useCurrentUser } from '../lib/currentUser.js'
import { loadBellFeed, markAllRead as apiMarkAllRead } from '../lib/bellFeed.js'
import { subscribeStaffRefresh, unsubscribeStaffRefresh } from '../lib/echo.js'
import { Bell, Inbox, CalendarCheck, GraduationCap, ListChecks, TriangleAlert as AlertTriangle, Banknote, UserPlus } from 'lucide-vue-next'

const route = useRoute()
const { currentUser, activeUserId } = useCurrentUser()
const uid = computed(() => activeUserId.value || currentUser.value?.id || '')

import PlatformActions from './PlatformActions.vue'
const actionCounts=ref({})
function updateCounts(event){ actionCounts.value=event.detail }
onMounted(()=>window.addEventListener('bb-review-counts',updateCounts))
onUnmounted(()=>window.removeEventListener('bb-review-counts',updateCounts))
const open = ref(false)
const items = ref([])
const filter = ref('all')
const support = Boolean(supportSession())
const digest = ref(false), operations = ref(0)
const visible = computed(() => visibleNotices(items.value,filter.value))
const groups = computed(()=>groupNotices(visible.value,digest.value && filter.value==='all'))
async function openItem(n) {
  open.value = false
  if (!support && !n.read && (await apiFetch('/admin/notifications/read/'+n.id,{ method:'POST' })).success) refresh()
}
const unread = ref(0)
let timer = null
let busy = false
let refreshChannel = null
let liveRefreshTimer = null

async function refresh() {
  if (!uid.value || busy) return
  busy = true
  try {
    const feed = await loadBellFeed()
    actionCounts.value = feed.actionCounts||{}
    digest.value = feed.digest
    operations.value = feed.operations
    items.value = feed.items
    unread.value = feed.unread
  } finally { busy = false }
}

/** Debounce bursty Pusher events into one feed reload. */
function scheduleLiveRefresh() {
  if (liveRefreshTimer) clearTimeout(liveRefreshTimer)
  liveRefreshTimer = setTimeout(() => { liveRefreshTimer = null; refresh() }, 400)
}

function setupPusher() {
  teardownPusher()
  if (!uid.value) return
  refreshChannel = subscribeStaffRefresh(uid.value, (payload) => {
    if (import.meta.env.DEV) {
      console.log('[Bookboll Bell] refresh event', payload)
    }
    scheduleLiveRefresh()
  })
}

function teardownPusher() {
  if (refreshChannel) {
    unsubscribeStaffRefresh(refreshChannel)
    refreshChannel = null
  }
}

const isUnread = (n) => !n.read
const unreadCount = computed(() => unread.value)

async function markAllSeen() {
  if (!unread.value) return
  if (support || !await apiMarkAllRead()) return
  items.value = items.value.map(n => ({ ...n, read: true }))
  unread.value = 0
}
function toggle() {
  open.value = !open.value
  // Opening only re-reads the feed. Unread items stay highlighted until the
  // reader clears them with "Mark all read" — auto-clearing on open made that
  // button dead and hid what was new before it could be seen.
  if (open.value) refresh()
}

const rootEl = ref(null)
function onDocClick(e) { if (open.value && rootEl.value && !rootEl.value.contains(e.target)) open.value = false }

onMounted(() => {
  refresh()
  setupPusher()
  // Fallback when Pusher is offline / misconfigured
  timer = setInterval(refresh, 120000)
  document.addEventListener('click', onDocClick, true)
})
onUnmounted(() => {
  clearInterval(timer)
  if (liveRefreshTimer) clearTimeout(liveRefreshTimer)
  teardownPusher()
  document.removeEventListener('click', onDocClick, true)
})
watch(uid, () => { refresh(); setupPusher() })
watch(() => route.fullPath, () => { if (!open.value) refresh() })

const ICONS = { payment: CreditCard, booking: CalendarCheck, member: GraduationCap, approval: ListChecks, wallet: Banknote, provider: UserPlus }
function iconFor(n) { return n.tone === 'warn' ? AlertTriangle : (ICONS[n.kind] || Bell) }

function ago(ts) {
  const s = Math.max(0, (Date.now() - new Date(ts).getTime()) / 1000)
  if (appLang.value==='ar') return s<60?'الآن':new Intl.RelativeTimeFormat('ar').format(-Math.floor(s/(s<3600?60:s<86400?3600:86400)),s<3600?'minute':s<86400?'hour':'day')
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}
</script>

<template>
  <div ref="rootEl" class="ab" :data-no-translate="appLang==='ar'?'':null">
    <button class="icon-btn ab-btn" :class="{ on: open }" :title="local('Notifications')" :aria-label="local('Notifications')" :aria-expanded="open" @click="toggle">
      <Bell :size="18" />
      <span v-if="unreadCount" class="ab-badge">{{ unreadCount > 9 ? '9+' : unreadCount }}</span>
    </button>

    <div v-if="open" class="ab-panel">
      <div class="ab-head">
        <span>{{local("Notifications")}}</span>
        <button v-if="unread && !support" class="ab-clear" @click="markAllSeen">{{local("Mark all read")}}</button>
      </div>

      <PlatformActions v-if="!support && Object.keys(actionCounts).length" compact :counts="actionCounts" @close="open=false"/>
      <div class="ab-tabs" :aria-label="local('Inbox filters')">
        <button v-for="(label,k) in {all:'All',unread:'Unread',action:'Action needed'}" :key="k" :aria-pressed="filter===k" @click="filter=k">{{local(label)}}</button>
      </div>
      <router-link v-if="operations" class="ab-settings" to="/notifications?tab=operations" @click="open=false"><AlertTriangle :size="16"/>{{local('Delivery issues')}} ({{operations}})</router-link>
      <div v-if="!visible.length" class="ab-empty">
        <Inbox :size="26" />
        <span>{{local("No new messages")}}</span>
        <small>{{local("Bookings, members, approvals and payout updates show up here.")}}</small>
      </div>

      <div v-else class="ab-list">
        <component v-for="group in groups" :key="group.key" :is="group.day?'details':'div'">
          <summary v-if="group.day">{{new Date(group.rows[0].ts).toLocaleDateString(appLang)}} · {{ group.rows.length }} {{tr('routine updates','تحديثات عادية')}}</summary>
        <router-link v-for="n in group.rows" :key="n.id" :to="n.to" class="ab-item" :class="{ unread: isUnread(n) }" @click="openItem(n)">
          <span class="ab-ico" :class="n.tone"><component :is="iconFor(n)" :size="15" /></span>
          <span class="ab-body">
            <span class="ab-title">{{ local(n.title) }}</span>
            <span v-if="n.sub" class="ab-sub">{{ local(n.sub) }}</span>
            <span class="ab-time">{{ ago(n.ts) }}</span>
          </span>
          <span v-if="isUnread(n)" class="ab-dot"></span>
        </router-link>
        </component>
      </div>
      <router-link class="ab-settings" to="/notifications" @click="open=false"><Settings2 :size="16"/>{{local("Notification settings")}}</router-link>
    </div>
  </div>
</template>

<style scoped>
.ab-list summary {color:var(--text);font-size:13px;font-weight:650;padding:14px;cursor:pointer;border-block-start:1px solid var(--border)}
.ab { position: relative; display: flex; }
.ab-btn { position: relative; }
.ab-badge {
  position: absolute; top: -4px; right: -4px; min-width: 17px; height: 17px; padding: 0 4px;
  box-sizing: border-box; border-radius: 999px; background: #ef4444; color: #fff;
  font-size: 10.5px; font-weight: 800; display: flex; align-items: center; justify-content: center;
  border: 2px solid var(--card, #fff);
}
.ab-panel {
  position: absolute; top: 46px; inset-inline-end: 0; width: 360px; max-width: 90vw;
  background: var(--card, #fff); border: 1px solid var(--border, #e2e8f0); border-radius: 14px;
  box-shadow: 0 16px 40px rgba(0,0,0,.16); overflow: hidden; z-index: 1200;
}
.ab-head {
  display: flex; align-items: center; justify-content: space-between; padding: 12px 16px;
  border-bottom: 1px solid var(--border, #eef2f6); font-size: 14px; font-weight: 800; color: var(--text, #0f172a);
}
.ab-clear { background: none; border: none; color: var(--primary-ink, #0f766e); font-weight: 700; font-size: 12.5px; cursor: pointer; }
.ab-empty { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 30px 20px; color: var(--text-light, #94a3b8); text-align: center; }
.ab-empty span { font-size: 14px; font-weight: 700; color: var(--text-muted, #64748b); }
.ab-empty small { font-size: 12.5px; }
.ab-list { max-height: min(62vh, 460px); overflow-y: auto; -webkit-overflow-scrolling: touch; }
.ab-item { display: flex; align-items: flex-start; gap: 11px; padding: 12px 16px; text-decoration: none; border-bottom: 1px solid var(--border, #f1f5f9); }
.ab-item:last-child { border-bottom: none; }
.ab-item:hover { background: var(--bg, #f8fafc); }
.ab-item.unread { background: color-mix(in srgb, var(--primary, #0f766e) 7%, var(--card, #fff)); }
.ab-ico { width: 30px; height: 30px; flex-shrink: 0; border-radius: 9px; display: flex; align-items: center; justify-content: center; color: #fff; }
.ab-ico.ok { background: #16a34a; }
.ab-ico.info { background: #0e7490; }
.ab-ico.warn { background: #dc2626; }
.ab-body { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.ab-title { font-size: 13.5px; font-weight: 600; color: var(--text, #0f172a); line-height: 1.35; }
.ab-sub { font-size: 12.5px; color: var(--text-muted, #64748b); line-height: 1.35; }
.ab-time { font-size: 11.5px; color: var(--text-light, #94a3b8); }
.ab-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--primary, #0f766e); flex-shrink: 0; margin-top: 6px; }

@media (max-width: 760px) {
  .ab-panel { position: fixed; left: 12px; right: 12px; top: calc(66px + var(--business-support-height, 0px)); width: auto; max-width: none; max-height: calc(100dvh - 90px - var(--business-support-height, 0px)); overflow-y: auto; }
  .ab-head { position: sticky; top: 0; background: var(--card, #fff); z-index: 1; }
  .ab-title, .ab-sub { overflow-wrap: anywhere; }
}
.ab-tabs,.ab-settings {display:flex;align-items:center;gap:6px;padding:9px 14px;border-top:1px solid var(--border);color:var(--primary-ink);font-size:13px;font-weight:600}
.ab-settings {padding-block:14px}
.ab-tabs button {border:0;background:none;color:var(--text-muted);padding:9px 8px;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer}
.ab-tabs button[aria-pressed=true]{background:color-mix(in srgb,var(--primary) 12%,transparent);color:var(--primary-ink)}
.ab-panel {max-height:calc(100dvh - 96px);overflow:auto}
</style>
