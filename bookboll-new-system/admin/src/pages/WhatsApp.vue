<script setup>
/**
 * WhatsApp.vue — GUIDED Meta WhatsApp Business setup wizard.
 *
 * PER-PROVIDER, like the Email sender:
 *  - A provider connects THEIR OWN number + access token (stored on businesses.whatsapp_config)
 *    and markets their own customers from it. Booking notifications always ride Bookboll's
 *    number. Each sender can connect its Meta app for delivery receipts.
 *  - Bookboll (super admin) configures its OWN number here (platform settings, token included —
 *    the backend uses dashboard values first, the WHATSAPP_ACCESS_TOKEN env value as fallback)
 *    — used for marketplace notifications, Bookboll marketing and the booking bot.
 *
 * REAL infrastructure: the test send delivers an actual WhatsApp message via Meta's Cloud API.
 */
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useCurrentUser } from '../lib/currentUser.js'
import { CAP } from '../lib/permissions.js'
import { usePremium } from '../lib/premium.js'
import { pushToast } from '../lib/toast.js'
import { markDirty, clearDirty } from '../lib/unsavedGuard.js'
import {
  blankWhatsappConfig, readWhatsappSettings, saveWhatsappConfig, loadWaCampaignReadiness, invokeWhatsapp,
  webhookCallbackUrl, generateVerifyToken,
} from '../lib/whatsapp.js'
import MarketingBanner from '../components/MarketingBanner.vue'
import WaTemplateManager from '../components/WaTemplateManager.vue'
import WaDeliveryReport from '../components/WaDeliveryReport.vue'
import {
  Check, Info, Loader, Send, ShieldCheck, RefreshCw, HelpCircle, Save, Inbox, ChartNoAxesCombined,
  Settings2, AppWindow, Smartphone, KeyRound, Radio, CircleCheck, CirclePause, ArrowLeft, ChevronRight,
  Plus, ArrowRight, Copy, Eye, EyeOff,
} from 'lucide-vue-next'

const { currentOwnerUserId, currentUser, allUsers, can } = useCurrentUser()
const route = useRoute()
const router = useRouter()
const view = computed(() => ['campaigns', 'setup'].includes(route.query.view) ? route.query.view : 'sends')
const campaignSetup = computed(() => view.value === 'setup' && route.query.intent === 'campaign')
const canCreate = computed(() => can(CAP.MANAGE_CUSTOMERS))
const { isPremium } = usePremium()
const audienceRoute = { path: '/customers', query: { campaign: 'whatsapp' } }
const setupRoute = { path: '/whatsapp', query: { view: 'setup', intent: 'campaign' } }
const ownerId = computed(() => currentOwnerUserId.value || null)
const isPlatform = computed(() => !ownerId.value)          // Bookboll (super admin) vs a provider
const businessName = computed(() => {
  const o = allUsers.value.find(u => u.id === ownerId.value) || currentUser.value
  return o?.business_name || o?.brand_name || 'your business'
})

const cfg = ref(blankWhatsappConfig())
const loading = ref(true)
const settingsError = ref('')
const readiness = ref(null)
const missingLabels = {
  phone_number_id: 'Phone number ID', waba_id: 'WhatsApp Business Account ID',
  access_token: 'Permanent access token', enabled: 'Enable your sender by saving its details',
}
const missingSettings = computed(() => (readiness.value?.missing || [])
  .filter(key => missingLabels[key] && (key !== 'enabled' || readiness.value.missing.length === 1))
  .map(key => missingLabels[key]))
const starting = ref(false)
const senderKey = computed(() => String(currentUser.value?.id) + '/' + String(ownerId.value))
let setupVersion = 0
let statusVersion = 0
let entryVersion = 0
const saving = ref(false)
const templateVersion = ref(0)
const showToken = ref(false)
const showSecret = ref(false)

// Live function status (per this business)
const fnStatus = ref(null)
const checking = ref(false)

// Test send
const testTo = ref('')
const testTemplate = ref('hello_world')
const testLang = ref('en_US')
const testing = ref(false)

const connectedOk = computed(() => !!(fnStatus.value?.ok && fnStatus.value.hasToken && fnStatus.value.configured && fnStatus.value.phone))

// ── The wizard ────────────────────────────────────────────────────────────────
const filled = (v) => !!String(v || '').trim()
const CALLBACK_URL = webhookCallbackUrl()

