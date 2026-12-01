<script setup>
/**
 * PublishNag.vue — a slim banner across the WHOLE provider dashboard while the
 * business's website is still unpublished: "your site is a draft — publish it".
 * Dismissible per session (×) or forever ("Don't show again", per business,
 * stored in localStorage). Hidden on /brand itself (that page IS the fix),
 * for platform roles, and once the site is live.
 */
import { ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { allUsers, currentOwnerUserId } from '../lib/currentUser.js'
import { providerSlug, brandHost } from '../lib/brand.js'
import { Globe2, ArrowRight, X } from 'lucide-vue-next'

const route = useRoute()
const owner = computed(() => allUsers.value.find(u => u.id === currentOwnerUserId.value) || null)
const storeKey = computed(() => `bb_pubnag_${currentOwnerUserId.value || ''}`)

const hiddenForever = ref(false)
const hiddenSession = ref(false)
function loadDismissal() {
  try {
    hiddenForever.value = localStorage.getItem(storeKey.value) === 'never'
    hiddenSession.value = sessionStorage.getItem(storeKey.value) === 'later'
  } catch { /* storage unavailable → just show */ }
}
watch(storeKey, loadDismissal, { immediate: true })

function dismissSession() {
  hiddenSession.value = true
  try { sessionStorage.setItem(storeKey.value, 'later') } catch { /* ignore */ }
}
function dismissForever() {
  hiddenForever.value = true
  try { localStorage.setItem(storeKey.value, 'never') } catch { /* ignore */ }
}

const host = computed(() => owner.value ? brandHost(providerSlug(owner.value)) : '')
// Only nag when we positively KNOW the site is unpublished (column present,
// value false) — never for platform roles or pre-migration databases.
const show = computed(() =>
  !!owner.value && owner.value.brand_enabled === false &&
  !hiddenForever.value && !hiddenSession.value &&
  route.path !== '/brand')
</script>

<template>
  <div v-if="show" class="pn">
    <Globe2 :size="16" class="pn-ico" />
    <div class="pn-txt">
      <b>Your website is still a draft</b>
      <span>Preview your site, then publish it when you’re ready.</span>
      <span class="pn-host" data-no-translate>{{ host }}</span>
    </div>
    <router-link to="/brand" class="pn-cta">Review website <ArrowRight :size="14" /></router-link>
    <button type="button" class="pn-never" @click="dismissForever">Don't show again</button>
    <button type="button" class="pn-x" title="Dismiss for now" aria-label="Dismiss website reminder" @click="dismissSession"><X :size="16" /></button>
  </div>
</template>

<style scoped>
.pn { display: flex; align-items: center; gap: 10px; padding: 10px 14px; margin-bottom: 16px;
  background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 12px; font-size: 13px; color: var(--warning-ink, #92400e); }
.pn-ico { flex-shrink: 0; color: var(--warning-ink, #d97706); }
.pn-txt { flex: 1; min-width: 0; line-height: 1.45; }
.pn-txt b { color: var(--warning-ink, #78350f); }
.pn-host { font-weight: 800; color: var(--warning-ink, #78350f); }
.pn-cta { display: inline-flex; align-items: center; gap: 5px; flex-shrink: 0; background: #d97706; color: #fff;
  font-size: 12.5px; font-weight: 800; padding: 8px 14px; border-radius: 999px; text-decoration: none; white-space: nowrap; }
.pn-cta:hover { background: #b45309; }
.pn-never { flex-shrink: 0; background: none; border: none; font-size: 12px; font-weight: 700; color: var(--warning-ink, #b45309);
  text-decoration: underline; cursor: pointer; padding: 4px; white-space: nowrap; }
.pn-x { flex-shrink: 0; width: 30px; height: 30px; border: none; background: none; color: var(--warning-ink, #b45309);
  border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.pn-x:hover { background: var(--warning-bg, #fef3c7); }
@media (max-width: 700px) {
  .pn { flex-wrap: wrap; }
  .pn-txt { flex-basis: calc(100% - 56px); }
  .pn-cta { min-height: 40px; }
}
.pn{background:var(--surface);border-color:var(--border);border-left:3px solid var(--primary);border-radius:8px;padding:16px 20px;gap:16px;color:var(--text-secondary);align-items:center}
.pn-ico{color:var(--primary);width:22px;height:22px}.pn-txt{display:flex;flex-wrap:wrap;gap:3px 10px;font-size:12px;line-height:1.6}.pn-txt b{color:var(--text);font-size:14px;flex-basis:100%}.pn-host{color:var(--text-muted);font-weight:400;overflow-wrap:anywhere}.pn-cta{background:var(--primary);border-radius:7px;font-weight:600;padding:10px 14px}.pn-cta:hover{background:var(--primary);filter:brightness(.95)}.pn-never{color:var(--text-muted);font-weight:400;text-decoration:none}.pn-never:hover{text-decoration:underline}.pn-x{color:var(--text-muted);min-width:36px;min-height:36px}.pn-x:hover{background:var(--bg)}
@media(max-width:700px){.pn{position:relative;gap:12px;padding:16px}.pn-txt{padding-right:20px}.pn-cta{margin-left:38px}.pn-x{position:absolute;right:8px;top:8px}.pn-never{white-space:normal}}
</style>
