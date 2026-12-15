<script setup>
/**
 * ManageRequests.vue — a dedicated host page for working through join requests, off the
 * event page so a flood of requests never buries the bracket / event details. Shared by
 * games, hangouts AND tournaments (all `hosted_games` rows). Filter + search make a big
 * pile manageable; accept/decline/remove mirror the inline actions they replaced.
 */
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRoute } from 'vue-router'
import { customer, isCustomer, selectedCountry } from '../../lib/customerSession.js'
import { loadGame, loadGameRequests, respondToRequest, markAttendance, acceptAllRequests, addGameParticipant, inviteGameParticipant } from '../../customer/apiGames.js'
import EventInviteLinks from '../components/EventInviteLinks.vue'
import { totalGames } from '../../customer/bracket.js'
import { meetupState } from '../../customer/meetup.js'
import { pushToast } from '../../lib/toast.js'
import { useConfirm } from '../../lib/confirm.js'
import { useSeo } from '../../lib/seo.js'
import PhoneInput from '../components/PhoneInput.vue'
import FormAnswers from '../../components/FormAnswers.vue'
import WhatsappIcon from '../../components/WhatsappIcon.vue'
import { ArrowLeft, Users, Check, X, Phone, Search, Trophy, Clock, UserCheck, UserX, Star, Plus, ShieldCheck, Mail, Send, CreditCard, Banknote, Copy, RefreshCw } from 'lucide-vue-next'

const route = useRoute()
const confirm = useConfirm()
useSeo({ title: 'Manage participants', noindex: true, path: route.path })

const game = ref(null)
const instantPaid = computed(() => Number(game.value?.payment_model_version) === 2)
const requests = ref([])
const loading = ref(true)
const err = ref('')
const busyId = ref('')
const fStatus = ref('pending')   // default to the ones that need action
const q = ref('')
const adding = ref(false), addBusy = ref(false), addError = ref('')
const inviteTarget = ref(null), channel = ref('email'), contact = ref({email:'',phone:''})
const countryIso = computed(() => selectedCountry.value?.iso_code || (navigator.language?.split('-')[1]) || '')
async function openAdd() {
  addBusy.value=true; err.value=''
  try {
    const result=await addGameParticipant(game.value.id,{request_key:crypto.randomUUID()})
    if(result.error){err.value=result.error;return}
    requests.value=await loadGameRequests(game.value.id);fStatus.value='accepted'
    pushToast('Place added. Invite your player when ready.')
  } finally {addBusy.value=false}
}
function openInvite(player) {inviteTarget.value=player;contact.value={email:'',phone:''};channel.value='email';addError.value='';adding.value=true;nextTick(()=>document.getElementById('invite-title')?.focus())}
async function sendInvite() {
  const payload={email:channel.value!=='whatsapp'?contact.value.email.trim():'',phone:channel.value!=='email'?contact.value.phone.replace(/[^+0-9]/g,''):''}
  if ((!payload.email && channel.value!=='whatsapp') || (!payload.phone && channel.value!=='email')) {addError.value='Enter the contact details below.';return}
  if (payload.phone && !/^\+[1-9][0-9]{6,14}$/.test(payload.phone)) {addError.value='Enter a valid number including its country code.';return}
  addBusy.value=true;addError.value=''
  try {
    const result=await inviteGameParticipant(game.value.id,inviteTarget.value.id,payload)
    if(result.error){addError.value=result.error;return}
    requests.value=await loadGameRequests(game.value.id);adding.value=false;pushToast('Invitation queued. Check delivery below the player.')
  } finally {addBusy.value=false}
}
function trapInviteFocus(event) {
  const items=[...event.currentTarget.querySelectorAll('button:not(:disabled),input:not(:disabled),[tabindex="0"]')].filter(el=>el.getClientRects().length)
  if (!items.length) return
  const first=items[0],last=items[items.length-1]
  if (event.shiftKey && (document.activeElement===first || document.activeElement.id==='invite-title')) {event.preventDefault();last.focus()}
  else if (!event.shiftKey && document.activeElement===last) {event.preventDefault();first.focus()}
}
async function copyInvite(player) {
  try { await navigator.clipboard.writeText(`${location.origin}/games/${game.value.id}?invite=${encodeURIComponent(player.invitation_code)}`);pushToast('Private invitation link copied') }
  catch {err.value='Could not copy. Use the invitation code shown on the player.'}
}
function money(value, currency=game.value?.currency) { return `${currency || ''} ${Number(value || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}` }
const paidTotal=computed(()=>accepted.value.reduce((n,r)=>n+Number(r.amount_paid||0),0))
const arrivalTotal=computed(()=>accepted.value.filter(r=>!r.host_added).reduce((n,r)=>n+Number(r.arrival_due||0),0))
const placesHeld=computed(()=>awaitingPayment.value.filter(r=>r.seat_reserved_until && new Date(r.seat_reserved_until)>new Date()).length)

