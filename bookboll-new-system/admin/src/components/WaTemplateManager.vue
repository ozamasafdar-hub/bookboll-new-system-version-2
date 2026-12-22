<script setup>
/**
 * WaTemplateManager — author, submit and track WhatsApp message templates from the
 * dashboard (no Meta Business Manager round-trips), plus the queued-campaign board.
 *
 * Mounted on the /whatsapp page for BOTH the super admin (platform number) and
 * providers (their own number). Flow: build template → "Submit for review" → shows PENDING →
 * "Check for updates" (also runs automatically on open) → APPROVED (usable in the
 * Customers composer; any queued campaign auto-sends) or REJECTED (reason shown).
 */
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import {
  listWaTemplates, createWaTemplate, deleteWaTemplate,
  slugifyTemplateName, renderTemplateBody, processWaQueue, loadWaQueue,
  dismissWaQueueItem, cancelWaQueueItem,
} from '../lib/whatsapp.js'
import { pushToast } from '../lib/toast.js'
import { askConfirm } from '../lib/confirm.js'
import { FileText, Plus, RefreshCw, Trash2, Send, CheckCircle2, Clock3, XCircle, Loader2, Megaphone, X,
  MessageSquareText, Braces, Languages, Users, CalendarDays, ArrowUpRight, ChevronDown } from 'lucide-vue-next'

const props = defineProps({
  ownerId: { type: [String, Number], default: null },
  canManageCampaigns: Boolean,
  checkQueueOnOpen: Boolean,
})

const templates = ref([])
const tplState = ref('')          // '' | 'loading' | 'ready' | 'error'
const tplError = ref('')
const queue = ref([])
const checking = ref(false)
const hasWaitingCampaigns = computed(() => props.canManageCampaigns && queue.value.some(q => q.status === 'awaiting_approval'))
let active = true
onBeforeUnmount(() => { active = false })

const LANGS = [
  { code: 'en_US', label: 'English (US)' }, { code: 'en_GB', label: 'English (UK)' },
  { code: 'ar', label: 'Arabic' }, { code: 'fr', label: 'French' }, { code: 'es', label: 'Spanish' },
  { code: 'de', label: 'German' }, { code: 'hi', label: 'Hindi' }, { code: 'ur', label: 'Urdu' },
]

// ── Builder ──
const showBuilder = ref(false)
const submitting = ref(false)
const form = ref({ name: '', language: 'en_US', category: 'MARKETING', headerText: '', bodyText: '', footerText: '' })
const cleanName = computed(() => slugifyTemplateName(form.value.name))
const varCount = computed(() => {
  let n = 0
  for (const m of String(form.value.bodyText).matchAll(/\{\{(\d+)\}\}/g)) n = Math.max(n, Number(m[1]))
  return n
})
const examples = ref([])
function syncExamples() { examples.value = Array.from({ length: varCount.value }, (_, i) => examples.value[i] || '') }
function insertVar() {
  form.value.bodyText += `{{${varCount.value + 1}}}`
  syncExamples()
}
const previewBody = computed(() => renderTemplateBody(form.value.bodyText, examples.value.map((e, i) => e || `Sample ${i + 1}`)))

async function refresh({ silent } = {}) {
  if (!silent) tplState.value = 'loading'
  const res = await listWaTemplates(props.ownerId)
  if (res.ok) {
    templates.value = res.templates || []
    tplState.value = 'ready'
    tplError.value = ''
  } else {
    tplState.value = 'error'
    tplError.value = res.error || 'Could not load templates.'
  }
  if (props.canManageCampaigns) queue.value = await loadWaQueue()
}

/** Check statuses AND run the auto-send pump (queued campaigns fire on approval). */
async function checkNow() {
  checking.value = true
  const pump = hasWaitingCampaigns.value ? await processWaQueue() : {}
  if (pump.error) pushToast(pump.error, 'error')
  for (const s of pump.sent || []) {
    const r = s.result || {}
    pushToast(r.error
      ? `Queued campaign "${s.template_name}" failed to send: ${r.error}`
      : `Template "${s.template_name}" was APPROVED — queued campaign auto-sent to ${r.sent} customer${r.sent === 1 ? '' : 's'}.`,
      r.error ? 'error' : 'success')
  }
  for (const r of pump.rejected || []) {
    pushToast(`Template "${r.template_name}" was REJECTED: ${r.reject_reason}. The queued campaign was NOT sent.`, 'error')
  }
  await refresh({ silent: true })
  checking.value = false
}

