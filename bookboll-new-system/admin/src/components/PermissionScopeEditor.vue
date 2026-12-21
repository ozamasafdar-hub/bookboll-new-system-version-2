<script setup>
/**
 * PermissionScopeEditor.vue — per-user capability overrides + location/listing/
 * program scope, for the My Team / Users editor.
 *
 * The chosen ROLE already sets sensible permissions. This component lets you
 * pin the person to specific locations/listings/programs (searchable pickers),
 * and fine-tune beyond the role under an "Advanced — custom permissions" collapse
 * (toggling a role-default cap OFF records a `revoke`; toggling an extra cap ON
 * records a `grant`).
 */
import { ref, computed, watch } from 'vue'
import { PLATFORM_DEPS, CAP_INFO, ROLE_INFO, roleBaseCaps, effectiveCaps, editableCapsForRole, prereqsOf, dependentsOf } from '../lib/permissions.js'
import {
  BarChart3, Building2, CalendarDays, Check, ChevronDown, Download, Gift, Globe2,
  Landmark, Link2, LockKeyhole, MapPin, Megaphone, RotateCcw, Search, Settings,
  ShieldCheck, SlidersHorizontal, Users, Wallet, X,
} from 'lucide-vue-next'
import MultiSelect from './MultiSelect.vue'

const props = defineProps({
  role:        { type: String, default: 'staff' },
  platformScope: { type: Boolean, default: false },
  permissionsOnly: { type: Boolean, default: false },
  permissions: { type: Object, default: () => ({}) },     // { grant:[], revoke:[] }
  locationIds: { type: Array,  default: () => [] },
  listingIds:  { type: Array,  default: () => [] },
  programIds:  { type: Array,  default: () => [] },
  availableLocations: { type: Array, default: () => [] },  // [{id,name}]
  availableListings:  { type: Array, default: () => [] },  // [{id,name,location_id}]
  availablePrograms:  { type: Array, default: () => [] },  // [{id,name,location_id}]
  editableCapabilities: { type: Array, default: null },
  allowWholeBusiness: { type: Boolean, default: true },
})
const emit = defineEmits([
  'update:permissions', 'update:locationIds', 'update:listingIds', 'update:programIds',
])

const advancedOpen = ref(false)
const search = ref('')
const changedOnly = ref(false)
const query = computed(() => search.value.trim().toLowerCase())
const baseCaps = computed(() => roleBaseCaps(props.role))
const grant = computed(() => props.permissions?.grant || [])
const revoke = computed(() => props.permissions?.revoke || [])
const hasCustom = computed(() => grant.value.length > 0 || revoke.value.length > 0)
const enabled = computed(() => new Set(effectiveCaps(props.role, props.permissions)))
const isOn = cap => enabled.value.has(cap)
const isBase = cap => baseCaps.value.includes(cap)
const isLocked = cap => !isOn(cap) && props.editableCapabilities && !props.editableCapabilities.includes(cap)

const groupIcons = {
  Operations: CalendarDays, Catalog: Building2, Reports: BarChart3, Marketing: Megaphone,
  Administration: Users, 'Platform admin': ShieldCheck, 'Business settings': Settings,
  'Refunds & wallets': Wallet, 'Payment setup': Landmark, 'Export data': Download,
  'My Website': Globe2, 'Loyalty rewards': Gift,
}

// Group capabilities by their CAP_INFO.group — limited to the caps that make sense
// for this role's side (e.g. provider Staff never see platform-only powers).
const groups = computed(() => {
  const m = {}
  for (const key of editableCapsForRole(props.role).filter(c => !props.editableCapabilities || props.editableCapabilities.includes(c) || baseCaps.value.includes(c))) {
    const info = CAP_INFO[key]
    if (!info || info.retired) continue
    const setupOnly = key === 'view_wallet' && ['platform_staff', 'platform_viewer'].includes(props.role)
    ;(m[info.group] ||= []).push({ key, label: setupOnly ? 'View payment setup' : info.label })
  }
  return Object.entries(m).map(([group, items]) => {
    const caps = items.filter(({ key, label }) =>
      (!query.value || (label + ' ' + group).toLowerCase().includes(query.value)) &&
      (!changedOnly.value || grant.value.includes(key) || revoke.value.includes(key))
    )
    return { group, caps, count: caps.filter(c => isOn(c.key)).length }
  }).filter(g => g.caps.length)
})