const isTournament = computed(() => game.value?.game_type === 'tournament')
// Accurate type label, matching GameCard / GameDetail (game_type 'event' = hangout).
const typeLabel = computed(() => game.value?.game_type === 'tournament' ? 'Tournament' : game.value?.game_type === 'event' ? 'Hangout' : 'Game')
const typeWord = computed(() => typeLabel.value.toLowerCase())
const isHost = computed(() => isCustomer.value && game.value && customer.value.id === game.value.host_customer_id)
const backPath = computed(() => game.value ? (isTournament.value ? `/tournaments/${game.value.id}` : `/games/${game.value.id}`) : '/my-games')
const unitLabel = computed(() => isTournament.value ? 'teams' : 'players')
const cap = computed(() => Number(isTournament.value ? (game.value?.num_teams || game.value?.max_players) : game.value?.max_players) || 0)

const pending = computed(() => requests.value.filter(r => r.status === 'pending'))
const awaitingPayment = computed(() => requests.value.filter(r => r.status === 'payment_pending'))
const accepted = computed(() => requests.value.filter(r => r.status === 'accepted'))
const rejected = computed(() => requests.value.filter(r => r.status === 'rejected'))
const waitlisted = computed(() => requests.value.filter(r => r.status === 'waitlisted'))
const capFull = computed(() => cap.value > 0 && accepted.value.length + placesHeld.value >= cap.value)

const TABS = computed(() => {
  if (instantPaid.value) return [
    { key:'pending',label:'Needs approval',n:pending.value.length },
    { key:'accepted',label:'Confirmed',n:accepted.value.length },
    { key:'payment_pending',label:'Awaiting payment',n:awaitingPayment.value.length },
    ...(waitlisted.value.length ? [{key:'waitlisted',label:'Waitlist',n:waitlisted.value.length}] : []),
    {key:'rejected',label:'Removed',n:rejected.value.length},
    {key:'all',label:'All',n:requests.value.length},
  ]
  const t = [
    { key: 'pending', label: 'Pending', n: pending.value.length },
    { key: 'accepted', label: 'Confirmed', n: accepted.value.length },
    { key: 'rejected', label: 'Declined', n: rejected.value.length },
  ]
  if (waitlisted.value.length) t.splice(2, 0, { key: 'waitlisted', label: 'Waitlist', n: waitlisted.value.length })
  t.push({ key: 'all', label: 'All', n: requests.value.length })
  return t
})

const shown = computed(() => {
  const term = q.value.trim().toLowerCase()
  return requests.value
    .filter(r => fStatus.value === 'all' || r.status === fStatus.value)
    .filter(r => !term || (r.joiner_name || '').toLowerCase().includes(term) || (r.joiner_message || '').toLowerCase().includes(term))
})

// Attendance marking unlocks once the event is live/ended.
const lifeState = computed(() => meetupState(game.value, accepted.value.length))
const attendanceMode = computed(() => ['active', 'archived'].includes(lifeState.value))

