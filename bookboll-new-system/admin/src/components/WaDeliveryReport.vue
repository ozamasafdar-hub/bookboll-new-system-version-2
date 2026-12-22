<script setup>
import { computed, ref, watch, nextTick, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft, CalendarDays, Check, CheckCheck, ChevronDown, ChevronsLeft, ChevronLeft, ChevronRight,
  ChevronsRight, CircleAlert, CircleHelp, Clock3, Eye, Inbox, LoaderCircle, LockKeyhole, Megaphone,
  MessageCircle, RefreshCw, Send, ShieldCheck, SlidersHorizontal, UserRound, UsersRound,
} from 'lucide-vue-next'
import { loadWaCampaigns, loadWaOutbound } from '../lib/whatsapp.js'

const props = defineProps({ view: { type: String, required: true } })
const route = useRoute(), router = useRouter()
const statuses = { pending: 'Awaiting send confirmation', sent: 'Sent', delivered: 'Delivered', read: 'Read', failed: 'Failed', unknown: 'Unknown' }
const statusIcons = { pending:Clock3, sent:Check, delivered:CheckCheck, read:CheckCheck, failed:CircleAlert, unknown:CircleHelp }
const metrics = [
  { key:'sent', icon:Send }, { key:'delivered', icon:CheckCheck }, { key:'read', icon:Eye }, { key:'failed', icon:CircleAlert },
]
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
const rateFormat = new Intl.NumberFormat(undefined, { style:'percent', maximumFractionDigits:1 })
function readRate(summary) {
  if (!summary?.delivered || summary.read == null) return null
  return summary.read / summary.delivered
}
function rateLabel(summary) {
  const rate = readRate(summary)
  return rate == null ? '—' : rateFormat.format(rate)
}
function recipient(message) {
  return message.recipient_display || (message.recipient_masked ? 'Masked' : message.to_number || 'Unavailable')
}
const number = value => value == null ? '—' : Number(value).toLocaleString()
const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle:'medium', timeStyle:'short' })
function when(value) {
  const date = new Date(value)
  return value && Number.isFinite(date.getTime()) ? dateTime.format(date) : 'Date unavailable'
}
function recipientCount(count) { return count == null ? 'Audience size unavailable' : number(count) + (Number(count) === 1 ? ' intended recipient' : ' intended recipients') }
function campaignLink(id) {
  const query = { view:'campaigns', campaign:String(id) }
  if (list.value && page.value > 1) query.list_page = page.value
  if (list.value && size.value !== sizes[0]) query.list_size = size.value
  return { path:'/whatsapp', query }
}
const backLink = computed(() => {
  const query = { view:'campaigns' }
  if (route.query.list_page) query.page = route.query.list_page
  if (route.query.list_size) query.per_page = route.query.list_size
  return { path:'/whatsapp', query }
})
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
  error.value = ''; busy.value = true; rows.value = []; meta.value = null
  if (String(campaign.value?.id) !== campaignId.value) campaign.value = null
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
    if (request === version) {
      campaign.value = null
      error.value = failure.message
    }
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
  <section class="card wr" :class="{ 'wr-recent': !isCampaignView }" aria-labelledby="report-title">
    <RouterLink v-if="campaignId" class="wr-back" :to="backLink">
      <ArrowLeft :size="15" /> All campaigns
    </RouterLink>
    <header class="wr-header">
      <div class="wr-heading">
        <h2 id="report-title">{{ campaign ? (campaign.subject || 'Campaign #' + campaign.id) : title }}</h2>
        <span v-if="!campaignId && meta" class="wr-count">{{ number(rowCount) }}</span>
      </div>
      <button type="button" class="btn btn-secondary btn-sm wr-refresh" :disabled="busy" @click="load" aria-label="Refresh" title="Refresh">
        <RefreshCw :size="15" :class="{ 'wr-spin': busy }" /><span>Refresh</span>
      </button>
    </header>
    <template v-if="delivery">
      <div class="wr-meta">
        <span><Megaphone :size="15" /> Campaign #{{ campaign.id }}</span>
        <span><CalendarDays :size="15" /> {{ when(campaign.created_at) }}</span>
        <span><UsersRound :size="15" /> {{ recipientCount(campaign.recipient_count) }}</span>
        <span><MessageCircle :size="15" /> {{ number(delivery.total) }} {{ delivery.total === 1 ? 'recorded message' : 'recorded messages' }}</span>
      </div>
      <dl class="wr-totals">
        <div v-for="{ key, icon } in metrics" :key="key" :class="key">
          <dt><component :is="icon" :size="16" />{{ statuses[key] }}</dt>
          <dd>{{ number(delivery[key]) }}</dd>
        </div>
        <div class="wr-rate" title="Share of delivered messages marked as read">
          <dt>Read rate</dt>
          <dd>{{ rateLabel(delivery) }}</dd>
          <svg viewBox="0 0 40 40" aria-hidden="true">
            <circle cx="20" cy="20" r="17" />
            <circle v-if="readRate(delivery)" cx="20" cy="20" r="17" pathLength="100" :stroke-dasharray="(readRate(delivery) * 100) + ' 100'" />
          </svg>
        </div>
      </dl>
      <p v-if="campaign.historical" class="wr-note">Only linked messages are available for this campaign. The original campaign details are missing.</p>
      <dl class="wr-counts">
        <div><dt>Awaiting delivery receipt</dt><dd>{{ number(delivery.awaiting_delivery) }}</dd></div>
        <div><dt>Awaiting send confirmation</dt><dd>{{ number(delivery.pending) }}</dd></div>
        <div v-if="delivery.unknown"><dt>Unknown status</dt><dd>{{ number(delivery.unknown) }}</dd></div>
        <div v-if="delivery.untracked"><dt>Recipients without message records</dt><dd>{{ number(delivery.untracked) }}</dd></div>
      </dl>
      <details class="wr-guide">
        <summary><ShieldCheck :size="16" /> Delivery counts, failures and privacy <ChevronDown :size="15" /></summary>
        <p>Sent includes all messages WhatsApp accepted, even if they failed later. Delivered includes read messages. Read rate is the share of delivered messages marked as read.</p>
        <p>WhatsApp does not disclose whether a customer blocked your business. Missing receipts cannot confirm a block. These counts include only failures with a matching reason.</p>
        <dl class="wr-counts">
          <div><dt>Your business blocked the recipient</dt><dd>{{ number(delivery.blocked_by_business) }}</dd></div>
          <div><dt>The recipient opted out of marketing</dt><dd>{{ number(delivery.opted_out) }}</dd></div>
        </dl>
      </details>
      <div class="wr-heading wr-subheading">
        <h3>Recipient messages</h3><span v-if="meta" class="wr-count">{{ number(rowCount) }}</span>
      </div>
    </template>

    <label v-if="!list && (!campaignId || delivery)" class="wr-tools">
      <SlidersHorizontal :size="15" aria-hidden="true" />
      <select aria-label="Latest message status" :value="status" @change="updateQuery({status:$event.target.value, page:null})">
        <option value="">All statuses</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
      </select>
      <ChevronDown :size="15" aria-hidden="true" />
    </label>
    <div v-if="busy" role="status" class="wr-empty"><LoaderCircle class="wr-spin" :size="23" />Loading {{ list ? 'campaigns' : 'messages' }}…</div>
    <div v-else-if="error" role="alert" class="wr-empty"><CircleAlert :size="24" />{{ error }} <button type="button" class="btn btn-secondary btn-sm" @click="load">Try again</button></div>
    <div v-else-if="!rows.length" role="status" class="wr-empty">
      <Inbox :size="28" />
      {{ list ? 'No WhatsApp campaigns recorded yet.' : status ? 'No messages with this status.' : campaignId ? 'No individual message records are available for this campaign.' : 'No messages recorded for this sender yet.' }}
      <button v-if="status" type="button" class="btn btn-secondary btn-sm" @click="updateQuery({status:null,page:null})">Clear status filter</button>
    </div>
    <template v-else>
      <div class="wr-scroll" role="region" :aria-label="list ? 'Campaign delivery results' : 'Message delivery results'">
        <table v-if="list" class="wr-campaigns">
          <thead><tr>
            <th scope="col">Campaign</th>
            <th v-for="{ key, icon } in metrics" :key="key" scope="col" :class="key"><span><component :is="icon" :size="14" />{{ statuses[key] }}</span></th>
            <th scope="col" title="Share of delivered messages marked as read">Read rate</th>
          </tr></thead>
          <tbody><tr v-for="c in rows" :key="c.id">
            <th scope="row">
              <RouterLink class="wr-subject" :to="campaignLink(c.id)">
                <span class="wr-portrait"><Megaphone :size="18" /></span>
                <span><bdi>{{ c.subject || 'Campaign #' + c.id }}</bdi><small>#{{ c.id }} · {{ when(c.created_at) }}</small></span>
                <ChevronRight class="wr-open" :size="16" />
              </RouterLink>
            </th>
            <td v-for="{ key } in metrics" :key="key" :data-label="statuses[key]" :class="{ 'wr-issue':key === 'failed' && c.delivery?.failed > 0 }">{{ number(c.delivery?.[key]) }}</td>
            <td class="wr-rate-col">
              <div class="wr-rate-cell">
                <span>Read rate</span>
                <div aria-hidden="true"><i :style="{ width:(readRate(c.delivery) * 100) + '%' }"></i></div>
                <strong>{{ rateLabel(c.delivery) }}</strong>
              </div>
            </td>
          </tr></tbody>
        </table>
        <table v-else class="wr-messages">
          <thead><tr><th scope="col">Recipient</th><th scope="col">Message</th><th scope="col">Latest status</th><th scope="col">Recorded</th></tr></thead>
          <tbody><tr v-for="m in rows" :key="m.id">
            <th scope="row">
              <div class="wr-recipient">
                <span class="wr-portrait"><UserRound :size="17" /></span>
                <span><bdi dir="ltr">{{ recipient(m) }}</bdi><small v-if="m.recipient_masked"><LockKeyhole :size="11" /> Masked sample</small></span>
              </div>
            </th>
            <td>
              <bdi class="wr-template">{{ m.template_name || (m.kind === 'text' ? 'Text message' : m.kind || 'Message') }}</bdi>
              <div v-if="m.body || (m.campaign_id && !campaignId)" class="wr-actions">
                <RouterLink v-if="m.campaign_id && !campaignId" :to="campaignLink(m.campaign_id)"><Megaphone :size="13" /> Campaign #{{ m.campaign_id }}</RouterLink>
                <details v-if="m.body" class="wr-body"><summary>Message text<ChevronDown :size="13" /></summary><p dir="auto">{{ m.body }}</p></details>
              </div>
            </td>
            <td>
              <span class="wr-state" :class="m.status">
                <component :is="statusIcons[m.status] || CircleHelp" :size="15" :stroke-width="2.4" />{{ statuses[m.status] || 'Unknown' }}
              </span>
              <small v-if="m.status === 'failed' && reason(m)" class="wr-reason">{{ reason(m) }}</small>
            </td>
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
.wr {
  --wr-pad: 21px;
  --wr-green:var(--green,var(--positive-ink));
  --wr-mint:var(--tint,var(--positive-bg));
  --wr-meter:#0caf7b;
  display:grid;
  grid-template-columns:minmax(0,1fr) auto auto;
  align-items:center;
  min-width:0;
  color:var(--text);
  padding-block-start:17px;
  border-radius:15px;
  font-variant-numeric:tabular-nums;
  container:report / inline-size;
}
.adm-dark .wr { --wr-meter:#48d3a8; }
.wr > * { grid-column:1 / -1; min-width:0; }
.wr a { color:var(--primary-ink); }
.wr svg { flex-shrink:0; }
.wr-header,.wr-heading,.wr-back,.wr-actions,.wr-actions a,.wr-state,.wr-recipient,.wr-subject,.wr-meta,.wr-meta span,.wr summary,.wr-pagination,.wr-pagination>div,.wr-pagination label { display:flex; align-items:center; gap:7px; }
.wr-header { padding-inline:var(--wr-pad); justify-content:space-between; gap:12px; }
.wr-recent .wr-header { display:contents; }
.wr-recent .wr-heading { grid-column:1; grid-row:1; padding-inline-start:var(--wr-pad); }
.wr-recent .wr-refresh { grid-column:3; grid-row:1; margin-inline:10px var(--wr-pad); }
.wr-heading { gap:10px; min-width:0; flex-wrap:wrap; }
.wr h2,.wr h3 { margin:0; line-height:1.35; font-size:18px; letter-spacing:-.35px; font-weight:680; overflow-wrap:anywhere; }
.wr h3 { font-size:16px; }
.wr-count { background:var(--wr-mint); color:var(--wr-green); padding:2px 9px; font-size:12px; font-weight:650; border-radius:20px; }
.wr-subheading { grid-column:1; padding-inline-start:var(--wr-pad); }
.wr-tools { grid-column:2 / -1; position:relative; margin-inline-end:var(--wr-pad); }
.wr-recent .wr-tools { grid-column:2; grid-row:1; margin-inline-end:0; }
.wr-tools svg { position:absolute; top:50%; transform:translateY(-50%); pointer-events:none; color:var(--text-secondary); }
.wr-tools svg:first-child { inset-inline-start:11px; }
.wr-tools svg:last-child { inset-inline-end:10px; }
.wr select { font:inherit; font-size:13px; color:var(--text); background:var(--surface); border:1px solid var(--border); border-radius:9px; padding:7px; height:36px; }
.wr-tools select { appearance:none; padding-inline:34px; cursor:pointer; width:175px; text-overflow:ellipsis; }
.wr-tools select:has(option[value=pending]:checked) { width:260px; }
#app .app .wr-refresh { min-height:36px; padding-inline:13px; flex-shrink:0; }
.wr-back { width:fit-content; margin:0 var(--wr-pad) 14px; font-size:13px; font-weight:600; }
.wr-meta,.wr-note,.wr-guide p { color:var(--text-muted); font-size:13px; line-height:1.55; }
.wr-meta { margin:9px var(--wr-pad) 0; flex-wrap:wrap; gap:8px 21px; }
.wr-totals { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); margin:18px var(--wr-pad) 8px; border:1px solid var(--border); border-radius:12px; overflow:hidden; }
.wr-totals div { padding:17px; }
.wr-totals div+div { border-inline-start:1px solid var(--border); }
.wr-totals dt,.wr-counts dt { color:var(--text-secondary); font-size:13px; font-weight:500; }
.wr-totals dt,.wr thead span { display:flex; align-items:center; gap:7px; }
.wr-totals dd { font-size:25px; line-height:1.25; font-weight:680; margin:7px 0 0; letter-spacing:-.6px; overflow-wrap:anywhere; }
.wr-totals .wr-rate { color:var(--wr-green); background:var(--wr-mint); display:grid; grid-template-columns:1fr auto; align-items:center; }
.wr-rate dt { color:inherit; }
.wr-rate svg { width:43px; height:43px; grid-column:2; grid-row:1 / 3; transform:rotate(-90deg); }
.wr-rate circle { stroke:var(--wr-meter); fill:none; stroke-width:4; }
.wr-rate circle:first-child { opacity:.2; }
.wr-note { margin:5px var(--wr-pad); }
.wr-counts { display:flex; flex-wrap:wrap; gap:8px 26px; margin:8px var(--wr-pad); }
.wr-counts div { display:flex; align-items:baseline; gap:8px; }
.wr-counts dd { font-weight:650; font-size:13px; }
.wr-guide { border-bottom:1px solid var(--border); padding:5px var(--wr-pad) 15px; margin-block-end:17px; }
.wr summary { cursor:pointer; font-size:12px; font-weight:550; color:var(--text-secondary); width:fit-content; min-height:24px; list-style:none; }
.wr summary::-webkit-details-marker { display:none; }
.wr details[open] summary svg:last-child { transform:rotate(180deg); }
.wr summary:focus-visible { outline:2px solid var(--primary-ink); outline-offset:2px; }
.wr-guide summary { color:var(--primary-ink); font-size:13px; }
.wr-guide p { max-width:78ch; margin:9px 0; }
.wr-guide .wr-counts { margin-inline:0; }
.wr-empty { display:grid; justify-items:center; text-align:center; gap:13px; margin-top:17px; border-top:1px solid var(--border); padding:48px 20px; color:var(--text-secondary); font-size:14px; }
.wr-empty svg { color:var(--wr-green); }
.wr-empty[role=alert] svg { color:var(--danger-ink); }
.wr-scroll { margin-top:17px; border-top:1px solid var(--border); }
.wr table { table-layout:fixed; font-size:13px; }
#app .app .wr :is(th,td) { text-align:start; vertical-align:middle; padding:12px 10px; overflow-wrap:anywhere; }
#app .app .wr :is(th,td):where(:first-child) { padding-inline-start:var(--wr-pad); }
#app .app .wr :is(th,td):where(:last-child) { padding-inline-end:var(--wr-pad); }
#app .app .wr thead th { color:var(--text-secondary); font-size:12px; padding-block:11px; }
#app .app .wr tbody th { font-weight:600; font-size:13px; color:var(--text); background:transparent; }
.wr small { display:block; margin-top:3px; color:var(--text-muted); font-size:12px; font-weight:400; line-height:1.4; }
.wr-portrait { flex-shrink:0; width:35px; height:35px; display:grid; place-items:center; color:var(--wr-green); background:var(--wr-mint); border-radius:10px; }
.wr-recipient,.wr-subject { gap:11px; }
.wr-recipient .wr-portrait { border-radius:50%; background:var(--bg-subtle); color:var(--text-muted); }
.wr-recipient small { display:flex; align-items:center; gap:4px; font-size:11.5px; }
.wr-messages th:first-child { width:25%; }
.wr-messages th:nth-child(3) { width:19%; }
.wr-messages th:last-child { width:21%; }
.wr-template { display:block; font-weight:550; }
.wr-actions { gap:0 15px; flex-wrap:wrap; margin-top:2px; }
.wr-actions :is(a,summary) { font-size:12px; font-weight:500; gap:5px; }
.wr-actions a { min-height:24px; }
.wr summary:hover,.wr a:not(.wr-subject):hover { text-decoration:underline; text-underline-offset:3px; color:var(--primary-ink); }
.wr-body[open] { width:100%; }
.wr-body p { white-space:pre-wrap; margin:7px 0; padding:11px 13px; line-height:1.55; background:var(--wr-mint); border-radius:10px; border-start-start-radius:1px; }
.wr-state { width:fit-content; max-width:100%; gap:5px; padding:4px 10px; border-radius:12px; font-size:12px; font-weight:600; line-height:1.4; color:var(--text-secondary); background:var(--bg-subtle); }
.wr-state.pending { color:var(--warning-ink); background:var(--warning-bg); }
.wr-state.delivered { color:var(--wr-green); background:var(--wr-mint); }
.wr-state.read { color:var(--info-ink); background:var(--info-bg); }
.wr-state.failed { color:var(--danger-ink); background:var(--danger-bg); }
.wr .wr-reason { color:var(--danger-ink); font-size:12px; margin-top:5px; }
.wr time { color:var(--text-secondary); font-size:12.5px; }
.wr-campaigns th:first-child { width:34%; }
.wr-campaigns th:last-child { width:24%; }
.wr-campaigns tr { position:relative; }
.wr a.wr-subject { color:var(--text); }
.wr-subject::after { content:""; position:absolute; inset:0; }
.wr a.wr-subject:hover,.wr a.wr-subject:focus-visible { color:var(--primary-ink); }
.wr-open { position:absolute; inset-inline-end:var(--wr-pad); color:var(--text-muted); }
.wr-campaigns td { font-weight:550; }
.wr .delivered svg { color:var(--wr-green); }
.wr .sent svg { color:var(--text-secondary); }
.wr .read svg { color:var(--info-ink); }
.wr .failed svg,.wr .wr-issue { color:var(--danger-ink); }
.wr-rate-cell { display:flex; align-items:center; gap:9px; margin-inline-end:28px; }
.wr-rate-cell span { display:none; }
.wr-rate-cell div { flex:1; background:var(--border); height:6px; border-radius:6px; overflow:hidden; }
.wr-rate-cell i { display:block; height:100%; background:var(--wr-meter); border-radius:inherit; }
.wr-rate-cell strong { min-width:6ch; text-align:end; font-weight:600; }
.wr-pagination { justify-content:space-between; flex-wrap:wrap; gap:12px; padding:15px var(--wr-pad); font-size:12px; color:var(--text-muted); }
.wr-pagination>div { flex-wrap:wrap; }
.wr-pagination label { margin-inline-end:10px; }
.wr-pagination select { width:auto; }
.wr :is(.wr-pagination,.wr-back):dir(rtl) svg, .wr .wr-open:dir(rtl) { transform:scaleX(-1); }
@media (prefers-reduced-motion:no-preference) {
  .wr-spin { animation:wr-spin 1s linear infinite; }
  @keyframes wr-spin { to { transform:rotate(360deg); } }
}
@container report (max-width:1000px) {
  .wr-totals div { padding:13px; }
  .wr-totals dd { font-size:21px; }
  .wr-rate svg { display:none; }
  .wr-campaigns thead svg,.wr-recipient .wr-portrait { display:none; }
  .wr-campaigns th:first-child { width:33%; }
  .wr-campaigns th:last-child { width:23%; }
  .wr-messages th:first-child { width:23%; }
  .wr-messages th:nth-child(3) { width:20%; }
}
@container report (max-width:750px) {
  .wr > * { --wr-pad:16px; }
  .wr-totals { grid-template-columns:repeat(4,minmax(0,1fr)); }
  .wr-totals .wr-rate { grid-column:1 / -1; grid-template-columns:1fr auto auto; gap:10px; border-inline-start:none; border-top:1px solid var(--border); padding-block:10px; }
  .wr-rate dd { margin-top:0; font-size:18px; }
  .wr-rate svg { display:block; width:28px; height:28px; grid-column:3; grid-row:1; }
  .wr table,.wr tbody { display:block; }
  .wr thead { position:absolute; width:1px; height:1px; clip-path:inset(50%); overflow:hidden; }
  .wr tbody tr { display:grid; gap:9px 12px; border-bottom:1px solid var(--border); padding:15px var(--wr-pad); }
  #app .app .wr tbody :is(th,td) { padding:0; width:auto; border-bottom:none; }
  .wr-messages tbody tr { grid-template-columns:minmax(0,1fr) minmax(auto,43%); align-items:start; }
  .wr-recipient .wr-portrait { display:grid; width:31px; height:31px; }
  .wr-recipient { gap:8px; }
  .wr-messages td:nth-child(2) { grid-row:2; grid-column:1 / -1; }
  .wr-messages td:nth-child(3) { grid-row:1; grid-column:2; }
  .wr-messages td:nth-child(4) { grid-column:1 / -1; }
  .wr-messages time { font-size:12px; color:var(--text-muted); }
  .wr-messages .wr-state { margin-inline-start:auto; }
  .wr-actions :is(a,summary) { min-height:30px; }
  .wr-campaigns tbody tr { grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px 5px; }
  .wr-campaigns tbody th { grid-column:1 / -1; }
  .wr-subject { padding-inline-end:23px; }
  .wr-campaigns td::before { display:block; content:attr(data-label); color:var(--text-muted); font-size:11px; margin-bottom:3px; }
  .wr-campaigns td.wr-rate-col { grid-column:1 / -1; }
  .wr-rate-cell { margin:0; }
  .wr-rate-cell span { display:block; color:var(--text-secondary); font-size:12px; }
  .wr-pagination>div { width:100%; }
  .wr-pagination label { margin-inline-end:auto; }
  #app .app .wr-pagination button,.wr-pagination select { min-height:40px; }
}
@container report (max-width:580px) {
  .wr-recent .wr-heading { grid-column:1 / 3; }
  .wr-recent .wr-tools,.wr-tools { grid-column:1 / -1; grid-row:auto; margin:13px var(--wr-pad) 0; }
  .wr-tools select,.wr-tools select:has(option[value=pending]:checked) { width:100%; height:41px; }
  .wr-subheading { grid-column:1 / -1; }
  .wr-refresh span { display:none; }
  #app .app .wr-refresh { min-height:40px; width:40px; padding:0; }
  .wr-totals { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .wr-totals div:nth-child(3) { border-inline-start:none; }
  .wr-totals div:nth-child(n+3) { border-top:1px solid var(--border); }
  .wr-counts { display:grid; }
  .wr-counts div { justify-content:space-between; }
  .wr-pagination>div { justify-content:space-between; gap:5px; }
  .wr-pagination label { flex-basis:100%; justify-content:space-between; margin-bottom:8px; }
  #app .app .wr-pagination button { padding:0; min-width:38px; }
}
@container report (max-width:360px) {
  .wr > * { --wr-pad:12px; }
  .wr-recipient .wr-portrait { display:none; }
  .wr-campaigns tbody tr { grid-template-columns:0.85fr 1.3fr .85fr .85fr; }
  .wr-totals div { padding:10px; }
  #app .app .wr-pagination button { min-width:34px; }
}
</style>
