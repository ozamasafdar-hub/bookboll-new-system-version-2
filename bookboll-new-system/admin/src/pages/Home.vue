<script setup>
import { computed, inject, ref } from 'vue'
import { ArrowUpRight, ChevronRight, Copy, ExternalLink, Globe2, Mail, MessageCircle, Pencil, Search, Share2, X } from 'lucide-vue-next'
import { useRouter } from 'vue-router'
import { setupState } from '../lib/providerSetup.js'
import { supportSession } from '../lib/businessSupport.js'
import HomeAnalytics from '../components/HomeAnalytics.vue'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { appBaseUrl } from '../lib/appBase.js'
import { brandPreviewUrl, brandPreviewById, brandSiteUrl, wildcardDnsAvailable } from '../lib/brand.js'
import { matchFeatures } from '../lib/featureSearch.js'
import { homeDirectory } from '../lib/homeDirectory.js'
import { pushToast } from '../lib/toast.js'

const { currentUser, currentOwnerUserId, isProviderScoped: provider, can } = useCurrentUser()
const groups = inject('dashboardGroups')
const router = useRouter()
const firstName = computed(() => currentUser.value.full_name?.trim().split(/\s+/)[0] || 'there')
const editSite = computed(() => provider.value
  ? !!currentOwnerUserId.value && can(CAP.MANAGE_WEBSITE)
  : can(CAP.MANAGE_PLATFORM_WEBSITE))
const live = computed(() => !provider.value || currentUser.value.brand_enabled === true)
const siteName = computed(() => provider.value ? currentUser.value.business_name || 'Your website' : 'Bookboll marketplace')
const siteUrl = computed(() => {
  if (!provider.value) return appBaseUrl() + '/'
  const ownerId = currentOwnerUserId.value
  const user = currentUser.value
  if (!live.value) return editSite.value ? brandPreviewById(ownerId) : ''
  const slug = user.brand_subdomain || user.username
  const customDomain = user.brand_domain_status === 'active' ? user.brand_custom_domain : ''
  if (!wildcardDnsAvailable()) return slug ? brandPreviewUrl(slug) : ''
  return slug || customDomain ? brandSiteUrl({ slug, ownerId, customDomain, published: true }) : ''
})

const shareDialog = ref(null)
async function copyLink() {
  try {
    await navigator.clipboard.writeText(siteUrl.value)
    shareDialog.value?.close()
    pushToast('Link copied', 'success')
  } catch { pushToast('Use the website link above to copy its address.', 'error') }
}
async function shareSite() {
  if (!navigator.share) return shareDialog.value.showModal()
  try { await navigator.share({ title: siteName.value, url: siteUrl.value }) }
  catch (error) { if (error.name !== 'AbortError') shareDialog.value?.showModal() }
}

const query = ref('')
const input = ref(null)
const matches = ref(null)
const catalog = computed(() => homeDirectory(groups.value, { provider: provider.value, editSite: editSite.value, can }))
const results = computed(() => query.value.trim() ? matchFeatures(query.value, catalog.value.searchable) : null)
function clear() { query.value = ''; input.value.focus() }
function openFirst() { if (results.value?.length) router.push(results.value[0].to) }
function moveFocus(step) {
  const links = Array.from(matches.value?.querySelectorAll('a') || [])
  const index = links.indexOf(document.activeElement)
  if (index === 0 && step < 0) input.value.focus()
  else links[index < 0 ? (step > 0 ? 0 : links.length - 1) : index + step]?.focus()
}
</script>

