<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { CalendarCheck, Check, Gift, GraduationCap, ReceiptText, RotateCcw, Save, Sparkles } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import ProviderRewardActivity from '../components/ProviderRewardActivity.vue'
import { markDirty, clearDirty, confirmDiscardIfDirty } from '../lib/unsavedGuard.js'

const path = '/admin/provider-rewards'
const program = ref(null), rules = ref(null), example = ref(null)
const activity = ref(false)
const busy = ref(false), error = ref(''), saved = ref(false)
const spend = ref(100), points = ref(200)
const currency = computed(() => program.value?.currency)
const changed = computed(() => JSON.stringify(program.value?.rules) !== JSON.stringify(rules.value))
const fields = [
  { key: 'earn_points', name: 'Points earned', max: 10000 },
  { key: 'spend_units', name: 'For every', max: 10000, money: true },
  { key: 'redeem_points', name: 'Points needed', max: 1000000 },
  { key: 'discount_units', name: 'Discount', max: 10000, money: true },
  { key: 'max_percent', name: 'Max discount (%)', max: 100 },
  { key: 'expiry_months', name: 'Valid for (months)', min: 0, max: 60 },
]
const money = minor => currency.value + ' ' + (minor / program.value.factor).toLocaleString('en', {
  minimumFractionDigits: Math.log10(program.value.factor), maximumFractionDigits: Math.log10(program.value.factor),
})
watch(changed, dirty => dirty ? markDirty() : clearDirty())
watch([rules, spend, points], () => { example.value = null; saved.value = false }, { deep: true, flush: 'sync' })
onBeforeUnmount(clearDirty)

async function request(url, options) {
  const result = await apiFetch(url, options)
  if (!result.success) {
    error.value = result.status === 403 ? 'Your account cannot access these reward rules.'
      : Object.values(result.errors || {}).flat()[0] || result.message || 'Try again.'
    return null
  }
  return result.data
}
async function simulate() {
  example.value = await request(path + '/example', { method: 'POST', body: {
    currency: currency.value, rules: rules.value, subtotal_minor: spend.value * program.value.factor, points: points.value,
  } })
}
async function load(code) {
  if (changed.value && !await confirmDiscardIfDirty()) return
  busy.value = true
  error.value = ''
  try {
    const data = await request(path, { query: code ? { currency: code } : {} })
    if (!data) {
      if (changed.value) markDirty()
      return
    }
    program.value = data
    rules.value = { ...data.rules }
    points.value = data.rules.redeem_points * 2
    spend.value = Math.max(100, data.rules.discount_units * 2)
    if (data.access.configure) await simulate()
  } finally { busy.value = false }
}
async function submit(event) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    if (['save','publish','pause'].includes(event.submitter?.value)) {
      const data = await request(path, { method: 'PUT', body: {
        currency: currency.value, revision: program.value.revision, rules: rules.value,
        published: event.submitter.value === 'publish',
      } })
      if (!data) return
      program.value = data
      rules.value = { ...data.rules }
      saved.value = true
    }
    await simulate()
  } finally { busy.value = false }
}
onMounted(() => load())
</script>

<template>
  <div class="page rewards">
    <header>
      <div>
        <h1 class="page-title">Loyalty rewards</h1>
        <p v-if="program">{{ program.business }} · {{ currency }}</p>
      </div>
      <select v-if="program?.currencies.length > 1" aria-label="Reward currency" :value="currency" :disabled="busy"
        @change="e => { const code = e.target.value; e.target.value = currency; load(code) }">
        <option v-for="code in program.currencies" :key="code">{{ code }}</option>
      </select>
    </header>
    <div v-if="error" role="alert">{{ error }} <button type="button" @click="load(currency)">Reload</button></div>
    <p v-if="!program && busy" role="status">Loading rules…</p>
    <nav v-if="program" class="reward-nav" aria-label="Loyalty rewards">
      <button type="button" :aria-pressed="!activity" @click="activity=false"><Gift :size="17"/> Reward rules</button>
      <button v-if="program.access.points" type="button" :aria-pressed="activity" @click="activity=true"><ReceiptText :size="17"/> Activity</button>
    </nav>
    <ProviderRewardActivity v-if="program?.access.points && activity" :access="program.access" :key="currency" :currency="currency" :factor="program.factor"/>
    <form v-if="program" v-show="!activity" @submit.prevent="submit" :aria-busy="busy">
      <p class="notice"><Gift :size="19" /> {{ program.published ? 'Live at checkout. Updates apply to new sales.' : 'Rewards are off. Publish to start awarding points.' }} Points stay with your business.</p>
      <fieldset :disabled="busy || !program.access.configure">
        <section>
          <h2>Where customers earn and spend</h2>
          <div class="pair services">
            <label><CalendarCheck :size="18" /> Bookings<input v-model="rules.bookings" type="checkbox" /></label>
            <label><GraduationCap :size="18" /> Memberships<input v-model="rules.memberships" type="checkbox" /></label>
          </div>
          <h2>Earn points</h2>
          <div class="pair">
            <template v-for="field in fields" :key="field.key">
              <h2 v-if="field.key === 'redeem_points'">Redeem points</h2>
              <label>{{ field.name }} {{ field.money ? '(' + currency + ')' : '' }}
                <input v-model.number="rules[field.key]" required type="number" inputmode="numeric"
                  :min="field.min ?? 1" :max="field.max" step="1" />
              </label>
            </template>
          </div>
          <p>Set months to 0 for no expiry. Discounts apply in whole rewards.</p>
        </section>
        <aside v-if="program.access.configure">
          <h2><ReceiptText :size="19" /> Sample checkout</h2>
          <div class="pair">
            <label>Price ({{ currency }})<input v-model.number="spend" type="number" inputmode="numeric" min="1" max="1000000" required /></label>
            <label>Points held<input v-model.number="points" type="number" inputmode="numeric" min="0" max="1000000000" required /></label>
          </div>
          <button class="btn preview" type="submit" value="preview">Update example</button>
          <div aria-live="polite">
            <dl v-if="example">
              <div><dt>Price</dt><dd>{{ money(spend * program.factor) }}</dd></div>
              <div><dt>{{ example.points_used }} points used</dt><dd>{{ example.discount_minor ? '−' : '' }}{{ money(example.discount_minor) }}</dd></div>
              <div class="total"><dt>Customer pays</dt><dd>{{ money(example.fee_base_minor) }}</dd></div>
              <div class="earned"><dt><Sparkles :size="16" /> Points earned</dt><dd>+{{ example.points_earned }}</dd></div>
            </dl>
            <p v-if="example">Bookboll’s percentage fee would apply to {{ money(example.fee_base_minor) }}.</p>
            <p v-else>Update the example to see the new total.</p>
          </div>
        </aside>
      </fieldset>
      <footer v-if="program.access.configure || program.access.pause">
        <span role="status"><Check v-if="saved" :size="16" />{{ changed ? 'Unsaved changes' : program.published ? 'Live' : program.revision ? 'Draft saved' : 'Suggested rules' }}</span>
        <button v-if="changed" type="button" class="btn" :disabled="busy" @click="load(currency)"><RotateCcw :size="15" /> Reset</button>
        <button v-if="program.access.configure && !program.published" type="submit" value="save" class="btn" :disabled="busy || (!changed && !!program.revision)"><Save :size="16" /> Save draft</button>
        <button v-if="program.access.pause && program.published" type="submit" value="pause" class="btn" :disabled="busy || changed">Pause rewards</button>
        <button v-if="program.access.configure" type="submit" value="publish" class="btn btn-primary" :disabled="busy || (program.published && !changed)"><Gift :size="16" /> {{ program.published ? 'Update live rules' : 'Publish rewards' }}</button>
      </footer>
    </form>
  </div>