async function load() {
  loading.value = true; err.value = ''
  game.value = await loadGame(route.params.id)
  if (game.value) {
    requests.value = await loadGameRequests(game.value.id)
    if (instantPaid.value && !pending.value.length && fStatus.value === 'pending') fStatus.value = 'accepted'
  }
  loading.value = false
}

async function setAttendance(req, showed) {
  busyId.value = req.id
  const { error } = await markAttendance(req.id, showed)
  busyId.value = ''
  if (error) { err.value = error; return }
  requests.value = await loadGameRequests(game.value.id)
}
onMounted(load)
watch(() => route.params.id, load)
watch(() => customer.value?.id, load)

function playerContact(player) {
  const digits = String(player.joiner_whatsapp || player.joiner_phone || '').replace(/\D/g, '')
  if (digits.length < 7 || digits.length > 15) return ''
  return player.joiner_whatsapp ? 'https://wa.me/' + digits : 'tel:+' + digits
}

async function decide(req, status) {
  if (instantPaid.value && !req.private_invite && status === 'accepted') return
  if (req.payment_status === 'paid' && status === 'rejected') return
  if (req.private_invite && status === 'rejected') {
    const removing = req.status === 'accepted'
    if (!(await confirm({title: removing ? 'Remove this player?' : 'Decline this request?', message: 'This player won’t be able to reuse the same private link.', confirmText: removing ? 'Remove player' : 'Decline', cancelText:'Go back'}))) return
  } else if (req.host_added && status === 'rejected' && !(await confirm({title:'Remove this place?',message:'The invitation will stop working and a place will open for another player.',confirmText:'Remove place',cancelText:'Keep player'}))) return
  busyId.value = req.id
  const { error } = await respondToRequest(req.id, status)
  busyId.value = ''
  if (error) { err.value = error; return }
  err.value = ''
  requests.value = await loadGameRequests(game.value.id)
}

// Bulk-accept every pending request (two-tap confirm to avoid an accidental flood).
const confirmAll = ref(false)
const acceptAllBusy = ref(false)
async function acceptAll() {
  if (!confirmAll.value) { confirmAll.value = true; return }
  confirmAll.value = false
  acceptAllBusy.value = true
  err.value = ''
  const res = await acceptAllRequests(game.value.id)
  acceptAllBusy.value = false
  if (res.error) { err.value = res.error; return }
  requests.value = await loadGameRequests(game.value.id)
  if (res.full) { err.value = `All ${cap.value} spots are already filled — remove someone or raise "max ${unitLabel.value}" first.`; return }
  if (res.leftover > 0) pushToast(`Accepted ${res.accepted} — ${res.leftover} left pending (over the ${cap.value}-${isTournament.value ? 'team' : 'player'} cap).`)
  else pushToast(`Accepted all ${res.accepted} ${unitLabel.value} ✓`)
}

function waLink(num) { return 'https://wa.me/' + String(num || '').replace(/[^\d]/g, '') }
const PILL = { pending: 'rp-pending', payment_pending:'rp-pending', accepted: 'rp-accepted', rejected: 'rp-rejected', waitlisted: 'rp-pending' }
</script>

