<script setup>
import { ref, computed, onMounted, watch, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Globe2, MapPin, Info, ArrowDownWideNarrow, SlidersHorizontal, CalendarDays, GraduationCap, Monitor, CreditCard, QrCode, Trophy, Layers, Percent, Pencil, ChevronDown, Search, Award, X, ToggleLeft, ToggleRight, Plus, Trash2, RefreshCw } from 'lucide-vue-next'
import CatalogBanner from '../components/CatalogBanner.vue'
import PaginationBar from '../components/PaginationBar.vue'
import MarketSettingsEditor from '../components/MarketSettingsEditor.vue'
import { MARKET_GROUPS, BOOKING_FEE_FIELDS, feeSource, marketValue, overrideCount } from '../lib/marketSettings.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { pushToast } from '../lib/toast.js'
import { logAudit, AUDIT } from '../lib/audit.js'
import { fetchGeographyCountries, fetchGeographyCities, updateCountryStatus, updateCityStatus, bulkUpdateCityStatus, resetCountryRewards } from '../lib/geography.js'
import { DEFAULT_LOYALTY, loadLoyaltyPrograms, saveLoyaltyProgram } from '../lib/loyalty.js'
const router = useRouter()
const { isSuperAdmin, isCountryAdmin } = useCurrentUser()
const route = useRoute()
let openedFromLink = false
const canManageGeo = computed(() => isSuperAdmin.value || isCountryAdmin.value)
const countries = ref([]), globalSettings = ref(null), globalRewards = ref(DEFAULT_LOYALTY)
const marketView = ref('onboarded'), countryPanels = ref({}), cityViews = ref({}), cityErrors = ref({})
const loading = ref(true), loadError = ref(''), search = ref(''), statusFilter = ref(''), sort = ref('venues')
const expanded = ref(new Set()), saving = ref(new Set())
const citiesByCountry = ref({}), citiesLoaded = ref(new Set()), citiesLoading = ref(new Set())
const citySearch = ref({}), cityLimit = ref({}), editor = ref(null), bulkSaving = ref(false), bulkTarget = ref(null)
const countryPage = ref(1), countryPerPage = ref(25), countryTotal = ref(0)
const countryTotalPages = computed(() => Math.max(1, Math.ceil(countryTotal.value / countryPerPage.value)))
const countryVisiblePages = computed(() => Array.from({ length: countryTotalPages.value }, (_, i) => i + 1).filter(p => p === 1 || p === countryTotalPages.value || Math.abs(p - countryPage.value) <= 1))
// Keep the ledger in the same order as the editor, including both collection fees.
const feeHeadings = {
  facility: { icon: CalendarDays, title: 'Marketplace', label: 'Bookings' },
  program: { icon: GraduationCap, title: 'Marketplace', label: 'Memberships' },
  site: { icon: Monitor, title: 'Provider site', label: '& online links' },
  membership_collection: { icon: CreditCard, title: 'Collections', label: 'Membership' },
  booking_collection: { icon: QrCode, title: 'Collections', label: 'On arrival' },
}
const policyIcons = { marketplace: Percent, events: Trophy, services: Layers }
const tabs = { settings: SlidersHorizontal, cities: MapPin, rewards: Award }
const countLabel = (n, one, many) => Number(n).toLocaleString() + ' ' + (Number(n) === 1 ? one : many)
const overrideLabel = settings => countLabel(overrideCount(settings), 'override', 'overrides')
const summary = computed(() => {
  if (loadError.value) return 'Markets unavailable'
  if (loading.value) return 'Loading markets…'
  if (search.value.trim() || statusFilter.value) return countLabel(countryTotal.value, 'matching country', 'matching countries')
  if (marketView.value === 'onboarded') return countLabel(countryTotal.value, 'onboarded country', 'onboarded countries')
  return countLabel(countryTotal.value, 'country', 'countries') + (marketView.value === 'overrides' ? ' with overrides' : '')
})
const showFeeInfo = ref(false)
const showGlobalPolicies = ref(false)
const nonFeeGroups = MARKET_GROUPS.filter(group => group.key !== 'marketplace')
let loadSeq = 0, searchTimer
async function load(page = countryPage.value) {
  const seq = ++loadSeq
  loading.value = true; loadError.value = ''
  try {
    const res = await fetchGeographyCountries({ page, records_per_page: countryPerPage.value, search: search.value.trim() || undefined, status: statusFilter.value || undefined, sort: sort.value, view: marketView.value })
    if (seq !== loadSeq) return
    if (!res.success) throw new Error(res.message || 'Could not load countries.')
    countries.value = res.data.countries || []
    globalSettings.value = res.data.global_settings
    if (!openedFromLink && route.query.section === 'comeback') { openedFromLink = true; router.replace('/listings') }
    countryTotal.value = Number(res.data.pagination?.total || 0)
    countryPage.value = Number(res.data.pagination?.current_page || page)
  } catch (e) { if (seq === loadSeq) loadError.value = e.message }
  finally { if (seq === loadSeq) loading.value = false }
}
watch(search, () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => load(1), 300) })
watch([statusFilter, sort, countryPerPage, marketView], () => load(1))
onBeforeUnmount(() => { clearTimeout(searchTimer); loadSeq++ })
function countryGoTo(page) { load(page) }
function citiesOf(id) { return citiesByCountry.value[id] || [] }
function cityOverrides(id) { return citiesOf(id).filter(c => overrideCount(c.settings)).length }
function matchingCities(id) { const q = (citySearch.value[id] || '').toLowerCase(); return citiesOf(id).filter(c => c.name.toLowerCase().includes(q) && (cityViews.value[id] !== 'overrides' || overrideCount(c.settings)) && (cityViews.value[id] !== 'disabled' || c.status === 'inactive')) }
function shownCities(id) { return matchingCities(id).slice(0, cityLimit.value[id] || 12) }
async function ensureCities(id, force = false) {
  if ((!force && citiesLoaded.value.has(id)) || citiesLoading.value.has(id)) return
  citiesLoading.value = new Set(citiesLoading.value).add(id)
  cityErrors.value[id] = ''
  cityViews.value[id] ||= 'all'
  try {
    const res = await fetchGeographyCities(id)
    if (!res.success) throw new Error(res.message || 'Could not load cities.')
    citiesByCountry.value[id] = res.data.cities || []
    citiesLoaded.value = new Set(citiesLoaded.value).add(id)
  } catch (e) { cityErrors.value[id] = e.message }
  finally { citiesLoading.value.delete(id); citiesLoading.value = new Set(citiesLoading.value) }
}
function toggle(id) { expanded.value = expanded.value.has(id) ? new Set() : new Set([id]); if (expanded.value.has(id)) ensureCities(id) }
async function refresh() { await load(); for (const id of expanded.value) await ensureCities(id, true); await loadLoyalty() }
function openSettings(scope, item = {}, section = 'marketplace') { editor.value = { scope, id: Number(item.id || 0), name: item.name || 'Global defaults', section } }
async function settingsSaved() { editor.value = null; pushToast('Settings saved.', 'success'); citiesLoaded.value = new Set(); await refresh() }
async function toggleStatus(item, type) {
  const key = type + item.id
  if (!canManageGeo.value || saving.value.has(key)) return
  saving.value = new Set(saving.value).add(key)
  try {
    const target = item.status === 'active' ? 'inactive' : 'active'
    const res = await (type === 'country' ? updateCountryStatus : updateCityStatus)(item.id, target)
    if (!res.success) throw new Error(res.message || 'Could not save availability.')
    item.status = target
    pushToast(`${item.name} ${target === 'active' ? 'enabled' : 'disabled'}.`, 'success')
  } catch (e) { pushToast(e.message, 'error') }
  finally { saving.value.delete(key); saving.value = new Set(saving.value) }
}
async function applyBulkAvailability() {
  const { country, status } = bulkTarget.value
  bulkSaving.value = true
  try {
    await ensureCities(country.id)
    if (cityErrors.value[country.id]) throw new Error(cityErrors.value[country.id])
    const ids = citiesOf(country.id).filter(c => c.status !== status).map(c => c.id)
    if (ids.length) {
      const res = await bulkUpdateCityStatus(country.id, status, ids)
      if (!res.success) throw new Error(res.message || 'Could not update cities.')
      await ensureCities(country.id, true)
    }
    bulkTarget.value = null
    pushToast('City availability updated.', 'success')
  } catch (e) { pushToast(e.message, 'error') }
  finally { bulkSaving.value = false }
}
async function useGlobalRewards(country) {
  const res = await resetCountryRewards(country.id)
  if (!res.success) return pushToast(res.message || 'Could not reset rewards.', 'error')
  await loadLoyalty(); pushToast(`${country.name} now uses global rewards.`, 'success')
}
/* ── Loyalty programs (per country) ──────────────────────────────────────────
   A country with no saved row falls back to DEFAULT_LOYALTY, so every country
   always has an effective program — saving is what creates the row. */
