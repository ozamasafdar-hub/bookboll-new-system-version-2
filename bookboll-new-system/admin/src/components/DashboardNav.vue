<script setup>
import { computed, inject, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ChevronDown, Search, X } from 'lucide-vue-next'
import { isCurrentItem } from '../lib/navGroups.js'
import { matchFeatures } from '../lib/featureSearch.js'
import { homeDirectory } from '../lib/homeDirectory.js'
import { useCurrentUser } from '../lib/currentUser.js'

const props = defineProps({ mobile: Boolean, collapsed: Boolean, activeKey: String })
const emit = defineEmits(['expand', 'navigate'])
const route = useRoute()
const router = useRouter()
const groups = inject('dashboardGroups')
const { can, isProviderScoped } = useCurrentUser()
const label = inject('navigationLabel')
const list = ref(null)
const field = ref(null)
const query = ref('')
const opened = ref('')
const id = key => (props.mobile ? 'mobile-nav-' : 'nav-') + key
const rows = computed(() => groups.value.map(group => ({
  ...group, direct: group.to ? { ...group, path: group.to } : group.items.length === 1 ? group.items[0] : null,
})))
const results = computed(() => {
  if (!query.value.trim() || props.collapsed) return null
  const editSite = groups.value.some(g => g.items?.some(item => item.path === '/brand'))
  const { searchable } = homeDirectory(groups.value, { provider: isProviderScoped.value, editSite, can })
  const home = groups.value.find(group => group.key === 'home')
  if (home) searchable.unshift({ to: home.to, icon: home.icon, title: home.label, description: '', group: '', keywords: 'dashboard' })
  return matchFeatures(query.value, searchable)
})
function reveal(el) {
  const box = list.value
  if (!box?.clientHeight || !el) return
  const { top, bottom } = box.getBoundingClientRect()
  const rect = el.getBoundingClientRect()
  if (rect.bottom > bottom) box.scrollTop += rect.bottom - bottom + 5
  if (rect.top < top) box.scrollTop += rect.top - top - 5
}
watch([() => props.activeKey, () => route.fullPath], async () => {
  opened.value = props.activeKey
  query.value = ''
  await nextTick()
  const active = list.value?.querySelector('[aria-current="page"]') || list.value?.querySelector('.active')
  const group = active?.closest('.rail-group')
  reveal(group && group.clientHeight < list.value.clientHeight ? group : active)
}, { immediate:true })
watch(() => props.collapsed, () => { query.value = '' })
async function toggle(key) {
  if (props.collapsed) emit('expand')
  opened.value = !props.collapsed && opened.value === key ? '' : key
  await nextTick()
  const group = document.getElementById(id(key))?.parentElement
  if (group) reveal(group)
}
function clearSearch() {
  if (!query.value) return false
  query.value = ''
  field.value?.focus()
  return true
}
defineExpose({ clearSearch })
function selected() { query.value = ''; emit('navigate') }
function openFirst() {
  const first = results.value?.[0]
  if (first) { router.push(first.to); selected() }
}
</script>

