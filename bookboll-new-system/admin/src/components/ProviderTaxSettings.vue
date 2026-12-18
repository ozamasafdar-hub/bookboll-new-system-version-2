<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { CalendarDays, Check, CirclePause, Info, Pencil, Plus, ReceiptText, Star, Trash2, X } from 'lucide-vue-next'
import ProviderTaxAssignments from './ProviderTaxAssignments.vue'
import { apiFetch } from '../lib/api.js'

const base = '/business/settings/taxes'
const settings = ref(null)
const assigning = ref(false)

function switchView(assign) {
  if (busy.value || assigning.value === assign) return
  assigning.value = assign
  notice.value = error.value = ''
  if (assign && (!settings.value?.assignments || stale.value)) request('GET', '/assignments')
  else if (stale.value) request()
}
const dialog = ref(null)
const draft = ref(null)
const busy = ref(false)
const removing = ref(false)
const error = ref('')
const stale = ref(false)
const notice = ref('')
const localDate = () => {
  const now = new Date()
  return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10)
}
const sum = parts => parts.reduce((total, part) => total + part.rate_bps, 0)
const rate = computed(() => draft.value?.components.reduce((total, part) => total + Math.round(Number(part.percent) * 100), 0) || 0)
const example = computed(() => {
  const included = draft.value.pricing === 'inclusive'
  const base = draft.value.discount_basis === 'before' ? 10000 : 8000
  const tax = Math.round(base * rate.value / (10000 + (included ? rate.value : 0)))
  const total = included ? 8000 : 8000 + tax
  return [total - tax, tax, total].map(n => (n / 100).toFixed(2))
})

async function request(method = 'GET', path = '', data, message = '') {
  if (busy.value) return
  busy.value = true
  error.value = notice.value = ''
  const body = data && { ...data, revision: settings.value.revision }
  const result = await apiFetch(base + path, { method, body, timeout: 15000 })
  busy.value = false
  if (!result.success || !Array.isArray(result.data?.groups)) {
    stale.value = result.status === 409
    error.value = stale.value ? 'Someone changed these settings. Reload to see the latest groups.'
      : Object.values(result.errors || {}).flat()[0] || result.message || 'Unable to load tax settings. Try again.'
    return
  }
  stale.value = false
  settings.value = result.data
  notice.value = message
  dialog.value?.close()
}

onMounted(() => request())

function edit(group) {
  error.value = notice.value = ''
  removing.value = false
  draft.value = group ? {
    ...group, components: group.components.map(c => ({ name: c.name, percent: c.rate_bps / 100 })),
  } : {
    name: '', discount_basis: 'after', pricing: 'inclusive', registration_number: '', effective_from: localDate(),
    active: true, components: [{ name: '', percent: '' }],
  }
  nextTick(() => dialog.value.showModal())
}

function save() {
  const { id, components, ...fields } = draft.value
  const data = { ...fields, components: components.map(part => ({
    name: part.name.trim(), rate_bps: Math.round(part.percent * 100),
  })) }
  request(id ? 'PUT' : 'POST', '/groups' + (id ? '/' + id : ''), data, id ? 'Group updated' : 'Group created')
}
</script>

