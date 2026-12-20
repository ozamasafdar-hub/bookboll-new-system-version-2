<script setup>
import { computed, ref, watch } from 'vue'
import { Globe, MapPin, Building2, Map, ChevronDown, Search, Check } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { scopes } from '../lib/ruleScopes.js'

const props = defineProps({ current:Object, disabled:Boolean, policy:String })
const emit = defineEmits(['choose'])
const icons = { platform:Globe, country:Map, city:MapPin, business:Building2 }
const open = ref(false), kind = ref('country'), query = ref(''), options = ref([]), status = ref('')
const label = computed(() => props.current.labels[props.current.scope])
const area = computed(() => ['city','country'].filter(k => k !== props.current.scope).map(k => props.current.labels[k]).filter(Boolean).join(', '))
function choose(scope, target, venue) {
  open.value = false
  emit('choose', { scope, target, venue })
}
watch([kind,query,open], ([type,q,visible], _, cleanup) => {
  if (!visible) return
  options.value = []
  status.value = 'Searching…'
  let active = true
  const timer = setTimeout(async () => {
    try {
      const params = new URLSearchParams({lookup:type,q:q.trim()})
      const result = await apiFetch('/admin/service-rules?' + params)
      if (!active) return
      if (!result.success) throw new Error()
      options.value = result.data.options
      status.value = options.value.length ? '' : 'No matches. Try a different name.'
    } catch { if (active) status.value = 'Search failed. Close and reopen to retry.' }
  }, q ? 300 : 0)
  cleanup(() => { active = false; clearTimeout(timer) })
})
</script>

<template>
  <section class="rule-scope" :aria-label="policy ? 'Agreement audience' : 'Rule scope'" @keydown.esc="open=false">
    <div class="scope-row">
      <button v-if="current.can_edit" type="button" class="scope-toggle" :disabled="disabled" :aria-expanded="open" @click="open=!open">
        <component :is="icons[current.scope]" :size="19" />
        <span><small>{{ policy ? 'Agreement audience' : current.scope==='platform' ? 'Applies everywhere' : scopes[current.scope] + ' override' }}</small>
          <strong>{{ current.scope==='platform' ? (policy || 'Platform defaults') : label }}</strong></span>
        <ChevronDown :size="17" />
      </button>
      <label v-if="current.venues.length">
        {{ current.can_edit ? 'Preview venue' : 'Your venue' }}
        <select aria-label="Venue" :disabled="disabled || current.venues.length===1" :value="current.venue" @change="choose(current.scope,current.target,$event.target.value)">
          <option v-for="venue in current.venues" :key="venue.id" :value="venue.id">{{ venue.name }}</option>
        </select>
      </label>
      <span v-if="policy" class="area"><slot /></span>
      <span v-else-if="current.scope==='business' || area" class="area">
        <MapPin v-if="area" :size="15" />{{ area }}
        <small v-if="current.scope==='business'">Changes apply to all venues of this business.</small>
      </span>
      <span v-else-if="current.can_edit && !open" class="area">Select a country, city or business to set exceptions.</span>
    </div>
    <div v-if="open" class="finder">
      <div class="scope-kinds">
        <button type="button" v-for="(name,key) in scopes" :key="key" :aria-pressed="kind===key"
          @click="key==='platform' ? choose('platform') : (kind=key, query='')">
          <component :is="icons[key]" :size="16" />{{ name }}
        </button>
      </div>
      <label class="scope-search"><Search :size="17" />
        <input type="search" v-model="query" maxlength="100" :aria-label="'Search '+scopes[kind]" :placeholder="'Search by '+scopes[kind].toLowerCase()+' name or ID'">
      </label>
      <div class="matches">
        <p v-if="status" role="status">{{ status }}</p>
        <button v-for="option in options" :key="option.id" type="button" @click="choose(kind,option.id)">
          {{ option.name }}<small>{{ option.country }} #{{ option.id }}</small>
          <Check v-if="current.scope===kind && current.target===option.id" :size="15" />
        </button>
      </div>
      <small v-if="options.length===40">Showing the first 40 matches. Type more to narrow the list.</small>
    </div>
  </section>
</template>

<style scoped>
.rule-scope {margin:0 0 14px;min-width:0}
.scope-row,.scope-kinds,.area,.scope-search,.rule-scope button {display:flex;align-items:center;gap:9px}
.scope-row,.area {flex-wrap:wrap;gap:12px 18px}
.rule-scope button,.rule-scope select,.scope-search,.finder {background:var(--surface);border:1px solid var(--border);border-radius:10px;color:var(--text)}
.rule-scope button,.rule-scope select {padding:9px 13px;min-height:44px;max-width:100%;font-size:14px;text-align:start;cursor:pointer;overflow-wrap:anywhere}
.rule-scope button:hover,.scope-kinds button[aria-pressed=true] {background:var(--primary-soft);color:var(--primary-ink)}
.scope-toggle span {display:grid;gap:2px;flex:1;min-width:0;overflow-wrap:anywhere}
.scope-toggle {max-width:100%}
.scope-toggle {min-width:min(230px,100%);gap:13px}
.rule-scope svg {flex-shrink:0;color:var(--primary-ink)}
.rule-scope small,.area,.scope-row label,.matches p {font-size:13px;color:var(--text-muted)}
.area {flex:1;gap:5px;overflow-wrap:anywhere}
.area small {width:100%}
.scope-row label {display:grid;gap:4px;min-width:0;max-width:100%}
.scope-row select {width:100%;max-width:310px}
.finder {margin-top:10px;padding:14px;max-width:620px}
.scope-kinds {display:grid;grid-template-columns:repeat(4,1fr)}
.scope-kinds button {justify-content:center}
.scope-search {padding-inline:12px;margin:12px 0}
.scope-search input {background:transparent;min-width:0;flex:1;font-size:16px;color:var(--text);min-height:44px;border:0}
.matches {max-height:220px;overflow:auto}
.matches button {width:100%;border:none;border-radius:6px}
.matches small {margin-inline-start:auto;flex-shrink:0}
@media(max-width:620px) {
  .scope-row {display:grid;grid-template-columns:minmax(0,1fr);gap:8px}
  .scope-row select {max-width:none;font-size:16px}
  .scope-kinds {grid-template-columns:1fr 1fr}
  .scope-kinds button {padding:6px;gap:5px}
  .matches button {flex-wrap:wrap}
}
</style>