const stepLabels = { app: 'App', product: 'Number', token: 'Token', webhook: 'Updates', test: 'Review' }
const stepIcons = { app: AppWindow, product: Smartphone, token: KeyRound, webhook: Radio, test: ShieldCheck }
const deliveryOff = computed(() => readiness.value?.delivery_enabled === false)
const edited = ref(false)
const steps = computed(() => {
  const c = cfg.value
  const tokenOk = filled(c.access_token) || (isPlatform.value && fnStatus.value?.tokenSource === 'secret')
  const list = [
    {
      key: 'app',
      title: 'Meta app',
      // Provider: the App ID field is optional, so a filled phone number ID proves the app exists.
      done: isPlatform.value ? (filled(c.app_id) && filled(c.app_secret)) : (filled(c.app_id) || filled(c.phone_number_id)),
    },
    // WABA ID is REQUIRED here: without it Meta won't let us list/create/send templates,
    // so marketing simply can't work. (status can go green on phone+token alone — that only
    // proves you can send — but this step must reflect marketing-readiness.)
    { key: 'product', title: 'WhatsApp number', done: filled(c.phone_number_id) && filled(c.waba_id) },
    { key: 'token', title: 'Access token', done: tokenOk },
  ]
  list.push({ key: 'webhook', title: 'Delivery updates', done: filled(c.verify_token) && filled(c.app_secret) })
  list.push({ key: 'test', title: deliveryOff.value ? 'Review & save' : 'Save & test', done: !edited.value && (deliveryOff.value ? readiness.value?.ready : connectedOk.value) })
  return list
})
const stepMap = computed(() => {
  const m = {}
  steps.value.forEach((s, i) => { m[s.key] = { ...s, num: i + 1 } })
  return m
})
const reviewFields = computed(() => [
  { label: 'Phone number ID', step: 'product', ok: filled(cfg.value.phone_number_id) },
  { label: 'Business account ID', step: 'product', ok: filled(cfg.value.waba_id) },
  { label: 'Access token', step: 'token', ok: stepMap.value.token.done },
  { label: 'App secret', step: 'app', ok: filled(cfg.value.app_secret) },
  { label: 'Verify token', step: 'webhook', ok: filled(cfg.value.verify_token) },
])
const doneCount = computed(() => steps.value.filter(s => s.done).length)
const openStep = ref('app')
const stepTitle = ref(null)

async function selectStep(key) {
  if (!stepMap.value[key]) return
  openStep.value = key
  showToken.value = showSecret.value = false
  await nextTick()
  stepTitle.value?.focus({ preventScroll: true })
  stepTitle.value?.scrollIntoView({ block: 'nearest' })
}
function autoOpen() {
  if (campaignSetup.value) {
    const missing = readiness.value?.missing || []
    if (missing.includes('phone_number_id') || missing.includes('waba_id')) { openStep.value = 'product'; return }
    if (missing.includes('access_token')) { openStep.value = 'token'; return }
    if (missing.includes('enabled')) { openStep.value = 'test'; return }
  }
  const first = steps.value.find(s => !s.done)
  openStep.value = first ? first.key : 'test'
}

function genVerify() { cfg.value.verify_token = generateVerifyToken() }

// ── Status / data loading (unchanged logic) ───────────────────────────────────
async function refreshStatus() {
  const version = ++statusVersion
  checking.value = true
  const status = await invokeWhatsapp({ action: 'status', ownerId: ownerId.value })
  if (version !== statusVersion) return
  fnStatus.value = status
  checking.value = false
}

async function load() {
  const version = ++setupVersion
  loading.value = true
  settingsError.value = ''
  const settings = await readWhatsappSettings()
  if (version !== setupVersion) return
  if (settings.error) { settingsError.value = settings.error; loading.value = false; return }
  readiness.value = settings.readiness
  cfg.value = settings.config
  testTo.value = (allUsers.value.find(u => u.id === ownerId.value) || currentUser.value)?.phone?.replace(/\D/g, '') || ''
  loading.value = false
  clearDirty()
  autoOpen()
  if (readiness.value?.delivery_enabled !== false) refreshStatus()
}
watch([senderKey, () => view.value === 'setup', campaignSetup], () => {
  ++setupVersion
  ++statusVersion
  ++entryVersion
  loading.value = true
  checking.value = false
  starting.value = false
  saving.value = false
  edited.value = false
  showToken.value = false
  showSecret.value = false
  templateVersion.value = 0
  settingsError.value = ''
  fnStatus.value = null
  readiness.value = null
  cfg.value = blankWhatsappConfig()
  if (view.value === 'setup') load()
}, { immediate: true })
onBeforeUnmount(() => { ++setupVersion; ++entryVersion; ++statusVersion })

async function newCampaign() {
  if (!canCreate.value || starting.value || saving.value) return
  const version = ++entryVersion
  const path = route.fullPath
  starting.value = true
  const state = await loadWaCampaignReadiness()
  if (version !== entryVersion) return
  starting.value = false
  if (path !== router.currentRoute.value.fullPath) return
  if (state.error) { readiness.value = { ...readiness.value, error: state.error }; return }
  readiness.value = state
  if (state.ready) await router.push(audienceRoute)
  else if (!campaignSetup.value) await router.push(setupRoute)
  else autoOpen()
}
watch(cfg, () => { if (!loading.value) { edited.value = true; markDirty() } }, { deep: true, flush: 'sync' })