const loyaltyPrograms = ref({})    // { [country_id]: normalized program }
const loyaltyLoaded = ref(false)

async function loadLoyalty() {
  if (!isSuperAdmin.value) return
  const res = await loadLoyaltyPrograms()
  if (res.error) { pushToast(res.error, 'error'); return }
  globalRewards.value = res.defaults || DEFAULT_LOYALTY
  loyaltyPrograms.value = res.byCountry
  loyaltyTiers.value = (res.tiers || []).filter(t => t.is_active !== false)
  loyaltyLoaded.value = true
}

/** The saved row for a country, or null when it's still on platform defaults. */
const programFor = (countryId) => loyaltyPrograms.value[countryId] || null
/** What actually applies — the saved row, else the platform defaults. */
const effectiveProgram = (countryId) => programFor(countryId) || globalRewards.value

// ── Loyalty tiers ────────────────────────────────────────────────────────────
// Each country's own ladder. A customer's tier is the highest one whose
// threshold their lifetime points reach, so the ladder is per country: what
// counts as "Legend" in one market is not the same spend in another.
function defaultLTier(sortOrder = 0) {
  return { name: '', color: '#92400e', bg_color: '#fef3c7', threshold: 0, multiplier: 1, sort_order: sortOrder }
}
const loyaltyTiers = ref([])       // every tier row the server holds, all countries
const lTiers = ref([])             // the ladder being edited in the modal
function addLTier() { lTiers.value.push({ ...defaultLTier(lTiers.value.length), name: '' }) }
function removeLTier(i) { lTiers.value.splice(i, 1) }