<template>
  <section class="taxes">
    <nav class="tax-views" aria-label="Tax settings">
      <button :aria-pressed="!assigning" :disabled="busy" @click="switchView(false)">Tax groups</button>
      <button :aria-pressed="assigning" :disabled="busy" @click="switchView(true)">Assignments</button>
    </nav>
    <header v-if="!assigning">
      <h2><ReceiptText :size="20" /> Tax groups</h2>
      <button v-if="settings" class="btn btn-primary" :disabled="busy || stale" @click="edit()"><Plus :size="16" />Add group</button>
    </header>
    <p class="hint"><Info :size="16" />Active tax rates apply to new booking and membership checkouts.</p>
    <p v-if="notice" role="status" class="success"><Check :size="16" />{{ notice }}</p>
    <div v-if="error && !draft" role="alert">{{ error }} <button class="link" @click="request('GET', assigning ? '/assignments' : '')">Reload</button></div>
    <p v-if="busy && (!settings || (assigning && !settings.assignments))" role="status">Loading tax settings…</p>
    <ProviderTaxAssignments v-if="assigning && settings?.assignments"
      :settings="settings" :busy="busy || stale"
      @save="data => request('PUT', '/assignments', data)"
      @reload="request('GET', '/assignments')" @groups="switchView(false)" />
    <template v-if="settings && !assigning">
      <div v-if="!settings.groups.length" class="empty">
        <ReceiptText :size="32" />
        <h3>No tax groups yet</h3>
        <p>Create a group with one or more tax rates.</p>
      </div>
      <template v-else>
        <label class="default"><span><Star :size="16" />Business default</span>
          <select :value="settings.default_group_id ?? ''" :disabled="busy || stale"
            @change="e => { const id = Number(e.target.value) || null; e.target.value = settings.default_group_id ?? ''; request('PUT', '', { default_group_id: id }, 'Default updated') }">
            <option value="">No default</option>
            <option v-for="g in settings.groups.filter(g => g.active)" :key="g.id" :value="g.id">{{ g.name }}</option>
          </select>
        </label>
        <article v-for="g in settings.groups" :key="g.id">
          <div class="row">
            <h3>{{ g.name }}</h3>
            <button class="link" :aria-label="'Edit ' + g.name" :disabled="busy || stale" @click="edit(g)"><Pencil :size="15" />Edit</button>
          </div>
          <div class="row">
            <strong>{{ sum(g.components) / 100 }}% · {{ g.pricing === 'inclusive' ? 'Included in price' : 'Added to price' }} · {{g.discount_basis === 'before' ? 'Before discounts' : 'After discounts'}}</strong>
            <span v-if="!g.active" class="badge paused"><CirclePause :size="14" />Paused</span>
            <span v-else-if="g.effective_from > settings.today" class="badge"><CalendarDays :size="14" />From {{ g.effective_from }}</span>
            <span v-else class="badge success"><Check :size="14" />Active</span>
          </div>
          <p>{{ g.components.map(c => c.name + ' ' + c.rate_bps / 100 + '%').join('  ·  ') }}</p>
        </article>
      </template>
    </template>

    <dialog ref="dialog" aria-labelledby="tax-heading" @cancel="busy && $event.preventDefault()" @close="draft = null; error = ''">
      <form v-if="draft" @submit.prevent="removing ? request('DELETE', '/groups/' + draft.id, {}, 'Group deleted') : save()">
        <header>
          <h2 id="tax-heading">{{ removing ? 'Delete tax group?' : draft.id ? 'Edit tax group' : 'New tax group' }}</h2>
          <button type="button" class="icon" aria-label="Close" :disabled="busy" @click="dialog.close()"><X :size="20" /></button>
        </header>
        <div v-if="removing" class="body">Delete {{ settings.groups.find(g => g.id === draft.id)?.name }}? This cannot be undone.</div>
        <div v-else class="body">
          <label>Group name<input v-model.trim="draft.name" autofocus required maxlength="80" placeholder="Standard rate" /></label>
          <fieldset>
            <legend>Tax rates</legend>
            <div v-for="(part, i) in draft.components" :key="i" class="rates">
              <input v-model.trim="part.name" :aria-label="'Tax name ' + (i+1)" placeholder="Tax name" required maxlength="40" />
              <div class="percent"><input v-model="part.percent" :aria-label="'Rate (%) ' + (i+1)" type="number" inputmode="decimal" placeholder="0" min="0" max="100" step="0.01" required /><span>%</span></div>
              <button v-if="draft.components.length > 1" type="button" class="icon" :aria-label="'Remove rate ' + (i+1)" @click="draft.components.splice(i, 1)"><X :size="17" /></button>
            </div>
            <button v-if="draft.components.length < 10" type="button" class="link" @click="draft.components.push({name:'', percent:''})"><Plus :size="16" />Add rate</button>
          </fieldset>
          <fieldset>
            <legend>Pricing</legend>
            <div class="modes">
              <label v-for="(title, mode) in {inclusive:'Included in price', exclusive:'Added to price'}" :key="mode">
                <input v-model="draft.pricing" type="radio" name="pricing" :value="mode" />{{ title }}
              </label>
            </div>
          </fieldset>
          <fieldset>
            <legend>Calculate tax</legend>
            <div class="modes">
              <label v-for="(title, mode) in {after:'After discounts', before:'Before discounts'}" :key="mode">
                <input v-model="draft.discount_basis" type="radio" name="discount_basis" :value="mode" />{{ title }}
              </label>
            </div>
            <small>Applies to promotions and loyalty rewards.</small>
          </fieldset>
          <div v-if="rate > 10000 || rate < 0" role="alert">Combined tax must be between 0 and 100%.</div>
          <div v-else class="example" aria-live="polite">
            <strong><ReceiptText :size="16" />100 price · 20 discount</strong>
            <div class="row">Before tax<span>{{ example[0] }}</span></div>
            <div class="row">Tax ({{ rate / 100 }}%)<span>{{ example[1] }}</span></div>
            <div class="row total">Customer pays<span>{{ example[2] }}</span></div>
          </div>
          <div class="details">
            <label>Effective from<input v-model="draft.effective_from" type="date" required /></label>
            <label>Registration number<input v-model.trim="draft.registration_number" maxlength="64" placeholder="Optional" /></label>
          </div>
          <label class="tax-switch"><input v-model="draft.active" type="checkbox" role="switch" :disabled="draft.id === settings.default_group_id" />Active</label>
          <p v-if="draft.id === settings.default_group_id">Change the business default before pausing or deleting this group.</p>
        </div>
        <div v-if="error" role="alert">{{ error }} <button v-if="stale" type="button" class="link" @click="request()">Reload</button></div>
        <footer>
          <button v-if="!removing && draft.id && draft.id !== settings.default_group_id" type="button" class="icon danger" aria-label="Delete tax group" :disabled="busy" @click.prevent="removing = true; error = ''"><Trash2 :size="17" /></button>
          <button type="button" class="btn" :disabled="busy" @click="removing ? removing = false : dialog.close()">Cancel</button>
          <button class="btn" :class="removing ? 'delete' : 'btn-primary'" :disabled="busy || stale || (!removing && (rate > 10000 || rate < 0))">{{ busy ? 'Saving…' : removing ? 'Delete' : 'Save group' }}</button>
        </footer>
      </form>
    </dialog>
  </section>
