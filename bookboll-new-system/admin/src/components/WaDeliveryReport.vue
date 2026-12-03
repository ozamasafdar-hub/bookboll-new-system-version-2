<script setup>
import { computed, ref, watch, nextTick, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, ChevronsLeft, ChevronLeft, ChevronRight, ChevronsRight, RefreshCw } from 'lucide-vue-next'
import { loadWaCampaigns, loadWaOutbound } from '../lib/whatsapp.js'

const props = defineProps({ view: { type: String, required: true } })
const route = useRoute(), router = useRouter()
const statuses = { pending: 'Awaiting send confirmation', sent: 'Sent', delivered: 'Delivered', read: 'Read', failed: 'Failed', unknown: 'Unknown' }
const sizes = [15, 30, 50, 100]
const isCampaignView = computed(() => props.view === 'campaigns')
const campaignId = computed(() => isCampaignView.value && route.query.campaign ? String(route.query.campaign) : '')
const list = computed(() => isCampaignView.value && !campaignId.value)
const page = computed(() => Math.max(1, Number.parseInt(route.query.page, 10) || 1))
const size = computed(() => sizes.includes(Number(route.query.per_page)) ? Number(route.query.per_page) : 15)
const status = computed(() => Object.hasOwn(statuses, route.query.status) ? route.query.status : '')
const rows = ref([]), campaign = ref(null), meta = ref(null), error = ref(''), busy = ref(false)
const pager = ref(null)
let focusControl = ''
const title = computed(() => list.value ? 'Campaign analytics' : campaignId.value ? 'Campaign report' : 'Recent sends')
const rowCount = computed(() => meta.value?.total ?? 0)
const first = computed(() => rowCount.value ? (page.value - 1) * size.value + 1 : 0)
const last = computed(() => Math.min(page.value * size.value, rowCount.value))
const delivery = computed(() => campaign.value?.delivery)
const number = value => value == null ? '—' : Number(value).toLocaleString()
const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle:'medium', timeStyle:'short' })
function when(value) {
  const date = new Date(value)
  return value && Number.isFinite(date.getTime()) ? dateTime.format(date) : 'Date unavailable'
}
function recipientCount(count) { return count == null ? 'Audience size unavailable' : number(count) + (Number(count) === 1 ? ' intended recipient' : ' intended recipients') }
function campaignLink(id) { return { path:'/whatsapp', query:{ view:'campaigns', campaign:String(id), ...(list.value && page.value > 1 ? { list_page:page.value } : {}) } } }
function updateQuery(next, replace = false) {
  const query = { ...route.query, ...next }
  for (const k of Object.keys(query)) if (!query[k]) delete query[k]
  return router[replace ? 'replace' : 'push']({ path:route.path, query })
}
function changePage(query, control) {
  focusControl = control
  return updateQuery(query)
}
function reason(message) {
  if (String(message.error_code) === '130403') return 'The business blocked this recipient.'
  if (String(message.error_code) === '131050') return 'The recipient opted out of marketing messages.'
  return message.error || (message.error_code ? 'WhatsApp error ' + message.error_code : '')
}
let version = 0
async function load() {
  const request = ++version
  error.value = ''; busy.value = true; rows.value = []; campaign.value = null; meta.value = null
  try {
    const query = { page:page.value, per_page:size.value }
    if (campaignId.value && !/^\d+$/.test(campaignId.value)) throw Error('This campaign is unavailable.')
    if (campaignId.value) query.campaign_id = campaignId.value
    if (!list.value && status.value) query.status = status.value
    const response = list.value ? await loadWaCampaigns(query) : await loadWaOutbound(query)
    if (request !== version) return
    if (!response.success) throw Error(response.status === 404 ? 'This campaign is unavailable.' : 'Could not load ' + title.value.toLowerCase() + '.')
    const data = response.data
    if (!data?.pagination || !Array.isArray(list.value ? data.campaigns : data.outbound)) throw Error('The report is unavailable.')
    if (page.value > Math.max(1, data.pagination.last_page)) {
      await updateQuery({page:Math.max(1,data.pagination.last_page)}, true)
      return
    }
    rows.value = list.value ? data.campaigns : data.outbound
    campaign.value = data.campaign || null
    meta.value = data.pagination
  } catch (failure) {
    if (request === version) error.value = failure.message
  } finally {
    if (request === version) {
      busy.value = false
      if (focusControl) {
        await nextTick()
        if (request === version) {
          const target = pager.value?.querySelector('[data-page-control="' + focusControl + '"]:not(:disabled)') || pager.value?.querySelector('button:not(:disabled)')
          target?.focus({preventScroll:true})
          focusControl = ''
        }
      }
    }
  }
}
watch([() => props.view, campaignId, page, size, status], load, {immediate:true})
onBeforeUnmount(() => { ++version })
</script>