<template>
  <div v-if="currentUser" class="page home-page">
    <header class="welcome">
      <svg class="court" viewBox="0 0 510 210" preserveAspectRatio="xMaxYMax meet" aria-hidden="true" fill="none">
        <g transform="translate(82 144) skewY(-19) scale(1 .75)">
          <rect width="490" height="300" rx="5" fill="#498bff" fill-opacity=".48"/>
          <path d="M0 0H490V300H0Z M0 35H490M0 265H490M122 35V265M368 35V265M122 150H368M245 0V300" stroke="#b4dbff" stroke-opacity=".62" stroke-width="3"/>
        </g>
        <path d="M12 63Q86 32 170 171Q207 79 290 77" stroke="#eaf8ff" stroke-opacity=".8" stroke-dasharray="6 9" stroke-width="2.5" stroke-linecap="round"/>
        <ellipse cx="171" cy="174" rx="18" ry="4" fill="#102e9b" opacity=".45"/>
        <g transform="rotate(-27 333 80)">
          <circle cx="333" cy="80" r="45" fill="#a6d83b"/>
          <circle cx="335" cy="76" r="42" fill="#dbfb62"/>
          <path d="M308 43C336 74 337 87 307 116M360 44C331 73 331 88 359 116" stroke="#faffde" stroke-width="5"/>
        </g>
        <path d="m393 50 17-6m-28-7 9-15m8 44 14 3" stroke="#dbfb62" stroke-linecap="round" stroke-width="4"/>
      </svg>
      <h1>Welcome back, {{ firstName }}</h1>
      <div class="address">
        <Globe2 :size="16" aria-hidden="true"/>
        <a v-if="siteUrl" :href="siteUrl" target="_blank" rel="noopener noreferrer" :title="siteUrl">
          {{ live ? siteName : 'Preview website' }} <ExternalLink :size="14" />
        </a>
        <span v-else>{{ siteName }}</span>
        <span v-if="!live" class="draft">Unpublished</span>
      </div>
      <div v-if="(live && siteUrl) || editSite" class="actions">
        <template v-if="live && siteUrl">
          <button type="button" @click="copyLink()"><Copy :size="16"/>Copy link</button>
          <button type="button" @click="shareSite"><Share2 :size="16"/>Share</button>
        </template>
        <router-link v-if="editSite && can(CAP.MANAGE_LISTINGS) && !supportSession() && setupState(currentUser)" to="/setup"><ArrowUpRight :size="15"/>Resume setup</router-link>
        <router-link v-if="editSite" to="/brand"><Pencil :size="15"/>{{ live ? 'Edit site' : 'Edit & publish' }}</router-link>
      </div>
    </header>

    <dialog v-if="live && siteUrl" ref="shareDialog" aria-labelledby="share-title">
      <form method="dialog"><h2 id="share-title">Share website</h2><button aria-label="Close"><X :size="18" /></button></form>
      <p>{{ siteUrl }}</p>
      <a :href="'mailto:?subject=' + encodeURIComponent(siteName) + '&body=' + encodeURIComponent(siteUrl)"><Mail :size="18" />Email</a>
      <a :href="'https://wa.me/?text=' + encodeURIComponent(siteUrl)" target="_blank" rel="noopener noreferrer"><MessageCircle :size="18" />WhatsApp</a>
      <button type="button" @click="copyLink"><Copy :size="18"/>Copy link</button>
    </dialog>

    <HomeAnalytics v-if="can(CAP.VIEW_ANALYTICS)" :key="currentUser.id" />

    <section class="directory" aria-label="Pages and settings" @keydown.esc="clear" @keydown.down.prevent="moveFocus(1)" @keydown.up.prevent="moveFocus(-1)">
      <form role="search" @submit.prevent="openFirst">
        <Search :size="21" aria-hidden="true"/>
        <input id="feature-search-input" ref="input" v-model="query" type="search" autocomplete="off" placeholder="Search pages and settings…" aria-label="Search pages and settings" />
        <button v-if="query" type="button" aria-label="Clear search" @click="clear"><X :size="18" /></button>
      </form>
      <template v-if="results">
        <p role="status">{{ results.length ? results.length + (results.length === 1 ? ' result' : ' results') : 'No matches. Try another page or setting.' }}</p>
        <div v-if="results.length" ref="matches" class="matches">
          <router-link v-for="item in results" :key="item.to" :to="item.to">
            <component :is="item.icon" :size="18" />
            <span>{{ item.title }}<small>{{ item.group }}</small></span>
            <ArrowUpRight :size="16" />
          </router-link>
        </div>
      </template>
      <div v-else class="sections">
        <section v-for="section in catalog.directory" :key="section.title" :class="section.color">
          <h2>{{ section.title }}</h2>
          <router-link v-for="page in section.pages" :key="page.to" :to="page.to">
            <component :is="page.icon" :size="17" aria-hidden="true"/>
            <span>{{ page.title }}</span>
            <ChevronRight class="chevron" :size="15" aria-hidden="true"/>
          </router-link>
        </section>
      </div>
    </section>
  </div>
</template>