/** This country's ladder, falling back to the presets when it has none yet. */
function tiersForProgram(programId) {
  const mine = loyaltyTiers.value.filter(t => t.program_id === programId)
  const base = mine
  return base
    .slice()
    .sort((a, b) => Number(a.threshold || 0) - Number(b.threshold || 0))
    .map((t, i) => ({
      name: t.name, color: t.color || '#92400e', bg_color: t.bg_color || '#fef3c7',
      threshold: Number(t.threshold || 0), multiplier: Number(t.multiplier ?? 1), sort_order: i,
    }))
}

const loyaltyCountry = ref(null)   // the country whose program is open in the editor
const lForm = ref({ ...DEFAULT_LOYALTY })
const lSaving = ref(false)
const lTriedSave = ref(false), rewardSection = ref('rules'), rewardInitial = ref(''), rewardDiscard = ref(false)
const rewardSnapshot = () => JSON.stringify([lForm.value, lTiers.value])
const rewardDirty = computed(() => rewardSnapshot() !== rewardInitial.value)

function openLoyalty(country) {
  loyaltyCountry.value = country
  lForm.value = { ...effectiveProgram(country.id) }
  lTiers.value = tiersForProgram(programFor(country.id)?.id ?? null)
  lTriedSave.value = false; rewardSection.value = 'rules'; rewardDiscard.value = false; rewardInitial.value = rewardSnapshot()
}
function closeLoyalty() { if (lSaving.value) return; if (rewardDirty.value) rewardDiscard.value = true; else loyaltyCountry.value = null }

async function saveLoyalty() {
  const country = loyaltyCountry.value
  if (!country || lSaving.value) return
  lTriedSave.value = true
  if (!lForm.value.name?.trim()) { pushToast('Program name is required.', 'error'); return }
  for (const [key, min, max] of [['earn_rate', 0, 999999], ['redeem_rate', 1, 2147483647], ['min_redeem', 0, 2147483647], ['max_redeem_pct', 0, 100], ['expiry_months', 0, 600]]) {
    const value = Number(lForm.value[key])
    if (lForm.value[key] === '' || !Number.isFinite(value) || value < min || value > max || (key !== 'earn_rate' && !Number.isInteger(value))) {
      pushToast('Check reward rates, limits and expiry before saving.', 'error'); return
    }
  }

  lSaving.value = true
  let res
  try { res = await saveLoyaltyProgram(country.id, lForm.value, lTiers.value) }
  catch (e) { pushToast(e.message || 'Could not save rewards.', 'error'); return }
  finally { lSaving.value = false }
  if (res.error) { pushToast(res.error, 'error'); return }

  if (country.id === null) globalRewards.value = res.program
  else loyaltyPrograms.value = { ...loyaltyPrograms.value, [country.id]: res.program }
  // Replace this program's tiers with what the server actually stored.
  if (res.tiers) {
    const pid = country.id === null ? null : res.program?.id ?? null
    loyaltyTiers.value = [...loyaltyTiers.value.filter(t => t.program_id !== pid), ...res.tiers]
  }
  logAudit({
    action: AUDIT.UPDATED,
    entity_type: 'loyalty_program',
    entity_id: country.id,
    details: `Saved loyalty program "${res.program.name}" for ${country.name}`,
  })
  pushToast(`Loyalty program saved for ${country.name}.`, 'success')
  loyaltyCountry.value = null
  await loadLoyalty()
}

onMounted(() => { load(1); loadLoyalty() })
</script>