<template>
  <section class="card wr" aria-labelledby="report-title">
    <RouterLink v-if="campaignId" class="wr-back" :to="{path:'/whatsapp',query:{view:'campaigns', ...(route.query.list_page ? {page:route.query.list_page} : {})}}">
      <ArrowLeft :size="14" /> All campaigns
    </RouterLink>
    <header class="wr-header">
      <div>
        <h2 id="report-title">{{ campaign ? (campaign.subject || 'Campaign #' + campaign.id) : title }}</h2>
        <p v-if="campaign">Campaign #{{ campaign.id }} · {{ when(campaign.created_at) }} · {{ recipientCount(campaign.recipient_count) }}<template v-if="delivery"> · {{ number(delivery.total) }} {{ delivery.total === 1 ? 'recorded message' : 'recorded messages' }}</template></p>
        <p v-else-if="list">Select a campaign to see its delivery results and individual messages.</p>
        <p v-else-if="!campaignId">Messages from this WhatsApp sender, newest first.</p>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" :disabled="busy" @click="load"><RefreshCw :size="14" /> Refresh</button>
    </header>

    <template v-if="delivery">
      <dl class="wr-totals">
        <div><dt>Sent</dt><dd>{{ number(delivery.sent) }}</dd></div>
        <div><dt>Delivered</dt><dd>{{ number(delivery.delivered) }}</dd></div>
        <div><dt>Read</dt><dd>{{ number(delivery.read) }}</dd></div>
        <div><dt>Failed</dt><dd>{{ number(delivery.failed) }}</dd></div>
      </dl>
      <p class="wr-note">Sent counts messages accepted by WhatsApp, including any that failed later. Delivered includes messages marked as read.</p>
      <dl class="wr-counts">
        <div><dt>Awaiting delivery receipt</dt><dd>{{ number(delivery.awaiting_delivery) }}</dd></div>
        <div><dt>Awaiting send confirmation</dt><dd>{{ number(delivery.pending) }}</dd></div>
        <div v-if="delivery.unknown"><dt>Unknown status</dt><dd>{{ number(delivery.unknown) }}</dd></div>
        <div v-if="delivery.untracked"><dt>Recipients without message records</dt><dd>{{ number(delivery.untracked) }}</dd></div>
      </dl>
      <p v-if="campaign.historical" class="wr-note">This report uses messages linked to campaign #{{ campaign.id }}. The original campaign details are unavailable.</p>
      <details class="wr-guide">
        <summary>Failure reasons and privacy</summary>
        <p>WhatsApp does not disclose whether a customer blocked your business. A missing delivery or read receipt does not establish a block.</p>
        <p>These counts include failures for which WhatsApp gave a matching reason.</p>
        <dl class="wr-counts">
          <div><dt>Failed because your business blocked the recipient</dt><dd>{{ number(delivery.blocked_by_business) }}</dd></div>
          <div><dt>Failed because the recipient opted out of marketing</dt><dd>{{ number(delivery.opted_out) }}</dd></div>
        </dl>
      </details>
      <h3>Recipient messages</h3>
    </template>

    <div v-if="!list" class="wr-tools">
      <label>Latest message status
        <select :value="status" @change="updateQuery({status:$event.target.value, page:null})">
          <option value="">All statuses</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
        </select>
      </label>
    </div>
    <div v-if="busy" role="status" class="wr-empty">Loading {{ list ? 'campaigns' : 'messages' }}…</div>
    <div v-else-if="error" role="alert" class="wr-empty">{{ error }} <button type="button" class="btn btn-secondary btn-sm" @click="load">Try again</button></div>
    <div v-else-if="!rows.length" role="status" class="wr-empty">
      {{ list ? 'No WhatsApp campaigns recorded yet.' : status ? 'No messages with this status.' : campaignId ? 'No individual message records are available for this campaign.' : 'No messages recorded for this sender yet.' }}
      <button v-if="status" type="button" class="btn btn-secondary btn-sm" @click="updateQuery({status:null,page:null})">Clear status filter</button>
    </div>
    <template v-else>
      <div class="wr-scroll" tabindex="0" role="region" :aria-label="list ? 'Campaign delivery results' : 'Message delivery results'">
        <table v-if="list" class="wr-campaigns">
          <thead><tr><th scope="col">Campaign</th><th scope="col">Sent</th><th scope="col">Delivered</th><th scope="col">Read</th><th scope="col">Failed</th></tr></thead>
          <tbody><tr v-for="c in rows" :key="c.id">
            <th scope="row"><RouterLink :to="campaignLink(c.id)">{{ c.subject || 'Campaign #' + c.id }}</RouterLink><small>#{{ c.id }} · {{ when(c.created_at) }}</small></th>
            <td data-label="Sent">{{ number(c.delivery?.sent) }}</td><td data-label="Delivered">{{ number(c.delivery?.delivered) }}</td><td data-label="Read">{{ number(c.delivery?.read) }}</td><td data-label="Failed">{{ number(c.delivery?.failed) }}</td>
          </tr></tbody>
        </table>
        <table v-else class="wr-messages">
          <thead><tr><th scope="col">Recipient</th><th scope="col">Message</th><th scope="col">Latest status</th><th scope="col">Recorded</th></tr></thead>
          <tbody><tr v-for="m in rows" :key="m.id">
            <th scope="row"><bdi>{{ m.recipient_display || m.to_number || 'Unavailable' }}</bdi><small v-if="m.recipient_masked">Masked sample</small></th>
            <td><span>{{ m.template_name || (m.kind === 'text' ? 'Text message' : m.kind || 'Message') }}</span>
              <details v-if="m.body" class="wr-body"><summary>Message text</summary><p>{{ m.body }}</p></details>
              <RouterLink v-if="m.campaign_id && !campaignId" :to="campaignLink(m.campaign_id)">Campaign #{{ m.campaign_id }}</RouterLink>
            </td>
            <td><span class="wr-state" :class="m.status">{{ statuses[m.status] || 'Unknown' }}</span><small v-if="m.status === 'failed' && reason(m)" class="wr-reason">{{ reason(m) }}</small></td>
            <td><time :datetime="m.created_at">{{ when(m.created_at) }}</time></td>
          </tr></tbody>
        </table>
      </div>
      <nav ref="pager" class="wr-pagination" :aria-label="list ? 'Campaign pages' : 'Message pages'">
        <span role="status">{{ number(first) }}–{{ number(last) }} of {{ number(rowCount) }} {{ list ? 'campaigns' : 'messages' }}</span>
        <div><label>Rows per page <select data-page-control="size" :value="size" @change="changePage({per_page:$event.target.value,page:null},'size')"><option v-for="n in sizes" :key="n" :value="n">{{ n }}</option></select></label>
        <button v-if="meta.last_page > 2" class="btn btn-secondary btn-sm" data-page-control="first" type="button" :disabled="page <= 1" aria-label="First page" @click="changePage({page:null},'first')"><ChevronsLeft :size="16" /></button>
        <button class="btn btn-secondary btn-sm" data-page-control="previous" type="button" :disabled="page <= 1" aria-label="Previous page" @click="changePage({page:page-1},'previous')"><ChevronLeft :size="16" /></button>
        <span>Page {{ page }} of {{ meta.last_page }}</span>
        <button class="btn btn-secondary btn-sm" data-page-control="next" type="button" :disabled="page >= meta.last_page" aria-label="Next page" @click="changePage({page:page+1},'next')"><ChevronRight :size="16" /></button>
        <button v-if="meta.last_page > 2" class="btn btn-secondary btn-sm" data-page-control="last" type="button" :disabled="page >= meta.last_page" aria-label="Last page" @click="changePage({page:meta.last_page},'last')"><ChevronsRight :size="16" /></button></div>
      </nav>
    </template>
  </section>