// Search results open immediately. Clearing filters restores the browsed sections.
const expanded = ref({})
const resultExpansion = ref({})
const filtering = computed(() => !!query.value || changedOnly.value)
const openGroups = computed(() => filtering.value ? resultExpansion.value : expanded.value)
const groupOpen = name => openGroups.value[name] ?? (filtering.value || groups.value.length === 1)
watch([query, changedOnly], () => { resultExpansion.value = {} })
watch(hasCustom, value => { if (!value) changedOnly.value = false })

// Toggle a capability, cascading dependencies so a contradictory state is
// impossible: turning a cap ON also turns on its prerequisites (e.g. Manage
// bookings ⇒ View bookings); turning a cap OFF also turns off anything that
// depends on it (View bookings off ⇒ Manage bookings off). The resulting
// effective set is converted back into { grant, revoke } relative to the role.
function toggleCap(cap) {
  if (isLocked(cap)) return
  const editable = editableCapsForRole(props.role)
  const on = new Set(editable.filter(c => isOn(c)))
  if (on.has(cap)) {
    on.delete(cap)
    for (const d of dependentsOf(cap)) on.delete(d)
    if(props.platformScope)for(const [d,deps] of Object.entries(PLATFORM_DEPS))if(deps.includes(cap))on.delete(d)
  } else {
    on.add(cap)
    for (const p of (props.platformScope ? (PLATFORM_DEPS[cap]||[]) : prereqsOf(cap))) if(!props.editableCapabilities || props.editableCapabilities.includes(p)) on.add(p)
  }
  const base = new Set(baseCaps.value)
  const g = [], r = []
  for (const c of editable) {
    const want = on.has(c)
    if (want && !base.has(c)) g.push(c)
    else if (!want && base.has(c)) r.push(c)
  }
  emit('update:permissions', { grant: g, revoke: r })
}
function resetToRole() { emit('update:permissions', { grant: [], revoke: [] }) }

// ── Scope pickers ──
const asOptions = (items) => items.map(i => ({ value: i.id, label: i.name }))
const locationOptions = computed(() => asOptions(props.availableLocations))
const selectedLocations = computed(() => props.availableLocations.filter(l => props.locationIds.includes(l.id)))
const allLocationsSelected = computed(() => props.availableLocations.length > 0 && props.availableLocations.every(l => props.locationIds.includes(l.id)))
function selectAllLocations() { emit('update:locationIds', props.availableLocations.map(l => l.id)) }
function unselectAllLocations() { emit('update:locationIds', []) }
function removeLocation(id) { emit('update:locationIds', props.locationIds.filter(x => x !== id)) }
// Selected locations narrow the listing/program choices to those AT the chosen
// venues. Items with no venue (location_id null) are business-wide and stay
// pickable regardless of the location selection.
const scopedListings = computed(() =>
  props.locationIds.length
    ? props.availableListings.filter(l => !l.location_id || props.locationIds.includes(l.location_id))
    : props.availableListings)
const scopedPrograms = computed(() =>
  props.locationIds.length
    ? props.availablePrograms.filter(p => !p.location_id || props.locationIds.includes(p.location_id))
    : props.availablePrograms)
const listingOptions = computed(() => asOptions(scopedListings.value))
const programOptions = computed(() => asOptions(scopedPrograms.value))
</script>

