<script setup>
import { computed, ref, watch } from 'vue'
import { Building2, CalendarDays, Check, Dumbbell, ListFilter, Package, RefreshCw, Search, Settings2, Undo2 } from 'lucide-vue-next'

const props = defineProps({ settings: { type: Object, required: true }, busy: Boolean })
const emit = defineEmits(['save', 'reload', 'groups'])
const categories = {
  venues: { label: 'Venues', icon: Building2, parent: 'business' },
  listings: { label: 'Listings', icon: CalendarDays, parent: 'venue' },
  memberships: { label: 'Memberships', icon: Dumbbell, parent: 'venue or business' },
  addons: { label: 'Add-ons', icon: Package, parent: 'listing' },
}
const kind = ref('venues')
const query = ref('')
const overrides = ref(false)
const limit = ref(20)
const pending = ref(null)
const saved = ref(null)
const groups = computed(() => new Map(props.settings.groups.map(g => [g.id, g])))
const active = computed(() => props.settings.groups.filter(g => g.active))
const index = computed(() => Object.fromEntries(Object.entries(props.settings.assignments)
  .map(([type, items]) => [type, new Map(items.map(row => [row.id, row]))])))
const items = computed(() => props.settings.assignments[kind.value].map(row => {
  const parent = index.value[row.parent]?.get(row.parent_id)
  const venue = index.value[parent?.parent]?.get(parent?.parent_id)
  const context = [venue?.name, parent?.name].filter(Boolean).join(' / ')
  const own = row.choice !== 'inherit'
  const source = row.source === 'business' ? 'Business default' : row.source === kind.value ? 'Override'
    : row.source === 'venues' ? 'From venue' : 'From listing'
  return { ...row, context, own, source }
}))
const matches = computed(() => items.value.filter(row => (!overrides.value || row.own)
  && [row.name, row.context, '#' + row.id, groups.value.get(row.effective_id)?.name]
    .join(' ').toLowerCase().includes(query.value.trim().toLowerCase())))

function title(id) {
  const group = groups.value.get(id)
  if (!group) return 'No tax'
  const rate = group.components.reduce((a, c) => a + c.rate_bps, 0) / 100
  return group.name + ' · ' + rate + '%'
}

function save(row, value) {
  const mode = ['none', 'inherit'].includes(value) ? value : 'group'
  pending.value = row.id
  saved.value = null
  emit('save', { type: kind.value, id: row.id, mode, group_id: mode === 'group' ? Number(value) : null })
}

watch(kind, () => { query.value = ''; overrides.value = false; saved.value = null })
watch([kind, query, overrides], () => { limit.value = 20 })
watch(() => props.busy, busy => {
  if (!busy) pending.value = null
})
watch(() => props.settings.revision, () => { saved.value = pending.value }, { flush: 'sync' })
</script>

<template>
  <div class="assignments">
    <div class="summary">
      <div>
        <span>Business default</span>
        <strong>{{ title(settings.default_group_id) }}</strong>
      </div>
      <button class="action" :disabled="busy" @click="emit('groups')"><Settings2 :size="16" />{{ active.length ? 'Edit groups' : 'Set up groups' }}</button>
    </div>

    <div class="categories" role="group" aria-label="Assign taxes to">
      <button v-for="(cat, key) in categories" :key="key" :aria-pressed="kind === key"
        :disabled="busy" @click="kind = key">
        <component :is="cat.icon" :size="17" />{{ cat.label }}
      </button>
    </div>
    <p v-if="kind === 'addons'">Each add-on follows its listing. Changes apply only to that listing.</p>
    <p v-else-if="kind === 'memberships'">Memberships follow their venue, or the business default without a venue.</p>
    <p v-else>{{ categories[kind].label }} follow the {{ categories[kind].parent }} by default. Choose a group to override it.</p>
    <div class="tools">
      <label class="find"><Search :size="17" /><input v-model="query" type="search" :aria-label="'Search ' + categories[kind].label" placeholder="Search by name or group" /></label>
      <button class="filter" :aria-pressed="overrides" @click="overrides = !overrides"><ListFilter :size="16" />Overrides only</button>
      <button class="action refresh" :disabled="busy" aria-label="Refresh assignments" @click="emit('reload')"><RefreshCw :size="16" /></button>
    </div>
    <div v-if="!matches.length" class="empty">
      <strong>{{ !items.length ? 'No ' + categories[kind].label.toLowerCase() + ' yet' : 'No matches' }}</strong>
      <p v-if="!items.length && kind === 'addons'">Connect an add-on to a listing to see it here.</p>
      <button v-if="items.length" class="action" @click="query = ''; overrides = false">Clear filters</button>
    </div>
    <div v-for="row in matches.slice(0, limit)" :key="kind + row.id" class="assignment">
      <div class="identity">
        <strong>{{ row.name }}</strong>
        <p v-if="row.context">{{ row.context }}</p>
        <span class="source" :class="{custom: row.own}">{{ row.source }}</span>
        <span class="current">{{ title(row.effective_id) }}</span>
        <p v-if="groups.get(row.choice)?.effective_from > settings.today" class="future">Override starts {{ groups.get(row.choice).effective_from }}</p>
      </div>
      <div class="control">
        <select :aria-label="'Tax for ' + row.name + (row.context ? ' at ' + row.context : '')"
          :value="row.choice" :disabled="busy"
          @change="e => { const value = e.target.value; e.target.value = row.choice; save(row, value) }">
          <option value="inherit">Inherit from {{ row.parent === 'listings' ? 'listing' : row.parent ? 'venue' : 'business' }}</option>
          <option value="none">No tax</option>
          <optgroup v-if="active.length" label="Tax groups">
            <option v-for="g in active" :value="g.id" :key="g.id">{{ title(g.id) }}{{ g.effective_from > settings.today ? ' from ' + g.effective_from : '' }}</option>
          </optgroup>
        </select>
        <button v-if="row.own" class="action reset" :disabled="busy" :aria-label="'Reset ' + row.name + ' to inherited tax'" title="Reset to inherited tax" @click="save(row, 'inherit')"><Undo2 :size="17" /></button>
        <span v-if="pending === row.id || saved === row.id" class="saved" role="status"><Check v-if="saved === row.id" :size="14" />{{ pending === row.id ? 'Saving…' : 'Saved' }}</span>
      </div>
    </div>
    <button v-if="matches.length > limit" class="action" @click="limit += 20">Show more ({{ matches.length - limit }} left)</button>
  </div>