</template>

<style scoped>
.wr { min-width:0; padding:20px; color:var(--text); }
.wr-header,.wr-pagination,.wr-pagination>div { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
.wr-header { align-items:flex-start; }
.wr-header h2,.wr h3 { margin:0; line-height:1.35; }
.wr-header h2 { font-size:20px; overflow-wrap:anywhere; }
.wr h3 { margin:20px 0 12px; font-size:15px; }
.wr-header p,.wr-note,.wr-guide p { margin:6px 0; max-width:72ch; color:var(--text-muted); font-size:13px; line-height:1.5; }
.wr a { color:var(--primary); }
.wr-back { display:inline-flex; align-items:center; gap:6px; margin:0 0 14px; font-size:13px; }
.wr-totals { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); margin:18px 0 7px; background:var(--bg); border:1px solid var(--border); border-radius:9px; }
.wr-totals div { padding:12px 16px; }
.wr-totals div+div { border-inline-start:1px solid var(--border); }
.wr-totals dt,.wr-counts dt { color:var(--text-muted); font-size:12px; }
.wr-totals dd { font-size:24px; font-weight:700; margin:4px 0 0; font-variant-numeric:tabular-nums; }
.wr-counts { margin:12px 0; display:grid; gap:6px; }
.wr-counts div { display:flex; justify-content:space-between; align-items:baseline; gap:10px; max-width:430px; }
.wr-counts dd { margin:0; font-weight:650; font-size:13px; }
.wr-guide { border-block:1px solid var(--border); padding:11px 0; margin-top:12px; }
.wr summary { cursor:pointer; font-size:12px; font-weight:600; }
.wr-tools { margin:14px 0 0; }
.wr-tools label,.wr-pagination label { display:inline-flex; align-items:center; gap:7px; font-size:12px; color:var(--text-muted); }
.wr select { color:var(--text); background:var(--surface); border:1px solid var(--border); border-radius:6px; padding:7px; font-size:13px; }
.wr-empty { display:flex; align-items:center; flex-wrap:wrap; gap:12px; margin:18px 0 0; border-top:1px solid var(--border); padding:20px 0; font-size:14px; }
.wr-scroll { width:100%; overflow:auto; margin-top:15px; }
.wr table { width:100%; border-collapse:collapse; font-size:13px; }
.wr th,.wr td { padding:10px; text-align:start; vertical-align:top; border-bottom:1px solid var(--border); }
.wr thead th { font-size:12px; font-weight:600; color:var(--text-muted); background:var(--bg); white-space:nowrap; }
.wr tbody th { font-weight:600; text-transform:none; letter-spacing:normal; color:var(--text); background:transparent; }
.wr-campaigns td { font-variant-numeric:tabular-nums; }
.wr small { display:block; margin-top:3px; color:var(--text-muted); font-size:12px; font-weight:400; line-height:1.45; }
.wr-messages { min-width:570px; }
.wr-messages td { overflow-wrap:anywhere; }
.wr-messages th[scope="row"] { white-space:nowrap; }
.wr-body { margin:4px 0; }
.wr-body p { white-space:pre-wrap; max-width:42ch; margin:5px 0; }
.wr-state { display:inline-block; padding:3px 8px; border-radius:4px; font-size:12px; font-weight:600; color:var(--text-muted); background:var(--bg); }
.wr-state.sent { color:var(--info-ink,#184d94); background:var(--info-bg,#e9f1ff); }
.wr-state.read,.wr-state.delivered { color:var(--positive-ink,#14663f); background:var(--positive-bg,#e7f6ee); }
.wr-state.failed { color:var(--danger-ink,#9e2424); background:var(--danger-bg,#fff0ef); }
.wr-reason { max-width:32ch; }
.wr-pagination { padding-top:14px; font-size:12px; color:var(--text-muted); }
.wr-pagination>div { justify-content:flex-start; gap:8px; }
@media(max-width:620px) {
  .wr { padding:14px; }
  .wr-totals { grid-template-columns:repeat(2,1fr); }
  .wr-totals div:nth-child(3) { border-inline-start:0; }
  .wr-totals div:nth-child(n+3) { border-top:1px solid var(--border); }
  .wr-tools label { flex-direction:column; align-items:stretch; width:100%; }
  .wr-messages,.wr-campaigns { min-width:0; }
  .wr thead { position:absolute; width:1px; height:1px; clip-path:inset(50%); overflow:hidden; }
  .wr tbody { display:block; }
  .wr tbody tr { display:grid; gap:4px 12px; border-top:1px solid var(--border); padding:10px 0; }
  .wr tbody th,.wr tbody td { padding:0; border:0; }
  .wr-messages tbody tr { grid-template-columns:minmax(0,1fr) minmax(0,1fr); }
  .wr-messages td:nth-child(2) { grid-row:2; grid-column:1 / -1; }
  .wr-messages td:nth-child(3) { grid-row:1; grid-column:2; text-align:end; }
  .wr-messages td:nth-child(4) { grid-column:1 / -1; font-size:12px; color:var(--text-muted); }
  .wr-messages .wr-state { text-align:start; }
  .wr-campaigns tbody tr { grid-template-columns:repeat(4,minmax(0,1fr)); padding-block:14px; }
  .wr-campaigns tbody th { grid-column:1 / -1; margin-bottom:4px; }
  .wr-campaigns td::before { display:block; content:attr(data-label); color:var(--text-muted); font-size:11px; }
  .wr-pagination>div { width:100%; }
  .wr-pagination label { flex-basis:100%; }
  .wr-pagination select { width:auto; }
  .wr-pagination button,.wr-pagination select { min-height:38px; }
}
</style>