async function submitTemplate() {
  syncExamples()
  if (!cleanName.value || !form.value.bodyText.trim()) { pushToast('Give the template a name and body text.', 'error'); return }
  submitting.value = true
  const res = await createWaTemplate(props.ownerId, {
    name: cleanName.value, language: form.value.language, category: form.value.category,
    headerText: form.value.headerText, bodyText: form.value.bodyText, footerText: form.value.footerText,
    examples: examples.value,
  })
  submitting.value = false
  if (!res.ok) { pushToast(res.error || 'Meta rejected the submission.', 'error'); return }
  pushToast(`Template "${cleanName.value}" submitted — Meta usually reviews within minutes to a few hours.`, 'success')
  showBuilder.value = false
  form.value = { name: '', language: 'en_US', category: 'MARKETING', headerText: '', bodyText: '', footerText: '' }
  examples.value = []
  refresh({ silent: true })
}

async function removeTemplate(t) {
  const ok = await askConfirm({
    title: `Delete template "${t.name}"?`,
    message: 'This removes it from your WhatsApp Business Account. Campaigns queued on it will never send.',
    confirmText: 'Delete', cancelText: 'Keep',
  })
  if (!ok) return
  const res = await deleteWaTemplate(props.ownerId, t.name)
  if (!res.ok) { pushToast(res.error || 'Could not delete.', 'error'); return }
  pushToast(`Template "${t.name}" deleted.`, 'success')
  refresh({ silent: true })
}

async function dismiss(row) {
  const result = await dismissWaQueueItem(row.id)
  if (result.success) queue.value = queue.value.filter(q => q.id !== row.id)
  else pushToast(result.message || 'Could not dismiss the campaign.', 'error')
}
async function cancelQueued(row) {
  const ok = await askConfirm({ title: 'Cancel this queued campaign?', message: 'It will not send when the template is approved.', confirmText: 'Cancel campaign', cancelText: 'Keep queued' })
  if (!ok) return
  const result = await cancelWaQueueItem(row.id)
  if (!result.success) pushToast(result.message || 'Could not cancel the campaign.', 'error')
  refresh({ silent: true })
}

const STATUS_META = {
  APPROVED: { icon: CheckCircle2, cls: 'ok', label: 'Approved' },
  PENDING: { icon: Clock3, cls: 'wait', label: 'In review' },
  REJECTED: { icon: XCircle, cls: 'bad', label: 'Rejected' },
}
const statusMeta = (s) => STATUS_META[s] || { icon: Clock3, cls: 'wait', label: s }
const recipientCount = row => row.recipient_count ?? row.payload?.recipients?.length ?? 0
const fmtT = (ts) => ts ? new Date(ts).toLocaleString('en-US', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true }) : ''

onMounted(async () => {
  await refresh()
  if (active && props.checkQueueOnOpen && hasWaitingCampaigns.value) await checkNow()
})
</script>