<style scoped>
.home-page { display:grid; grid-template-columns:minmax(0,1fr); gap:26px; }
.welcome {
  position:relative; isolation:isolate; overflow:hidden; border-radius:18px;
  background:linear-gradient(105deg,#1038b3,#1659e8 68%,#236aff);
  padding:26px 30px; color:white;
}
.court { position:absolute; z-index:-1; inset-inline-end:0; bottom:0; width:min(49%,520px); height:100%; pointer-events:none; }
:dir(rtl) .court, :dir(rtl) .chevron { transform:scaleX(-1); }
.welcome h1 { margin:0; font-size:clamp(23px,2.3vw,32px); font-weight:700; line-height:1.2; letter-spacing:-.03em; color:inherit; overflow-wrap:anywhere; max-width:62%; }
.address, .address a, .actions, .actions > * { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.address { margin-top:8px; color:#e4efff; font-size:14px; max-width:62%; overflow-wrap:anywhere; }
.address a { color:inherit; font-weight:550; min-height:26px; }
.address a:hover { text-decoration:underline; text-underline-offset:4px; }
.draft { font-size:12px; border-radius:6px; padding:3px 7px; background:#102979; }
.actions { margin-top:19px; }
.actions > * { color:white; font:inherit; font-weight:600; font-size:13px; background:#0f2f9b73; border:1px solid #ffffff52; border-radius:9px; padding:0 14px; min-height:39px; cursor:pointer; }
.actions a { background:white; color:#133eae; }
.actions button:hover { background:#0f318d; }
.actions a:hover { background:#e9f0ff; }
dialog { margin:auto; width:min(360px,92vw); padding:20px; border-radius:16px; border:1px solid var(--border); color:var(--text); background:var(--surface); }
dialog::backdrop { background:#08163388; }
dialog :is(form,button,a) { display:flex; align-items:center; gap:12px; min-height:44px; font-size:14px; color:inherit; }
dialog form { justify-content:space-between; }
dialog form button { width:44px; justify-content:center; }
dialog h2 { font-size:18px; }
dialog p { font-size:13px; overflow-wrap:anywhere; margin:8px 0; color:var(--text-muted); }
dialog :is(a,button):hover { color:var(--primary-ink); }
#app .welcome :is(button,a):focus-visible { outline:3px solid #dbfb62; }
.directory { min-width:0; }
.directory form { display:flex; align-items:center; gap:12px; background:var(--surface); color:var(--primary-ink); border:1px solid var(--border-strong,var(--border)); border-radius:13px; padding:0 16px; }
.directory form:focus-within { border-color:var(--primary-ink); box-shadow:0 0 0 3px var(--primary-soft); }
#app .directory input { flex:1; min-width:0; height:54px; padding:0; color:var(--text); font-size:16px; background:transparent; border:0; box-shadow:none; outline:none; }
.directory input::-webkit-search-cancel-button { display:none; }
.directory button { display:grid; place-items:center; width:42px; height:44px; color:var(--text-muted); }
.directory p { font-size:14px; color:var(--text-secondary); margin:16px 0; }
.sections, .matches { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr)); gap:16px; margin-top:18px; }
.sections { grid-template-columns:repeat(3,minmax(0,1fr)); }
.sections:has(> :nth-child(2):last-child) { grid-template-columns:repeat(2,minmax(0,1fr)); }
.sections section, .matches a { background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:10px; }
.sections h2 { font-size:16px; letter-spacing:-.015em; color:var(--text); font-weight:680; margin:7px 10px 9px; }
.directory a { display:flex; align-items:center; gap:12px; font-size:14px; min-height:42px; padding:9px 10px; text-decoration:none; color:var(--text-secondary); font-weight:520; }
.directory a span { flex:1; overflow-wrap:anywhere; }
.directory a svg { flex-shrink:0; }
.directory a svg:first-child { color:var(--tone,var(--primary-ink)); }
.directory a svg:last-child { color:var(--text-muted); }
.sections a { border-radius:8px; }
.directory a:hover, .directory a:focus-visible { background:var(--surface-hover); color:var(--text); }
.matches a { padding:14px 16px; }
.matches small { display:block; font-size:12px; margin-top:3px; color:var(--text-muted); }
.violet { --tone:var(--purple-ink); }
.green { --tone:var(--positive-ink); }
.orange { --tone:var(--warning-ink); }
.teal { --tone:var(--info-ink); }
.slate { --tone:var(--text-muted); }
@media(max-width:1150px) {
  .sections { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media(max-width:680px) {
  .home-page { gap:20px; }
  .welcome { padding:20px 16px 16px; border-radius:14px; }
  .welcome h1, .address { max-width:72%; }
  .address { font-size:13px; gap:5px; }
  .court { width:225px; height:auto; top:0; inset-inline-end:-38px; bottom:auto; mask-image:radial-gradient(ellipse at 80% 23%, black 31%,transparent 61%); }
  .actions { gap:6px; margin-top:22px; }
  .actions > * { font-size:12px; min-height:44px; padding:0 8px; gap:6px; }
  .actions > *:not(:only-child) { flex:1 0 auto; justify-content:center; }
  .directory .sections:has(> section) { grid-template-columns:1fr; gap:12px; }
  .directory a { min-height:46px; }
}
</style>
