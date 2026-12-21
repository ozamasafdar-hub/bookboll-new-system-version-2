<script setup>
import { ref, computed, onMounted } from 'vue'
import { ArrowDownWideNarrow, ChevronDown } from 'lucide-vue-next'
import { SORT_OPTIONS, normalizeSortKey, sortLabel } from '../lib/storefrontSort.js'
import { fetchStorefrontSort, saveStorefrontSortValue } from '../lib/paymentAccounts.js'
defineProps({ marketplace: Boolean })
const current = ref({ space: 'recommended', venue: 'recommended' }), saved = ref(null)
const loading = ref(true), saving = ref(false), error = ref(''), message = ref('')
const changed = computed(() => saved.value && ['space', 'venue'].some(k => current.value[k] !== saved.value[k]))
async function load() {
  loading.value = true; error.value = ''
  try { const value = await fetchStorefrontSort(); current.value = { space: normalizeSortKey(value.space), venue: normalizeSortKey(value.venue) }; saved.value = { ...current.value } }
  catch (e) { error.value = e.message }
  finally { loading.value = false }
}
async function save() {
  if (!changed.value || saving.value) return
  const wanted = { ...current.value }; saving.value = true; error.value = ''; message.value = ''
  try {
    for (const view of ['space', 'venue']) {
      if (wanted[view] === saved.value[view]) continue
      const res = await saveStorefrontSortValue(view, wanted[view])
      if (!res.success) throw new Error(res.message || 'Could not save customer ordering.')
    }
    const confirmed = await fetchStorefrontSort()
    saved.value = { ...confirmed }
    if (['space', 'venue'].some(k => confirmed[k] !== wanted[k])) throw new Error('The saved order could not be confirmed. Please retry.')
    message.value = 'Default orders saved.'
  } catch (e) { error.value = e.message }
  finally { saving.value = false }
}
const expanded = ref(false)
const description = computed(() => {
  if (loading.value) return 'Loading…'
  if (error.value) return 'Check settings'
  if (changed.value) return 'Unsaved changes'
  const { venue, space } = current.value
  return space === venue ? sortLabel(space) : 'Venues · ' + sortLabel(venue) + ' / Listings · ' + sortLabel(space)
})
onMounted(load)
</script>
<template>
  <section class="customer-order" aria-label="Customer default ordering" :aria-busy="loading || saving">
    <button type="button" class="order-intro" :aria-expanded="expanded" aria-controls="order-panel" @click="expanded = !expanded">
      <ArrowDownWideNarrow :size="17" />{{ marketplace ? 'Marketplace default order' : 'Your website’s default order' }}
      <span :class="{ attention: error || changed }">{{ description }}</span>
      <ChevronDown :size="16"/>
    </button>
    <div id="order-panel" v-show="expanded">
    <div class="order-controls">
      <label>Venue view<select v-model="current.venue" :disabled="loading || saving || !saved" @change="message = ''"><option v-for="o in SORT_OPTIONS" :key="o.key" :value="o.key">{{ o.label }}</option></select></label>
      <label>Listing view<select v-model="current.space" :disabled="loading || saving || !saved" @change="message = ''"><option v-for="o in SORT_OPTIONS" :key="o.key" :value="o.key">{{ o.label }}</option></select></label>
      <button class="btn btn-primary" type="button" :disabled="!changed || saving || loading" @click="save">{{ saving ? 'Saving…' : 'Save defaults' }}</button>
    </div>
    <p class="order-help">Customers see this order first. Choose Recommended to use your drag-and-drop order.</p>
    <p v-if="error" class="order-error" role="alert">{{ error }} <button v-if="!saved" type="button" @click="load">Retry</button></p>
    <p v-else-if="message" class="order-success" role="status">{{ message }}</p>
    </div>
  </section>
</template>
<style scoped>
.customer-order { border-top:1px solid var(--border); }
.order-intro { display:flex; width:100%; background:none; border:0; color:var(--text); text-align:start; cursor:pointer; align-items:center; gap:9px; padding:12px 18px; font:inherit; font-weight:600; font-size:13px; }
.order-intro svg { color:var(--primary-ink); flex:none; }
.order-intro span { color:var(--text-muted); font-size:12px; font-weight:500; }
.order-intro span.attention { color:var(--warning-ink); }
.order-intro svg:last-child { margin-inline-start:auto; color:var(--text-muted); }
.order-intro[aria-expanded=true] svg:last-child { transform:rotate(180deg); }
.order-intro:hover { color:var(--primary-ink); }
#order-panel { padding:4px 18px 16px; }
.order-help { font-size:13px; color:var(--text-muted); margin:0; line-height:1.5; }
.order-controls { display:flex; align-items:flex-end; gap:16px; flex-wrap:wrap; }
.order-controls label { flex:1; min-width:180px; display:grid; gap:7px; font-size:13px; font-weight:600; color:var(--text); }
.order-controls select { width:100%; min-height:44px; background:var(--bg); color:var(--text); border:1px solid var(--border); border-radius:8px; padding:10px; font:inherit; }
.order-controls button { min-height:44px; }
.order-help { margin-top:12px; }
.order-error,.order-success { margin:12px 0 0; font-size:14px; color:var(--danger-ink, #b91c1c); }
.order-error button { color:inherit; text-decoration:underline; background:none; border:0; padding:8px; }
.order-success { color:var(--positive-ink); }
@media(max-width:600px) { .order-intro { padding:12px; } .order-intro span:not(.attention) { display:none; } .order-controls { display:grid; grid-template-columns:1fr; gap:12px; } .order-controls select { font-size:16px; } }
</style>