<template>
  <div class="pse">
    <!-- Scope: locations / listings / programs -->
    <section v-if="!permissionsOnly" class="pse-scope-card" aria-labelledby="pse-scope-title">
      <div class="pse-scope-top">
        <div>
          <div id="pse-scope-title" class="pse-section-title">Access scope</div>
          <p class="pse-hint">{{ allowWholeBusiness ? (platformScope ? 'Venues narrow the assigned countries, cities or businesses. Without any assignment, no records are accessible.' : 'Leave locations empty to give access to the whole business.') : 'Select at least one venue within your own access.' }}</p>
        </div>
        <span class="pse-scope-pill" :class="{ all: !locationIds.length }"><MapPin :size="13" />{{ !locationIds.length ? (allowWholeBusiness ? (platformScope ? 'Assigned scope' : 'Whole business') : 'Select venues') : `${locationIds.length} of ${availableLocations.length} locations` }}</span>
      </div>

      <div class="pse-field">
        <div class="pse-field-head">
          <span class="pse-scope-head">Locations</span>
          <div v-if="availableLocations.length" class="pse-bulk">
            <button type="button" :disabled="allLocationsSelected" @click="selectAllLocations">Select all</button>
            <span aria-hidden="true">·</span>
            <button type="button" :disabled="!locationIds.length" @click="unselectAllLocations">Unselect all</button>
          </div>
        </div>
        <MultiSelect v-if="availableLocations.length" :model-value="locationIds" :options="locationOptions" :placeholder="platformScope ? 'Use assigned scope (or narrow to venues)' : allowWholeBusiness ? 'All locations' : 'Select venues'" :max-display="2" @update:model-value="emit('update:locationIds', $event)" />
        <div v-else class="pse-empty">No locations yet.</div>
        <div v-if="selectedLocations.length" class="pse-selected" aria-label="Selected locations">
          <span v-for="l in selectedLocations" :key="l.id" class="pse-tagchip">{{ l.name }}<button type="button" :aria-label="`Remove ${l.name}`" @click="removeLocation(l.id)"><X :size="12" /></button></span>
        </div>
      </div>

      <div v-if="availableListings.length || availablePrograms.length" class="pse-sub-grid">
        <div v-if="availableListings.length" class="pse-field">
          <span class="pse-scope-head">Listings <span class="pse-opt">optional</span></span>
          <MultiSelect v-if="scopedListings.length" :model-value="listingIds" :options="listingOptions" placeholder="All listings" :max-display="1" @update:model-value="emit('update:listingIds', $event)" />
          <div v-else class="pse-empty">No listings at the selected locations.</div>
        </div>
        <div v-if="availablePrograms.length" class="pse-field">
          <span class="pse-scope-head">Programs <span class="pse-opt">optional</span></span>
          <MultiSelect v-if="scopedPrograms.length" :model-value="programIds" :options="programOptions" placeholder="All programs" :max-display="1" @update:model-value="emit('update:programIds', $event)" />
          <div v-else class="pse-empty">No programs at the selected locations.</div>
        </div>
      </div>
    </section>

    <!-- Advanced: custom permissions (collapsed by default) -->
    <div class="pse-adv" :class="{'pse-standalone':permissionsOnly}">
      <button v-if="!permissionsOnly" type="button" class="pse-adv-head" :aria-expanded="advancedOpen" :class="{ open: advancedOpen }" @click="advancedOpen = !advancedOpen">
        <SlidersHorizontal :size="15" />
        <span class="pse-adv-title">Advanced — custom permissions</span>
        <span v-if="hasCustom" class="pse-adv-badge">customised</span>
        <ChevronDown :size="16" class="pse-adv-chev" :class="{ rot: advancedOpen }" />
      </button>

      <div v-show="advancedOpen||permissionsOnly" class="pse-adv-body">
        <div class="pse-defaults">
          <span role="status" class="pse-default-summary">
            <template v-if="hasCustom">
              <span v-if="grant.length" class="pse-tag granted">{{ grant.length }} added</span>
              <span v-if="revoke.length" class="pse-tag revoked">{{ revoke.length }} removed</span>
            </template>
            <template v-else>
              <ShieldCheck :size="17" aria-hidden="true" />
              Using {{ ROLE_INFO[role]?.label || 'role' }} defaults
            </template>
          </span>
          <button v-if="hasCustom" type="button" class="pse-reset" @click="resetToRole">
            <RotateCcw :size="14" aria-hidden="true" />Reset to defaults
          </button>
        </div>
        <div class="pse-tools">
          <div class="pse-search">
            <Search :size="16" aria-hidden="true" />
            <input v-model="search" placeholder="Find a permission" aria-label="Find a permission" />
            <button v-if="search" type="button" aria-label="Clear permission search" @click="search = ''">
              <X :size="16" />
            </button>
          </div>
          <button type="button" class="pse-changes" :aria-pressed="changedOnly" :disabled="!hasCustom" @click="changedOnly = !changedOnly">
            <Check v-if="changedOnly" :size="14" aria-hidden="true" />
            Changes <b>{{ grant.length + revoke.length }}</b>
          </button>
        </div>
        <div v-if="groups.length" class="pse-groups">
          <div v-for="grp in groups" :key="grp.group" class="pse-group">
            <button type="button" class="pse-group-name" :aria-expanded="groupOpen(grp.group)" @click="openGroups[grp.group] = !groupOpen(grp.group)">
              <span class="pse-icon" :data-category="grp.group">
                <component :is="groupIcons[grp.group] || SlidersHorizontal" :size="16" aria-hidden="true" />
              </span>
              <span class="pse-group-title">{{ grp.group }}</span>
              <small :class="{full: grp.count === grp.caps.length}">
                {{ grp.caps.length === 1 ? (grp.count ? 'On' : 'Off') : `${grp.count} of ${grp.caps.length} enabled` }}
              </small>
              <ChevronDown :size="16" aria-hidden="true" />
            </button>
            <div v-if="groupOpen(grp.group)" class="pse-items" role="group" :aria-label="grp.group">
              <label v-for="c in grp.caps" :key="c.key" class="pse-cap" :class="{locked: isLocked(c.key)}">
                <input type="checkbox" :disabled="isLocked(c.key)" :checked="isOn(c.key)" @change="toggleCap(c.key)" class="pse-native-check" />
                <span class="pse-check" aria-hidden="true"><Check v-if="isOn(c.key)" :size="14" :stroke-width="3" /></span>
                <span class="pse-cap-label">{{ c.label }}</span>
                <LockKeyhole v-if="isLocked(c.key)" :size="14" aria-label="Restricted by your access" />
                <span v-if="!isBase(c.key) && isOn(c.key)" class="pse-tag granted">Added</span>
                <span v-else-if="isBase(c.key) && !isOn(c.key)" class="pse-tag revoked">Removed</span>
              </label>
            </div>
          </div>
        </div>
        <p v-else class="pse-empty" role="status">
          {{ filtering ? 'No matching permissions.' : 'No editable permissions for this role.' }}
          <button v-if="filtering" type="button" class="pse-reset" @click="search = ''; changedOnly = false">Clear filters</button>
        </p>
        <p v-if="groups.length && role !== 'data_room'" class="pse-dependency-note">
          <Link2 :size="15" aria-hidden="true" />Related permissions update together.
        </p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.pse { display: flex; flex-direction: column; gap: 14px; }