<template>
  <div class="page admin-workspace countries-workspace">
    <CatalogBanner kind="markets" title="Countries &amp; cities">
      <template #summary>{{ summary }}</template>
      <template #actions>
        <button class="btn btn-secondary" :disabled="loading" @click="refresh"><RefreshCw :size="15"/> Refresh</button>
      </template>
    </CatalogBanner>

    <section class="geo-directory" aria-labelledby="geo-title">
      <div class="geo-directory-heading">
        <h2 id="geo-title">Transaction fees</h2>
        <button class="geo-info" :aria-expanded="showFeeInfo" aria-controls="fee-guide" @click="showFeeInfo = !showFeeInfo">
          <Info :size="15"/> How fees work
        </button>
      </div>
      <div v-show="showFeeInfo" id="fee-guide" class="geo-guide-panel">
        <p>Country overrides stay fixed when global fees change. Cities, businesses, venues and listings can set their own rates.</p>
        <p>Provider site fees include online membership links. Collections cover online payments for membership periods and outstanding booking balances.</p>
        <p>Free and Premium share the same rates. Full online payments also incur Stripe fees. Bookboll covers processing on booking deposits.</p>
      </div>
      <div class="geo-toolbar">
        <label class="geo-search">
          <Search :size="17"/><input v-model="search" type="search" aria-label="Search countries or cities" placeholder="Find a country or city…"/>
        </label>
        <select v-model="marketView" aria-label="Show markets">
          <option value="onboarded">Onboarded markets</option>
          <option value="all">All countries</option>
          <option value="overrides">With overrides</option>
        </select>
        <select v-model="statusFilter" aria-label="Availability">
          <option value="">All statuses</option>
          <option value="active">Enabled</option>
          <option value="inactive">Disabled</option>
        </select>
        <label class="geo-sort">
          <ArrowDownWideNarrow :size="16"/>
          <select v-model="sort" aria-label="Sort countries">
            <option value="venues">Most venues</option>
            <option value="businesses">Most businesses</option>
            <option value="name">Country name</option>
          </select>
        </label>
      </div>
      <p v-if="loadError" role="alert" class="geo-error">{{ loadError }} <button class="geo-link" @click="load()">Try again</button></p>
      <div v-else class="geo-table" :aria-busy="loading">
        <div class="geo-columns" aria-hidden="true">
          <span>Country</span><span>Onboarded</span>
          <span v-for="field in BOOKING_FEE_FIELDS" :key="field.key" class="geo-col-label" :data-col="field.key" :title="field.label">
            <component :is="feeHeadings[field.key].icon" :size="17"/>
            {{ feeHeadings[field.key].title }}<b>{{ feeHeadings[field.key].label }}</b>
          </span>
        </div>
        <section v-if="globalSettings" class="geo-defaults" aria-label="Global defaults">
          <div class="geo-country-row">
            <div class="geo-global-title">
              <span class="geo-world"><Globe2 :size="22"/></span>
              <div>
                <h3>Global defaults</h3>
                <button class="geo-link" :aria-expanded="showGlobalPolicies" aria-controls="geo-global-policies" @click="showGlobalPolicies = !showGlobalPolicies">
                  Events, services &amp; rewards <ChevronDown :size="14" :class="{ rotated: showGlobalPolicies }"/>
                </button>
              </div>
            </div>
            <div v-for="field in BOOKING_FEE_FIELDS" :key="field.key" class="geo-rate">
              <span class="geo-rate-label"><component :is="feeHeadings[field.key].icon" :size="15"/>{{ field.label }}</span>
              <strong>{{ marketValue(globalSettings.effective, field.key) }}</strong>
            </div>
            <button v-if="isSuperAdmin" class="btn btn-primary btn-sm geo-manage" aria-label="Edit transaction fees" @click="openSettings('global')">
              <Pencil :size="14"/> Edit fees
            </button>
          </div>
          <div v-show="showGlobalPolicies" id="geo-global-policies" class="geo-policy-grid">
            <section v-for="group in nonFeeGroups" :key="group.key" class="geo-policy">
              <div class="geo-policy-title">
                <h3><component :is="policyIcons[group.key]" :size="16"/> {{ group.short === 'Services' ? 'Available services' : group.label }}</h3>
                <button v-if="isSuperAdmin" class="geo-link" :aria-label="'Edit global ' + group.label.toLowerCase()" @click="openSettings('global', {}, group.key)">Edit <Pencil :size="13"/></button>
              </div>
              <dl>
                <div v-for="field in group.fields" :key="field.key">
                  <dt>{{ field.label }}</dt>
                  <dd :class="{ 'geo-off': field.boolean && !globalSettings.effective[field.key] }">{{ marketValue(globalSettings.effective, field.key) }}</dd>
                </div>
              </dl>
            </section>
            <section class="geo-policy">
              <div class="geo-policy-title">
                <h3><Award :size="16"/>Customer rewards</h3>
                <button v-if="isSuperAdmin && loyaltyLoaded" class="geo-link" aria-label="Edit global rewards" @click="openLoyalty({ id: null, name: 'Global defaults', currency_code: 'currency unit' })">Edit <Pencil :size="13"/></button>
              </div>
              <template v-if="loyaltyLoaded">
                <strong class="geo-reward-state">{{ globalRewards.is_active ? 'Enabled' : 'Disabled' }}</strong>
                <p>Earn {{ countLabel(globalRewards.earn_rate, 'point', 'points') }} per currency unit.</p>
                <p>{{ globalRewards.redeem_rate }} points = 1 unit off.</p>
                <p>Shared by all cities in a country.</p>
              </template>
              <p v-else>{{ isSuperAdmin ? 'Loading rewards…' : 'Managed by superadmin' }}</p>
            </section>
          </div>
        </section>

        <article v-for="country in countries" :key="country.id" class="geo-country" :class="{ expanded: expanded.has(country.id) }">
          <div class="geo-country-row">
            <button class="geo-country-name" :aria-expanded="expanded.has(country.id)" @click="toggle(country.id)">
              <span class="geo-iso">{{ country.iso_code }}</span>
              <span>
                <strong>{{ country.name }}</strong>
                <small :class="{ enabled: country.status === 'active' }">
                  <i></i>{{ country.status === 'active' ? 'Enabled' : 'Disabled' }}<span>{{ country.currency_code }}</span>
                </small>
              </span>
            </button>
            <div class="geo-footprint">
              <strong>{{ countLabel(country.venues_count, 'venue', 'venues') }}</strong>
              <small>{{ countLabel(country.businesses_count, 'business', 'businesses') }}</small>
            </div>
            <div v-for="field in BOOKING_FEE_FIELDS" :key="field.key" class="geo-rate" :class="{ custom: country.settings.sources[field.key] === 'country' }" :title="field.label + ' · ' + feeSource(country.settings, field.key)">
              <span class="geo-rate-label">{{ field.label }}</span>
              <strong>{{ marketValue(country.settings.effective, field.key) }}</strong>
              <small>{{ feeSource(country.settings, field.key) }}</small>
            </div>
            <div class="geo-actions">
              <button class="btn btn-secondary btn-sm geo-manage" :aria-label="`Manage ${country.name}`" :aria-expanded="expanded.has(country.id)" @click="toggle(country.id)">
                {{ expanded.has(country.id) ? 'Close' : 'Manage' }}<ChevronDown :size="14" :class="{ rotated: expanded.has(country.id) }"/>
              </button>
              <span v-if="overrideCount(country.settings)" class="geo-source custom"><SlidersHorizontal :size="12"/>{{ overrideLabel(country.settings) }}</span>
              <span v-else class="geo-source">Global defaults</span>
            </div>
          </div>
          <div v-if="expanded.has(country.id)" class="geo-country-body">
            <div class="geo-country-head">
              <nav class="geo-tabs" :aria-label="country.name + ' management'">
                <button v-for="(icon, panel) in tabs" :key="panel" :aria-pressed="(countryPanels[country.id] || 'settings') === panel" @click="countryPanels[country.id] = panel">
                  <component :is="icon" :size="15"/>
                  {{ panel === 'settings' ? 'Fees & services' : panel === 'cities' ? 'Cities (' + country.cities_count + ')' : 'Rewards' }}
                </button>
              </nav>
              <button class="geo-status" :class="{ enabled: country.status === 'active' }" :disabled="!canManageGeo || saving.has('country' + country.id)" :aria-label="`${country.name} availability: ${country.status === 'active' ? 'enabled' : 'disabled'}`" :aria-pressed="country.status === 'active'" @click="toggleStatus(country, 'country')">
                {{ country.status === 'active' ? 'Country enabled' : 'Country disabled' }}<ToggleRight v-if="country.status === 'active'" :size="18"/><ToggleLeft v-else :size="18"/>
              </button>
            </div>
            <template v-if="(countryPanels[country.id] || 'settings') === 'settings'">
              <div class="geo-policy-grid">
                <section v-for="group in MARKET_GROUPS" :key="group.key" class="geo-policy">
                  <div class="geo-policy-title">
                    <h3><component :is="policyIcons[group.key]" :size="16"/>{{ group.short }}</h3>
                    <button v-if="canManageGeo" class="geo-link" :aria-label="'Edit ' + country.name + ' ' + group.label.toLowerCase()" @click="openSettings('country', country, group.key)">Edit <Pencil :size="13"/></button>
                  </div>
                  <dl>
                    <div v-for="field in group.fields" :key="field.key">
                      <dt>{{ field.label }}<small :class="{ custom: country.settings.sources[field.key] === 'country' }">{{ feeSource(country.settings, field.key) }}</small></dt>
                      <dd>{{ marketValue(country.settings.effective, field.key) }}</dd>
                    </div>
                  </dl>
                </section>
              </div>
              <p class="geo-context-note"><MapPin :size="14"/>Open Cities to check local overrides.</p>
            </template>
            <template v-else-if="countryPanels[country.id] === 'cities'">
              <div class="geo-city-heading">
                <h3>Cities in {{ country.name }}</h3>
                <details v-if="canManageGeo && citiesLoaded.has(country.id) && citiesOf(country.id).length && !citiesLoading.has(country.id) && !cityErrors[country.id]" class="geo-bulk-menu">
                  <summary>Bulk availability <ChevronDown :size="14"/></summary>
                  <div>
                    <button @click="bulkTarget = { country, status: 'active' }">Enable all cities</button>
                    <button @click="bulkTarget = { country, status: 'inactive' }">Disable all cities</button>
                  </div>
                </details>
              </div>
              <div class="geo-city-filters">
                <label class="geo-search"><Search :size="16"/><input v-model="citySearch[country.id]" type="search" :aria-label="'Search cities in ' + country.name" placeholder="Find a city…" @input="cityLimit[country.id] = 12"/></label>
                <select v-model="cityViews[country.id]" :aria-label="country.name + ' city filter'" @change="cityLimit[country.id] = 12">
                  <option value="all">All cities</option>
                  <option value="overrides">With overrides ({{ cityOverrides(country.id) }})</option>
                  <option value="disabled">Disabled cities</option>
                </select>
              </div>
              <p v-if="citiesLoading.has(country.id)" role="status">Loading cities…</p>
              <p v-else-if="cityErrors[country.id]" class="geo-error" role="alert">{{ cityErrors[country.id] }} <button class="geo-link" @click="ensureCities(country.id, true)">Retry</button></p>
              <div v-else class="geo-city-list">
                <div v-if="shownCities(country.id).length" class="geo-city-cols" aria-hidden="true">
                  <span>City</span>
                  <span v-for="field in BOOKING_FEE_FIELDS" :key="field.key" :title="field.label">
                    {{ feeHeadings[field.key].title }}<br/>{{ feeHeadings[field.key].label }}
                  </span>
                </div>
                <div v-for="city in shownCities(country.id)" :key="city.id" class="geo-city">
                  <div class="geo-city-name">
                    <strong>{{ city.name }}</strong>
                    <small :class="{ custom: overrideCount(city.settings) }">{{ overrideCount(city.settings) ? overrideLabel(city.settings) : 'Inherits rates' }}</small>
                  </div>
                  <div v-for="field in BOOKING_FEE_FIELDS" :key="field.key" class="geo-rate" :class="{ custom: city.settings.sources[field.key] === 'city' }">
                    <span class="geo-rate-label">{{ field.label }}</span>
                    <strong>{{ marketValue(city.settings.effective, field.key) }}</strong>
                    <small>{{ feeSource(city.settings, field.key) }}</small>
                  </div>
                  <div class="geo-actions">
                    <button class="geo-status" :class="{ enabled: city.status === 'active' }" :disabled="!canManageGeo || saving.has('city' + city.id)" :aria-label="`${city.name} availability: ${city.status === 'active' ? 'enabled' : 'disabled'}`" :aria-pressed="city.status === 'active'" @click="toggleStatus(city, 'city')">
                      {{ city.status === 'active' ? 'Enabled' : 'Disabled' }}<ToggleRight v-if="city.status === 'active'" :size="16"/><ToggleLeft v-else :size="16"/>
                    </button>
                    <button v-if="canManageGeo" class="geo-link" :aria-label="'Edit ' + city.name + ' settings'" @click="openSettings('city', city)">Edit <Pencil :size="13"/></button>
                  </div>
                </div>
                <p v-if="!matchingCities(country.id).length" class="geo-empty">No cities match these filters.</p>
              </div>
              <button v-if="matchingCities(country.id).length > shownCities(country.id).length" class="btn btn-secondary btn-sm geo-more" @click="cityLimit[country.id] = (cityLimit[country.id] || 12) + 24">Show more cities ({{ shownCities(country.id).length }} of {{ matchingCities(country.id).length }})</button>
            </template>
            <section v-else class="geo-rewards-panel"><template v-if="isSuperAdmin && loyaltyLoaded"><div class="geo-policy-title"><div><h3>{{ country.name }} customer rewards</h3><p>{{ programFor(country.id) ? 'This country has its own rewards rules.' : 'Following global rewards. Changes to global rewards apply here.' }}</p></div><button class="btn btn-secondary btn-sm" @click="openLoyalty(country)">Edit rewards</button></div><dl class="geo-reward-facts"><div><dt>Status</dt><dd>{{ effectiveProgram(country.id).is_active ? 'Enabled' : 'Disabled' }}</dd></div><div><dt>Earn per {{ country.currency_code || 'unit' }}</dt><dd>{{ effectiveProgram(country.id).earn_rate }} points</dd></div><div><dt>Redeem {{ country.currency_code || 'unit' }} 1</dt><dd>{{ effectiveProgram(country.id).redeem_rate }} points</dd></div><div><dt>Expiry</dt><dd>{{ effectiveProgram(country.id).expiry_months ? effectiveProgram(country.id).expiry_months + ' months' : 'No expiry' }}</dd></div></dl><p>Rewards apply to marketplace customers and are shared by every city in this country.</p><button v-if="programFor(country.id)" class="geo-link geo-more" @click="useGlobalRewards(country)">Restore global rewards</button></template><p v-else>{{ isSuperAdmin ? 'Loading rewards…' : 'Rewards are managed by the platform superadmin.' }}</p></section>
          </div>
        </article>
        <p v-if="loading" role="status" class="geo-empty">{{ countries.length ? 'Updating country overview…' : 'Loading markets…' }}</p><p v-else-if="!countries.length" class="geo-empty">No countries match these filters. <button class="geo-link" @click="marketView = 'all'; search = ''; statusFilter = ''">Show all countries</button></p>
      </div>
      <PaginationBar v-if="!loadError && countryTotal > 0" :page="countryPage" :perPage="countryPerPage" :totalPages="countryTotalPages" :total="countryTotal" :visiblePages="countryVisiblePages" @update:perPage="countryPerPage = $event" @goTo="countryGoTo"/>
    </section>
    <MarketSettingsEditor v-if="editor" :scope="editor.scope" :scope-id="editor.id" :name="editor.name" :initial-section="editor.section" @close="editor = null" @saved="settingsSaved"/>
    <Teleport to="body"><div v-if="bulkTarget" class="ly-backdrop" @click.self="!bulkSaving && (bulkTarget = null)"><section class="ly-modal geo-confirm" v-dialog role="dialog" aria-modal="true" aria-labelledby="geo-bulk-title"><div class="ly-head"><h2 id="geo-bulk-title">{{ bulkTarget.status === 'active' ? 'Enable' : 'Disable' }} all cities in {{ bulkTarget.country.name }}?</h2></div><div class="ly-body"><p>This changes availability for every city in this country, including cities outside the search results. Service overrides and existing bookings stay unchanged.</p></div><div class="ly-foot"><button class="btn btn-secondary" :disabled="bulkSaving" @click="bulkTarget = null">Cancel</button><button class="btn btn-primary" :disabled="bulkSaving" @click="applyBulkAvailability">{{ bulkSaving ? 'Saving…' : 'Confirm availability change' }}</button></div></section></div></Teleport>

    <!-- ── Loyalty program editor (per country) ─────────────────────────── -->
    <Teleport to="body">
      <div v-if="loyaltyCountry" class="ly-backdrop" @click.self="closeLoyalty">
        <div class="ly-modal" role="dialog" aria-modal="true" aria-labelledby="reward-dialog-title" v-dialog="closeLoyalty">
          <div class="ly-head">
            <div>
              <div class="ly-title" id="reward-dialog-title"><Award :size="17" />Loyalty Program — {{ loyaltyCountry.name }}</div>
              <div class="ly-sub">{{ loyaltyCountry.id === null ? 'Shared defaults for every country without its own rewards program' : 'Country rewards · shared by all cities in this country' }}</div>
            </div>
            <div class="ly-head-right">
              <button class="ly-toggle" @click="lForm.is_active = !lForm.is_active" :title="lForm.is_active ? 'Click to deactivate' : 'Click to activate'">
                <ToggleRight v-if="lForm.is_active" :size="22" class="toggle-on" />
                <ToggleLeft v-else :size="22" class="toggle-off" />
                <span>{{ lForm.is_active ? 'Active' : 'Inactive' }}</span>
              </button>
              <button class="ly-x" @click="closeLoyalty" aria-label="Close"><X :size="18" /></button>
            </div>
          </div>

          <nav class="ly-nav" aria-label="Reward settings"><button :class="{ active: rewardSection === 'rules' }" :aria-pressed="rewardSection === 'rules'" @click="rewardSection = 'rules'">Earn &amp; redeem</button><button :class="{ active: rewardSection === 'tiers' }" :aria-pressed="rewardSection === 'tiers'" @click="rewardSection = 'tiers'">Customer tiers ({{ lTiers.length }})</button></nav>
          <div class="ly-body">
            <div v-show="rewardSection === 'rules'" class="ly-card">
              <div class="ly-card-head"><Award :size="15" />Earn &amp; Redeem Rules</div>
              <div class="ly-card-body">
                <div class="form-group">
                  <label class="form-label">Program Name</label>
                  <input v-model="lForm.name" :class="{ 'ly-invalid': lTriedSave && !lForm.name?.trim() }" placeholder="e.g. Bookboll Rewards" />
                  <div v-if="lTriedSave && !lForm.name?.trim()" class="ly-err">Program name is required</div>
                </div>
                <div class="ly-rules-grid">
                  <div class="form-group">
                    <label class="form-label">Points per {{ loyaltyCountry.currency_code || 'unit' }} spent</label>
                    <input type="number" v-model="lForm.earn_rate" min="0" step="0.1" /><div class="ly-hint">New marketplace bookings earn this rate × the customer’s tier multiplier, on the booking total after discounts. Replaces fixed listing points.</div>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Points for {{ loyaltyCountry.currency_code || 'unit' }} 1 discount</label>
                    <input type="number" v-model="lForm.redeem_rate" min="1" />
                    <div class="ly-hint">e.g. 100 = 100 points redeem {{ loyaltyCountry.currency_code || 'unit' }} 1 off. Redemptions come out of Bookboll's fee, never the provider's share.</div>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Minimum points to redeem</label>
                    <input type="number" v-model="lForm.min_redeem" min="0" />
                  </div>
                  <div class="form-group">
                    <label class="form-label">Max redeem % of booking</label>
                    <input type="number" v-model="lForm.max_redeem_pct" min="0" max="100" />
                  </div>
                  <div class="form-group">
                    <label class="form-label">Points expire after (months, 0 = never)</label>
                    <input type="number" v-model="lForm.expiry_months" min="0" max="600" /><div class="ly-hint">Applies to rewards promised by new bookings. Existing points keep their original expiry.</div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Tiers — this country's own ladder -->
            <div v-show="rewardSection === 'tiers'" class="ly-card">
              <div class="ly-card-head">
                <Award :size="15" />Customer reward tiers
                <button class="btn btn-secondary btn-sm" style="margin-left:auto" @click="addLTier"><Plus :size="13" />Add Tier</button>
              </div>
              <div class="ly-card-body">
                <div v-if="!lTiers.length" class="ly-empty-tiers">No tiers yet. Add at least one.</div>
                <div v-for="(t, i) in lTiers" :key="i" class="ly-tier-row">
                  <div class="ly-tier-preview" :style="`background:${t.bg_color}; color:${t.color}`">
                    <Award :size="13" /><span>{{ t.name || '…' }}</span>
                  </div>
                  <div class="ly-tier-fields">
                    <div class="form-group sm"><label class="form-label">Name</label><input v-model="t.name" placeholder="e.g. Legend" /></div>
                    <div class="form-group sm"><label class="form-label">Threshold</label><input type="number" v-model="t.threshold" min="0" /></div>
                    <div class="form-group sm"><label class="form-label">Multiplier</label><input type="number" v-model="t.multiplier" min="0" step="0.1" /></div>
                    <div class="ly-color-pair">
                      <div class="form-group sm"><label class="form-label">Text</label><input type="color" v-model="t.color" class="ly-color-input" /></div>
                      <div class="form-group sm"><label class="form-label">Bg</label><input type="color" v-model="t.bg_color" class="ly-color-input" /></div>
                    </div>
                  </div>
                  <button class="ly-x danger" :aria-label="'Remove tier ' + (i + 1)" @click="removeLTier(i)"><Trash2 :size="15" /></button>
                </div>
                <div class="ly-hint">A customer sits in the highest tier their lifetime points reach.</div>
              </div>
            </div>
          </div>

          <div v-if="rewardDiscard" class="ly-discard" role="alert"><strong>Discard your unsaved reward changes?</strong><div><button class="btn btn-secondary btn-sm" @click="rewardDiscard = false">Keep editing</button><button class="btn btn-secondary btn-sm" @click="loyaltyCountry = null">Discard changes</button></div></div>
          <div class="ly-foot">
            <div class="ly-foot-hint">Turning rewards off disables them for this scope. Countries with their own program keep their settings.</div>
            <div style="display:flex; align-items:center; gap:10px;">
              <button class="btn btn-secondary" @click="closeLoyalty">Cancel</button>
              <button class="btn btn-primary" :disabled="lSaving || !rewardDirty" @click="saveLoyalty">
                {{ lSaving ? 'Saving…' : 'Save rewards' }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped src="./countries.css"></style>
<style scoped>
.geo-confirm { max-width: 520px; }
.ly-nav{display:flex;gap:8px;padding:12px 22px;border-bottom:1px solid var(--border)}.ly-nav button{border:0;background:none;color:var(--text-muted);padding:9px 14px;border-radius:6px;cursor:pointer}.ly-nav button.active{background:var(--primary-soft,var(--bg));color:var(--primary-ink);font-weight:650}.ly-discard{margin:0 22px 16px;padding:14px;border:1px solid var(--border);background:var(--bg);border-radius:8px;font-size:13px}.ly-discard>div{display:flex;gap:8px;margin-top:10px}

/* ── Loyalty editor modal ─────────────────────────────────────────────────── */
.ly-backdrop { position: fixed; inset: 0; background: rgba(15,23,42,.5); display: flex; align-items: center; justify-content: center; padding: 24px; z-index: 1000; }
.ly-modal { width: 100%; max-width: 760px; max-height:calc(100dvh - 48px); overflow:hidden; background: var(--surface, #ffffff); border-radius: 16px; box-shadow: 0 24px 60px rgba(0,0,0,.25); display: flex; flex-direction: column; }
.ly-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 18px 22px; border-bottom: 1px solid var(--border); }
.ly-title { display: flex; align-items: center; gap: 8px; font-size: 17px; font-weight: 800; color: var(--text); }
.ly-sub { font-size: 12.5px; color: var(--text-muted); margin-top: 3px; }
.ly-head-right { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
.ly-toggle { display: flex; align-items: center; gap: 6px; cursor: pointer; font-size: 13px; font-weight: 600; background: none; border: none; color: var(--text); }
.toggle-on { color: var(--positive-ink, #10b981); }
.toggle-off { color: var(--text-light, #94a3b8); }
.ly-x { width: 32px; height: 32px; border-radius: 8px; border: none; background: var(--bg, #f1f5f9); color: var(--text-secondary, #475569); cursor: pointer; display: flex; align-items: center; justify-content: center; }
.ly-x:hover { background: var(--border, #e2e8f0); }
.ly-x.danger { background: transparent; color: var(--danger-ink, #dc2626); width: auto; height: auto; padding: 6px; }
.ly-x.danger:hover { background: var(--danger-bg, #fef2f2); }
.ly-body { padding: 18px 22px; display: flex; flex-direction: column; gap: 16px; overflow-y: auto; min-height:0; }
.ly-card { flex-shrink: 0; border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
.ly-card-head { display: flex; align-items: center; gap: 8px; padding: 12px 16px; border-bottom: 1px solid var(--border); font-size: 14px; font-weight: 700; color: var(--text); background: var(--surface-hover, #f8fafc); }
.ly-card-body { padding: 16px; }
.ly-rules-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 16px; }
@media (max-width: 640px) { .ly-rules-grid { grid-template-columns: 1fr; } }
.ly-invalid { border-color: #ef4444 !important; }
.ly-err { font-size: 12px; color: var(--danger-ink, #dc2626); margin-top: 4px; }
.ly-hint { font-size: 11.5px; color: var(--text-light, #94a3b8); margin-top: 4px; line-height: 1.45; }
.ly-empty-tiers { text-align: center; padding: 24px; color: var(--text-muted); font-size: 13px; background: var(--surface-hover, #fafafa); border-radius: 8px; }
.ly-tier-row { display: flex; align-items: flex-start; gap: 10px; padding: 14px 0; border-bottom: 1px solid var(--border); }
.ly-tier-row:last-child { border-bottom: none; }
.ly-tier-preview { min-width: 88px; padding: 6px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 5px; justify-content: center; flex-shrink: 0; margin-top: 22px; }
.ly-tier-fields { flex: 1; display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }
.ly-color-pair { display: flex; gap: 10px; align-items: flex-end; }
.form-group.sm { margin-bottom: 8px; }
.ly-color-input { width: 52px; height: 32px; padding: 0; border: 1px solid var(--border); border-radius: 6px; cursor: pointer; }
.ly-foot { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 22px; border-top: 1px solid var(--border); }
.ly-foot-hint { font-size: 12px; color: var(--text-muted); max-width: 320px; line-height: 1.4; }

/* ── Phone (≤600px) — mobile-only adjustments, desktop untouched ─────────── */
@media (max-width: 600px) {
  .ly-modal input { font-size: 16px; }
  /* Loyalty editor modal → full-screen bottom sheet; content scrolls inside body */
  .ly-backdrop { padding: 0; align-items: flex-end; overflow-y: hidden; }
  .ly-modal { max-width: none; height: 100dvh; max-height: 100dvh; border-radius: 0; }
  .ly-head { padding: 14px 16px; flex-wrap: wrap; }
  .ly-head-right { flex: 1; justify-content: space-between; }
  .ly-nav { padding: 8px 16px; }
  .ly-nav button { font-size: 12px; padding: 8px; }
  .ly-foot .btn { white-space: normal; justify-content: center; }
  .ly-title { font-size: 16px; }
  .ly-body { flex: 1; min-height: 0; overflow-y: auto; padding: 14px 16px; }

  /* Tier rows: wrap — preview pill + delete on line 1, fields full-width below */
  .ly-tier-row { flex-wrap: wrap; }
  .ly-tier-preview { margin-top: 0; }
  .ly-tier-row .ly-x.danger { order: 1; margin-inline-start: auto; }
  .ly-tier-fields { grid-template-columns: 1fr; min-width: 0; flex: 1 1 100%; order: 2; }

  /* Footer: stack hint under full-width button row */
  .ly-foot { flex-direction: column-reverse; align-items: stretch; gap: 10px; padding: 14px 16px; }
  .ly-foot > div:last-child { width: 100%; }
  .ly-foot .btn { flex: 1; min-height: 44px; }
  .ly-foot-hint { max-width: none; }
}

</style>