</template>

<style scoped>
.reward-nav { margin:16px 0; display:flex; border-bottom:1px solid var(--border); gap:12px; }
.reward-nav button { background:transparent; color:var(--muted); font:inherit; font-weight:600; border:0; border-bottom:3px solid transparent; cursor:pointer; min-height:46px; padding:0 8px; display:flex; gap:7px; align-items:center; }
.reward-nav button[aria-pressed=true] { border-color:var(--primary); color:var(--primary-ink); }
.rewards{max-width:1020px;margin-inline:auto;color:var(--text)}
.rewards header,.rewards footer,.rewards h2,.notice,.services label,.rewards dt,.rewards footer span,.rewards [role=alert]{display:flex;align-items:center;gap:9px}
.rewards header,.rewards [role=alert]{justify-content:space-between}
.rewards p{margin:6px 0 0;color:var(--muted);font-size:13px;line-height:1.55}
.rewards .notice,.rewards [role=alert]{padding:13px 16px;border-radius:10px;background:var(--bg);color:var(--primary-ink);margin:16px 0;border:1px solid var(--border)}
.rewards [role=alert]{color:var(--danger-ink)}
.rewards svg{flex-shrink:0}
.rewards fieldset{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);align-items:start;gap:20px;min-width:0;margin:0;padding:0;border:none}
.rewards section,.rewards aside{background:var(--surface);border:1px solid var(--border);padding:24px;border-radius:14px;min-width:0}
.rewards h2{font-size:16px;margin:0 0 14px;grid-column:1/-1}
.services+h2,.pair h2{padding-top:20px;border-top:1px solid var(--border);margin-top:20px}
.pair h2{margin:6px 0 0}
.pair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:12px}
.rewards label{font-size:13px;font-weight:600;min-width:0}
.rewards input,.rewards select,.services label{border:1px solid var(--border);border-radius:9px;background:var(--surface);color:var(--text);padding:10px;min-height:44px}
.rewards input[type=number]{width:100%;display:block;margin-top:6px;font-size:16px;box-sizing:border-box}
.services label{cursor:pointer;flex-wrap:wrap;box-sizing:border-box}
.services input{margin-inline-start:auto;accent-color:var(--primary);width:18px;height:18px;min-height:0}
.services label:has(:checked){color:var(--primary-ink);border-color:currentColor}
.rewards aside{border-top:4px solid var(--primary)}
.preview{width:100%;color:var(--primary-ink);border:1px solid var(--border);min-height:42px}
.rewards dl{border-top:1px dashed var(--border);padding-top:12px;margin:20px 0 8px}
.rewards dl div{display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;padding:9px 0;font-size:14px}
.rewards dd{margin:0;font-weight:600;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.rewards dl .total{border-top:1px solid var(--border);margin-top:8px;padding-top:16px;font-size:17px;font-weight:700}
.rewards .earned{color:var(--positive-ink);font-weight:600}
.rewards footer{margin-top:16px;flex-wrap:wrap;justify-content:end}
.rewards footer span{margin-inline-end:auto;font-size:13px;color:var(--muted)}
.rewards footer button{min-height:44px}
@media(max-width:850px){.rewards fieldset{grid-template-columns:1fr;gap:14px}.rewards section,.rewards aside{padding:16px}.pair{gap:10px}}
@media(max-width:480px){.services{grid-template-columns:1fr}.rewards footer span{width:100%}.rewards footer button{flex:auto}}
</style>