async function save() {
  if (saving.value || loading.value || settingsError.value) return
  const version = setupVersion
  saving.value = true
  // Provider: mark connected when the required fields are present.
  if (ownerId.value) cfg.value.enabled = !!(String(cfg.value.phone_number_id || '').trim() && String(cfg.value.access_token || '').trim())
  const { error, config, readiness: state } = await saveWhatsappConfig(null, cfg.value)
  if (version !== setupVersion) return
  if (error) { saving.value = false; pushToast(error.message || 'Could not save.', 'error'); return }
  if (config) cfg.value = { ...blankWhatsappConfig(), ...config }
  clearDirty()
  edited.value = false
  pushToast('WhatsApp settings saved.', 'success')
  readiness.value = state
  ++templateVersion.value
  saving.value = false
  if (campaignSetup.value) autoOpen()
  if (readiness.value?.delivery_enabled !== false) refreshStatus()
}

async function sendTest() {
  if (testing.value || deliveryOff.value) return
  const to = testTo.value.replace(/\D/g, '')
  if (!to) { pushToast('Enter the destination number (digits with country code).', 'error'); return }
  testing.value = true
  const res = await invokeWhatsapp({ action: 'send_template', ownerId: ownerId.value, to, template: { name: testTemplate.value.trim() || 'hello_world', language: testLang.value.trim() || 'en_US' } })
  testing.value = false
  if (!res.ok) { pushToast(res.error || 'Send failed.', 'error'); return }
  pushToast(`Test message sent to ${to} — check WhatsApp.`, 'success')
}

const copied = ref('')
async function copyCmd(text, key) {
  try { await navigator.clipboard.writeText(text) } catch { pushToast('Could not copy. Select the text and copy it manually.', 'error'); return }
  copied.value = key
  setTimeout(() => { if (copied.value === key) copied.value = '' }, 1200)
}

</script>