</template>

<style scoped>
.tax-views { display: flex; border-bottom: 1px solid var(--border); gap: 18px; }
.tax-views button { font: inherit; color: var(--text-secondary); min-height: 44px; border: 0; border-bottom: 3px solid transparent; background: transparent; }
.tax-views button[aria-pressed=true] { color: var(--primary-ink); border-color: currentColor; font-weight: 700; }
.taxes { display: grid; gap: 14px; grid-template-columns: minmax(0,1fr); font-size: 14px; color: var(--text); overflow-wrap: anywhere; }
header, .row, footer, .default { display: flex; align-items: center; gap: 10px; justify-content: space-between; flex-wrap: wrap; }
h2, .link, .icon, strong, .badge, .default span, .hint, .success, .tax-switch { display: flex; align-items: center; gap: 7px; }
h2 { font-size: 18px; letter-spacing: -.4px; }
h3 { font-size: 16px; }
svg { flex-shrink: 0; }
h2 svg, .link, .empty svg { color: var(--primary-ink); }
p { color: var(--text-muted); font-size: 13px; line-height: 1.5; }
.hint { align-items: flex-start; }
.hint svg { margin-top: 2px; }
button { cursor: pointer; }
button:disabled { opacity: .6; cursor: default; }
button:focus-visible, input:focus-visible, select:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 2px; }
.link, .icon { background: transparent; border: 0; min-height: 42px; font: inherit; font-weight: 600; }
.link:hover { text-decoration: underline; }
.icon { color: var(--text-secondary); justify-content: center; width: 42px; border-radius: 9px; }
.icon:hover { background: var(--surface-hover); }
.empty, article { padding: 8px 18px 16px; border: 1px solid var(--border); border-radius: 12px; }
.empty { text-align: center; padding: 36px 16px; background: var(--bg-subtle); border-style: dashed; }
.empty h3 { margin: 10px 0 5px; }
article p { margin-top: 6px; }
.badge, .success { font-size: 12px; font-weight: 600; border-radius: 7px; padding: 5px 8px; color: var(--info-ink); background: var(--info-bg); }
.success { color: var(--positive-ink); background: var(--positive-bg); }
.paused { color: var(--warning-ink); background: var(--warning-bg); }
.default { border-top: 1px solid var(--border); padding-top: 14px; }
.default select { flex: 1 1 175px; max-width: 320px; }
dialog { margin: auto; padding: 0; width: min(510px, 94vw); border: 0; background: var(--card); color: var(--text); border-radius: 18px; box-shadow: var(--shadow-lg); max-height: 94dvh; }
dialog::backdrop { background: rgb(8 20 42 / .55); }
form { max-height: 94dvh; display: flex; flex-direction: column; }
form header, footer { padding: 10px 20px; flex-shrink: 0; }
form header { border-bottom: 1px solid var(--border); }
.body { padding: 18px 20px; overflow-y: auto; overscroll-behavior: contain; display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; }
fieldset { border: none; min-width: 0; }
label, legend { font-size: 13px; font-weight: 600; }
label { display: grid; gap: 6px; min-width: 0; }
.rates, .modes, .details { display: grid; gap: 8px; grid-template-columns: repeat(2,minmax(0,1fr)); }
.rates, .modes { margin-top: 7px; }
.rates { grid-template-columns: minmax(0,1fr) minmax(86px, 30%) auto; }
input:not([type=radio],[type=checkbox]), select { width: 100%; min-width: 0; border: 1px solid var(--border-strong); background: var(--surface); border-radius: 9px; height: 44px; padding: 0 10px; color: var(--text); font-family: inherit; font-size: 14px; font-weight: 400; }
.percent { position: relative; }
.percent input[type=number] { padding-inline-end: 28px; appearance: textfield; }
.percent input::-webkit-inner-spin-button { appearance: none; }
.percent span { position: absolute; right: 10px; top: 13px; color: var(--text-muted); }
.modes label, .tax-switch { display: flex; align-items: center; cursor: pointer; min-height: 42px; }
.modes label { padding: 8px; border-radius: 9px; border: 1px solid var(--border); }
.modes label:has(:checked) { color: var(--primary-ink); background: var(--primary-soft); border-color: var(--primary-ink); }
.modes input { accent-color: var(--primary-ink); width: 16px; height: 16px; flex-shrink: 0; }
.tax-switch input { appearance: none; width: 38px; height: 22px; padding: 0; border: 0; flex-shrink: 0; border-radius: 14px; background: var(--text-muted); cursor: pointer; }
.tax-switch input:checked { background: var(--positive-ink); }
.tax-switch input::after { content: ''; display: block; margin: 3px; background: var(--card); width: 16px; height: 16px; border-radius: 50%; }
.tax-switch input:checked::after { transform: translateX(16px); }
.tax-switch input:disabled { cursor: default; opacity: .6; }
.example { background: var(--bg-subtle); padding: 14px; font-size: 13px; display: grid; gap: 7px; font-variant-numeric: tabular-nums; border-radius: 10px; }
.total { border-top: 1px dashed var(--border-strong); padding-top: 8px; font-weight: 700; }
footer { border-top: 1px solid var(--border); justify-content: end; }
.danger { color: var(--danger-ink); margin-inline-end: auto; }
[role=alert], .delete { color: var(--danger-ink); background: var(--danger-bg); padding: 10px 16px; }
@media(max-width: 520px) {
  .rates { grid-template-columns: minmax(0,1fr) minmax(92px, 30%) auto; gap: 5px; }
  .details { grid-template-columns: minmax(0,1fr); }
  dialog { margin: auto 0 0; width: 100%; max-width: 100%; border-radius: 16px 16px 0 0; }
  .body, form header, footer { padding-inline: 15px; }
  footer { padding-bottom: max(10px,env(safe-area-inset-bottom)); gap: 6px; }
  input:not([type=radio],[type=checkbox]), select { font-size: 16px; }
  .default select { max-width: 100%; }
  .btn { min-height: 44px; }
}
</style>