<template>
  <section class="wtm" aria-labelledby="wtm-title">
    <div class="wtm-head">
      <h2 id="wtm-title"><FileText :size="20" /> Message templates</h2>
      <div class="wtm-actions">
        <button type="button" class="btn btn-secondary" :disabled="checking" @click="checkNow">
          <Loader2 v-if="checking" :size="15" class="wtm-spin" /><RefreshCw v-else :size="15" />
          {{ hasWaitingCampaigns ? 'Check approvals and send queued campaigns' : 'Refresh templates' }}
        </button>
        <button type="button" class="btn btn-primary" :aria-expanded="showBuilder" @click="showBuilder = !showBuilder">
          <X v-if="showBuilder" :size="16" /><Plus v-else :size="16" /> {{ showBuilder ? 'Close editor' : 'New template' }}
        </button>
      </div>
    </div>

    <div v-if="showBuilder" class="wtm-builder">
      <div class="wtm-grid">
        <div>
          <label class="form-label" for="wtm-name">Template name</label>
          <input id="wtm-name" v-model="form.name" placeholder="Weekend padel offer" />
          <div v-if="cleanName" class="wtm-hint">Submitted as <code data-no-translate>{{ cleanName }}</code></div>
        </div>
        <div>
          <label class="form-label" for="wtm-lang">Language</label>
          <select id="wtm-lang" v-model="form.language"><option v-for="l in LANGS" :key="l.code" :value="l.code">{{ l.label }}</option></select>
        </div>
        <div>
          <label class="form-label" for="wtm-category">Category</label>
          <select id="wtm-category" v-model="form.category">
            <option value="MARKETING">Marketing (offers & news)</option>
            <option value="UTILITY">Utility (account or booking updates)</option>
          </select>
        </div>
      </div>

      <div class="wtm-editor">
        <div class="wtm-fields">
          <div>
            <label class="form-label" for="wtm-header">Header <span>Optional</span></label>
            <input id="wtm-header" v-model="form.headerText" maxlength="60" placeholder="Short headline without variables" />
          </div>
          <div>
            <label class="form-label" for="wtm-body">Message <span>{{ form.bodyText.length }} / 1024</span></label>
            <textarea id="wtm-body" v-model="form.bodyText" rows="4" maxlength="1024" @input="syncExamples"
              placeholder="Hi {{1}}! Get 20% off padel bookings this weekend."></textarea>
            <div class="wtm-body-tools">
              <button type="button" class="btn btn-secondary btn-sm" @click="insertVar"><Plus :size="14" /> Add variable <span data-no-translate v-text="'{{' + (varCount + 1) + '}}'"></span></button>
              <span class="wtm-hint">Personalize each message when you send.</span>
            </div>
          </div>
          <div v-if="varCount">
            <p class="form-label">Example values</p>
            <p class="wtm-hint">Meta needs a sample for each variable.</p>
            <div class="wtm-examples">
              <input v-for="(e, i) in examples" :key="i" v-model="examples[i]" :aria-label="`Example for variable ${i + 1}`" :placeholder="`Example for {{${i + 1}}}`" />
            </div>
          </div>
          <div>
            <label class="form-label" for="wtm-footer">Footer <span>Optional</span></label>
            <input id="wtm-footer" v-model="form.footerText" maxlength="60" placeholder="Reply STOP to unsubscribe" />
          </div>
        </div>

        <div class="wtm-preview">
          <div class="wtm-preview-h"><MessageSquareText :size="17" /> Message preview</div>
          <div v-if="form.bodyText" class="wtm-bubble" dir="auto" data-no-translate>
            <div v-if="form.headerText" class="wtm-bubble-head">{{ form.headerText }}</div>
            <div class="wtm-bubble-body">{{ previewBody }}</div>
            <div v-if="form.footerText" class="wtm-bubble-foot">{{ form.footerText }}</div>
          </div>
          <div v-else class="wtm-bubble wtm-placeholder">Start typing to preview your message.</div>
        </div>
      </div>
      <div class="wtm-submit">
        <span class="wtm-hint">Once Meta approves your template, you can use it in Customers.</span>
        <button type="button" class="btn btn-primary" :disabled="submitting || !cleanName || !form.bodyText.trim()" @click="submitTemplate">
          <Loader2 v-if="submitting" :size="15" class="wtm-spin" /><Send v-else :size="15" /> Submit for Meta review
        </button>
      </div>
    </div>

    <!-- Template list -->
    <div v-if="tplState === 'loading'" class="wtm-empty" role="status"><Loader2 :size="18" class="wtm-spin" /> Loading templates…</div>
    <div v-else-if="tplState === 'error'" class="wtm-empty" role="alert"><XCircle :size="18" /> {{ tplError }}</div>
    <div v-else-if="tplState === 'ready' && !templates.length" class="wtm-empty"><MessageSquareText :size="20" /> No templates yet. Create a template to submit it for Meta review.</div>
    <div v-else-if="templates.length" class="wtm-list">
      <div v-for="t in templates" :key="t.name + t.language" class="wtm-row">
        <div class="wtm-row-main">
          <span class="wtm-name" data-no-translate>{{ t.name }}</span>
          <span class="wtm-chip" :class="statusMeta(t.status).cls"><component :is="statusMeta(t.status).icon" :size="13" /> {{ statusMeta(t.status).label }}</span>
        </div>
        <div class="wtm-meta">
          <span>{{ t.category?.toLowerCase() }}</span>
          <span><Languages :size="14" /> {{ LANGS.find(l => l.code === t.language)?.label || t.language }}</span>
          <span v-if="t.varCount"><Braces :size="14" /> {{ t.varCount }} {{ t.varCount === 1 ? 'variable' : 'variables' }}</span>
        </div>
        <details v-if="t.bodyText" class="wtm-copy">
          <summary><ChevronDown :size="15" /><span class="wtm-snippet" dir="auto" data-no-translate>{{ t.bodyText }}</span><span class="wtm-hide">Hide message</span></summary>
          <p dir="auto" data-no-translate>{{ t.bodyText }}</p>
        </details>
        <div v-if="t.status === 'REJECTED'" class="wtm-reject">Meta rejected this template. {{ t.rejectedReason }} Revise the message and submit it under a new name.</div>
        <button type="button" class="wtm-del" :aria-label="`Delete template ${t.name}`" @click="removeTemplate(t)"><Trash2 :size="16" /></button>
      </div>
    </div>

    <!-- Queued campaigns -->
    <template v-if="queue.length">
      <h3 class="wtm-qh"><Megaphone :size="18" /> Queued &amp; recent campaigns</h3>
      <div class="wtm-list">
        <div v-for="q in queue" :key="q.id" class="wtm-row" :class="'q-' + q.status">
          <div class="wtm-row-main">
            <span class="wtm-name" data-no-translate>{{ q.template_name }}</span>
            <span v-if="q.status === 'awaiting_approval'" class="wtm-chip wait"><Clock3 :size="12" /> Sends on approval</span>
            <span v-else-if="q.status === 'processing'" class="wtm-chip wait"><Clock3 :size="12" /> Sending</span>
            <span v-else-if="q.status === 'sent'" class="wtm-chip ok"><CheckCircle2 :size="12" /> Auto-sent {{ fmtT(q.sent_at) }}</span>
            <span v-else-if="q.status === 'rejected'" class="wtm-chip bad"><XCircle :size="12" /> Template rejected</span>
            <span v-else-if="q.status === 'failed'" class="wtm-chip bad"><XCircle :size="12" /> Failed</span>
            <span v-else class="wtm-chip">{{ q.status === 'cancelled' ? 'Cancelled' : 'Status unavailable' }}</span>
          </div>
          <div class="wtm-meta">
            <span><Users :size="14" /> {{ recipientCount(q) }} {{ recipientCount(q) === 1 ? 'recipient' : 'recipients' }}</span>
            <span><CalendarDays :size="14" /> Queued {{ fmtT(q.created_at) }}</span>
          </div>
          <div v-if="['sent','failed'].includes(q.status) && q.result" class="wtm-row-body">
            {{ q.result.sent || 0 }} sent<template v-if="q.result.pending"> · {{ q.result.pending }} awaiting confirmation</template><template v-if="q.result.failed"> · {{ q.result.failed }} failed</template><template v-if="q.result.unknown"> · {{ q.result.unknown }} unconfirmed</template><template v-if="q.result.dropped"> · {{ q.result.dropped }} beyond the send limit</template>{{ q.result.error ? ' — ' + q.result.error : '' }}
            <RouterLink v-if="q.result.campaign_id" :to="{ path: '/whatsapp', query: { view: 'campaigns', campaign: q.result.campaign_id } }">View campaign report <ArrowUpRight :size="14" /></RouterLink>
          </div>
          <div v-if="q.status === 'rejected'" class="wtm-reject">This campaign was not sent. {{ q.reject_reason }}</div>
          <button v-if="q.status === 'awaiting_approval'" type="button" class="wtm-del" aria-label="Cancel queued campaign" @click="cancelQueued(q)"><X :size="16" /></button>
          <button v-else-if="q.status !== 'processing'" type="button" class="wtm-del" aria-label="Dismiss" @click="dismiss(q)"><X :size="16" /></button>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.wtm {
  --pad: 22px;
  margin-top: 20px;
  border: 1px solid var(--border);
  border-radius: 16px;
  background: var(--surface);
  color: var(--text);
  font-size: 14px;
  overflow-wrap: anywhere;
  line-height: 1.5;
  container-type: inline-size;
}
.wtm svg { flex-shrink: 0; }
.wtm-head, .wtm-actions, .wtm-submit, .wtm-body-tools, .wtm-row-main, .wtm-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
.wtm-head, .wtm-submit { justify-content: space-between; gap: 14px; }
.wtm-head, .wtm-qh { padding: 18px var(--pad); }
.wtm h2, .wtm h3, .wtm-preview-h {
  display: flex;
  align-items: center;
  gap: 9px;
  font-size: 18px;
  font-weight: 680;
  letter-spacing: -.02em;
  margin: 0;
}
.wtm h2 svg, .wtm-preview-h { color: var(--positive-ink); }
.wtm h3 { font-size: 16px; background: var(--bg-subtle); }
.wtm h3 svg { color: var(--primary-ink); }
.wtm .btn { white-space: normal; font-size: 13px; max-width: 100%; padding-inline: 13px; }
.wtm .wtm-actions { min-width: 0; }
.wtm-builder, .wtm-qh, .wtm-row, .wtm-empty { border-top: 1px solid var(--border); }
.wtm-builder { padding: var(--pad); }
.wtm-grid, .wtm-editor, .wtm-fields, .wtm-examples { display: grid; gap: 16px; }
.wtm-grid { grid-template-columns: 1.3fr 1fr 1.4fr; }
.wtm-editor { grid-template-columns: 1.5fr 1fr; margin-block: 16px 20px; }
.wtm-grid > *, .wtm-editor > *, .wtm-fields > * { min-width: 0; }
.wtm-examples { grid-template-columns: repeat(auto-fill, minmax(min(160px, 100%), 1fr)); gap: 8px; margin-top: 8px; }
.wtm-builder :is(input, select, textarea) { display: block; min-width: 0; min-height: 42px; }
.wtm-builder textarea { resize: vertical; line-height: 1.55; }
.wtm .form-label { display: flex; align-items: center; justify-content: space-between; font-weight: 600; gap: 8px; }
.wtm .form-label span, .wtm-hint { font-size: 12px; color: var(--text-muted); font-weight: 450; }
.wtm-hint code { color: var(--text-secondary); background: var(--bg-subtle); padding: 1px 4px; border-radius: 4px; }
.wtm-grid .wtm-hint { margin-top: 5px; }
.wtm-body-tools { margin-top: 8px; }
.wtm-body-tools .wtm-hint, .wtm-submit .wtm-hint { flex: 1 1 170px; }
.wtm-preview {
  padding: 18px;
  background-color: var(--positive-bg);
  background-image: radial-gradient(color-mix(in srgb, var(--positive-ink) 10%, transparent) 1px, transparent 1px);
  background-size: 15px 15px;
  border-radius: 12px;
}
.wtm-preview-h { font-size: 14px; font-weight: 650; letter-spacing: 0; }
.wtm-bubble {
  position: relative;
  margin-top: 14px;
  margin-inline-start: 7px;
  padding: 12px 14px;
  color: var(--text);
  background: var(--surface);
  box-shadow: 0 2px 3px #003b2914;
  border-radius: 12px;
  border-start-start-radius: 0;
  white-space: pre-wrap;
  text-align: start;
}
.wtm-bubble::before {
  content: '';
  position: absolute;
  top: 0;
  inset-inline-start: -7px;
  border-top: 10px solid var(--surface);
  border-inline-start: 8px solid transparent;
}
.wtm-bubble-head { font-weight: 700; margin-bottom: 4px; }
.wtm-bubble-foot, .wtm-placeholder { font-size: 12.5px; color: var(--text-muted); }
.wtm-bubble-foot { margin-top: 6px; }
.wtm-empty { display: flex; align-items: center; gap: 10px; padding: 26px var(--pad); color: var(--text-muted); }
.wtm-empty[role=alert] { color: var(--danger-ink); }
.wtm-row { position: relative; padding: 16px var(--pad); padding-inline-end: calc(var(--pad) + 48px); }
.wtm-row-main { justify-content: space-between; gap: 6px; }
.wtm-name { font-size: 14px; font-weight: 650; }
.wtm-chip, .wtm-meta span, .wtm-row-body a { display: inline-flex; align-items: center; gap: 5px; }
.wtm-chip { font-weight: 600; font-size: 12px; padding: 3px 9px; border-radius: 8px; color: var(--text-secondary); background: var(--bg-subtle); }
.wtm-chip.ok { background: var(--positive-bg); color: var(--positive-ink); }
.wtm-chip.wait { background: var(--warning-bg); color: var(--warning-ink); }
.wtm-chip.bad { background: var(--danger-bg); color: var(--danger-ink); }
.wtm-meta { gap: 6px 16px; font-size: 12px; color: var(--text-muted); margin-top: 4px; }
.wtm-meta span:first-child { text-transform: capitalize; }
.wtm-row-body, .wtm-copy, .wtm-reject { color: var(--text-secondary); margin-top: 8px; font-size: 13px; }
.wtm-copy summary { cursor: pointer; display: flex; align-items: center; gap: 6px; list-style: none; }
.wtm-copy summary::-webkit-details-marker { display: none; }
.wtm-copy summary:focus-visible { outline: 2px solid var(--primary-ink); outline-offset: 3px; }
.wtm-copy .wtm-snippet { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.wtm-copy[open] .wtm-snippet, .wtm-copy:not([open]) .wtm-hide { display: none; }
.wtm-copy[open] svg { transform: rotate(180deg); }
.wtm-copy p { margin-top: 8px; white-space: pre-wrap; }
.wtm-row-body a, .wtm-copy[open] summary, .wtm-copy summary:hover { color: var(--primary-ink); }
.wtm-row-body a { display: flex; width: fit-content; margin-top: 8px; font-weight: 600; }
.wtm-reject { color: var(--danger-ink); background: var(--danger-bg); border-radius: 8px; padding: 8px 12px; }
.wtm-del {
  position: absolute;
  top: 10px;
  inset-inline-end: var(--pad);
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 9px;
  color: var(--text-muted);
}
.wtm-del:hover, .wtm-del:focus-visible { background: var(--danger-bg); color: var(--danger-ink); }
@media (prefers-reduced-motion: no-preference) {
  .wtm-spin { animation: wtmspin 1s linear infinite; }
}
@keyframes wtmspin { to { transform: rotate(360deg); } }
@container (max-width: 740px) {
  .wtm-head, .wtm-builder, .wtm-row, .wtm-qh, .wtm-empty { --pad: 16px; }
  .wtm-grid, .wtm-editor { grid-template-columns: minmax(0, 1fr); }
  .wtm-builder :is(input, select, textarea) { font-size: 16px; }
  .wtm-actions { width: 100%; }
  .wtm-actions .btn, .wtm-submit .btn { flex: 1 1 auto; }
  .wtm-del { width: 44px; height: 44px; inset-inline-end: 8px; top: 6px; }
  .wtm-copy summary { min-height: 36px; }
}
@container (max-width: 460px) {
  .wtm-row { padding-inline-end: var(--pad); }
  .wtm-row-main { flex-direction: column; align-items: flex-start; padding-inline-end: 40px; }
  .wtm-meta { margin-top: 9px; }
  .wtm-actions .btn, .wtm-submit .btn { flex-basis: 100%; }
}
</style>