<template>
  <div class="page whatsapp">
    <MarketingBanner kind="whatsapp" title="WhatsApp">
      <template #summary>{{ isPlatform ? 'Manage Bookboll campaigns and track delivery.' : 'Message customers who opted in to hear from ' + businessName + '.' }}</template>
      <template v-if="canCreate && !campaignSetup" #actions>
        <button type="button" class="btn btn-primary" :disabled="starting || saving" @click="newCampaign">
          <Loader v-if="starting" :size="16" class="wa-spin" /><Plus v-else :size="17" /> {{ starting ? 'Checking sender…' : 'New campaign' }}
        </button>
      </template>
    </MarketingBanner>
    <p v-if="readiness?.error" class="wa-feedback" role="alert">{{ readiness.error }}
      <button type="button" class="btn btn-secondary btn-sm" :disabled="starting" @click="newCampaign">Try again</button>
    </p>

    <nav class="wa-views" aria-label="WhatsApp sections">
      <RouterLink to="/whatsapp" :aria-current="view === 'sends' ? 'page' : 'false'"><Inbox :size="17" />Recent sends</RouterLink>
      <RouterLink to="/whatsapp?view=campaigns" :aria-current="view === 'campaigns' ? 'page' : 'false'"><ChartNoAxesCombined :size="17" />Campaign analytics</RouterLink>
      <RouterLink to="/whatsapp?view=setup" :aria-current="view === 'setup' ? 'page' : 'false'"><Settings2 :size="17" />Connection &amp; templates</RouterLink>
    </nav>
    <WaDeliveryReport v-if="view !== 'setup'" :key="String(currentUser?.id) + ':' + String(ownerId)" :view="view" />
    <p v-else-if="loading" class="wa-feedback" role="status">Loading sender settings…</p>
    <p v-else-if="settingsError" class="wa-feedback" role="alert">{{ settingsError }}
      <button type="button" class="btn btn-secondary btn-sm" @click="load">Reload settings</button>
    </p>
    <template v-else>
    <section v-if="campaignSetup && canCreate && readiness && !readiness.error" class="wa-next" aria-labelledby="wa-next-title">
      <div>
        <h2 id="wa-next-title">{{ readiness.ready ? 'Continue your campaign' : 'Set up your sender to start a campaign' }}</h2>
        <p v-if="readiness.ready">Your sender details are saved. Choose who will receive your message.</p>
        <template v-else>
          <p>Save the following details, then continue to your audience.</p>
          <ul><li v-for="label in missingSettings" :key="label">{{ label }}</li></ul>
        </template>
      </div>
      <button v-if="readiness.ready" type="button" class="btn btn-primary" :disabled="starting || saving" @click="newCampaign">
        Continue to audience <ArrowRight :size="16" />
      </button>
    </section>

    <section class="wa-setup" aria-label="Sender setup">
      <div class="wa-rail">
        <div class="wa-steps-heading">
          <h2>Sender setup</h2>
          <span>{{ doneCount }} of {{ steps.length }} done</span>
        </div>
        <nav class="wa-steps" aria-label="Sender setup steps">
          <button v-for="step in steps" :key="step.key" type="button"
            :class="{ done: step.done }" :aria-current="openStep === step.key ? 'step' : undefined"
            :aria-label="step.title + (step.done ? ', complete' : '')"
            aria-controls="wa-editor" @click="selectStep(step.key)">
            <span class="step-icon"><component :is="stepIcons[step.key]" :size="18" /></span>
            <span class="step-name">{{ step.title }}</span><span class="step-short">{{ stepLabels[step.key] }}</span>
            <Check v-if="step.done" class="step-done" :size="16" :stroke-width="2.7" />
            <ChevronRight v-else :size="16" class="step-next" />
          </button>
        </nav>
      </div>
      <div id="wa-editor" class="wa-editor">
        <div class="wa-status" :class="{ connected: !deliveryOff && connectedOk }" role="status">
          <CirclePause v-if="deliveryOff" :size="20" />
          <Loader v-else-if="checking" :size="18" class="wa-spin" />
          <CircleCheck v-else-if="connectedOk" :size="20" />
          <Info v-else :size="19" />
          <div>
            <template v-if="deliveryOff"><b>Delivery disabled</b> You can save settings here. Sending and template review are off in this workspace.</template>
            <template v-else-if="checking">Checking the connection…</template>
            <template v-else-if="fnStatus && fnStatus.ok === false"><b>WhatsApp service unavailable</b> {{ fnStatus.error || 'Try again in a moment.' }}</template>
            <template v-else-if="connectedOk"><b>Connected to {{ fnStatus.phone.name }}</b> {{ fnStatus.phone.number }} <span v-if="fnStatus.phone.quality"> · {{ String(fnStatus.phone.quality).toLowerCase() }} quality</span></template>
            <template v-else-if="fnStatus && !fnStatus.hasToken"><b>Token missing</b> Add a permanent access token, then save.</template>
            <template v-else-if="fnStatus && !fnStatus.configured"><b>Number missing</b> Add your phone number ID, then save.</template>
            <template v-else-if="fnStatus?.phoneError"><b>Check your token and number</b> {{ fnStatus.phoneError }}</template>
            <template v-else>Complete the sender setup to connect your number.</template>
          </div>
          <button v-if="!deliveryOff" class="btn btn-secondary btn-sm" :disabled="checking" @click="refreshStatus"><RefreshCw :size="14" /> Recheck</button>
        </div>
        <div v-if="connectedOk && !filled(cfg.waba_id)" class="wa-note warn">
          <Info :size="16" /> Add your WhatsApp Business Account ID under WhatsApp number to use marketing templates.
        </div>
        <div v-if="!isPlatform" class="wa-note">
          <Info :size="15" /> Your number is used for campaigns. Bookboll sends booking notifications separately.
        </div>
        <h2 ref="stepTitle" tabindex="-1">{{ stepMap[openStep].title }}</h2>
        <div v-show="openStep === 'app'" class="wa-step-body">
          <p class="wa-lead">Enter the app details from Meta for Developers.</p>
          <details class="wa-help">
            <summary><HelpCircle :size="14" /> Where do I find this?</summary>
            <ol>
              <li>Open <b>developers.facebook.com/apps</b> and log in with the Facebook account that manages your business.</li>
              <li>Click <b>Create app</b> → choose the <b>Business</b> app type → <b>Next</b>.</li>
              <li>Give it a name (e.g. “Bookboll”) and click <b>Create app</b>.</li>
              <li>In the left menu open <b>App settings → Basic</b>.</li>
              <li>Copy the <b>App ID</b> shown at the top → paste it below.</li>
              <li>For delivery reports, copy the <b>App secret</b> from the same page.</li>
            </ol>
          </details>
          <div class="wa-grid">
            <label class="wa-field">
              <span>App ID <i v-if="!isPlatform" class="wa-opt">optional</i> <Check v-if="filled(cfg.app_id)" :size="13" class="wa-okck" /></span>
              <input class="wa-input" v-model.trim="cfg.app_id" placeholder="e.g. 1089216549371284" spellcheck="false" inputmode="numeric" />
              <em>{{ isPlatform ? 'App settings → Basic → “App ID”.' : 'For your reference only.' }}</em>
            </label>
            <label class="wa-field">
              <span>App secret <Check v-if="filled(cfg.app_secret)" :size="13" class="wa-okck" /></span>
              <div class="wa-pass">
                <input class="wa-input" :type="showSecret ? 'text' : 'password'" v-model.trim="cfg.app_secret" placeholder="Click “Show” in Meta, then paste" spellcheck="false" autocomplete="off" />
                <button type="button" class="wa-eye" :aria-label="showSecret ? 'Hide app secret' : 'Show app secret'" @click="showSecret = !showSecret"><component :is="showSecret ? EyeOff : Eye" :size="15" /></button>
              </div>
              <em><ShieldCheck :size="11" style="vertical-align:-1px" /> Verifies delivery updates from Meta.</em>
            </label>
          </div>
        </div>
        <div v-show="openStep === 'product'" class="wa-step-body">
          <p class="wa-lead">Find both IDs in your Meta app under WhatsApp → API Setup.</p>
          <details class="wa-help">
            <summary><HelpCircle :size="14" /> Where do I find this?</summary>
            <ol>
              <li>In your app's dashboard scroll to <b>Add product</b> (or “Add products to your app”), find <b>WhatsApp</b> and click <b>Set up</b>. Meta automatically creates a WhatsApp Business Account for you.</li>
              <li>In the left menu open <b>WhatsApp → API Setup</b> — you'll see a sender (“From”) number.</li>
              <li>Copy <b>Phone number ID</b> (shown right under the number) → paste it below.</li>
              <li>Copy <b>WhatsApp Business account ID</b> (same screen) → paste it below.</li>
              <li>Type the phone number itself into “Your WhatsApp number” below.</li>
              <li v-if="isPlatform"><i>Optional:</i> your <b>Business Manager ID</b> is at <b>business.facebook.com → Business settings → Business info</b>.</li>
            </ol>
          </details>
          <div class="wa-grid">
            <label class="wa-field">
              <span>Phone number ID <Check v-if="filled(cfg.phone_number_id)" :size="13" class="wa-okck" /></span>
              <input class="wa-input" v-model.trim="cfg.phone_number_id" placeholder="e.g. 1194070043783253" spellcheck="false" inputmode="numeric" />
              <em>Use the ID shown below your sender number.</em>
            </label>
            <label class="wa-field">
              <span>WhatsApp Business account ID <Check v-if="filled(cfg.waba_id)" :size="13" class="wa-okck" /></span>
              <input class="wa-input" :class="{ 'wa-input-need': !filled(cfg.waba_id) }" v-model.trim="cfg.waba_id" placeholder="WhatsApp Business Account ID" spellcheck="false" inputmode="numeric" />
              <em>Required to load and send campaign templates.</em>
            </label>
            <label class="wa-field">
              <span>Your WhatsApp number <i class="wa-opt">optional</i> <Check v-if="filled(cfg.display_number)" :size="13" class="wa-okck" /></span>
              <input class="wa-input" v-model.trim="cfg.display_number" placeholder="e.g. +974 5031 8233" spellcheck="false" />
              <em>For display only.</em>
            </label>
            <label v-if="isPlatform" class="wa-field">
              <span>Business Manager ID <i class="wa-opt">optional</i> <Check v-if="filled(cfg.business_id)" :size="13" class="wa-okck" /></span>
              <input class="wa-input" v-model.trim="cfg.business_id" placeholder="business.facebook.com → Business info" spellcheck="false" inputmode="numeric" />
              <em>business.facebook.com → Business settings → Business info.</em>
            </label>
          </div>
        </div>
        <div v-show="openStep === 'token'" class="wa-step-body">
          <p class="wa-lead">Use a permanent system user token for campaigns. Temporary tokens expire after 24 hours.</p>
          <details class="wa-help">
            <summary><HelpCircle :size="14" /> Where do I find this?</summary>
            <ol>
              <li>Go to <b>business.facebook.com → Business settings</b> (gear icon).</li>
              <li>Open <b>Users → System users</b> and click <b>Add</b>. Name it anything (e.g. “bookboll-sender”), set the role to <b>Admin</b>, and create it.</li>
              <li>Click <b>Add assets → Apps</b>, select the app from step 1, turn on <b>Full control</b> → <b>Save changes</b>.</li>
              <li>Click <b>Generate token</b>, select the same app, and set <b>Token expiration: Never</b> (no expiry).</li>
              <li>Tick <b>both</b> permissions: <code>whatsapp_business_messaging</code> and <code>whatsapp_business_management</code>.</li>
              <li>Click <b>Generate token</b> and copy it right away — Meta shows it only once. Paste it below.</li>
            </ol>
          </details>
          <div class="wa-grid">
            <label class="wa-field wa-col-2">
              <span>Access token <Check v-if="filled(cfg.access_token)" :size="13" class="wa-okck" /></span>
              <div class="wa-pass">
                <input class="wa-input" :type="showToken ? 'text' : 'password'" v-model.trim="cfg.access_token" placeholder="EAAa… (permanent System-User token)" spellcheck="false" autocomplete="off" />
                <button type="button" class="wa-eye" :aria-label="showToken ? 'Hide access token' : 'Show access token'" @click="showToken = !showToken"><component :is="showToken ? EyeOff : Eye" :size="15" /></button>
              </div>
              <em v-if="isPlatform"><ShieldCheck :size="11" style="vertical-align:-1px" /> Your access token is stored securely and used to send messages.</em>
              <em v-else><ShieldCheck :size="11" style="vertical-align:-1px" /> Stored securely and only used to send your messages.</em>
            </label>
          </div>
          <div v-if="isPlatform && !filled(cfg.access_token) && fnStatus?.tokenSource === 'secret'" class="wa-note ok">
            <Check :size="13" />
            <span>A token is configured on the server. Leave this empty to keep using it.</span>
          </div>
        </div>
        <div v-show="openStep === 'webhook'" class="wa-step-body">
          <p class="wa-lead">Connect Meta to track delivery, reads and failures.</p>
          <details class="wa-help">
            <summary><HelpCircle :size="14" /> Where do I paste these?</summary>
            <ol>
              <li>Click <b>Generate</b> below (if empty), then <b>Save</b> this page first.</li>
              <li>In your Meta app open <b>WhatsApp → Configuration</b>.</li>
              <li>Next to <b>Webhook</b> click <b>Edit</b>, paste the <b>Callback URL</b> and <b>Verify token</b> exactly as shown here, then click <b>Verify and save</b>.</li>
              <li>Under <b>Webhook fields</b> click <b>Manage</b> and subscribe to <b>messages</b> and <b>message_template_status_update</b>.</li>
            </ol>
          </details>
          <div class="wa-grid">
            <div class="wa-field wa-col-2">
              <span>Callback URL <Check v-if="!!CALLBACK_URL" :size="13" class="wa-okck" /></span>
              <div class="wa-copy-row">
                <input class="wa-input wa-ro" :value="CALLBACK_URL" readonly aria-label="Callback URL" spellcheck="false" @focus="$event.target.select()" />
                <button type="button" class="btn btn-secondary" @click="copyCmd(CALLBACK_URL, 'cb')"><Check v-if="copied === 'cb'" :size="14" /><Copy v-else :size="14" /> Copy</button>
              </div>
              <em>Paste into Meta exactly as shown.</em>
            </div>
            <div class="wa-field wa-col-2">
              <span>Verify token <Check v-if="filled(cfg.verify_token)" :size="13" class="wa-okck" /></span>
              <div class="wa-copy-row">
                <input class="wa-input" v-model.trim="cfg.verify_token" type="password" autocomplete="off" aria-label="Verify token" placeholder="Generate or paste a token" spellcheck="false" />
                <button v-if="!filled(cfg.verify_token)" type="button" class="btn btn-secondary" @click="genVerify">Generate</button>
                <button v-else type="button" class="btn btn-secondary" @click="copyCmd(cfg.verify_token, 'vt')"><Check v-if="copied === 'vt'" :size="14" /><Copy v-else :size="14" /> Copy</button>
              </div>
              <em>Copy this token into your Meta webhook settings.</em>
            </div>
          </div>
          <div class="wa-note warn">
            <Info :size="13" />
            <span>Save your app secret and verify token here before you select “Verify and save” in Meta.</span>
          </div>
        </div>
        <div v-show="openStep === 'test'" class="wa-step-body">
          <p class="wa-lead">Check your details before saving. Select a field to make changes.</p>
          <div class="wa-review">
            <button v-for="item in reviewFields" :key="item.label" type="button" @click="selectStep(item.step)">
              <span>{{ item.label }}</span>
              <span :class="{ supplied: item.ok }"><Check v-if="item.ok" :size="14" />{{ item.ok ? 'Added' : 'Missing' }}</span>
              <ChevronRight :size="15" />
            </button>
          </div>
        </div>
        <footer class="wa-actions">
          <button v-if="stepMap[openStep].num > 1" type="button" class="btn btn-secondary wa-back" @click="selectStep(steps[stepMap[openStep].num - 2].key)">
            <ArrowLeft :size="15" /> Back
          </button>
          <button type="button" class="btn" :class="openStep === 'test' ? 'btn-primary' : 'btn-secondary'" :disabled="saving" @click="save">
            <Loader v-if="saving" :size="16" class="wa-spin" /><Save v-else :size="16" /> {{ saving ? 'Saving…' : 'Save settings' }}
          </button>
          <button v-if="openStep !== 'test'" type="button" class="btn btn-primary" @click="selectStep(steps[stepMap[openStep].num].key)">
            Next <ArrowRight :size="15" />
          </button>
        </footer>
        <section v-if="openStep === 'test' && !deliveryOff" class="wa-test">
          <h3><Send :size="17" /> Send a test message</h3>
          <p class="wa-lead">This sends a real WhatsApp message. In Meta test mode, use a number on your test recipient list.</p>
          <div class="wa-grid">
            <label class="wa-field wa-col-2"><span>Recipient with country code</span>
              <input class="wa-input" v-model.trim="testTo" placeholder="97450318233" inputmode="tel" spellcheck="false" />
            </label>
            <label class="wa-field"><span>Template name</span><input class="wa-input" v-model.trim="testTemplate" placeholder="hello_world" spellcheck="false" /></label>
            <label class="wa-field"><span>Template language</span><input class="wa-input" v-model.trim="testLang" placeholder="en_US" spellcheck="false" /></label>
          </div>
          <button type="button" class="btn btn-secondary" :disabled="testing || saving || edited" @click="sendTest">
            <Loader v-if="testing" :size="14" class="wa-spin" /><Send v-else :size="14" /> {{ testing ? 'Sending…' : 'Send test' }}
          </button>
          <span v-if="edited" class="wa-note">Save your changes first.</span>
        </section>
      </div>
    </section>

    <WaTemplateManager v-if="readiness?.ready && readiness.delivery_enabled" :key="senderKey + ':' + templateVersion"
      :owner-id="ownerId" :can-manage-campaigns="canCreate && isPremium" :check-queue-on-open="!campaignSetup && templateVersion === 0" />
    </template>
  </div>