<template>
  <nav class="dashboard-nav" :class="{ 'rail-nav': !mobile, 'drawer-nav': mobile, compact: collapsed }" :aria-label="mobile ? 'Mobile navigation' : 'Main navigation'">
    <form v-if="!collapsed && (mobile || route.path !== '/admin') && rows.length > 1" role="search" aria-label="Dashboard navigation" @submit.prevent="openFirst">
      <Search :size="16" aria-hidden="true" />
      <input ref="field" v-model="query" type="search" aria-label="Find a page" placeholder="Find a page" autocomplete="off"
        @keydown.esc="clearSearch" @keydown.down.prevent="list.querySelector('a')?.focus()" />
      <button v-if="query" type="button" aria-label="Clear navigation search" @click="clearSearch"><X :size="15"/></button>
    </form>
    <div ref="list" class="destinations">
      <template v-if="results">
        <p v-if="!results.length" role="status">No matching pages</p>
        <router-link v-for="page in results" :key="page.to" class="destination result" :to="page.to" @click="selected">
          <component :is="page.icon" :size="17" aria-hidden="true" />{{ label(page.title) }}
        </router-link>
      </template>
      <template v-else>
      <template v-for="(group,index) in rows" :key="group.key">
        <div v-if="group.section && group.section !== rows[index-1]?.section" class="category">
          <span v-if="!collapsed">{{ group.section }}</span>
        </div>
        <div class="rail-group">
          <router-link v-if="group.direct" :to="{path:group.direct.path,query:group.direct.query}" class="destination"
            :class="[mobile ? 'nav-item' : 'rail-btn', { active: activeKey === group.key }]"
            :title="collapsed ? label(group.direct.label) : undefined" :aria-label="label(group.direct.label)" @click="selected">
            <component :is="group.direct.icon" :size="19" aria-hidden="true" />
            <span v-if="!collapsed">{{ label(group.direct.label) }}</span>
          </router-link>
          <template v-else>
            <button type="button" class="destination" :class="[mobile ? 'nav-item nav-group-toggle' : 'rail-btn', {active: activeKey === group.key}]"
              :aria-label="label(group.label)" :title="collapsed ? label(group.label) : undefined" :aria-controls="id(group.key)"
              :aria-expanded="!collapsed && opened === group.key" @click="toggle(group.key)">
              <component :is="group.icon" :size="19" aria-hidden="true" />
              <span v-if="!collapsed">{{ label(group.label) }}</span>
              <ChevronDown v-if="!collapsed" :size="15" class="indicator" aria-hidden="true"/>
            </button>
            <div v-if="!collapsed && opened === group.key" :id="id(group.key)" class="children" :class="mobile ? 'drawer-subnav' : 'rail-subnav'">
              <router-link v-for="item in group.items" :key="item.label" :to="{path:item.path,query:item.query}"
                active-class="" exact-active-class="" :class="{active:isCurrentItem(item,route)}" :aria-current="isCurrentItem(item,route)?'page':'false'" @click="selected">
                {{ label(item.label) }}
              </router-link>
            </div>
          </template>
        </div>
      </template>
      </template>
    </div>
  </nav>
</template>

<style scoped>
.dashboard-nav { display:flex; flex-direction:column; flex:1; min-height:0; width:100%; gap:14px; }
.destinations { min-height:0; overflow:auto; scrollbar-width:thin; scrollbar-color:var(--border) transparent; overscroll-behavior:contain; padding:2px; }
.category { display:flex; gap:10px; align-items:center; margin:18px 10px 7px; font-size:11.5px; font-weight:600; color:var(--text-muted); }
.category::after { content:''; height:1px; flex:1; background:var(--border); }
.compact .category { margin:10px 8px; }
.compact .destination { justify-content:center; }
.rail-group { margin:2px 0; }
.destination, .children a {
  display:flex; align-items:center; width:100%; min-height:41px; border-radius:9px;
  gap:10px; color:var(--text-secondary); font-size:13px; font-weight:540; text-align:start;
  line-height:1.35; padding:8px 10px; border:0; background:none; cursor:pointer; text-decoration:none;
}
.destination svg { flex:none; stroke-width:1.8; }
.indicator { margin-inline-start:auto; color:var(--text-muted); }
[aria-expanded=true] .indicator { transform:rotate(180deg); }
.destination:hover, .children a:hover { background:var(--surface-hover); color:var(--text); }
.destination.active { color:var(--primary-ink); background:var(--primary-soft); font-weight:650; }
.children { margin-block:3px 6px; margin-inline-start:19px; border-inline-start:1px solid var(--border); padding-inline-start:9px; }
.children a { position:relative; min-height:36px; padding:7px 9px; font-size:12.5px; font-weight:480; }
.children a.active { color:var(--primary-ink); font-weight:650; }
.children a.active::before { content:''; position:absolute; inset-inline-start:-11px; height:21px; width:3px; border-radius:4px; background:currentColor; }
form { display:flex; align-items:center; margin-inline:2px; background:var(--bg); color:var(--text-muted); border:1px solid var(--border); border-radius:10px; padding-inline:11px 4px; gap:8px; }
form svg { flex:none; }
form:focus-within { border-color:var(--primary-ink); color:var(--primary-ink); }
#app .dashboard-nav input { flex:1; min-width:0; background:none; padding:0; color:var(--text); border:0; outline:none; box-shadow:none; height:37px; font-size:13px; }
input::-webkit-search-cancel-button { display:none; }
form button { display:grid; place-items:center; width:32px; height:32px; color:inherit; }
p { font-size:13px; margin:8px; color:var(--text-muted); }
#app .dashboard-nav .destinations :is(a,button):focus-visible { outline-offset:-2px; }
.drawer-nav { padding:12px 10px 0; }
.drawer-nav .destination, .drawer-nav .children a { min-height:45px; font-size:14px; }
#app .drawer-nav input { height:44px; font-size:16px; }
@media(max-height:800px) and (min-width:901px) {
  .category { margin-block:11px 5px; }
  .destination { min-height:36px; }
}
</style>