</template>

<style scoped>
.assignments { container-type: inline-size; color: var(--text); min-width: 0; }
.summary, .categories, .tools, .control, .find, button, .saved { display: flex; align-items: center; gap: 8px; }
.summary { justify-content: space-between; flex-wrap: wrap; padding: 12px 15px; background: var(--bg-subtle); border-radius: 10px; }
.summary span, p { color: var(--text-muted); font-size: 13px; line-height: 1.5; }
strong { display: block; line-height: 1.45; }
button, select, .find { min-height: 44px; background: var(--surface); border: 1px solid var(--border-strong); border-radius: 9px; color: var(--text-secondary); font: inherit; padding: 0 10px; }
button, select { cursor: pointer; }
button { justify-content: center; font-size: 13px; font-weight: 600; }
button:disabled, select:disabled { cursor: wait; opacity: .75; }
button[aria-pressed=true] { color: var(--primary-ink); border-color: currentColor; background: var(--primary-soft); }
button:hover { color: var(--primary-ink); background: var(--primary-soft); }
button:focus-visible, select:focus-visible, .find:focus-within { outline: 2px solid var(--primary-ink); outline-offset: 2px; }
.action { color: var(--primary-ink); background: transparent; border: none; }
.categories { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); margin: 18px 0 10px; }
.categories button { padding: 4px; gap: 6px; }
.tools { margin: 16px 0 10px; flex-wrap: wrap; }
.find { flex: 1 1 200px; min-width: 0; }
.find input { background: transparent; color: var(--text); border: 0; padding: 0; min-width: 0; width: 100%; font: inherit; outline: none; }
.refresh, .reset { width: 44px; flex: none; }
.assignment { display: grid; grid-template-columns: minmax(0,1fr) minmax(210px,39%); gap: 10px; padding: 16px 0; border-top: 1px solid var(--border); align-items: center; }
.source, .current { display: inline-block; font-size: 12px; margin-top: 6px; }
.source { font-weight: 600; border-radius: 6px; color: var(--info-ink); background: var(--info-bg); padding: 4px 7px; margin-right: 6px; }
.source.custom { color: var(--purple-ink); background: var(--purple-bg); }
.current { font-weight: 600; }
.control { flex-wrap: wrap; }
.control select { min-width: 0; width: 0; flex: 1; color: var(--text); text-overflow: ellipsis; }
.saved { flex: 1 0 100%; color: var(--positive-ink); font-size: 12px; gap: 4px; }
.future { color: var(--warning-ink); }
.empty { padding: 20px 0; }
@container (max-width: 590px) {
  .categories { grid-template-columns: repeat(2,minmax(0,1fr)); }
  .assignment { grid-template-columns: minmax(0,1fr); }
  .find { flex-basis: 100%; }
  .control select, .find input { font-size: 16px; }
  .filter { flex: 1; }
}
</style>