<template>
  <div class="mrq">
    <router-link :to="backPath" class="cback"><ArrowLeft :size="16" /> Back to game</router-link>
    <p v-if="loading" class="mrq-empty">Loading players…</p>
    <p v-else-if="!game || !isHost" class="mrq-empty">Only the host can manage this game.</p>
    <template v-else>
      <header class="mrq-head">
        <div><h1>Manage participants</h1><p>{{ game.title || game.sport }}</p></div>
        <button class="quiet" aria-label="Refresh" @click="load"><RefreshCw :size="16" /> Refresh</button>
      </header>
      <section class="roster-overview" aria-label="Player and payment totals">
        <div class="confirmed">
          <span><Users :size="18" /> Confirmed players</span>
          <strong>{{ accepted.length }} <small>/ {{ cap }}</small></strong>
        </div>
        <div class="paid">
          <span><CreditCard :size="18" /> Paid online</span>
          <strong>{{ money(paidTotal) }}</strong>
        </div>
        <div class="arrival">
          <span><Banknote :size="18" /> Due on arrival</span>
          <strong>{{ money(arrivalTotal) }}</strong>
        </div>
      </section>
      <section class="mrq-add" v-if="game.status!=='cancelled' && lifeState!=='archived'">
        <div><h2>Your own players</h2><p>Add a free place or share an invitation.</p></div>
        <div class="mrq-invite-actions">
          <EventInviteLinks v-if="instantPaid && !isTournament && !game.payment_summary?.manual_only && !['locked','active'].includes(lifeState)" :key="game.id" :game-id="game.id" />
          <button class="quiet" :disabled="capFull || addBusy" @click="openAdd"><Plus :size="18" /> {{ addBusy?'Adding…':'Add player' }}</button>
        </div>
      </section>
      <p v-if="waitlisted.length || placesHeld" class="waitlist-note"><Clock :size="16" /> {{ waitlisted.length }} waiting · {{ placesHeld }} places held for payment <span>When a place opens, the next player gets 30 minutes to pay.</span></p>
      <p v-if="err" class="error" role="alert">{{err}}</p>
      <section class="roster-list">
        <div class="roster-tools"><div class="mrq-tabs"><button v-for="tab in TABS" :key="tab.key" :class="{on:fStatus===tab.key}" :aria-pressed="fStatus===tab.key" @click="fStatus=tab.key">{{tab.label}} <span>{{tab.n}}</span></button></div><label class="mrq-search"><Search :size="17"/><input v-model="q" type="search" aria-label="Search players" placeholder="Search players"/></label></div>
        <div v-if="!shown.length" class="mrq-empty"><Users :size="28"/><p>{{q?'No matching players.':'No players in this view yet.'}}</p></div>
        <article v-for="r in shown" :key="r.id" class="player-row">
          <div class="player-main"><span class="player-avatar" :class="{manual:r.host_added}"><Users :size="20"/></span><div><strong>{{r.joiner_name || 'Player'}}</strong><div class="player-tags"><span class="status" :class="r.status">{{r.status==='pending'?'Needs approval':r.status==='accepted'?'Confirmed':r.status==='rejected'?'Removed':r.status==='payment_pending'?'Awaiting payment':r.status}}</span><span v-if="r.host_added">{{ r.private_invite ? 'Private link · Free' : 'Added by you · Free' }}</span></div></div></div>
          <div v-if="!r.host_added" class="player-money"><div><span>Paid online</span><b>{{money(r.amount_paid,r.currency)}}</b></div><div v-if="r.status==='accepted' || r.status==='payment_pending'"><span>Due on arrival</span><b class="arrival-text">{{money(r.arrival_due,r.currency)}}</b></div><div v-if="r.payment_status==='refunded'"><span>Refunded</span><b>{{money(r.amount_refunded,r.currency)}}</b></div><span v-else-if="r.payment_status==='refund_pending'" class="refund-pending">Refund processing</span></div>
          <div class="player-actions">
            <button v-if="r.host_added && r.status==='accepted' && !r.invitation_code && !r.invitation_claimed" class="primary compact" @click="openInvite(r)"><Send :size="15"/> Invite</button>
            <button v-if="r.invitation_code" class="quiet" @click="copyInvite(r)"><Copy :size="15"/> Copy invite</button>
            <div v-if="r.status==='accepted' && r.payment_status==='paid'" class="paid-player-help">
              <a v-if="playerContact(r)" :href="playerContact(r)" target="_blank" rel="noopener noreferrer">Contact player</a>
              <small>Ask the player to choose <b>Leave event</b> in their account.</small>
            </div>
            <button v-else-if="r.status==='accepted'" class="remove" :disabled="busyId===r.id" @click="decide(r,'rejected')"><X :size="15"/> Remove</button>
            <template v-if="(!instantPaid || r.private_invite) && r.status==='pending'"><button class="primary compact" :disabled="busyId===r.id || capFull" @click="decide(r,'accepted')">Approve</button><button class="remove" :disabled="busyId===r.id" @click="decide(r,'rejected')">Decline</button><small v-if="capFull">All spots are filled or held.</small></template>
          </div>
          <div v-if="r.invitation_code" class="invite-code"><span>Private code</span><code>{{r.invitation_code}}</code><span v-for="(state,channelName) in r.invitation_delivery" :key="channelName" v-show="state!=='not_requested'">{{channelName==='email'?'Email':'WhatsApp'}}: {{({pending:'Queued',sending:'Sending',sent:'Sent',preview:'Preview · not sent',needs_review:'Needs attention'})[state] || state}}</span></div>
          <div v-if="r.status==='accepted' && attendanceMode" class="attendance"><span>Attendance</span><button :class="{selected:r.attended===true}" :disabled="busyId===r.id" @click="setAttendance(r,true)"><UserCheck :size="15"/> Arrived</button><button :class="{selected:r.attended===false}" :disabled="busyId===r.id" @click="setAttendance(r,false)">No-show</button></div>
        </article>
      </section>
    </template>
    <Teleport to="body"><div v-if="adding" class="invite-overlay" @click.self="!addBusy && (adding=false)" @keydown.esc="!addBusy && (adding=false)" @keydown.tab="trapInviteFocus"><section class="invite-dialog" role="dialog" aria-modal="true" aria-labelledby="invite-title"><header><span class="invite-icon"><Send :size="22"/></span><button class="quiet" aria-label="Close invitation" :disabled="addBusy" @click="adding=false"><X :size="20"/></button></header><h2 id="invite-title" tabindex="-1">Invite your player</h2><p>{{inviteTarget?.joiner_name}} · free place</p><form @submit.prevent="sendInvite"><fieldset><legend>Send invitation by</legend><label v-for="option in ['email','whatsapp','both']" :key="option" :class="{selected:channel===option}"><input v-model="channel" type="radio" :value="option"/>{{option==='email'?'Email':option==='whatsapp'?'WhatsApp':'Both'}}</label></fieldset><label v-if="channel!=='whatsapp'" class="contact-field">Email<input v-model="contact.email" required type="email" placeholder="player@example.com" :aria-invalid="!!addError"/></label><div v-if="channel!=='email'" class="contact-field"><label for="invite-phone">WhatsApp number</label><PhoneInput v-model="contact.phone" input-id="invite-phone" :default-iso="countryIso" :invalid="!!addError" described-by="invite-error"/></div><p v-if="addError" id="invite-error" class="error" role="alert">{{addError}}</p><p class="invite-help"><ShieldCheck :size="16"/> A private code confirms this place. No checkout.</p><footer><button type="button" class="quiet" :disabled="addBusy" @click="adding=false">Cancel</button><button class="primary" :disabled="addBusy"><Send :size="16"/> {{addBusy?'Sending…':'Send invitation'}}</button></footer></form></section></div></Teleport>
  </div>