.pse-section-title { font-size: 14px; font-weight: 700; color: var(--text); }
.pse-hint { font-weight: 500; color: var(--text-muted); }

/* Scope card + searchable pickers */
.pse-scope-card { border: 1px solid var(--border); border-radius: 12px; padding: 16px; display: flex; flex-direction: column; gap: 16px; background: var(--surface, #fff); }
.pse-scope-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.pse-scope-top .pse-hint { margin: 3px 0 0; font-size: 12.5px; }
.pse-scope-pill { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: var(--primary-soft, #f0fdfa); color: var(--primary-ink); }
.pse-scope-pill.all { background: var(--bg, #f1f5f9); color: var(--text-muted); }
.pse-field { display: flex; flex-direction: column; gap: 7px; min-width: 0; }
.pse-field-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.pse-scope-head { font-size: 13px; font-weight: 700; color: var(--text); }
.pse-opt { font-size: 11.5px; font-weight: 500; color: var(--text-muted); margin-left: 4px; }
.pse-bulk { display: flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--text-muted); }
.pse-bulk button { background: none; border: 0; padding: 4px 2px; font: inherit; font-weight: 600; color: var(--primary-ink, var(--primary)); cursor: pointer; }
.pse-bulk button:disabled { color: var(--text-muted); opacity: .55; cursor: default; }
.pse-bulk button:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 2px; border-radius: 4px; }
.pse-selected { display: flex; flex-wrap: wrap; gap: 6px; max-height: 112px; overflow-y: auto; }
.pse-tagchip { display: inline-flex; align-items: center; gap: 4px; padding: 3px 3px 3px 10px; border-radius: 999px; font-size: 12.5px; font-weight: 600; background: var(--primary-soft, #f0fdfa); color: var(--primary-ink); border: 1px solid color-mix(in srgb, var(--primary) 30%, transparent); }
.pse-tagchip button { display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; border: 0; background: transparent; color: inherit; cursor: pointer; }
.pse-tagchip button:hover { background: color-mix(in srgb, var(--primary) 18%, transparent); }
.pse-tagchip button:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 1px; }
.pse-sub-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
.pse-empty { font-size: 12.5px; color: var(--text-muted); }

/* Advanced collapse */
.pse-adv { border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
.pse-adv-head { width: 100%; display: flex; align-items: center; gap: 9px; padding: 12px 14px; background: var(--surface-hover, #f8fafc); border: none; cursor: pointer; font: inherit; color: var(--text); }
.pse-adv-head:hover { background: var(--bg, #f1f5f9); }
.pse-adv-head.open { border-bottom: 1px solid var(--border); }
.pse-adv-head svg:first-child { color: var(--text-muted); }
.pse-adv-title { font-size: 13.5px; font-weight: 700; }
.pse-adv-badge { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; padding: 2px 7px; border-radius: 999px; background: var(--info-bg, #eff6ff); color: var(--info-ink, #2563eb); }
.pse-adv-chev { margin-left: auto; color: var(--text-muted); transition: transform .15s; }
.pse-adv-chev.rot { transform: rotate(180deg); }
.pse-adv-body { padding: 13px; }
.pse-standalone { border: 0; overflow: visible; }
.pse-standalone .pse-adv-body { padding: 0; }
.pse-adv-body svg { flex: none; }
.pse-adv-body button { background: none; border: 0; font: inherit; color: inherit; cursor: pointer; }
.pse-adv-body button:disabled { cursor: default; color: var(--text-muted); }
.pse-adv-body button:focus-visible,
.pse-cap:focus-within { outline: 2px solid var(--primary-ink); outline-offset: -2px; border-radius: 8px; }

.pse-defaults, .pse-default-summary, .pse-tools, .pse-search, .pse-adv-body .pse-reset,
.pse-adv-body .pse-changes, .pse-adv-body .pse-group-name, .pse-cap, .pse-dependency-note {
  display: flex; align-items: center; gap: 8px;
}
.pse-defaults {
  justify-content: space-between; flex-wrap: wrap; row-gap: 0; min-height: 36px; margin-bottom: 6px;
  color: var(--text-secondary); font-size: 12.5px; font-weight: 550;
}
.pse-default-summary { flex-wrap: wrap; gap: 6px; }
.pse-default-summary svg { color: var(--positive-ink); }
.pse-adv-body .pse-reset { font-size: 12px; color: var(--primary-ink); font-weight: 600; min-height: 36px; padding: 0; gap: 5px; }
.pse-tag { font-size: 11.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; white-space: nowrap; }
.pse-tag.granted { color: var(--positive-ink); background: var(--positive-bg); }
.pse-tag.revoked { color: var(--danger-ink); background: var(--danger-bg); }

.pse-tools { align-items: stretch; margin-bottom: 12px; }
.pse-search, .pse-adv-body .pse-changes {
  min-height: 42px; border: 1px solid var(--border-strong); background: var(--surface);
  border-radius: 9px; padding: 0 11px; font-weight: 600; font-size: 12.5px;
}
.pse-search { flex: 1; min-width: 0; color: var(--text-muted); padding-inline-end: 4px; }
.pse-search:focus-within { border-color: var(--primary-ink); box-shadow: 0 0 0 3px var(--primary-soft); }
.pse-search input {
  flex: 1; min-width: 0; align-self: stretch; border: 0; outline: none; color: var(--text);
  font: inherit; font-weight: 400; font-size: 13px; padding: 0; background: none;
}
.pse-search input:focus { box-shadow: none !important; }
.pse-search button { display: grid; place-items: center; width: 36px; height: 38px; padding: 0; }
.pse-adv-body .pse-changes { gap: 6px; border-color: var(--border); }
.pse-adv-body .pse-changes[aria-pressed=true] { border-color: var(--primary-ink); background: var(--primary-soft); color: var(--primary-ink); }
.pse-changes b { font-size: 11.5px; min-width: 20px; padding: 2px 5px; background: var(--bg-subtle); border-radius: 5px; }
.pse-changes[aria-pressed=true] b { background: var(--surface); }

.pse-groups { border: 1px solid var(--border); border-radius: 12px; background: var(--surface); overflow: hidden; }
.pse-group + .pse-group { border-top: 1px solid var(--border); }
.pse-adv-body .pse-group-name {
  width: 100%; text-align: start; padding: 10px 12px; gap: 10px;
  font-size: 13px; color: var(--text); font-weight: 650; line-height: 1.4;
}
.pse-group-name[aria-expanded=true] { background: var(--bg-subtle); }
.pse-group-name > svg { color: var(--text-muted); }
.pse-group-name[aria-expanded=true] > svg { transform: rotate(180deg); }
.pse-group-title { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.pse-group-name small { font-size: 12px; font-weight: 500; color: var(--text-muted); font-variant-numeric: tabular-nums; }
.pse-group-name small.full { color: var(--positive-ink); }
.pse-icon {
  display: grid; place-items: center; flex: none; width: 30px; height: 30px; border-radius: 8px;
  color: var(--primary-ink); background: var(--primary-soft);
}
.pse-icon:is([data-category="Payment setup"],[data-category="Refunds & wallets"]) { color: var(--positive-ink); background: var(--positive-bg); }
.pse-icon:is([data-category="Reports"],[data-category="Loyalty rewards"],[data-category="Export data"]) { color: var(--purple-ink); background: var(--purple-bg); }
.pse-cap {
  position: relative; min-height: 44px; padding: 9px 14px; padding-inline-start: 20px;
  gap: 10px; cursor: pointer; font-size: 13px; line-height: 1.4; color: var(--text); border-top: 1px solid var(--border);
}
.pse-cap.locked { color: var(--text-muted); cursor: not-allowed; }
.pse-cap-label { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.pse-check {
  display: grid; place-items: center; width: 19px; height: 19px; border-radius: 5px;
  border: 1.5px solid var(--text-muted); color: white; flex: none;
}
.pse-native-check { position: absolute; width: 19px; height: 19px; margin: 0; opacity: 0; cursor: inherit; }
.pse-native-check:checked + .pse-check { background: var(--primary); border-color: var(--primary); }
.pse-dependency-note { margin: 12px 0 0; font-size: 12px; color: var(--text-muted); line-height: 1.5; }
.pse-adv-body .pse-empty { margin: 0; text-align: center; padding: 18px 0; }
.pse-empty .pse-reset { margin: 0 auto; }
@media (hover: hover) {
  .pse-cap:not(.locked):hover, .pse-adv-body .pse-group-name:hover,
  .pse-adv-body .pse-changes:enabled:hover { background: var(--surface-hover); }
  .pse-adv-body .pse-reset:hover { text-decoration: underline; }
}

@media (max-width: 600px) {
  .pse-scope-card { padding: 14px; }
  .pse-scope-top { flex-direction: column; gap: 8px; }
  .pse-bulk button { min-height: 36px; }
  .pse-search, .pse-adv-body .pse-changes, .pse-adv-body .pse-reset { min-height: 44px; }
  .pse-search input { font-size: 16px; }
  .pse-search input::placeholder { font-size: 13px; }
  .pse-adv-body .pse-changes { padding: 0 8px; }
  .pse-adv-body .pse-group-name, .pse-cap { gap: 8px; padding: 10px; }
  .pse-cap { min-height: 48px; }
}
@media (forced-colors: active) {
  .pse-native-check { position: static; opacity: 1; }
  .pse-check { display: none; }
}
</style>