</template>

<style scoped>
.whatsapp { --green:#00755e; --tint:#e0f6ed; --edge:#a5dfc9; }
html.adm-dark .whatsapp { --green:#6fe4bd; --tint:#123d39; --edge:#246553; }
.whatsapp :is(button,a,summary):focus-visible { outline:3px solid var(--primary); outline-offset:2px; }
.wa-spin { animation:waspin 1s linear infinite; }
@keyframes waspin { to { transform:rotate(360deg); } }
@media(prefers-reduced-motion:reduce) { .wa-spin { animation:none; } }
.wa-feedback,.wa-next { display:flex; gap:12px; align-items:center; flex-wrap:wrap; padding:18px; margin-bottom:16px; border:1px solid var(--border); background:var(--surface); border-radius:15px; font-size:14px; }
.wa-next { justify-content:space-between; }
.wa-next h2 { font-size:18px; }
.wa-next p,.wa-next ul { margin:5px 0 0; font-size:13px; }
.wa-next ul { padding-inline-start:18px; }
.wa-views { display:flex; align-items:stretch; gap:12px; border-bottom:1px solid var(--border); margin-bottom:20px; }
.wa-views a { display:flex; align-items:center; gap:8px; color:var(--text-muted); text-decoration:none; font-size:14px; font-weight:600; padding:12px 14px 14px; border-radius:10px 10px 0 0; border-bottom:3px solid transparent; margin-bottom:-1px; }
.wa-views a:hover { background:var(--surface); color:var(--text); }
.wa-views a[aria-current="page"] { color:var(--green); border-color:var(--green); }
.wa-setup {
  display:grid; grid-template-columns:clamp(260px,25%,315px) minmax(0,1fr); margin-bottom:20px;
  border:1px solid var(--border); background:var(--surface); border-radius:18px; overflow-wrap:anywhere;
}
.wa-rail { border-inline-end:1px solid var(--border); padding:25px 16px; }
.wa-steps-heading { display:flex; align-items:baseline; justify-content:space-between; flex-wrap:wrap; gap:6px; margin:0 8px 18px; }
.wa-steps-heading h2 { margin:0; font-size:17px; letter-spacing:-.025em; }
.wa-steps-heading span { font-size:12px; color:var(--text-muted); }
.wa-steps { display:grid; gap:6px; }
.wa-steps button {
  display:flex; align-items:center; gap:11px; padding:11px; cursor:pointer; text-align:start; font:inherit;
  font-weight:600; color:var(--text); font-size:14px; background:transparent; border:1px solid transparent; border-radius:12px;
}
.wa-steps button:hover { background:var(--bg); }
.wa-steps button[aria-current] { background:var(--tint); color:var(--green); border-color:var(--edge); }
.step-icon { flex:none; display:grid; place-items:center; width:34px; height:34px; background:var(--bg); color:var(--text-muted); border-radius:10px; }
.done .step-icon { color:var(--green); background:var(--tint); }
[aria-current] .step-icon { color:#fff; background:#008368; }
.step-name { flex:1; }
.step-short { display:none; }
.step-done,.wa-okck,.wa-review .supplied { color:var(--green); }
.step-next { color:var(--text-muted); }
.wa-editor { min-width:0; padding:24px 28px; }
.wa-editor h2 { font-size:22px; letter-spacing:-.03em; margin:22px 0 5px; line-height:1.25; outline:none; scroll-margin-top:95px; }
.wa-status,.wa-note,.wa-lead,.wa-field em { color:var(--text-muted); line-height:1.5; font-size:13px; }
.wa-status,.wa-note { display:flex; gap:10px; align-items:flex-start; }
.wa-status { padding:13px 15px; background:var(--bg); border-radius:12px; align-items:center; }
.wa-status > div { flex:1; }
.wa-status b { font-size:14px; color:var(--text); display:block; }
.wa-status.connected { background:var(--tint); }
.wa-status.connected b,.wa-status.connected svg { color:var(--green); }
.wa-status > svg,.wa-note > svg { flex:none; }
.wa-note { margin-top:12px; align-items:baseline; }
.wa-note.warn { color:var(--warning-ink); background:var(--warning-bg); border-radius:10px; padding:10px 12px; }
.wa-lead { margin:0 0 16px; font-size:14px; }
.wa-help { margin-bottom:17px; font-size:13px; }
.wa-help summary { display:flex; align-items:center; gap:6px; width:fit-content; cursor:pointer; font-weight:600; color:var(--green); list-style:none; }
.wa-help summary::-webkit-details-marker { display:none; }
.wa-help ol { padding:12px 14px; padding-inline-start:30px; border-radius:10px; background:var(--bg); margin:9px 0 0; line-height:1.55; }
.wa-help li + li { margin-top:6px; }
.wa-help code { white-space:normal; }
.wa-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px 14px; align-items:start; }
.wa-col-2 { grid-column:1/-1; }
.wa-field { display:flex; flex-direction:column; gap:7px; min-width:0; }
.wa-field > span { display:flex; align-items:center; flex-wrap:wrap; gap:5px; font-size:13px; font-weight:650; }
.wa-opt,.wa-field em { font-size:12px; color:var(--text-muted); font-style:normal; font-weight:400; }
.wa-input { min-width:0; width:100%; border:1px solid var(--border); border-radius:9px; padding:10px 12px; min-height:43px; font:inherit; font-size:14px; background:var(--surface); color:var(--text); }
.wa-input:focus { outline:2px solid var(--green); outline-offset:1px; }
.wa-input.wa-ro { background:var(--bg); }
.wa-pass { position:relative; }
.wa-pass .wa-input { padding-inline-end:45px; }
.wa-eye { position:absolute; inset-inline-end:3px; top:1px; display:grid; place-items:center; width:40px; height:40px; border:none; background:none; cursor:pointer; color:var(--text-muted); }
.wa-copy-row { display:flex; gap:8px; }
.wa-copy-row .wa-input { flex:1; }
.wa-review { border:1px solid var(--border); border-radius:12px; }
.wa-review button {
  display:flex; align-items:center; gap:10px; width:100%; background:transparent; text-align:start; cursor:pointer;
  font:inherit; color:var(--text); font-size:14px; padding:13px 15px; border:none;
}
.wa-review button:first-child { border-radius:11px 11px 0 0; }
.wa-review button:last-child { border-radius:0 0 11px 11px; }
.wa-review button + button { border-top:1px solid var(--border); }
.wa-review button:hover { background:var(--bg); }
.wa-review button span + span { display:flex; align-items:center; gap:5px; font-size:13px; font-weight:600; margin-inline-start:auto; }
.wa-review button > svg { flex:none; color:var(--text-muted); }
.wa-actions { display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:flex-end; margin-top:24px; padding-top:18px; border-top:1px solid var(--border); }
.wa-actions .btn-primary { color:white; background:#00775e; border-color:transparent; }
.wa-actions .btn-primary:hover { background:#005945; }
.wa-back { margin-inline-end:auto; }
.wa-test { margin-top:24px; padding-top:18px; border-top:1px solid var(--border); }
.wa-test h3 { display:flex; gap:8px; align-items:center; font-size:16px; margin:0 0 8px; }
.wa-test .btn { margin-top:14px; }
.whatsapp:dir(rtl) :is(.step-next,.wa-actions svg.lucide-arrow-left,.wa-actions svg.lucide-arrow-right,.wa-review button > svg) { transform:scaleX(-1); }

@media(max-width:1100px) {
  .wa-editor { padding:20px; }
  .wa-grid { grid-template-columns:minmax(0,1fr); }
}
@media(max-width:900px) {
  .wa-setup { grid-template-columns:minmax(0,1fr); }
  .wa-rail { border-inline-end:none; border-bottom:1px solid var(--border); padding:17px; }
  .wa-steps-heading { margin:0 0 12px; }
  .wa-steps { grid-template-columns:repeat(5,minmax(0,1fr)); }
  .wa-steps button { position:relative; flex-direction:column; gap:5px; font-size:12px; text-align:center; padding:8px 2px; }
  .step-next { display:none; }
  .step-done { position:absolute; top:2px; inset-inline-end:3px; width:15px; height:15px; padding:2px; border-radius:50%; background:var(--surface); }
  .wa-views { gap:3px; }
  .wa-views a { padding-inline:8px; font-size:13px; }
}
@media(max-width:650px) {
  .wa-views { display:grid; grid-template-columns:1fr 1.15fr 1.3fr; margin-bottom:14px; }
  .wa-views a { flex-direction:column; padding:9px 2px; gap:5px; text-align:center; line-height:1.3; font-size:12px; text-wrap:balance; }
  .wa-views a[aria-current="page"] { background:var(--tint); }
  .wa-setup { border-radius:15px; }
  .wa-rail,.wa-editor { padding:14px; }
  .wa-steps button { padding:6px 0; }
  .step-name { display:none; }
  .step-short { display:block; font-size:11px; }
  .wa-steps { gap:2px; }
  .wa-steps button { padding-inline:0; }
  .wa-views a { justify-content:flex-start; }
  .wa-views a:nth-child(2) { padding-inline:6px; }
  .wa-editor h2 { font-size:20px; margin-top:16px; }
  .wa-actions { gap:6px; margin-top:14px; padding-top:14px; }
  .wa-review button { padding:12px 10px; font-size:13px; gap:6px; }
  .wa-review button span + span { font-size:12px; }
  .wa-actions .btn { min-height:44px; padding-inline:10px; font-size:13px; gap:5px; }
  .wa-status { padding:10px; font-size:12px; flex-wrap:wrap; align-items:flex-start; }
  .wa-status > div { min-width:70%; }
  .wa-status > svg { margin-top:2px; }
  .wa-input { font-size:16px; }
}
@media(max-width:415px) {
  .step-short { font-size:10px; }
  .wa-actions .btn svg { display:none; }
  .wa-actions .btn { padding-inline:8px; font-size:12px; }
  .wa-rail,.wa-editor { padding:12px; }
}
</style>