</template>
<style scoped>
.paid-player-help{display:grid;gap:4px;max-width:24ch;line-height:1.45;color:var(--text-muted)}
.mrq-invite-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.mrq-invite-actions :deep(.invite-open){width:auto}
@media(max-width:650px){.mrq-invite-actions{width:100%}.mrq-invite-actions>*{flex:1 1 auto;min-height:44px}}
.mrq{max-width:1080px;margin:0 auto;padding-bottom:40px;color:var(--text)}
.cback{display:inline-flex;align-items:center;gap:7px;color:var(--brand-ink);text-decoration:none;font-size:13px;font-weight:650;min-height:44px;margin:0 0 12px}
.mrq-head{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:24px}
h1{font-size:30px;letter-spacing:-.7px;margin:0 0 6px}
h2{font-size:17px;margin:0 0 6px}
.mrq-head p,.mrq-add p{margin:0;color:var(--text-muted);font-size:14px}
.cback:hover{text-decoration:underline}
.mrq-head>div{min-width:0;overflow-wrap:anywhere}
.roster-overview{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:20px}
.roster-overview>div{display:grid;align-content:start;gap:10px;padding:18px 20px;background:var(--surface);border:1px solid var(--border);border-radius:14px}
.roster-overview span{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;line-height:1.35}
.roster-overview svg{flex-shrink:0}
.confirmed svg{color:var(--brand-ink)}
.roster-overview strong{font-size:24px;line-height:1.2;letter-spacing:-.4px;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.roster-overview small{font-size:16px;color:var(--text-muted)}
.roster-overview .paid{background:var(--success-bg);color:var(--success-ink);border-color:var(--success-border)}
.roster-overview .arrival{background:var(--warning-bg);color:var(--warning-ink);border-color:var(--warning-border)}
.arrival-text,.refund-pending{color:var(--warning-ink)}
.mrq-add{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:20px;border:1px solid var(--border);border-radius:14px;background:var(--surface);margin-bottom:18px}
button{font:inherit;cursor:pointer}
button:disabled{opacity:.5;cursor:default}
.primary,.quiet,.remove,.attendance button{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:42px;padding:10px 15px;border-radius:9px;font-size:13px;font-weight:650;border:1px solid transparent;text-decoration:none}
.primary{background:color-mix(in srgb,var(--brand) 85%,#142132);color:white}
.quiet{background:var(--surface);border-color:var(--border);color:var(--text)}
.remove{color:var(--danger-ink);background:var(--danger-bg);border-color:var(--danger-border)}
.remove:hover:not(:disabled){border-color:var(--danger-ink)}
.compact{padding:8px 12px}
.waitlist-note{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12px;color:var(--text-muted);line-height:1.6;margin:18px 0}
.waitlist-note>span{flex-basis:100%;margin-left:24px}
.roster-list{border:1px solid var(--border);background:var(--surface);border-radius:14px;overflow:hidden}
.roster-tools{padding:18px;border-bottom:1px solid var(--border)}
.mrq-tabs{display:flex;gap:6px;overflow-x:auto;padding-bottom:15px}
.mrq-tabs button{display:flex;align-items:center;gap:7px;white-space:nowrap;border:0;border-radius:8px;padding:9px 11px;font-size:12px;font-weight:650;background:transparent;color:var(--text-muted)}
.mrq-tabs button.on{background:var(--brand-tint,#edf3ff);color:var(--brand-ink)}
.mrq-tabs button span{font-size:12px;font-variant-numeric:tabular-nums}
.mrq-search{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--border);border-radius:8px;color:var(--text-muted)}
.mrq-search input{border:0;outline:0;background:transparent;color:var(--text);font:inherit;font-size:13px;min-width:0;width:100%}
.player-row{display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:16px;align-items:center;padding:22px 20px;border-bottom:1px solid var(--border)}
.player-row:last-child{border-bottom:0}
.player-actions button{min-height:44px}
.player-main{display:flex;gap:12px;align-items:center;min-width:0}
.player-main strong{font-size:14px;overflow-wrap:anywhere}
.player-avatar{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:var(--brand-tint,#edf3ff);color:var(--brand-ink);flex-shrink:0}
.player-tags{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12px;color:var(--text-secondary);margin-top:6px}
.status{font-weight:600;padding:4px 8px;border-radius:6px;background:var(--canvas)}
.player-avatar.manual,.status.accepted,.attendance .selected{background:var(--success-bg);color:var(--success-ink)}
.status.rejected,.error{background:var(--danger-bg);color:var(--danger-ink)}
.status.payment_pending,.status.pending,.status.waitlisted{background:var(--warning-bg);color:var(--warning-ink)}
.player-money{display:flex;flex-wrap:wrap;gap:20px}
.player-money>div{display:grid;gap:5px;font-size:13px}
.player-money span{font-size:11px;color:var(--text-muted)}
.player-actions{grid-column:-2/-1;display:flex;justify-content:flex-end;gap:8px}
.invite-code,.attendance{grid-column:1/-1;display:flex;gap:10px;flex-wrap:wrap;align-items:center;font-size:11px;color:var(--text-muted);padding-left:54px}
.invite-code code{font-size:12px;letter-spacing:1px;color:var(--text);overflow-wrap:anywhere}
.attendance button{min-height:34px;padding:5px 10px;background:var(--canvas);border-color:var(--border);font-size:11px;color:var(--text-muted)}
.attendance .selected{border-color:var(--success-border)}
.error{border:1px solid var(--danger-border);padding:12px;border-radius:8px;font-size:13px}
.mrq-empty{text-align:center;padding:50px 20px;color:var(--text-muted);font-size:14px}
.invite-overlay{position:fixed;inset:0;background:#0b172b88;z-index:3000;display:grid;place-items:center;padding:20px}
.invite-dialog{width:100%;max-width:440px;max-height:calc(100dvh - 40px);overflow:auto;box-sizing:border-box;background:var(--surface,#fff);color:var(--text,#14213a);border-radius:20px;padding:26px;box-shadow:0 24px 80px #0003}
.invite-dialog header{display:flex;justify-content:space-between;align-items:center;margin-bottom:18px}
.invite-icon{display:grid;place-items:center;width:44px;height:44px;background:var(--brand-tint,#edf3ff);color:var(--brand-ink);border-radius:12px}
.invite-dialog h2{font-size:23px}
.invite-dialog p{color:var(--text-muted);font-size:13px;line-height:1.5}
.invite-dialog fieldset{border:0;padding:0;margin:20px 0;display:flex;gap:8px}
.invite-dialog legend{font-size:12px;font-weight:650;margin-bottom:10px}
.invite-dialog fieldset label{flex:1;padding:11px 8px;border:1px solid var(--border);border-radius:8px;font-size:12px;display:flex;gap:5px;align-items:center;cursor:pointer}
.invite-dialog fieldset label.selected{color:var(--brand-ink);background:var(--brand-tint,#edf3ff);border-color:var(--brand-ink)}
.contact-field{display:grid;gap:8px;margin:14px 0;font-size:13px;font-weight:650}
.contact-field>input{font:inherit;color:var(--text);background:var(--surface);border:1px solid var(--border);border-radius:9px;padding:13px;width:100%;box-sizing:border-box}
.contact-field>input[aria-invalid=true]{border-color:#dc2626}
.invite-help{display:flex;gap:8px;align-items:center;padding:12px;background:var(--success-bg,#effaf5);border-radius:8px}
.invite-dialog footer{display:flex;justify-content:flex-end;gap:10px;margin-top:22px}
.mrq :is(button,a,input):focus-visible,.invite-dialog :is(button,input):focus-visible{outline:2px solid var(--brand-ink);outline-offset:3px}
@media(max-width:850px){.player-row{grid-template-columns:1fr auto}
.player-money{grid-column:1/-1;grid-row:2;padding-left:54px}
.roster-overview strong{font-size:20px}
.roster-overview>div{padding:15px 12px}
}
@media(max-width:560px){h1{font-size:25px}
.mrq-head{align-items:flex-start}
.mrq-head>.quiet{font-size:0;padding:10px}
.roster-overview{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}

.roster-overview .confirmed{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between}

.roster-overview>div{padding:13px 10px}
.roster-overview strong{font-size:17px}
.roster-overview span{font-size:12px;gap:5px}
.mrq-add{padding:16px;align-items:flex-start;flex-direction:column}
.mrq-add>.primary{width:100%}
.player-row{display:flex;flex-wrap:wrap;padding:18px 15px;gap:14px}
.player-main{width:100%}
.player-money{padding-left:0;width:100%}
.player-actions{width:100%;justify-content:flex-end;flex-wrap:wrap}
.invite-code,.attendance{padding-left:0}
.invite-dialog{padding:20px}
.invite-dialog fieldset{gap:5px}
.roster-tools{padding:12px}
.mrq-tabs{padding-bottom:12px}
.roster-overview strong small{font-size:12px}
}
@media(max-width:360px){
  .roster-overview span{font-size:11px}
  .roster-overview svg{width:15px}
  .mrq-invite-actions{display:grid;grid-template-columns:1fr}
}
</style>
