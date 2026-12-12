<script setup>
import { ref, onMounted, onBeforeUnmount, computed, watch, nextTick } from 'vue'
import { appBaseUrl } from '../../lib/appBase.js'
import { useRouter, useRoute } from 'vue-router'
import { selectedCity, selectedCountry, customer, isCustomer } from '../../lib/customerSession.js'
import { isWhiteLabel } from '../../lib/brand.js'
import CheckoutRewards from '../components/CheckoutRewards.vue'
import { ensureSignedIn } from '../../lib/authGate.js'
import { useSeo } from '../../lib/seo.js'
useSeo({ title: 'Host a game', description: 'Book a venue, set your available spots and invite players to your game on Bookboll.', path: '/host-game' })
import { loadLocations, loadFacility, loadFacilities, loadListing } from '../../customer/data.js'
import { canModerateCommunity } from '../../lib/communityAccess.js'
import { quoteGameVenue, createGame, gamesEnabled, probeGames, tournamentsEnabled, probeTournaments, hangoutLocationEnabled, probeHangoutLocation, gameConfig, createTournament, courtPaymentPlan, splitCourt, PAY_METHOD_LABEL } from '../../customer/apiGames.js'
import { PLAY_FORMATS } from '../../customer/matchmaking.js'
import { loadDayAvailability, buildDaySlots, holdSlots } from '../../customer/apiBooking.js'
import { hostDraft, saveHostDraft, clearHostDraft } from '../../customer/hostDraft.js'
import { loadCommunity } from '../../customer/community.js'
import { getPrefillPhone, saveCustomerPhone } from '../../customer/customerPhones.js'
import { TEAM_OPTIONS, roundsFor, matchesInRound, totalGames, roundName, fmtTime, consecutiveSlots, normTime, addMinutes } from '../../customer/bracket.js'
import PhoneInput from '../components/PhoneInput.vue'
import EventFeeSummary from '../components/EventFeeSummary.vue'
import HostFlowActions from '../components/HostFlowActions.vue'
import { eventSpotAmounts, suggestedSpotPrice } from '../../lib/eventPayments.js'
import { validateHostBasics } from '../../lib/hostBasics.js'
import { validateHostMedia } from '../../lib/hostMedia.js'
import LiabilityWaiver from '../components/LiabilityWaiver.vue'
import VenueBrowse from '../components/VenueBrowse.vue'
import CustomFormBuilder from '../../components/CustomFormBuilder.vue'
import { ArrowLeft, ArrowRight, Trophy, Gamepad2, Info, Sparkles, Check, MapPin, Clock, UsersRound, Loader, Calendar, Building2, X, Plus, Pencil, Gift, EyeOff, ImagePlus, Copy, Share2, ShieldCheck, CreditCard, Banknote, Zap, RefreshCw, Hourglass, CalendarDays } from 'lucide-vue-next'
import { subcategoriesFor } from '../../lib/venueCategories.js'
import { uploadImage } from '../../lib/imageUpload.js'
import { durationLabel, SLOT_DURATIONS, toMinutes, endMinutes } from '../../lib/slots.js'

// Event duration options for the "Event's duration" dropdown — 15-minute steps (15 min
// up to 8 hours), matching the admin listing form's duration selector. Stored in hours to
// match the rest of the wizard. This is the EVENT length only — independent of the venue
// slots the host books — used only for a hangout at the host's own spot (no venue booking).
const GAME_DURATIONS = SLOT_DURATIONS.map(d => ({ value: d.value / 60, label: d.label }))
function durLabel(h) { return durationLabel(Math.round(h * 60)) }

const router = useRouter()
const route = useRoute()

// Hosting FOR a community (arrived via /host-game?community=<id> from a community's
// Meetups tab). Survives the court-pick round trip via hostDraft.communityId; the
// published event is stamped with community_id so it shows on the community page.
const communityId = ref('')
const communityBlocked = ref('')   // name of a community the viewer tried to host in but may not
const communityName = ref('')
const listPublic = ref(false)   // community event → also list in public Events (opt-in)
function ymd(d) { const z = n => String(n).padStart(2, '0'); return `${d.getFullYear()}-${z(d.getMonth() + 1)}-${z(d.getDate())}` }
const today = ymd(new Date())
function fmtDate(d) { return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) : '' }
const quotedVenue = ref(null)
const pricingVenue = ref(false)
const currency = computed(() => quotedVenue.value?.currency || selectedCountry.value?.currency_code || '')

const type = ref('')        // Choose the audience before selecting a venue.
const step = ref(1)
const signupForm = ref([])  // optional custom sign-up questions for this event
const saving = ref(false)
const err = ref('')
const venues = ref([])

// shared basics
const f = ref({
  title: '', sport: '', skill_level: 'all', description: '', images: [],
  allow_waitlist: true,   // when full, queue joiners for freed spots
  price_per_person: '', max_players: '',   // blank — the host types their own capacity
  manual_participants: [], deposit_per_person: '',
  payment_mode: 'full_online',   // joiners pay in full online, or a host-selected deposit
  approval_mode: 'instant',  // 'review' (host approves each request) | 'instant' (anyone joins until full)
  prize_on: false, prize_places: [{ amount: '' }],   // optional prize pot, split by place (1st, 2nd…)
  lock_minutes_before: 0,    // roster lock: 0 = at start time, else minutes before start
  play_format: '', courts_count: 1, team_size: 2,          // optional live rounds (game day engine)
  // hangout-only: own-spot (no venue), hidden exact location
  spot_mode: '',               // '' = not picked yet (hangouts choose on their own screen) · 'venue' = book a court · 'own' = host's own place
  loc_name: '', loc_address: '', own_date: '', own_start: '',
  hide_location: false,
  host_name: '', host_phone: '', host_whatsapp: '',
  request_deadline: '',   // optional (recommended) cut-off for join requests/applications
})
const titleInput = ref(null), sportInput = ref(null), capacityInput = ref(null), priceInput = ref(null)
const basicsErrors = computed(() => {
  const errors = validateHostBasics(f.value, type.value)
  if (minimumSpotPrice.value > 0 && Number(f.value.price_per_person) < minimumSpotPrice.value) errors.price_per_person = `Set a spot price of at least ${currency.value} ${minimumSpotPrice.value.toFixed(2)}.`
  return errors
})
const hostWaiver = ref(false)   // must agree to the liability waiver before publishing

// ── Event photos (at least one required for games and hangouts): drop/pick → compress → our own storage. First = cover. ──
const imgUploading = ref(false)
const imgError = ref('')
const dropActive = ref(false)
const gFileInput = ref(null)
const descriptionInput = ref(null), photoButton = ref(null), mediaAttempted = ref(false)
const mediaErrors = computed(() => validateHostMedia(f.value, { photosRequired: false }))
function pickGameFiles() { gFileInput.value?.click() }
async function addGameImages(files) {
  if (imgUploading.value) return
  const list = Array.from(files || []).filter(file => file.type?.startsWith('image/'))
  if (!list.length) return
  imgError.value = ''; imgUploading.value = true
  try {
    for (const file of list) {
      const res = await uploadImage(file, 'games')
      if (res.error || !res.url) { imgError.value = res.error || 'The photo could not be uploaded. Please try again.'; break }
      f.value.images.push(res.url)
    }
  } catch {
    imgError.value = 'The photo could not be uploaded. Please try again.'
  } finally {
    imgUploading.value = false
    if (gFileInput.value) gFileInput.value.value = ''
  }
}
function onGameFilesChange(e) { addGameImages(e.target.files) }
function onGameDrop(e) { dropActive.value = false; addGameImages(e.dataTransfer?.files) }
function removeGameImage(i) { f.value.images.splice(i, 1) }

// ── Prize pot: toggle + a row per place (1st, 2nd, 3rd…), total auto-summed ──
function ordinal(n) { const s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]) }
function placeBadge(i) { return i + 1 }
const prizeTotal = computed(() => f.value.prize_on ? f.value.prize_places.reduce((n, p) => n + (Number(p.amount) || 0), 0) : 0)
// Human breakdown for 2+ funded places (a single prize needs no breakdown — the total says it all).
const prizeBreakdown = computed(() => {
  if (!f.value.prize_on) return ''
  const filled = f.value.prize_places.map((p, i) => ({ i, amt: Number(p.amount) || 0 })).filter(p => p.amt > 0)
  if (filled.length < 2) return ''
  return filled.map(p => `${ordinal(p.i + 1)} ${currency.value} ${p.amt.toLocaleString()}`).join(' · ')
})
function togglePrize() { f.value.prize_on = !f.value.prize_on; if (f.value.prize_on && !f.value.prize_places.length) f.value.prize_places = [{ amount: '' }] }
function addPlace() { f.value.prize_places.push({ amount: '' }) }
function removePlace(i) { if (f.value.prize_places.length > 1) f.value.prize_places.splice(i, 1) }


// ── GAME state ──
const cityCourts = ref([])        // every bookable court in the city (browse-able cards)
const gCourt = ref('')            // selected listing id
const gCourtObj = ref(null)       // the full listing row (needed for slot generation)
const gVenue = ref('')            // selected court's location id
const gVenueName = ref('')
const gOwned = ref(false)         // is the venue Bookboll-owned? (→ full online)
const gCourtLoading = ref(false)
const gDate = ref('')
const gSlots = ref([])            // visible (non-past) slots for the day
const gLoading = ref(false)
const gSel = ref([])              // selected block's slots
const gHoldExpiresAt = ref(0)     // epoch ms the game's picked slots are reserved until (0 = none)
// How this court may be paid for (the provider's own settings) and the host's pick.
const payPlan = ref({ methods: [], depositAmount: 0, depositPercentage: 0 })
const payMethod = ref('')
const payLabel = PAY_METHOD_LABEL
// Events per-seat commission — the chosen court's COUNTRY rate (admin-set on the
// Countries page), resolved by the server for the selected court.
const eventConfig = ref({})
const seatPct = computed(() => f.value.payment_mode === 'deposit' ? 30 : 20)
const minimumSpotPrice = computed(() => ownSpot.value ? 0 : Number(eventConfig.value.minimumSpotPrice || 0))
let eventConfigSequence = 0
async function loadEventConfig(listingId = null) {
  const sequence = ++eventConfigSequence
  const config = await gameConfig(listingId, !!communityId.value)
  if (sequence === eventConfigSequence) eventConfig.value = config
  return config
}

// ── TOURNAMENT state ──
const numTeams = ref(0)
// Event/match length is DERIVED from the venue slots the host books — there's no length
// field for games or tournaments. (Only a hangout at the host's OWN spot, which has no
// booking, still uses a manual duration; see gameHours.)
function hoursLabel(h) { return (Number.isInteger(h) ? h : h.toFixed(1)) + ' hr' }
// Minutes from a "HH:MM[:SS]" time — used to infer a match/event length from booked slots.
function toMin(t) { const p = normTime(t).split(':'); return (+p[0]) * 60 + (+p[1]) }
const rounds = ref([])            // [{ games: [{ location_id, courts, listing_id, date, daySlots, loading, slot, err }] }]

// Community meetups may carry their own platform commission rate.
onMounted(async () => {
  // Returning from a court's listing page? Restore the draft FIRST (synchronously) so
  // we land on the right step immediately — the court detail loads in the background.
  // A fresh "Host a meetup for this community" click carries ?community= in the URL
  // (the court-pick round trip returns to a bare /host-game, using the draft instead).
  // On that fresh intent, always start at the type chooser — never let a stale saved
  // draft skip straight into a game.
  if (hostDraft.active && hostDraft.type !== 'game') clearHostDraft()
  const fromCommunity = !!route.query.community
  // Auto-restore ONLY the court-pick round trip (a court/slot was just chosen on
  // a listing page — selectedCourtId is set). A plain visit with a leftover
  // draft shows the CHOOSER first, with a continue-or-start-new banner.
  const dType = (hostDraft.active && !fromCommunity && hostDraft.selectedCourtId) ? hostDraft.type : ''
  const restoring = dType === 'game' || dType === 'event' || dType === 'tournament'
  // capture what we need BEFORE clearing the shared draft
  const pendingCourtId = hostDraft.selectedCourtId
  const pendingDate = hostDraft.gameDate
  const pendingSlots = hostDraft.gameSlots
  const pendingHold = hostDraft.pickHoldExpiresAt || 0
  // Community context: fresh from the URL, or carried through the draft round trip.
  communityId.value = String(route.query.community || hostDraft.communityId || '')
  if (communityId.value) loadCommunity(communityId.value).then(cm => {
    communityName.value = cm?.name || ''
    // Hosting into a community is for its owner, admins and moderators — the
    // API refuses anyone else at publish, so refuse here, where it can still be
    // explained, and fall back to a public event.
    if (cm && isCustomer.value && !canModerateCommunity(cm, customer.value?.id)) {
      communityBlocked.value = cm.name || 'this community'
      communityId.value = ''
      communityName.value = ''
    }
  })
  // Fresh community intent → drop any unrelated stale draft so the chooser is clean.
  if (fromCommunity && hostDraft.active) clearHostDraft()
  // Leftover draft, no pending court pick → offer it on the chooser (don't clear).
  if (hostDraft.active && !dType) { draftAvailable.value = true; type.value = '' }
  loadEventConfig()
  const tDraft = dType === 'tournament'
    ? { numTeams: hostDraft.numTeams, games: hostDraft.games, matchRound: hostDraft.matchRound, matchIndex: hostDraft.matchIndex, basics: hostDraft.basics }
    : null

  if (dType === 'game' || dType === 'event') {
    resumedDraft.value = true
    type.value = 'game'
    if (hostDraft.basics) Object.assign(f.value, hostDraft.basics, {approval_mode:'instant',spot_mode:'venue'})
    // Court + time picked → Contact (step 3). Otherwise land where the host left
    // off — the autosaved step (hard-reload recovery) or Location & Schedule.
    step.value = pendingCourtId ? 2 : 1
    if (pendingCourtId) gCourtLoading.value = true
    clearHostDraft()
  } else if (dType === 'tournament') {
    resumedDraft.value = true
    type.value = 'game'
    if (tDraft.basics) Object.assign(f.value, tDraft.basics)
    if (tDraft.numTeams) {
      pickTeams(tDraft.numTeams)            // rebuild the (empty) bracket structure
      ;(tDraft.games || []).forEach(sg => { // re-apply every already-scheduled game
        const gm = rounds.value[sg.round]?.games[sg.index]
        if (gm) Object.assign(gm, { location_id: sg.location_id, listing_id: sg.listing_id, owned: sg.owned, date: sg.date, slot: sg.slot, venueName: sg.venueName, courtName: sg.courtName, paymentPlan: sg.paymentPlan, capacity: sg.capacity, holdExpiresAt: sg.holdExpiresAt })
      })
      // Land the mobile bracket back on the round the host was just scheduling (else first open).
      activeBracketRound.value = tDraft.matchRound != null ? tDraft.matchRound : defaultBracketRound()
      step.value = 3                        // land back on the bracket chart
    } else {
      // Autosaved before teams were picked (hard-reload recovery) → resume the step.
      step.value = hostDraft.step >= 1 && hostDraft.step <= 5 ? hostDraft.step : 1
    }
    clearHostDraft()
  }

  if (!restoring && isCustomer.value) {
    f.value.host_name = customer.value.full_name || ''
    const savedPhone = getPrefillPhone(selectedCountry.value?.id)   // this country's number, else the account's
    f.value.host_phone = savedPhone
    f.value.host_whatsapp = savedPhone
  }

  loadMyManagedCommunities()

  await Promise.all([probeGames(), probeTournaments(), probeHangoutLocation()])
  const [locs, courts] = await Promise.all([loadLocations(selectedCity.value?.id), loadFacilities(selectedCity.value?.id)])
  venues.value = locs            // venues (locations) — name lookups
  cityCourts.value = courts      // court cards — browsing (games + tournament matches)

  if ((dType === 'game' || dType === 'event') && pendingCourtId) {
    const d = await loadListing(pendingCourtId)
    const card = cityCourts.value.find(c => c.id === pendingCourtId) || { id: pendingCourtId, locationId: d?.location?.id, pinText: d?.location?.name }
    applyCourt(card, d)              // resets gDate/gSel…
    gDate.value = pendingDate || ''  // …then restore the date + slots picked on the listing page
    gSel.value = pendingSlots || []
    gHoldExpiresAt.value = pendingHold
    gCourtLoading.value = false
  } else if (dType === 'tournament' && pendingCourtId && pendingSlots?.length && tDraft && tDraft.matchRound != null) {
    // Slot the court+date+time the host just picked into the match they were scheduling.
    const gm = rounds.value[tDraft.matchRound]?.games[tDraft.matchIndex]
    if (gm) {
      const d = await loadListing(pendingCourtId)
      const card = cityCourts.value.find(c => c.id === pendingCourtId) || { id: pendingCourtId, locationId: d?.location?.id, pinText: d?.location?.name, name: d?.listing?.name }
      const sorted = pendingSlots.slice().sort((a, b) => String(a.start_time).localeCompare(String(b.start_time)))
      Object.assign(gm, {
        location_id: card.locationId, listing_id: card.id,
        owned: d?.location ? !d.location.owner_user_id : false,
        date: pendingDate || '',
        slot: { start_time: sorted[0].start_time, end_time: sorted[sorted.length - 1].end_time, price: sorted.reduce((n, s) => n + (Number(s.price) || 0), 0) },
        venueName: card.pinText || d?.location?.name || '', courtName: card.name || d?.listing?.name || '',
        paymentPlan: await courtPaymentPlan(card.id),
        capacity: Math.max(1, Number(d?.listing?.max_bookings_per_slot) || 1),   // games this court can host per slot
        holdExpiresAt: pendingHold,   // this match's court is reserved until here
      })
    }
  }
})

// ── "Post as" — personal, or a community the host owns/admins ────────────────
// Shown on the type chooser. Picking a community stamps community_id on publish
// (same mechanism as arriving via a community's Host button / ?community=).
const myManagedCommunities = ref([])
const communityChoiceOpen = ref(false)
const managedCommunitiesLoading = ref(false)
async function loadMyManagedCommunities() {
  if (!isCustomer.value) return
  managedCommunitiesLoading.value = true
  try {
    const { myCommunities } = await import('../../customer/community.js')
    const rows = await myCommunities(customer.value.id)
    // Same rule as the API's canHostEvent: owner, admins and moderators.
    myManagedCommunities.value = rows.filter(c => canModerateCommunity(c, customer.value.id))
  } catch { myManagedCommunities.value = [] }
  finally { managedCommunitiesLoading.value = false }
}
function postAs(id, name) {
  communityId.value = id
  communityName.value = name
  listPublic.value = false
}
function startPublicGame() { postAs('', ''); chooseType('game') }
function selectManagedCommunity(event) {
  const cm = myManagedCommunities.value.find(c => String(c.id) === event.target.value)
  postAs(cm ? String(cm.id) : '', cm?.name || '')
}

// ── step model ──
// An "event" is a simpler, generic game (no sport/skill/prize), so it shares the game flow.
const isGameLike = computed(() => type.value === 'game' || type.value === 'event')

// Live rounds (round robin / Swiss / king of the court, 1–2 players per side across
// courts) only make sense for small court/racket sports — never for team sports like
// football. Gate the whole "Run rounds" section to those.
const ROUNDS_SPORTS = ['padel', 'paddle', 'tennis', 'pickle', 'badminton', 'squash', 'racquet', 'ping']

// ── Sport: ONE searchable dropdown of the sports taxonomy (the same 'Sports'
// types the admin listing form uses). Typing filters the list — and anything
// typed that isn't in it is simply kept as the sport, so nothing is blocked.
const SPORT_OPTIONS = subcategoriesFor('sports').filter(t => t !== 'Other')
// Hangouts can be ANY activity — bowling night, board games, casual football —
// so their list is the full hangout taxonomy plus the sports.
const ACTIVITY_OPTIONS = [
  ...subcategoriesFor('hangout').filter(t => t !== 'Other'),
  ...SPORT_OPTIONS,
]
const sportChoices = computed(() => type.value === 'event' ? ACTIVITY_OPTIONS : SPORT_OPTIONS)
const sportOpen = ref(false)
const filteredSports = computed(() => {
  const q = (f.value.sport || '').trim().toLowerCase()
  if (!q) return sportChoices.value
  const hits = sportChoices.value.filter(t => t.toLowerCase().includes(q))
  return hits.length ? hits : sportChoices.value
})
function pickSport(t) { f.value.sport = t; sportOpen.value = false }
function onSportBlur() { setTimeout(() => { sportOpen.value = false }, 150) }
const supportsRounds = computed(() => {
  const s = (f.value.sport || '').trim().toLowerCase()
  return !!s && ROUNDS_SPORTS.some(k => s.includes(k))
})
// If the sport changes to one that can't run rounds, drop any format the host had picked.
watch(supportsRounds, (ok) => { if (!ok) { f.value.play_format = ''; f.value.courts_count = 1; f.value.team_size = 2 } })
const steps = computed(() => type.value === 'tournament'
  ? ['Details', 'Teams', 'Schedule', 'Contact & rules', 'Review']
  : ['Venue & slots', 'Players', 'Price & payments', 'Game details', 'Checkout'])
const lastStep = computed(() => steps.value.length)
const actionLabel = computed(() => saving.value ? 'Publishing…' : gCourtLoading.value ? 'Loading venue…' : pricingVenue.value ? 'Checking venue price…' : imgUploading.value ? 'Uploading photos…' : step.value < lastStep.value ? (step.value === lastStep.value - 1 ? 'Review & checkout' : 'Continue') : dueNowNet.value > 0 ? `Pay ${hostCharge.value.cur} ${dueNowNet.value.toLocaleString()} & publish` : type.value === 'tournament' ? 'Publish tournament' : type.value === 'event' ? 'Publish hangout' : 'Publish game')
watch(err, async value => {
  if (!value) return
  await nextTick()
  const target = document.querySelector('.hg [aria-invalid="true"]') || document.querySelector('.hg-err')
  if (target && !target.matches('input,textarea,select,button')) target.setAttribute('tabindex', '-1')
  target?.scrollIntoView({block:'center',behavior:'auto'})
  target?.focus({preventScroll:true})
})
const stepHeading = ref(null)
watch(step, async () => { await nextTick(); stepHeading.value?.focus({ preventScroll: true }); stepHeading.value?.scrollIntoView({block:'start',behavior:'auto'}) })

// ── Hangout: WHERE it's hosted is a screen of its own ─────────────────────────
// A hangout runs either at a Bookboll venue (browse → open a court → book a slot) or
// at the host's own spot (no booking at all — just a name, date and time). Those are
// two different flows, so step 2 opens on a choice screen and only then shows the
// matching one; the old tab strip sat above the venue cards and read as a filter.
// Empty spot_mode = nothing chosen yet. Games/tournaments never see this screen.
const spotChoiceOn = computed(() => type.value === 'event' && hangoutLocationEnabled.value !== false)
const needsSpotChoice = computed(() => spotChoiceOn.value && step.value === 2 && !f.value.spot_mode)
function chooseSpot(mode) { f.value.spot_mode = mode; err.value = '' }
// Own-spot hangouts switched off platform-side while one was being set up → there's no
// choice left to make and no own-spot form to show; fall back to the venue flow.
watch(hangoutLocationEnabled, (on) => { if (on === false && f.value.spot_mode === 'own') f.value.spot_mode = 'venue' })

// Steps that browse venue/court cards (or the tournament bracket) get a wider canvas;
// plain form steps — and the hosting-mode choice — stay a comfortable centered column.
const isWideStep = computed(() =>
  (type.value === 'tournament' && step.value === 3) ||
  (isGameLike.value && step.value === 1 && !needsSpotChoice.value && !(type.value === 'event' && f.value.spot_mode === 'own'))
)

// A clear title + helper line for every step, so each screen reads as a designed page.
const stepHead = computed(() => {
  const T = type.value, S = step.value, city = selectedCity.value?.name || 'your city'
  if (S === lastStep.value) return { title: 'Checkout', sub: 'Pay for your venue and publish your game.' }
  if (T === 'game') return ({1:{title:'Where are we playing?',sub:'Choose a listing, then book your slots.'},2:{title:'Who’s playing?',sub:'Set the total and the places you already have filled.'},3:{title:'Set the price for open spots',sub:'Choose how new players pay. See exactly what you receive.'},4:{title:'Make it your game',sub:'Add a title and your contact details.'}})[S] || {}
  if (S === lastStep.value - 1) return { title: 'Contact & joining rules', sub: 'Tell guests how to reach you and decide when joining closes.' }
  if (T === 'tournament') {
    if (S === 1) return { title: 'Tournament basics', sub: 'Name it, set the entry fee and an optional prize pot.' }
    if (S === 2) return { title: 'Format', sub: 'Choose how many teams will play.' }
    if (S === 3) return schedulingMatch.value
      ? { title: 'Pick a venue for this game', sub: `${roundName(schedulingMatch.value.r, rounds.value.length)} · Game ${schedulingMatch.value.i + 1} — open a venue to choose the date & time.` }
      : { title: 'Schedule the games', sub: 'Tap each game to set its venue, date & time — or auto‑schedule from Game 1.' }
  }
  if (S === 1) return T === 'event'
    ? { title: 'Hangout basics', sub: 'Name it, set who can join and how long it runs.' }
    : { title: 'Game basics', sub: 'Name it, set the price, and add a few photos.' }
  if (S === 2) {
    if (needsSpotChoice.value) return { title: 'Where will you host it?', sub: 'Book a Bookboll venue, or run it at a spot of your own. You can switch back on this step.' }
    if (T === 'event' && f.value.spot_mode === 'own') return { title: 'Where & when', sub: 'Use your own spot — set the place, date and time.' }
    return { title: 'Pick a venue & time', sub: `Browse venues in ${city}, open one to choose your date & time, then come back to finish.` }
  }
  return { title: '', sub: '' }
})

function chooseType(t) { type.value = 'game'; step.value = 1; err.value = ''; mediaAttempted.value = false }

// ── GAME: slot loading ──
async function loadGameSlots() {
  gSel.value = []
  gSlots.value = []
  if (!gCourtObj.value || !gDate.value) return
  gLoading.value = true
  const avail = await loadDayAvailability(gCourtObj.value, gDate.value)
  gSlots.value = buildDaySlots(gCourtObj.value, gDate.value, avail).filter(s => !s.past)
  gLoading.value = false
}
// Apply a chosen court (from its loaded listing detail) to the game state.
function applyCourt(card, d, preferredPayment = '') {
  quotedVenue.value = null
  gCourt.value = card.id; gVenue.value = card.locationId; gVenueName.value = card.pinText
  gDate.value = ''; gSel.value = []; gSlots.value = []
  gCourtObj.value = d?.listing || null
  gOwned.value = d?.location ? !d.location.owner_user_id : false
  payPlan.value = { methods: [], depositAmount: 0, depositPercentage: 0 }
  payMethod.value = ''
  courtPaymentPlan(card.id).then(pl => {
    if (gCourt.value !== card.id) return
    payPlan.value = pl
    payMethod.value = pl.methods.includes(preferredPayment) ? preferredPayment : pl.methods[0] || ''
  })
  loadEventConfig(card.id)
  if (!f.value.sport && gCourtObj.value?.sport_category) f.value.sport = gCourtObj.value.sport_category
}
// Open the court's FULL listing page (with a "Select this court" banner). The wizard
// draft is stashed so it survives the navigation and is restored on return.
function openCourtPage(card) {
  saveHostDraft({ type: type.value, basics: { ...f.value }, communityId: communityId.value })
  router.push(`/listings/${card.id}?host=${type.value}`)
}
// Own-spot hangout duration only (no venue booking there). For a venue game/hangout the
// length is DERIVED from the booked slots, so this is unused in that case.
const gameHours = ref(1)
const ownSpot = computed(() => type.value === 'event' && f.value.spot_mode === 'own')
// The event window players see:
//   • venue (game/hangout) → the span of the booked slots (first start → last end).
//   • own spot (hangout)   → the host's start time + the chosen duration (no booking).
const gameRange = computed(() => {
  if (ownSpot.value) {
    if (!f.value.own_start) return null
    const start = normTime(f.value.own_start)
    return { start, end: addMinutes(start, gameHours.value * 60), mins: gameHours.value * 60 }
  }
  if (!gSel.value.length) return null
  const start = normTime(gSel.value[0].start_time)
  const end = normTime(gSel.value[gSel.value.length - 1].end_time)
  return { start, end, mins: toMin(end) - toMin(start) }
})

// Joiners pay Bookboll; hosts never need a Stripe account.
const confirmedCount = computed({
  get: () => f.value.manual_participants.length,
  set: value => {
    const n = Math.min(Number(f.value.max_players) || 0, Math.max(0, Math.trunc(Number(value) || 0)))
    f.value.manual_participants = Array.from({length:n}, (_,i) => f.value.manual_participants[i] || {})
  }
})
watch(() => [f.value.max_players, f.value.manual_participants.length, f.value.price_per_person, f.value.deposit_per_person, f.value.payment_mode], () => {
  if ([2,3].includes(step.value)) err.value = ''
})
const openSpots = computed(() => Math.max(0, (Number(f.value.max_players) || 0) - f.value.manual_participants.length))
const eventFeeRate = computed(() => Number(eventConfig.value.seatFeePct ?? 10))
const spotSplit = computed(() => eventSpotAmounts(f.value.price_per_person, effectiveTicketMode.value, eventConfig.value.minorFactor, f.value.deposit_per_person, eventFeeRate.value))
const manualContributors = computed(() => f.value.manual_participants.length)
const projectedReturn = computed(() => openSpots.value * (spotSplit.value.hostCredit + spotSplit.value.arrivalDue) + manualContributors.value * (Number(f.value.price_per_person) || 0))
const depositError = computed(() => {
  if (effectiveTicketMode.value !== 'deposit') return ''
  if (f.value.deposit_per_person === '' || f.value.deposit_per_person == null) return 'Enter the deposit each player will pay online.'
  const deposit = Number(f.value.deposit_per_person), price = Number(f.value.price_per_person)
  if (!Number.isFinite(deposit) || deposit > price) return `Deposit cannot exceed the spot price of ${money(price)}.`
  if (deposit < spotSplit.value.platformFee) return `Deposit must cover the Bookboll fee of ${money(spotSplit.value.platformFee)}.`
  if (deposit < Number(eventConfig.value.minimumOnlineAmount || 0)) return 'Increase the deposit to meet the minimum online payment.'
  return ''
})
const recommendedPrice = computed(() => Math.ceil(Math.max(minimumSpotPrice.value, suggestedSpotPrice(hostCharge.value.courtTotal, openSpots.value, effectiveTicketMode.value, eventConfig.value.minorFactor, eventFeeRate.value, manualContributors.value))))
const money = value => currency.value + ' ' + Number(value || 0).toLocaleString(undefined, {minimumFractionDigits:2,maximumFractionDigits:3})
const effectiveTicketMode = computed(() => f.value.payment_mode === 'deposit' ? 'deposit' : 'full_online')
const instantJoinHint = computed(() => Number(f.value.price_per_person) > 0
  ? 'A spot is confirmed after the online payment succeeds. No approval step.'
  : 'People join instantly until all spots are taken. No approval step.')

// What the host pays now vs on arrival: court deposit (Bookboll commission) or full
// online for Bookboll venues. Spot fees are collected from joiners, never upfront.
function matchCourtSplit(price, plan) {
  const method = ['online', 'deposit', 'cash'].find(option => plan?.methods?.includes(option))
  return method ? splitCourt(price, method, plan) : { now: 0, arrival: 0 }
}

const hostCharge = computed(() => {
  const cur = currency.value
  if (isGameLike.value) {
    // An own-spot event has no venue charge or publishing fee.
    if (ownSpot.value) {
      const fee = 0
      return { cur, courtTotal: 0, courtNow: 0, courtArrival: 0, serviceFee: fee, dueNow: fee, dueArrival: 0, bookbollOwned: false }
    }
    const courtTotal = quotedVenue.value?.total ?? gSel.value.reduce((n, s) => n + (Number(s.price) || 0), 0)
    // Pay the court the way the provider allows — the same options and deposit a
    // regular booking of this court would offer.
    const courtNow = splitCourt(courtTotal, payMethod.value, payPlan.value).now
    // Seats = the cap — games and hangouts both set one.
    const serviceFee = 0
    return { cur, courtTotal, courtNow, courtArrival: courtTotal - courtNow, serviceFee, dueNow: courtNow + serviceFee, dueArrival: courtTotal - courtNow, bookbollOwned: payMethod.value === 'online', payMethod: payMethod.value }
  }
  let courtTotal = 0, courtNow = 0
  rounds.value.forEach(rd => rd.games.forEach(gm => {
    const p = Number(gm.slot?.price) || 0
    courtTotal += p
    courtNow += matchCourtSplit(p, gm.paymentPlan).now
  }))
  const serviceFee = 0
  return { cur, courtTotal, courtNow, courtArrival: courtTotal - courtNow, serviceFee, dueNow: courtNow + serviceFee, dueArrival: courtTotal - courtNow }
})

// ── Bookboll's cut, shown AS the host types the price ────────────────────────
// The service fee used to appear only on the last screen ("What you'll pay now"), so a
// host setting a price found out what it costs them at the very end. These reuse the
// same percentage and rounding as hostCharge, so the preview and the bill can't disagree.
const feeUnit = computed(() => type.value === 'tournament' ? 'team' : type.value === 'event' ? 'person' : 'player')
const feeUnits = computed(() => feeUnit.value === 'person' ? 'people' : feeUnit.value + 's')
// How many heads the fee is charged on: the roster cap (games/hangouts) or the bracket
// size (tournaments — not chosen until step 2, so 0 there means "not known yet").
const feeCount = computed(() => type.value === 'tournament' ? (Number(numTeams.value) || 0) : (Number(f.value.max_players) || 0))

// The full court payment may include provider revenue. Only an explicit
// server quote of commission + Bookboll fees can fund a rewards discount.
const rewardSelection = ref(null)
const rewardsControl = ref(null)
const loyaltyCountryId = computed(() => ownSpot.value || type.value === 'tournament' ? selectedCountry.value?.id : gCourtObj.value?.country_id || selectedCountry.value?.id || null)
const rewardsCheckout = computed(() => ({
  game_type:type.value,listing_id:ownSpot.value ? null : gCourt.value,
  country_id:loyaltyCountryId.value,city_id:selectedCity.value?.id,
  game_date:ownSpot.value ? f.value.own_date : gDate.value,
  start_time:gameRange.value?.start,end_time:gameRange.value?.end,
  price_per_person:Number(f.value.price_per_person)||0,max_players:Number(f.value.max_players)||0,
  num_teams:Number(numTeams.value)||0,payment_mode:effectiveTicketMode.value,
  payment_method:payMethod.value,community_id:communityId.value || null,
  matches:type.value === 'tournament' ? rounds.value.flatMap((rd,r)=>rd.games.map((gm,g)=>({round:r,index:g,listing_id:gm.listing_id,date:gm.date,start_time:gm.slot?.start_time,end_time:gm.slot?.end_time}))) : [],
}))
const loyaltyAmount = computed(() => rewardSelection.value?.amount || 0)
const dueNowNet = computed(() => Math.max(0, +(hostCharge.value.dueNow - loyaltyAmount.value).toFixed(2)))

// The event's START as a datetime-local string ("YYYY-MM-DDTHH:MM"), used to cap the
// "request to join" deadline — you can't apply once the event has started. Games/hangouts
// = their (single) date+start; tournaments = the EARLIEST scheduled match.
const eventStartLocal = computed(() => {
  if (isGameLike.value) {
    if (ownSpot.value) return (f.value.own_date && f.value.own_start) ? `${f.value.own_date}T${normTime(f.value.own_start)}` : ''
    return (gDate.value && gameRange.value) ? `${gDate.value}T${normTime(gameRange.value.start)}` : ''
  }
  let best = ''
  rounds.value.forEach(rd => rd.games.forEach(gm => {
    if (gm.date && gm.slot?.start_time) {
      const dt = `${gm.date}T${normTime(gm.slot.start_time)}`
      if (!best || dt < best) best = dt
    }
  }))
  return best
})

function venueName(id) { return venues.value.find(v => v.id === id)?.name || 'the venue' }
// The balance is paid to EACH provider at THAT venue on THAT date — not all at once.
// Group the on-arrival amounts by venue + date so the host sees each separate payment.
const arrivalBreakdown = computed(() => {
  if (isGameLike.value) {
    const arrival = hostCharge.value.courtArrival
    return arrival > 0 ? [{ name: gVenueName.value || venueName(gVenue.value), date: gDate.value, amount: arrival, games: 1 }] : []
  }
  const map = {}
  rounds.value.forEach(rd => rd.games.forEach(gm => {
    if (!gm.slot) return
    const price = Number(gm.slot.price) || 0
    const arrival = matchCourtSplit(price, gm.paymentPlan).arrival
    if (arrival <= 0) return
    const key = `${gm.location_id}|${gm.date}`
    if (!map[key]) map[key] = { name: venueName(gm.location_id), date: gm.date, amount: 0, games: 0 }
    map[key].amount += arrival; map[key].games += 1
  }))
  return Object.values(map).sort((a, b) => (a.date || '').localeCompare(b.date || '') || a.name.localeCompare(b.name))
})

// ── TOURNAMENT: bracket preview + scheduling ──
const bracketPreview = computed(() => {
  if (!numTeams.value) return null
  const tr = roundsFor(numTeams.value)
  return { rounds: tr, games: totalGames(numTeams.value), list: Array.from({ length: tr }, (_, r) => ({ name: roundName(r, tr), games: matchesInRound(numTeams.value, r) })) }
})
function newGame() {
  return { location_id: '', courts: [], listing_id: '', owned: false, date: '', daySlots: [], loading: false, slot: null, err: '', venueName: '', courtName: '' }
}
function pickTeams(n) {
  numTeams.value = n
  rounds.value = Array.from({ length: roundsFor(n) }, (_, r) => ({ games: Array.from({ length: matchesInRound(n, r) }, newGame) }))
  activeBracketRound.value = 0
}

// ── Bracket-chart scheduling ──────────────────────────────────────────────────
// The Schedule step shows the bracket as cards. Tapping a card opens a court browse for
// THAT match; tapping a court opens its real listing page (?host=tournament) to pick the
// date + match-length block — the SAME flow as hosting a game. Because navigating away
// unmounts this wizard, the whole draft is stashed in hostDraft and rebuilt on return.
const schedulingMatch = ref(null)   // { r, i } while picking a court for a match, else null
const scheduledCount = computed(() => rounds.value.reduce((n, rd) => n + rd.games.filter(g => g.slot).length, 0))
function scheduleMatch(r, i) { schedulingMatch.value = { r, i }; err.value = '' }
function backToChart() { schedulingMatch.value = null }
function serializeGames() {
  return rounds.value.flatMap((rd, r) => rd.games.map((gm, i) => ({
    round: r, index: i, location_id: gm.location_id, listing_id: gm.listing_id, owned: gm.owned,
    date: gm.date, slot: gm.slot ? { ...gm.slot } : null, venueName: gm.venueName, courtName: gm.courtName,
    paymentPlan: gm.paymentPlan, capacity: gm.capacity, holdExpiresAt: gm.holdExpiresAt,
  })))
}
// Open a court's listing page to schedule the match in schedulingMatch.
function openMatchCourt(card) {
  const m = schedulingMatch.value
  if (!m) return
  saveHostDraft({
    type: 'tournament', basics: { ...f.value },
    numTeams: numTeams.value, communityId: communityId.value,
    games: serializeGames(), matchRound: m.r, matchIndex: m.i,
    selectedCourtId: '', gameDate: '', gameSlots: null,   // reset the pick (so a cancel doesn't re-apply)
  })
  router.push(`/listings/${card.id}?host=tournament`)
}
// Per-game venue change → load that venue's courts.
async function onGameVenueT(r, g) {
  const gm = rounds.value[r].games[g]
  gm.courts = []; gm.listing_id = ''; gm.daySlots = []; gm.slot = null; gm.err = ''; gm.owned = false
  if (!gm.location_id) return
  const data = await loadFacility(gm.location_id)
  gm.courts = data?.listings || []
  gm.owned = !data?.location?.owner_user_id   // Bookboll venue → full online court payment
  gm.listing_id = gm.courts[0]?.id || ''
  if (gm.date) await loadTGameSlots(r, g)
}
function gameCourtObj(gm) { return (gm.courts || []).find(c => c.id === gm.listing_id) || null }
async function loadTGameSlots(r, g) {
  const gm = rounds.value[r].games[g]
  gm.slot = null; gm.err = ''; gm.daySlots = []
  const obj = gameCourtObj(gm)
  if (!obj || !gm.date) return
  gm.loading = true
  const listingId = gm.listing_id
  courtPaymentPlan(listingId).then(plan => { if (gm.listing_id === listingId) gm.paymentPlan = plan })
  loadEventConfig(gm.listing_id)
  const avail = await loadDayAvailability(obj, gm.date)
  gm.daySlots = buildDaySlots(obj, gm.date, avail).filter(s => s.available)   // each game is one bookable slot
  gm.loading = false
}
function pickGameBlock(r, g, b) {
  const gm = rounds.value[r].games[g]
  gm.slot = { start_time: b.start_time, end_time: b.end_time, price: Number(b.price) || 0 }
  gm.err = ''
}
const allGamesScheduled = computed(() => rounds.value.length > 0 && rounds.value.every(rd => rd.games.every(g => g.slot)))

// ── Mobile bracket: one round in focus at a time (Google-knockout style tabs) ──
// The desktop bracket scrolls its round columns side-by-side; on a phone that's a
// cramped horizontal scroll, so ≤760px shows round tabs + the active round's cards.
const activeBracketRound = ref(0)
const bracketSlideDir = ref(1)   // 1 = forward (later round), -1 = back — slide direction
const activeBracketCol = computed(() => rounds.value[activeBracketRound.value] || null)
// First round that still has an unscheduled game (else the last) — a sensible landing tab.
function defaultBracketRound() {
  const open = rounds.value.findIndex(rd => rd.games.some(g => !g.slot))
  return open >= 0 ? open : Math.max(0, rounds.value.length - 1)
}
function goBracketRound(r) {
  bracketSlideDir.value = r >= activeBracketRound.value ? 1 : -1
  activeBracketRound.value = r
}
// Swipe left/right to change round (pointer events → touch + mouse-drag).
let bswX = 0, bswY = 0, bswId = null
function onBracketSwipeStart(e) { bswId = e.pointerId; bswX = e.clientX; bswY = e.clientY }
function onBracketSwipeEnd(e) {
  if (bswId === null || e.pointerId !== bswId) return
  bswId = null
  const dx = e.clientX - bswX, dy = e.clientY - bswY
  if (Math.abs(dx) <= Math.abs(dy)) return
  const to = activeBracketRound.value + (dx < 0 ? 1 : -1)
  if (to >= 0 && to < rounds.value.length) goBracketRound(to)
}

// Auto-schedule: once Game 1 is set, fill every remaining game on the same court —
// the HOST picks the pacing first (preferences modal), then we plan around the
// venue's real availability and report the resulting plan back. Host can still edit.
const autoBusy = ref(false)
const autoErr = ref('')
const autoModal = ref(false)      // preferences sheet (opens on Auto-schedule)
const autoMode = ref('chain')     // 'chain' = back-to-back · 'rounds' = each round its own day
const autoGap = ref(0)            // rest days between rounds ('rounds' mode)
const autoDayStart = ref('same')  // later days start: 'same' = Game 1's time · 'earliest' = first free slot
const autoPlan = ref(null)        // { rounds:[{name,label}], notes:[] } — shown to the host after scheduling
const firstGameReady = computed(() => {
  const g0 = rounds.value[0]?.games[0]
  return !!(g0 && g0.location_id && g0.listing_id && g0.date && g0.slot)
})
function openAutoSchedule() { autoErr.value = ''; autoModal.value = true }

// Consecutive-slot blocks available on one day's open slots, starting from index `from`.
function blocksOnDay(open, from, count, max) {
  const out = []
  let i = from
  while (i + count <= open.length && out.length < max) {
    let ok = true
    for (let j = 1; j < count; j++) if (normTime(open[i + j].start_time) !== normTime(open[i + j - 1].end_time)) { ok = false; break }
    if (ok) { out.push(open.slice(i, i + count)); i += count }   // back-to-back
    else i++
  }
  return out
}

async function runAutoSchedule() {
  const g0 = rounds.value[0]?.games[0]
  if (!firstGameReady.value) return
  autoModal.value = false
  autoErr.value = ''; autoPlan.value = null; autoBusy.value = true
  let courtObj = (g0.courts || []).find(c => c.id === g0.listing_id)
  if (!courtObj) { const d = await loadListing(g0.listing_id); courtObj = d?.listing || null }   // after a nav rebuild, courts[] is empty
  if (!courtObj) { autoErr.value = "Couldn't load Game 1's venue — re-pick it and try again."; autoBusy.value = false; return }
  // Match length is inferred from Game 1's booked slots (number of consecutive slots).
  const slotDur = Number(courtObj.slot_duration) || 60
  const count = Math.max(1, Math.round((toMin(g0.slot.end_time) - toMin(g0.slot.start_time)) / slotDur))
  const need = totalGames(numTeams.value)
  const dayMap = {}        // date → that day's available slots (for the per-game grid)
  const notes = []         // smart decisions worth telling the host about
  const HORIZON = 45       // total days we're willing to scan
  async function openSlotsFor(ds) {
    if (!(ds in dayMap)) {
      const avail = await loadDayAvailability(courtObj, ds)
      dayMap[ds] = buildDaySlots(courtObj, ds, avail).filter(s => s.available)
    }
    return dayMap[ds]
  }
  // Index of the first slot at/after Game 1's start hour (end of list if none left).
  function fromG0Hour(open) {
    let i = 0
    while (i < open.length && normTime(open[i].start_time) < normTime(g0.slot.start_time)) i++
    return i
  }

  const perRound = rounds.value.map(rd => rd.games.length)
  const roundBlocks = []   // per round: [{ date, slots }]

  if (autoMode.value === 'chain') {
    // ── One chain, back-to-back: a single strictly-forward scan (bracket order
    // is inherent — block k+1 never starts before block k), rolling to the next
    // day whenever a day runs out. Sliced into rounds afterwards.
    const blocks = []
    const d = new Date(g0.date + 'T00:00:00')
    for (let day = 0; day < HORIZON && blocks.length < need; day++) {
      const ds = ymd(d)
      const open = await openSlotsFor(ds)
      const from = day === 0 ? fromG0Hour(open) : 0
      for (const slots of blocksOnDay(open, from, count, need - blocks.length)) blocks.push({ date: ds, slots })
      d.setDate(d.getDate() + 1)
    }
    if (blocks.length < need) {
      autoErr.value = `Couldn't fit ${need} matches from there — only room for ${blocks.length}. Try an earlier start, a shorter Game 1, or another venue.`
      autoBusy.value = false; return
    }
    let k = 0
    for (const n of perRound) roundBlocks.push(blocks.slice(k, k += n))
  } else {
    // ── One round per day: each round starts on its own date (Round 1 on Game 1's
    // date; every later round the day after the previous round ended + rest days),
    // still rolling forward if a round doesn't fit in one day.
    const d = new Date(g0.date + 'T00:00:00')
    let dayOffset = 0
    for (let r = 0; r < perRound.length; r++) {
      const needR = perRound[r]
      const got = []
      let firstDayOfRound = true
      while (got.length < needR && dayOffset < HORIZON) {
        const ds = ymd(d)
        const open = await openSlotsFor(ds)
        let from = 0
        if (r === 0 && firstDayOfRound) from = fromG0Hour(open)
        else if (autoDayStart.value === 'same') {
          from = fromG0Hour(open)
          if (from >= open.length && open.length) {
            from = 0   // nothing left at Game 1's hour → fall back to the day's first free slot
            notes.push(`${fmtDate(ds)}: nothing free from ${fmtTime(g0.slot.start_time)} — used the venue's earliest free slot instead.`)
          }
        }
        for (const slots of blocksOnDay(open, from, count, needR - got.length)) got.push({ date: ds, slots })
        if (got.length < needR) { d.setDate(d.getDate() + 1); dayOffset++; firstDayOfRound = false }
      }
      if (got.length < needR) {
        const placed = roundBlocks.reduce((n, b) => n + b.length, 0) + got.length
        autoErr.value = `Couldn't fit all ${need} matches — only room for ${placed}. Try an earlier start, a shorter Game 1, fewer rest days, or another venue.`
        autoBusy.value = false; return
      }
      roundBlocks.push(got)
      if (r < perRound.length - 1) {
        // Next round starts the day AFTER this round's last game, plus rest days.
        const target = new Date(got[got.length - 1].date + 'T00:00:00')
        target.setDate(target.getDate() + 1 + Math.max(0, autoGap.value))
        while (ymd(d) < ymd(target)) { d.setDate(d.getDate() + 1); dayOffset++ }
      }
    }
  }

  // Apply the plan to the bracket.
  for (let r = 0; r < rounds.value.length; r++) {
    for (let g = 0; g < rounds.value[r].games.length; g++) {
      const b = roundBlocks[r][g], gm = rounds.value[r].games[g]
      gm.location_id = g0.location_id; gm.courts = g0.courts; gm.owned = g0.owned
      gm.venueName = g0.venueName; gm.courtName = g0.courtName; gm.paymentPlan = g0.paymentPlan
      gm.capacity = Math.max(1, Number(courtObj.max_bookings_per_slot) || 1)
      gm.listing_id = g0.listing_id; gm.date = b.date; gm.daySlots = dayMap[b.date] || []; gm.err = ''
      gm.slot = { start_time: b.slots[0].start_time, end_time: b.slots[b.slots.length - 1].end_time, price: b.slots.reduce((n, x) => n + (Number(x.price) || 0), 0) }
    }
  }

  // Tell the host what was decided — per round: date(s), games, time span.
  const planRounds = roundBlocks.map((blocks, r) => {
    const dates = [...new Set(blocks.map(b => b.date))]
    const first = blocks[0], last = blocks[blocks.length - 1]
    let label
    if (dates.length === 1) {
      label = `${fmtDate(dates[0])} · ${blocks.length} game${blocks.length > 1 ? 's' : ''} · ${fmtTime(first.slots[0].start_time)}–${fmtTime(last.slots[last.slots.length - 1].end_time)}`
    } else {
      label = `${fmtDate(dates[0])} → ${fmtDate(dates[dates.length - 1])} · ${blocks.length} games`
      notes.push(`${roundName(r, roundBlocks.length)} didn't fit in one day at this venue — it continues on ${fmtDate(dates[dates.length - 1])}.`)
    }
    return { name: roundName(r, roundBlocks.length), label }
  })
  const allDates = [...new Set(roundBlocks.flat().map(b => b.date))]
  if (autoMode.value === 'chain' && allDates.length > 1) {
    notes.push(`The venue's days fill up, so the chain spans ${allDates.length} days (${fmtDate(allDates[0])} → ${fmtDate(allDates[allDates.length - 1])}).`)
  }
  autoPlan.value = { rounds: planRounds, notes: [...new Set(notes)] }
  autoBusy.value = false
}

// A court hosts only ONE game per time — two matches on the SAME court + date whose
// times overlap is a real double-booking (the exact bug the host hit). Draft matches
// aren't bookings yet, so nothing downstream catches this until publish; surface it
// here and block publishing (like orderError). Overlap is midnight-aware.
const slotClashes = computed(() => {
  const sched = []
  rounds.value.forEach((rd, r) => rd.games.forEach((gm, i) => {
    if (gm.slot && gm.date && gm.listing_id) sched.push({ r, i, id: gm.listing_id, date: gm.date, s: gm.slot.start_time, e: gm.slot.end_time, cap: Math.max(1, Number(gm.capacity) || 1) })
  }))
  // A court can host up to `capacity` games per slot (some listings allow several). Count
  // how many games overlap each one on the SAME court+date; it's only a clash once that
  // count EXCEEDS the court's capacity — a single-capacity court flags any overlap.
  for (let a = 0; a < sched.length; a++) {
    const x = sched[a]
    const others = sched.filter((y, b) => b !== a && x.id === y.id && x.date === y.date && toMinutes(x.s) < endMinutes(y.e) && toMinutes(y.s) < endMinutes(x.e))
    if (others.length + 1 > x.cap) {
      if (x.cap > 1) return `${roundName(x.r, rounds.value.length)} Game ${x.i + 1} has more games booked on that court at the same time than it can hold (max ${x.cap}). Move one to a different time, date or court.`
      const y = others[0]
      return `${roundName(x.r, rounds.value.length)} Game ${x.i + 1} and ${roundName(y.r, rounds.value.length)} Game ${y.i + 1} are booked on the same court at the same time — this court can only host one game per slot. Give one of them a different time, date or court.`
    }
  }
  return ''
})

// Rounds must be time-ordered: every game in a round finishes before the next round's
// earliest game starts (you can't play the final before the semis).
function dtv(date, time) { return new Date(`${date}T${normTime(time)}`).getTime() }
const orderError = computed(() => {
  for (let r = 0; r < rounds.value.length - 1; r++) {
    const cur = rounds.value[r].games.filter(g => g.slot && g.date)
    const nxt = rounds.value[r + 1].games.filter(g => g.slot && g.date)
    if (!cur.length || !nxt.length) continue
    const maxEnd = Math.max(...cur.map(g => dtv(g.date, g.slot.end_time)))
    const minStart = Math.min(...nxt.map(g => dtv(g.date, g.slot.start_time)))
    if (maxEnd > minStart) return `${roundName(r, rounds.value.length)} must finish before ${roundName(r + 1, rounds.value.length)} starts — adjust those dates/times.`
  }
  return ''
})

// ── navigation + validation ──
function validateStep(checkStep = step.value) {
  err.value = ''; mediaAttempted.value = true
  if (checkStep === 2) {
    if (basicsErrors.value.max_players) return (err.value = basicsErrors.value.max_players), false
    if (f.value.manual_participants.length > Number(f.value.max_players)) return (err.value = 'Total players cannot be fewer than the players you added.'), false
  }
  if (checkStep === 3 && openSpots.value > 0) {
    if (depositError.value) return (err.value = depositError.value), false
    if (basicsErrors.value.price_per_person) return (err.value = basicsErrors.value.price_per_person), false
    if (spotSplit.value.onlineDue < spotSplit.value.platformFee || spotSplit.value.onlineDue > Number(f.value.price_per_person)) return (err.value = 'Your deposit must cover the Bookboll fee and cannot exceed the spot price.'), false
    if (eventConfig.value.minimumOnlineAmount && spotSplit.value.onlineDue < Number(eventConfig.value.minimumOnlineAmount)) return (err.value = 'Increase the deposit to meet the minimum online payment.'), false
  }
  if (checkStep === 4) {
    mediaAttempted.value = true
    const firstInvalid = ['title','sport'].find(key => basicsErrors.value[key])
    if (firstInvalid) {
      err.value = basicsErrors.value[firstInvalid]
      nextTick(() => {
        const field = ({ title: titleInput, sport: sportInput, max_players: capacityInput, price_per_person: priceInput })[firstInvalid]?.value
        field?.scrollIntoView({ block: 'center', behavior: 'auto' })
        field?.focus({ preventScroll: true })
      })
      return false
    }
    if (mediaErrors.value.description || mediaErrors.value.images) {
      err.value = mediaErrors.value.description || mediaErrors.value.images
      nextTick(() => (mediaErrors.value.description ? descriptionInput.value : photoButton.value)?.focus())
      return false
    }
  }
  if (isGameLike.value) {
    if (checkStep === 1) {
      if (false && basicsErrors.value.price_per_person) return (err.value = basicsErrors.value.price_per_person + ' Go back to Details to update it.'), false
      if (needsSpotChoice.value) return (err.value = "Choose where you'll host it — a Bookboll venue or your own spot."), false
      if (ownSpot.value) {
        if (!f.value.loc_name.trim()) return (err.value = 'Give your spot a name (shown publicly).'), false
        if (!f.value.own_date) return (err.value = 'Pick a date for your hangout.'), false
        if (!f.value.own_start) return (err.value = 'Pick a start time.'), false
      } else if (!gCourt.value || !gDate.value || !gSel.value.length) {
        return (err.value = `Open a venue and pick a date & time for your ${type.value === 'event' ? 'hangout' : 'game'}.`), false
      }
    }
  } else {
    if (checkStep === 2) {
      if (!numTeams.value) return (err.value = 'Choose how many teams will play.'), false
    }
    if (checkStep === 3 && openSpots.value > 0) {
    if (depositError.value) return (err.value = depositError.value), false
      if (!allGamesScheduled.value) return (err.value = 'Tap every game in the bracket to set its court, date & time.'), false
      if (slotClashes.value) return (err.value = slotClashes.value), false
      if (orderError.value) return (err.value = orderError.value), false
    }
  }
  return true
}
async function next() {
  if (pricingVenue.value || gCourtLoading.value) return
  if (imgUploading.value) { err.value = 'Wait for your photos to finish uploading.'; return }
  if (step.value === lastStep.value - 1) {
    if (!f.value.host_name.trim() || !(f.value.host_whatsapp.trim() || f.value.host_phone.trim())) { err.value = 'Add your name and a WhatsApp or phone number.'; return }
    if (f.value.request_deadline && eventStartLocal.value && new Date(f.value.request_deadline) >= new Date(eventStartLocal.value)) { err.value = 'Set the join deadline before your event starts.'; return }
  }
  if (!validateStep()) return
  if (step.value === 2) {
    if (!isCustomer.value && !(await ensureSignedIn())) return
    pricingVenue.value = true
    try {
      const quote = await quoteGameVenue({listing_id:gCourt.value,game_date:gDate.value,start_time:normTime(gameRange.value.start),end_time:normTime(gameRange.value.end),max_players:Number(f.value.max_players)})
      if (quote.error) {err.value=quote.error;return}
      quotedVenue.value=quote
    } catch {err.value='Could not price the venue. Please try again.';return}
    finally {pricingVenue.value=false}
  }
  mediaAttempted.value = false
  step.value++
}
// Backing all the way out to the type chooser is an explicit "start over" —
// drop the autosaved draft so it doesn't resurrect on the next visit.
function back() {
  // Hangout step 2: the venue browser and the own-spot form each sit BEHIND the
  // "where will you host it?" screen — back out to that choice first, not to Basics.
  if (spotChoiceOn.value && step.value === 2 && f.value.spot_mode) { f.value.spot_mode = ''; err.value = ''; return }
  if (step.value > 1) step.value--; else { type.value = ''; clearHostDraft() }
}
// A saved draft resumes the wizard PAST the type chooser — say so, with a way out,
// so skipping the chooser never reads as the chooser being gone.
const resumedDraft = ref(false)
function startOver() { resumedDraft.value = false; step.value = 1; type.value = ''; clearHostDraft() }

// ── Leftover draft offered ON the chooser (plain visits never skip it) ────────
const draftAvailable = ref(false)
const draftLabel = computed(() =>
  ({ game: 'game', event: 'hangout', tournament: 'tournament' })[hostDraft.type] || 'event')
const draftTitle = computed(() => hostDraft.basics?.title || '')
function discardDraft() { clearHostDraft(); draftAvailable.value = false }
const restoringDraft = ref(false)
async function continueDraft() {
  if (hostDraft.type !== 'game') { discardDraft(); return }
  const saved = { basics: hostDraft.basics, booking: hostDraft.savedGameBooking, communityId: hostDraft.communityId }
  restoringDraft.value = true
  draftAvailable.value = false
  communityId.value = communityId.value || String(saved.communityId || '')
  type.value = 'game'
  step.value = 1
  if (saved.basics) Object.assign(f.value, saved.basics, { approval_mode: 'instant', spot_mode: 'venue' })
  try {
    const booking = saved.booking
    if (booking?.listingId && booking.date && booking.slots?.length) {
      gCourtLoading.value = true
      const d = await loadListing(booking.listingId)
      if (!d?.listing || !d?.location) { err.value = 'Choose an available venue to continue your saved game.'; return }
      applyCourt({ id: booking.listingId, locationId: d.location.id, pinText: d.location.name }, d, booking.paymentMethod)
      gDate.value = booking.date
      gSel.value = booking.slots
      gHoldExpiresAt.value = booking.holdExpiresAt || 0
      // Recheck player counts and current venue pricing before returning to checkout.
      step.value = 2
    } else {
      err.value = 'Your game details are saved. Choose your venue and time to continue.'
    }
  } catch { err.value = 'Could not restore the venue. Choose it again to continue your saved game.' }
  finally { gCourtLoading.value = false; restoringDraft.value = false; clearHostDraft() }
}

// ── publish ──
async function publishGame() {
  if (rewardSelection.value && !rewardsControl.value?.validate()) { err.value = 'Review your refreshed points discount before publishing.'; return }
  saving.value = true
  const own = ownSpot.value
  const seats = Number(f.value.max_players) || 10
  const res = await createGame({
    host_customer_id: isCustomer.value ? customer.value.id : null,
    host_name: f.value.host_name, host_phone: f.value.host_phone, host_whatsapp: f.value.host_whatsapp || f.value.host_phone,
    location_id: own ? null : gVenue.value, listing_id: own ? null : gCourt.value,
    city_id: selectedCity.value?.id || null, country_id: selectedCountry.value?.id || null,
    title: f.value.title, sport: f.value.sport, game_type: type.value,
    game_date: own ? f.value.own_date : gDate.value, start_time: gameRange.value.start, end_time: gameRange.value.end,
    price_per_person: Number(f.value.price_per_person) || 0, currency: currency.value,
    manual_participants: f.value.manual_participants, deposit_per_person: f.value.deposit_per_person,
    max_players: seats, skill_level: f.value.skill_level,
    allow_waitlist: f.value.allow_waitlist !== false,
    prize_pot: prizeTotal.value, prize_note: prizeBreakdown.value,
    custom_location_name: own ? f.value.loc_name.trim() : '',
    custom_location_address: own ? f.value.loc_address.trim() : '',
    hide_location: own ? !!f.value.hide_location : false,
    description: f.value.description, images: f.value.images, status: 'open',
    signup_form: signupForm.value,
    request_deadline: f.value.request_deadline ? new Date(f.value.request_deadline).toISOString() : null,
    approval_mode: 'instant',
    // The server prices the bill and reserves the court — it only needs to know
    // how the host wants to collect seat money and how many points to spend.
    rewards: rewardSelection.value,
    payment_mode: effectiveTicketMode.value,
    payment_method: payMethod.value || null,
    // Saved with the game itself, so there's no follow-up write to go wrong.
    community_id: communityId.value || null,
    community_public: !!listPublic.value,
    lock_minutes_before: Number(f.value.lock_minutes_before) || null,
    play_format: type.value === 'game' ? (f.value.play_format || null) : null,
    courts_count: type.value === 'game' && f.value.play_format ? (Number(f.value.courts_count) || 1) : null,
  })
  saving.value = false
  if (res.error) { err.value = res.error; return }
  saveCustomerPhone(selectedCountry.value?.id, f.value.host_whatsapp || f.value.host_phone)
  // Money is owed: the event exists but is not live, and the share link only
  // appears once Stripe confirms. Keep the draft so nothing is lost if the host
  // backs out of checkout — the return handler clears it.
  if (res.requiresPayment && res.checkoutUrl) { window.location.href = res.checkoutUrl; return }
  clearHostDraft()   // published — drop the autosaved draft
  published.value = { id: res.game.id, type: type.value }   // show the share modal
}
async function publishTournament() {
  if (rewardSelection.value && !rewardsControl.value?.validate()) { err.value = 'Review your refreshed points discount before publishing.'; return }
  saving.value = true
  const res = await createTournament({
    host_customer_id: isCustomer.value ? customer.value.id : null,
    host_name: f.value.host_name, host_phone: f.value.host_phone, host_whatsapp: f.value.host_whatsapp || f.value.host_phone,
    city_id: selectedCity.value?.id || null, country_id: selectedCountry.value?.id || null, currency: currency.value,
    title: f.value.title, sport: f.value.sport, skill_level: f.value.skill_level, description: f.value.description,
    price_per_person: Number(f.value.price_per_person) || 0, num_teams: numTeams.value,
    prize_pot: prizeTotal.value, prize_note: prizeBreakdown.value,
    rewards: rewardSelection.value,
    payment_mode: effectiveTicketMode.value,
    payment_method: payMethod.value || null,
    approval_mode: f.value.approval_mode,
    community_id: communityId.value || null,
    community_public: !!listPublic.value,
    lock_minutes_before: Number(f.value.lock_minutes_before) || null,
    signup_form: signupForm.value,
    request_deadline: f.value.request_deadline ? new Date(f.value.request_deadline).toISOString() : null,
    matches: rounds.value.flatMap((rd, r) => rd.games.map((gm, g) => ({
      round: r, index: g, listing_id: gm.listing_id, location_id: gm.location_id,
      date: gm.date, start_time: gm.slot.start_time, end_time: gm.slot.end_time,
      price: Number(gm.slot.price) || 0, bookbollOwned: !!gm.owned,
    }))),
  })
  saving.value = false
  if (res.error) { err.value = res.error; return }
  saveCustomerPhone(selectedCountry.value?.id, f.value.host_whatsapp || f.value.host_phone)
  if (res.requiresPayment && res.checkoutUrl) { window.location.href = res.checkoutUrl; return }
  clearHostDraft()   // published — drop the autosaved draft
  published.value = { id: res.tournament.id, type: 'tournament' }   // show the share modal
}
// "Publish" first validates + checks contact, then pops the "important bits" waiver modal.
const showWaiver = ref(false)
async function publish() {
  if (imgUploading.value) { err.value = 'Wait for your photos to finish uploading.'; return }
  for (let checkStep = 1; checkStep < lastStep.value; checkStep++) {
    if (!validateStep(checkStep)) { step.value = checkStep; return }
  }
  // Mandatory: must have a Bookboll account before publishing (the host is linked to it).
  if (!isCustomer.value && !(await ensureSignedIn())) return
  if (!f.value.host_name.trim() || !(f.value.host_whatsapp.trim() || f.value.host_phone.trim())) { err.value = 'Add your name and a WhatsApp/phone so players can reach you.'; return }
  // The request-to-join deadline must be before the event starts (can't apply once it has begun).
  if (f.value.request_deadline && eventStartLocal.value && new Date(f.value.request_deadline).getTime() >= new Date(eventStartLocal.value).getTime()) {
    err.value = `Set the join deadline before the ${type.value === 'tournament' ? 'tournament' : type.value === 'event' ? 'hangout' : 'game'} starts.`; return
  }
  err.value = ''
  showWaiver.value = true   // confirm the important bits, then publish from the modal
}
// Confirm from the waiver modal (requires the "I understand" tick).
function confirmPublish() {
  if (!hostWaiver.value) return
  showWaiver.value = false
  type.value === 'tournament' ? publishTournament() : publishGame()
}
// Opening the auth gate inline keeps the in-progress host wizard intact (instead of
// navigating to /account). When it resolves, isCustomer flips and the wizard appears.
async function signInToHost() { await ensureSignedIn() }

// ── Post-publish: share modal (copy link / share) before viewing the event ──
const published = ref(null)   // { id, type } once created

// ── Reserved-slot countdown ────────────────────────────────────────────────────
// The courts the host picks are held for the platform window (like a normal checkout),
// so nobody grabs them mid-setup. Surface the remaining time so the host publishes
// before it lapses; "Refresh" re-holds every picked slot for a fresh window.
const nowTick = ref(Date.now())
let holdTicker = null
onMounted(() => { holdTicker = setInterval(() => { nowTick.value = Date.now() }, 1000) })

// Back from paying for the courts. `published` carries the event Stripe just paid
// for, so the share modal opens exactly as it does for a free event; `payment=
// cancelled` means the event and its court holds were released and the host has
// to start again — their draft is still here.
onMounted(() => {
  if (route.query.published) {
    discardDraft()
    resumedDraft.value = false
    published.value = { id: String(route.query.published), type: String(route.query.type || 'game') }
    router.replace({ path: route.path, query: {} })
    return
  }
  if (route.query.payment === 'cancelled') {
    err.value = 'Payment was not completed, so the event was not published and the courts were released. You can pick your slots again below.'
    router.replace({ path: route.path, query: {} })
  }
})
onBeforeUnmount(() => { if (holdTicker) clearInterval(holdTicker) })
// The soonest any currently-picked court is released (0 = nothing held / holds not live).
const holdDeadline = computed(() => {
  if (published.value) return 0
  if (isGameLike.value) return gHoldExpiresAt.value || 0
  if (type.value === 'tournament') {
    const ends = rounds.value.flatMap(rd => rd.games).filter(g => g.slot && g.holdExpiresAt).map(g => g.holdExpiresAt)
    return ends.length ? Math.min(...ends) : 0
  }
  return 0
})
const holdRemainingMs = computed(() => holdDeadline.value ? holdDeadline.value - nowTick.value : 0)
const holdActive = computed(() => holdRemainingMs.value > 0)
const holdExpired = computed(() => holdDeadline.value > 0 && holdRemainingMs.value <= 0)
const holdMMSS = computed(() => {
  const s = Math.max(0, Math.round(holdRemainingMs.value / 1000))
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
})
const holdLow = computed(() => holdActive.value && holdRemainingMs.value <= 120000)   // ≤2 min → nudge
const holdRefreshing = ref(false)
// Re-hold every currently-picked slot for a fresh window (holdSlots only needs the listing id).
async function refreshHolds() {
  if (holdRefreshing.value) return
  holdRefreshing.value = true
  try {
    const stamp = held => held?.expiresAt ? new Date(held.expiresAt).getTime() : 0
    if (isGameLike.value) {
      if (gCourt.value && gDate.value && gSel.value.length)
        gHoldExpiresAt.value = stamp(await holdSlots({ id: gCourt.value }, gDate.value, gSel.value.map(s => ({ start_time: s.start_time, end_time: s.end_time })), { purpose: 'event' }))
    } else {
      for (const rd of rounds.value) for (const gm of rd.games) {
        if (!gm.slot || !gm.listing_id || !gm.date) continue
        gm.holdExpiresAt = stamp(await holdSlots({ id: gm.listing_id }, gm.date, [{ start_time: gm.slot.start_time, end_time: gm.slot.end_time }], { purpose: 'event' }))
      }
    }
  } catch { /* best-effort */ }
  holdRefreshing.value = false
}

// ── Autosave: an accidental refresh (or a mobile browser evicting the tab) used to
// wipe a half-built event. Mirror the basics + step into the sessionStorage-backed
// draft as the host types; the court-pick round trip's own richer save (which also
// carries slots / the bracket) is never clobbered.
let draftTimer = null
function persistDraft() {
  clearTimeout(draftTimer)
  if (!type.value || published.value || restoringDraft.value || hostDraft.selectedCourtId) return
  const patch = { type: type.value, basics: { ...f.value }, step: step.value, communityId: communityId.value,
    savedGameBooking: type.value === 'game' && gCourt.value ? { listingId:gCourt.value, date:gDate.value, slots:gSel.value.map(s=>({...s})), holdExpiresAt:gHoldExpiresAt.value, paymentMethod:payMethod.value } : null }
  if (type.value === 'tournament' && numTeams.value) {
    patch.numTeams = numTeams.value
    patch.games = serializeGames()
  }
  saveHostDraft(patch)
}
onMounted(() => window.addEventListener('pagehide', persistDraft))
onBeforeUnmount(() => { persistDraft(); window.removeEventListener('pagehide', persistDraft) })
watch([f, type, step, numTeams, gCourt, gDate, gSel, gHoldExpiresAt, payMethod], () => {
  if (!type.value || published.value || restoringDraft.value) return
  clearTimeout(draftTimer)
  draftTimer = setTimeout(persistDraft, 400)
}, { deep: true })
const linkCopied = ref(false)
const TYPE_LABEL = { game: 'game', event: 'hangout', tournament: 'tournament' }
const publishedLabel = computed(() => TYPE_LABEL[published.value?.type] || 'event')
const publishedPath = computed(() => !published.value ? '' : (published.value.type === 'tournament' ? `/tournaments/${published.value.id}` : `/games/${published.value.id}`))
const publishedUrl = computed(() => published.value ? `${appBaseUrl()}${publishedPath.value}` : '')
async function copyPublishedLink() {
  try { await navigator.clipboard.writeText(publishedUrl.value); linkCopied.value = true; setTimeout(() => { linkCopied.value = false }, 2000) } catch (e) { /* clipboard blocked */ }
}
async function sharePublished() {
  const text = `Join my ${publishedLabel.value} on Bookboll`
  if (navigator.share) { try { await navigator.share({ title: f.value.title || 'Bookboll event', text, url: publishedUrl.value }) } catch (e) { /* cancelled */ } }
  else window.open(`https://wa.me/?text=${encodeURIComponent(text + ' — ' + publishedUrl.value)}`, '_blank')
}
function goToPublished() { const p = publishedPath.value; published.value = null; router.push(p) }
</script>

<template>
  <div class="hg" :class="{ 'hg-wide': isWideStep, 'hg-choosing': !type, 'hg-reviewing': step===lastStep }">
    <router-link :to="communityId ? `/communities/${communityId}` : '/games'" class="cback"><ArrowLeft :size="16" /> Back to {{ communityId ? 'community' : 'events' }}</router-link>

    <!-- games not enabled yet -->
    <div v-if="gamesEnabled === false" class="hg-signin">
      <CalendarDays :size="34" /><h2>Events are coming soon!</h2>
      <p>Hosting isn't switched on just yet. Check back shortly.</p>
      <router-link to="/" class="hg-signin-btn">Back to home</router-link>
    </div>

    <!-- not signed in -->
    <div v-else-if="!isCustomer" class="hg-signin">
      <Sparkles :size="34" /><h2>Sign in to host</h2>
      <p>Book a venue, set your spot price and bring players together.</p>
      <button type="button" class="hg-signin-btn" @click="signInToHost">Sign in / Create account</button>
    </div>

    <!-- TYPE CHOOSER -->
    <template v-else-if="!type">
      <div v-if="communityId && communityName" class="hg-community-chip"><UsersRound :size="13" /> Posting to <b>{{ communityName }}</b></div>
      <div v-if="communityBlocked" class="hg-community-blocked" role="status"><UsersRound :size="14" /> Only the owner, admins and moderators of <b>{{ communityBlocked }}</b> can host meetups there. You can still host this as a public event.</div>
      <h1>Host a game{{ communityId && communityName ? ' for ' + communityName : '' }}</h1>
      <p class="hg-sub">Book a venue, set your spot price and bring players together.</p>

      <!-- Unfinished draft: continue it, or start something new below -->
      <div v-if="draftAvailable" class="hg-draft">
        <div class="hg-draft-txt">
          <b>You have an unfinished {{ draftLabel }}<template v-if="draftTitle"> — “{{ draftTitle }}”</template></b>
          <small>Continue where you left off, or start a new one below.</small>
        </div>
        <div class="hg-draft-btns">
          <button type="button" class="hg-draft-go" @click="continueDraft">Continue draft</button>
          <button type="button" class="hg-draft-x" @click="discardDraft">Discard</button>
        </div>
      </div>

      <section class="hg-audience" aria-labelledby="host-audience-title">
        <h2 id="host-audience-title">Who can join your game?</h2>
        <div class="hg-audience-options">
          <div class="hg-audience-public">
            <Gamepad2 :size="26" /><h3>Open to everyone</h3>
            <p>Players book a spot and join after payment.</p>
            <button type="button" class="hg-next" @click="startPublicGame">Skip &amp; choose venue <ArrowRight :size="17" /></button>
          </div>
          <div class="hg-audience-community">
            <ShieldCheck :size="26" /><h3>Only approved players?</h3>
            <p>Use a private community. Approve people once, then members can join your games.</p>
            <button v-if="!communityChoiceOpen && !communityId" type="button" class="hg-audience-open" @click="communityChoiceOpen = true">Host for a community <ArrowRight :size="17" /></button>
            <div v-else class="hg-audience-picker">
              <label for="host-community">Your community</label>
              <select id="host-community" :value="communityId" @change="selectManagedCommunity" :disabled="managedCommunitiesLoading">
                <option value="">{{ managedCommunitiesLoading ? 'Loading communities…' : 'Choose a community' }}</option>
                <option v-for="cm in myManagedCommunities" :key="cm.id" :value="String(cm.id)">{{ cm.name }} · {{ cm.is_private ? 'Private' : 'Open' }}</option>
              </select>
              <p v-if="communityId" class="hg-audience-selected">Members of {{ communityName }} can join. Private communities require approval first.</p>
              <button v-if="communityId" type="button" class="hg-next" @click="chooseType('game')">Choose venue <ArrowRight :size="17" /></button>
              <router-link class="hg-audience-create" to="/communities/new?next=host-game&amp;privacy=private">Create a private community <Plus :size="16" /></router-link>
            </div>
          </div>
        </div>
      </section>
    </template>

    <!-- WIZARD -->
    <template v-else>
      <!-- progress -->
      <nav class="hg-steps" aria-label="Event creation progress">
        <template v-for="(s, i) in steps" :key="s">
          <button type="button" class="hg-step" :aria-label="`Step ${i + 1}: ${s}`" :class="{ on: step === i + 1, done: step > i + 1 }" :disabled="i+1>step || saving" :aria-current="step===i+1 ? 'step' : undefined" @click="step=i+1;err=''">
            <span class="hg-step-n"><Check v-if="step > i + 1" :size="13" /><template v-else>{{ i + 1 }}</template></span>
            <span class="hg-step-t">{{ s }}</span>
          </button>
          <span v-if="i < steps.length - 1" class="hg-step-bar" :class="{ done: step > i + 1 }"></span>
        </template>
      </nav>

      <div class="hg-stephead">
        <div v-if="communityId && communityName" class="hg-community-chip"><UsersRound :size="13" /> Posting to <b>{{ communityName }}</b></div>
      <div v-if="communityBlocked" class="hg-community-blocked" role="status"><UsersRound :size="14" /> Only the owner, admins and moderators of <b>{{ communityBlocked }}</b> can host meetups there. You can still host this as a public event.</div>
        <div class="hg-badge" :class="type">
          <component :is="type === 'tournament' ? Trophy : type === 'event' ? Calendar : Gamepad2" :size="15" /> {{ type === 'tournament' ? 'Tournament' : type === 'event' ? 'Hangout' : 'Game' }}
        </div>
        <span class="hg-stepcount">Step {{ step }} of {{ lastStep }}</span><h2 ref="stepHeading" tabindex="-1" class="hg-steptitle">{{ stepHead.title }}</h2>
        <p v-if="stepHead.sub" class="hg-stepsub">{{ stepHead.sub }}</p>
      </div>

      <HostFlowActions v-if="!(type === 'tournament' && step === 3 && schedulingMatch)" :label="actionLabel" :busy="saving || pricingVenue || imgUploading || gCourtLoading" :show-next="!needsSpotChoice || step >= lastStep" @back="back" @next="step >= lastStep ? publish() : next()" />
      <p v-if="err && [2,3,4].includes(step)" class="hg-err" role="alert">{{ err }}</p>
      <!-- Resumed-draft notice: the chooser was skipped to restore progress -->
      <div class="hg-floating-notices"><div v-if="resumedDraft" class="hg-resume">
        <Info :size="14" />
        <span>Draft restored.</span>
        <button type="button" class="hg-resume-btn" @click="startOver">Start over</button>
        <button type="button" class="hg-resume-x" aria-label="Dismiss" @click="resumedDraft = false"><X :size="14" /></button>
      </div>

      <!-- Reserved-slot countdown: the picked courts are held for the platform window; nudge
           the host to publish before it lapses, with a Refresh to re-hold for a fresh window. -->
      <div v-if="holdActive || holdExpired" class="hg-hold" :class="{ warn: holdLow || holdExpired }">
        <Clock :size="15" />
        <span v-if="holdActive" class="hg-hold-t">Court held · <b>{{ holdMMSS }}</b></span>
        <span v-else class="hg-hold-t">Hold expired. Check availability again.</span>
        <button type="button" class="hg-hold-btn" :disabled="holdRefreshing" @click="refreshHolds">
          <Loader v-if="holdRefreshing" :size="13" class="hg-spin" /><RefreshCw v-else :size="13" /> {{ holdRefreshing ? 'Refreshing…' : 'Refresh' }}
        </button>
      </div>

      </div>
      <section v-if="step === 2" class="hg-card hg-players">
        <label for="host-total-players" class="hg-l">How many total players are you hosting?</label>
        <p class="hg-note">Already confirmed + new players needed. Include yourself if you’re playing.</p>
        <div class="hg-player-control"><button type="button" aria-label="Fewer players" :disabled="Number(f.max_players) <= Math.max(2, f.manual_participants.length)" @click="f.max_players = Math.max(2, f.manual_participants.length, (Number(f.max_players) || 2) - 1)">−</button><input id="host-total-players" :aria-invalid="mediaAttempted && !!basicsErrors.max_players" ref="capacityInput" v-model.number="f.max_players" type="number" min="2" max="1000" class="hg-in" inputmode="numeric" placeholder="—" /><span>players</span><button type="button" aria-label="More players" :disabled="Number(f.max_players) >= 1000" @click="f.max_players = Math.min(1000, (Number(f.max_players) || 1) + 1)">+</button></div>
        <p v-if="mediaAttempted && basicsErrors.max_players" class="hg-field-error" role="alert">{{ basicsErrors.max_players }}</p><div class="hg-seat-count" aria-live="polite"><div class="hg-confirmed"><div class="hg-confirmed-control"><button type="button" aria-label="Fewer confirmed players" :disabled="confirmedCount <= 0" @click="confirmedCount--">−</button><input v-model.number="confirmedCount" aria-label="Already confirmed players" type="number" min="0" :max="Number(f.max_players)" /><button type="button" aria-label="More confirmed players" :disabled="confirmedCount >= Number(f.max_players || 0)" @click="confirmedCount++">+</button></div><span>Already confirmed</span></div><div class="open"><b>{{ Number(f.max_players) > 0 ? openSpots : '—' }}</b><span>{{ communityId ? 'Open to members' : 'Open to book' }}</span></div></div>
        <p v-if="!Number(f.max_players)" class="hg-note hg-capacity-help">Set your total players above to see how many places are available.</p><div v-else class="hg-seat-result">{{ f.manual_participants.length }} out of {{ Number(f.max_players) || 0 }} players added. <b>{{ openSpots }} {{ communityId ? 'spots open to community members' : 'spots open for public bookings' }}.</b></div>
        <label class="hg-waitlist-label"><input type="checkbox" v-model="f.allow_waitlist" /> Allow a waitlist when full <small>Free to join · pay only when offered a spot</small></label>
      </section>
      <section v-if="step === 3" class="hg-card"><template v-if="openSpots > 0">        <div class="hg-row">
          <div><label class="hg-l">{{ type === 'tournament' ? 'Price per team' : 'Price per spot' }} ({{ currency }}) <span class="hg-tip" tabindex="0" aria-label="Price help"><Info :size="15" /><span role="tooltip">Set a price for each open spot, or use the suggested price below.</span></span></label><input ref="priceInput" :aria-invalid="mediaAttempted && !!basicsErrors.price_per_person" :aria-describedby="mediaAttempted && basicsErrors.price_per_person ? 'host-price-error' : undefined" aria-label="Price per person" v-model="f.price_per_person" type="number" :min="minimumSpotPrice" step="0.01" class="hg-in" placeholder="0" /><p v-if="mediaAttempted && basicsErrors.price_per_person" id="host-price-error" class="hg-field-error">{{ basicsErrors.price_per_person }}</p>
            <div v-if="projectedReturn < hostCharge.courtTotal" class="hg-price-tip" role="status"><Info :size="16" /><span>Cover your venue cost: try <b>{{ currency }} {{ recommendedPrice.toLocaleString() }}</b> per spot.</span><button type="button" @click="f.price_per_person = recommendedPrice">Use price</button></div>
          </div>
        </div>
        <p v-if="minimumSpotPrice > 0" class="hg-minimum">Minimum {{ currency }} {{ minimumSpotPrice.toFixed(2) }} per spot — one tenth of the listing’s base price.</p>
        <p v-else-if="!ownSpot" class="hg-minimum">Your venue selection sets the minimum spot price. You can adjust it before publishing.</p>
        <section v-if="Number(f.price_per_person) > 0" class="hg-tickets hg-event-payments" aria-labelledby="event-payment-heading">
          <h3 id="event-payment-heading" class="hg-l">How will guests pay?</h3>
          <div class="hg-tk-grid">
            <button type="button" class="hg-tk hg-tk-online" :class="{ on: effectiveTicketMode === 'full_online' }" :aria-pressed="effectiveTicketMode === 'full_online'" @click="f.payment_mode = 'full_online'">
              <span class="hg-tk-t"><CreditCard :size="20" /> Full online payment <span class="hg-tk-chip">Recommended</span></span>
              <strong>{{ eventFeeRate }}% Bookboll fee</strong>
              <span class="hg-tk-foot">Use it for future bookings. No cash withdrawals.</span>
            </button>
            <button type="button" class="hg-tk hg-tk-deposit" :class="{ on: effectiveTicketMode === 'deposit' }" :aria-pressed="effectiveTicketMode === 'deposit'" @click="f.payment_mode = 'deposit'">
              <span class="hg-tk-t"><Banknote :size="20" /> Deposit + on arrival <span class="hg-tk-chip hg-tk-risk">Risky · less secure</span></span>
              <strong>{{ eventFeeRate }}% Bookboll fee</strong>
              <span class="hg-tk-d">Choose the online deposit. Collect the rest directly on arrival.</span>
            </button>
          </div>
          <div v-if="effectiveTicketMode === 'deposit'" class="hg-deposit-field"><label for="host-deposit" class="hg-l">Online deposit per spot ({{ currency }})</label><input id="host-deposit" v-model="f.deposit_per_person" class="hg-in" :class="{ invalid: depositError }" :aria-invalid="!!depositError" aria-describedby="host-deposit-help" type="number" :min="spotSplit.platformFee" :max="Number(f.price_per_person)" :step="1 / (eventConfig.minorFactor || 100)" required placeholder="Enter deposit" /><small id="host-deposit-help" :class="{'hg-field-error': depositError }">{{ depositError || `Minimum ${money(spotSplit.platformFee)} · maximum ${money(Number(f.price_per_person))}` }}</small></div>
          <EventFeeSummary v-if="!depositError" :deposit="f.deposit_per_person === '' ? null : Number(f.deposit_per_person)" :currency="currency" :price="Number(f.price_per_person)" :mode="effectiveTicketMode" :fee-rate="eventFeeRate" :minor-factor="eventConfig.minorFactor" :unit="feeUnit" :own-spot="ownSpot" />
        </section>


        <section class="hg-coverage" aria-label="Booking cost coverage"><h3>Tip: Cover your venue booking cost</h3><div class="hg-coverage-figures"><div><span>Venue cost</span><b>{{ money(hostCharge.courtTotal) }}</b></div><div class="hg-coverage-return"><span>Your estimated total</span><b>{{ money(projectedReturn) }}</b></div></div><p>{{ openSpots }} paid spots after fees<template v-if="manualContributors"> + {{ manualContributors }} direct contributions, no fees</template></p><small>Assumes all {{ Number(f.max_players) || 0 }} players pay. Players you add pay you directly; Bookboll does not collect their contribution.</small></section>
        </template><p v-if="!openSpots" class="hg-note">All places are already filled. No public spot payments or platform fees will be collected.</p>
</section>

      <!-- Game details -->
      <div v-if="step === 4" class="hg-card hg-game-details"><div class="hg-section-title"><Trophy :size="22" /><h3>Game details</h3></div>
        <label class="hg-l">{{ type === 'tournament' ? 'Tournament name *' : type === 'event' ? 'Hangout title *' : 'Title *' }}</label>
        <input ref="titleInput" required :aria-invalid="mediaAttempted && !!basicsErrors.title" :aria-describedby="mediaAttempted && basicsErrors.title ? 'host-title-error' : undefined" aria-label="Event title" v-model="f.title" class="hg-in" :placeholder="type === 'tournament' ? 'e.g. Ramadan Cup' : type === 'event' ? 'e.g. Sunday picnic & football' : 'e.g. Friday night 5-a-side'" />
        <p v-if="mediaAttempted && basicsErrors.title" id="host-title-error" class="hg-field-error">{{ basicsErrors.title }}</p>
        <div class="hg-row">
          <div class="hg-sport-wrap">
            <label class="hg-l">{{ type === 'event' ? 'Activity (optional)' : 'Sport *' }}</label>
            <input ref="sportInput" :required="type !== 'event'" :aria-invalid="mediaAttempted && !!basicsErrors.sport" :aria-describedby="mediaAttempted && basicsErrors.sport ? 'host-sport-error' : undefined" aria-label="Sport or activity" v-model="f.sport" class="hg-in"
                   :placeholder="type === 'event' ? 'Football, bowling, board games…' : 'Search or type a sport…'"
                   @focus="sportOpen = true" @input="sportOpen = true" @blur="onSportBlur" />
            <p v-if="mediaAttempted && basicsErrors.sport" id="host-sport-error" class="hg-field-error">{{ basicsErrors.sport }}</p>
            <div v-if="sportOpen" class="hg-sport-dd">
              <button v-for="t in filteredSports" :key="t" type="button" class="hg-sport-opt"
                      :class="{ on: f.sport === t }" @mousedown.prevent="pickSport(t)">{{ t }}</button>
            </div>
          </div>
          <div v-if="type !== 'event'"><label class="hg-l">Skill level</label>
            <select v-model="f.skill_level" class="hg-in">
              <option value="all">All levels</option><option value="beginner">Beginner</option>
              <option value="intermediate">Intermediate</option><option value="advanced">Advanced</option>
            </select>
          </div>
        </div>
        <!-- Community event: who can see it (members-only by default, opt-in to public) -->
        <div v-if="communityId" class="hg-tickets">
          <label class="hg-l">Who can see this {{ type === 'tournament' ? 'tournament' : type === 'event' ? 'hangout' : 'game' }}?</label>
          <div class="hg-cv">
            <button type="button" class="hg-cv-opt" :class="{ on: !listPublic }" @click="listPublic = false">
              <UsersRound :size="17" /><b>Community event</b><span>Keep the game within {{ communityName || 'your community' }}.</span>
            </button>
            <button type="button" class="hg-cv-opt" :class="{ on: listPublic }" @click="listPublic = true">
              <Sparkles :size="17" /><b>Also show in Events</b><span>Help others discover it. They must join your community before joining the game.</span>
            </button>
          </div>
        </div>

        <details v-if="type !== 'event'" class="hg-disclosure"><summary>Prize pot <span>Optional</span></summary>
        <div class="hg-prize-toggle">
          <div class="hg-prize-tl">
            <div class="hg-prize-tt"><Gift :size="16" /> Offer a prize pot?</div>
            <div class="hg-prize-td">Reward the winners — it helps attract {{ type === 'tournament' ? 'teams' : 'players' }}.</div>
          </div>
          <button type="button" class="hg-switch" :class="{ on: f.prize_on }" @click="togglePrize" :aria-pressed="f.prize_on"><span class="hg-switch-k"></span></button>
        </div>
        <div v-if="f.prize_on" class="hg-prize-box">
          <div v-for="(p, i) in f.prize_places" :key="i" class="hg-prize-row">
            <span class="hg-prize-badge">{{ placeBadge(i) }}</span>
            <span class="hg-prize-place">{{ ordinal(i + 1) }} place</span>
            <div class="hg-prize-amt"><span class="hg-prize-cur">{{ currency }}</span><input v-model="p.amount" type="number" min="0" placeholder="0" /></div>
            <button v-if="f.prize_places.length > 1" type="button" class="hg-prize-x" @click="removePlace(i)" title="Remove"><X :size="15" /></button>
            <span v-else class="hg-prize-x ghost"></span>
          </div>
          <button type="button" class="hg-prize-add" @click="addPlace"><Plus :size="15" /> Add another place</button>
          <div class="hg-prize-total"><span>Total prize pot</span><b>{{ currency }} {{ prizeTotal.toLocaleString() }}</b></div>
          <div class="hg-note"><Info :size="14" /> You pay the winner(s) yourself — Bookboll never holds, guarantees or pays prizes.</div>
        </div>
        </details>

        <!-- Description (+ Photos for games/hangouts) side-by-side to use the width -->
        <section class="hg-media" aria-labelledby="host-media-heading">
          <h2 id="host-media-heading">{{ isGameLike ? 'Photos & description' : 'Event description' }}</h2>
          <p class="hg-media-help">{{ isGameLike ? 'Tell players what to expect.' : 'Tell teams what to expect at your tournament.' }}</p>
          <div :class="{ 'hg-twocol': isGameLike }">
          <div>
            <label for="host-description" class="hg-l">About your event <span class="hg-required">Required</span></label>
            <textarea id="host-description" ref="descriptionInput" required :aria-invalid="mediaAttempted && !!mediaErrors.description" :aria-describedby="mediaAttempted && mediaErrors.description ? 'host-description-error' : undefined" v-model="f.description" class="hg-in hg-ta" :rows="isGameLike ? 6 : 3" placeholder="Tell players what to expect — the format, who should come, what to bring, the vibe. This becomes the 'About this event' section on your event page."></textarea>
            <p v-if="mediaAttempted && mediaErrors.description" id="host-description-error" class="hg-field-error">{{ mediaErrors.description }}</p>
          </div>
          <div v-if="isGameLike">
            <div id="host-photos-label" class="hg-l">Photos <span class="hg-required">Optional</span></div>
            <div class="hg-drop" role="group" aria-labelledby="host-photos-label" :class="{ on: dropActive }" @dragover.prevent="dropActive = true" @dragleave.prevent="dropActive = false" @drop.prevent="onGameDrop">
              <div v-if="f.images.length" class="hg-imgs">
                <div v-for="(img, i) in f.images" :key="img" class="hg-img" :style="{ backgroundImage: `url(${img})` }">
                  <span v-if="i === 0" class="hg-img-cover">Cover</span>
                  <button type="button" class="hg-img-x" @click="removeGameImage(i)" title="Remove photo"><X :size="13" /></button>
                </div>
              </div>
              <button id="host-photos" ref="photoButton" type="button" class="hg-drop-btn" :aria-describedby="mediaAttempted && mediaErrors.images ? 'host-photos-hint host-photos-error' : 'host-photos-hint'" :disabled="imgUploading" @click="pickGameFiles">
                <Loader v-if="imgUploading" :size="15" class="hg-spin" /><ImagePlus v-else :size="15" />
                {{ imgUploading ? 'Uploading…' : (f.images.length ? 'Add more photos' : 'Upload photos') }}
              </button>
              <input ref="gFileInput" type="file" accept="image/*" multiple class="hg-file" @change="onGameFilesChange" />
              <div id="host-photos-hint" class="hg-drop-hint">Add a cover photo to help players recognise your game.</div>
            </div>
            <div v-if="imgError" class="hg-img-err" role="alert">{{ imgError }}</div>
            <p v-if="mediaAttempted && mediaErrors.images" id="host-photos-error" class="hg-field-error">{{ mediaErrors.images }}</p>
          </div>
          </div>
        </section>
      </div>

      <!-- STEP 2 (game/hangout) — book a venue OR (hangout) use your own spot -->
      <template v-if="isGameLike && step === 1">
        <!-- hangout: WHERE it's hosted, on a screen of its own -->
        <div v-if="needsSpotChoice" class="hg-choose hg-spotchoose">
          <button type="button" class="hg-choice" @click="chooseSpot('venue')">
            <div class="hg-choice-ico venue"><Building2 :size="30" /></div>
            <div class="hg-choice-t">Book a Bookboll venue</div>
            <div class="hg-choice-d">Browse venues in {{ selectedCity?.name || 'your city' }}, open one and pick your date &amp; time. We hold the slot while you finish.</div>
            <div class="hg-choice-tags">
              <span><MapPin :size="12" /> A real venue, shown publicly</span>
              <span><Clock :size="12" /> Your slot is reserved</span>
            </div>
          </button>
          <button type="button" class="hg-choice" @click="chooseSpot('own')">
            <div class="hg-choice-ico own"><MapPin :size="30" /></div>
            <div class="hg-choice-t">Use my own spot</div>
            <div class="hg-choice-d">Your place, a park, the beach — anywhere. Name the spot and set the date, start time and how long it runs yourself.</div>
            <div class="hg-choice-tags">
              <span><Check :size="12" /> No court to book — your place, your time</span>
              <span><EyeOff :size="12" /> The exact address can stay private</span>
              <span class="hg-choice-fee"><Check :size="12" /> Free events are free to publish</span>
            </div>
          </button>
        </div>

        <template v-else>
          <!-- which path you're on, with a way back to the choice -->
          <div v-if="spotChoiceOn" class="hg-modebar">
            <span class="hg-modebar-t">
              <component :is="ownSpot ? MapPin : Building2" :size="15" />
              {{ ownSpot ? 'At your own spot' : 'Booking a Bookboll venue' }}
            </span>
            <button type="button" class="hg-modebar-x" @click="chooseSpot('')">Change</button>
          </div>

          <!-- hangout · own spot (no venue booking) -->
          <div v-if="ownSpot" class="hg-card">
            <label for="host-spot-name" class="hg-l">Spot name * <span class="hg-opt">shown publicly</span></label>
            <input id="host-spot-name" v-model="f.loc_name" class="hg-in" placeholder="e.g. JBR Beach · Marina / My rooftop" />
            <label for="host-spot-address" class="hg-l">Exact address / details <span class="hg-opt">optional</span></label>
            <input id="host-spot-address" v-model="f.loc_address" class="hg-in" placeholder="Building, street, map pin, parking…" />
            <div class="hg-row">
              <div><label for="host-date" class="hg-l">Date *</label><input id="host-date" v-model="f.own_date" type="date" :min="today" class="hg-in" /></div>
              <div><label for="host-time" class="hg-l">Start time *</label><input id="host-time" v-model="f.own_start" type="time" class="hg-in" /></div>
            </div>
            <label class="hg-l">How long does it run?</label>
            <select aria-label="Event duration" v-model.number="gameHours" class="hg-in">
              <option v-for="d in GAME_DURATIONS" :key="d.value" :value="d.value">{{ d.label }}</option>
            </select>
            <div v-if="f.own_start" class="hg-note"><Clock :size="14" /> Runs ~{{ fmtTime(normTime(f.own_start)) }}–{{ fmtTime(addMinutes(normTime(f.own_start), gameHours * 60)) }} ({{ durLabel(gameHours) }}).</div>

            <div class="hg-prize-toggle" style="margin-top:14px">
              <div class="hg-prize-tl">
                <div class="hg-prize-tt"><EyeOff :size="16" /> Hide the exact spot?</div>
                <div class="hg-prize-td">Only people you accept see the address; everyone else sees just the name.</div>
              </div>
              <button type="button" class="hg-switch" aria-label="Hide the exact spot" :class="{ on: f.hide_location }" @click="f.hide_location = !f.hide_location" :aria-pressed="f.hide_location"><span class="hg-switch-k"></span></button>
            </div>
            <div class="hg-note"><Info :size="14" /> Your <b>spot name</b> is always shown publicly{{ f.hide_location ? '; the exact address stays private until you accept someone.' : '.' }}</div>
            <div v-if="!(Number(f.price_per_person) > 0)" class="hg-note"><Info :size="14" /> Free to join, free to publish. No venue charge at your own spot.</div>
          </div>

          <!-- venue browse (games always · hangout "Book a Bookboll venue") -->
          <VenueBrowse v-else :courts="cityCourts" :venues="venues" :selected-id="gCourt" :currency="currency" :city-name="selectedCity?.name" @select="openCourtPage" />
        </template>
      </template>

      <!-- STEP 2 (tournament) — how many teams -->
      <template v-if="type === 'tournament' && step === 2">
        <div class="hg-card">
          <label class="hg-l">How many teams? *</label>
          <div class="hg-teams">
            <button v-for="n in TEAM_OPTIONS" :key="n" type="button" class="hg-team" :class="{ on: numTeams === n }" @click="pickTeams(n)">{{ n }}</button>
          </div>

          <div v-if="bracketPreview" class="hg-preview">
            <div class="hg-preview-h"><Trophy :size="16" /> {{ bracketPreview.rounds }} rounds · {{ bracketPreview.games }} games</div>
            <div class="hg-preview-rounds">
              <div v-for="(r, i) in bracketPreview.list" :key="i" class="hg-preview-r"><span>{{ r.name }}</span><b>{{ r.games }} game{{ r.games > 1 ? 's' : '' }}</b></div>
            </div>
            <div class="hg-note"><Info :size="14" /> Next you'll schedule each game — any venue, date and time. A round just has to finish before the next one starts.</div>
          </div>
        </div>
      </template>

      <!-- STEP 3 (tournament) — bracket chart; tap a game to set its court/date/time -->
      <template v-if="type === 'tournament' && step === 3">

        <!-- (A) picking a court for ONE match → browse court cards (same as the game flow) -->
        <template v-if="schedulingMatch">
          <button type="button" class="hg-chart-back" @click="backToChart"><ArrowLeft :size="15" /> Back to bracket</button>
          <VenueBrowse :courts="cityCourts" :venues="venues" :currency="currency" :city-name="selectedCity?.name" @select="openMatchCourt" />
        </template>

        <!-- (B) the bracket chart of game cards -->
        <template v-else>
          <div class="hg-auto">
            <div class="hg-auto-l">
              <div class="hg-auto-t"><Sparkles :size="16" /> Auto‑schedule {{ totalGames(numTeams) }} games</div>
              <div class="hg-auto-d">Set Game 1, then choose how the rest is planned: one back‑to‑back chain, or each round on its own day. You can still edit any game after.</div>
              <div v-if="autoErr" class="hg-roundwarn" style="margin-top:8px"><Info :size="14" /> {{ autoErr }}</div>
            </div>
            <button type="button" class="hg-auto-btn" :disabled="!firstGameReady || autoBusy" @click="openAutoSchedule">
              <Sparkles :size="16" /> {{ autoBusy ? 'Scheduling…' : 'Auto‑schedule rest' }}
            </button>
          </div>

          <!-- The plan we decided on — so the host knows exactly what was scheduled and why -->
          <div v-if="autoPlan" class="hg-ap">
            <div class="hg-ap-h"><Check :size="15" /> Schedule set — here's the plan</div>
            <div v-for="(pr, i) in autoPlan.rounds" :key="i" class="hg-ap-row">
              <span>{{ pr.name }}</span><b>{{ pr.label }}</b>
            </div>
            <div v-for="(n, i) in autoPlan.notes" :key="'n' + i" class="hg-ap-note"><Info :size="13" /> {{ n }}</div>
          </div>

          <div class="hg-chart-bar">
            <span class="hg-chart-prog" :class="{ done: scheduledCount === totalGames(numTeams) }">
              <Check :size="14" /> {{ scheduledCount }} / {{ totalGames(numTeams) }} games scheduled
            </span>
            <span v-if="!firstGameReady" class="hg-chart-hint"><Info :size="13" /> Tap Game 1 to start</span>
          </div>

          <div class="hg-bracket">
            <div v-for="(rd, r) in rounds" :key="r" class="hg-bcol">
              <div class="hg-bcol-h">
                <span class="hg-round-name">{{ roundName(r, rounds.length) }}</span>
                <Check v-if="rd.games.length && rd.games.every(g => g.slot)" :size="15" class="hg-round-ok" />
              </div>
              <div class="hg-bcol-games">
                <button v-for="(gm, g) in rd.games" :key="g" type="button" class="hg-mcard" :class="{ done: !!gm.slot }" @click="scheduleMatch(r, g)">
                  <div class="hg-mcard-top">
                    <span class="hg-mcard-n">Game {{ g + 1 }}</span>
                    <span class="hg-mcard-badge" :class="{ todo: !gm.slot }"><Check v-if="gm.slot" :size="12" /><Plus v-else :size="12" /></span>
                  </div>
                  <template v-if="gm.slot">
                    <div class="hg-mcard-line venue"><MapPin :size="12" /> {{ gm.courtName || gm.venueName || 'Venue' }}</div>
                    <div class="hg-mcard-line"><Calendar :size="12" /> {{ fmtDate(gm.date) }}</div>
                    <div class="hg-mcard-line"><Clock :size="12" /> {{ fmtTime(gm.slot.start_time) }}–{{ fmtTime(gm.slot.end_time) }}</div>
                    <div class="hg-mcard-edit"><Pencil :size="11" /> Change</div>
                  </template>
                  <div v-else class="hg-mcard-empty"><Plus :size="13" /> Set venue &amp; time</div>
                </button>
              </div>
            </div>
          </div>

          <!-- Mobile (≤760px): round-by-round tabs, Google-knockout style — tap a round
               to bring its games forward. Same cards + scheduleMatch handler as desktop. -->
          <div class="hg-mb">
            <div class="hg-mb-tabs" role="tablist" aria-label="Rounds">
              <button v-for="(rd, r) in rounds" :key="'tb' + r" type="button" class="hg-mb-tab"
                :class="{ on: r === activeBracketRound, done: rd.games.length && rd.games.every(g => g.slot) }"
                :aria-pressed="r === activeBracketRound" @click="goBracketRound(r)">
                <span class="hg-mb-tab-t">{{ roundName(r, rounds.length) }}</span>
                <span class="hg-mb-tab-c"><Check v-if="rd.games.length && rd.games.every(g => g.slot)" :size="11" /><template v-else>{{ rd.games.filter(g => g.slot).length }}/{{ rd.games.length }}</template></span>
              </button>
            </div>
            <div class="hg-mb-area" @pointerdown="onBracketSwipeStart" @pointerup="onBracketSwipeEnd">
              <Transition :name="bracketSlideDir > 0 ? 'hgm' : 'hgm-back'" mode="out-in">
                <div v-if="activeBracketCol" :key="activeBracketRound" class="hg-mb-col">
                  <button v-for="(gm, g) in activeBracketCol.games" :key="g" type="button" class="hg-mcard" :class="{ done: !!gm.slot }" @click="scheduleMatch(activeBracketRound, g)">
                    <div class="hg-mcard-top">
                      <span class="hg-mcard-n">Game {{ g + 1 }}</span>
                      <span class="hg-mcard-badge" :class="{ todo: !gm.slot }"><Check v-if="gm.slot" :size="12" /><Plus v-else :size="12" /></span>
                    </div>
                    <template v-if="gm.slot">
                      <div class="hg-mcard-line venue"><MapPin :size="12" /> {{ gm.courtName || gm.venueName || 'Venue' }}</div>
                      <div class="hg-mcard-line"><Calendar :size="12" /> {{ fmtDate(gm.date) }}</div>
                      <div class="hg-mcard-line"><Clock :size="12" /> {{ fmtTime(gm.slot.start_time) }}–{{ fmtTime(gm.slot.end_time) }}</div>
                      <div class="hg-mcard-edit"><Pencil :size="11" /> Change</div>
                    </template>
                    <div v-else class="hg-mcard-empty"><Plus :size="13" /> Set venue &amp; time</div>
                  </button>
                </div>
              </Transition>
            </div>
          </div>
          <div v-if="slotClashes" class="hg-roundwarn hg-clashwarn"><Info :size="14" /> {{ slotClashes }}</div>
          <div v-if="orderError" class="hg-roundwarn"><Info :size="14" /> {{ orderError }}</div>

          <!-- Auto-schedule preferences — minimal: two icon cards + chips -->
          <div v-if="autoModal" class="hg-am-backdrop" @click.self="autoModal = false">
            <div class="hg-am" role="dialog" aria-modal="true">
              <div class="hg-am-head">
                <span><Sparkles :size="16" /> Auto‑schedule</span>
                <button type="button" class="hg-am-x" @click="autoModal = false"><X :size="17" /></button>
              </div>

              <div class="hg-am-opts">
                <button type="button" class="hg-am-opt" :class="{ on: autoMode === 'chain' }" @click="autoMode = 'chain'">
                  <span class="hg-am-opt-ic"><Zap :size="22" /></span>
                  <span class="hg-am-opt-t">Back‑to‑back</span>
                  <span class="hg-am-opt-d">One chain · fastest</span>
                  <span class="hg-am-viz">
                    <i class="a"></i><i class="a"></i><i class="a"></i><i class="a"></i>
                  </span>
                </button>
                <button type="button" class="hg-am-opt" :class="{ on: autoMode === 'rounds' }" @click="autoMode = 'rounds'">
                  <span class="hg-am-opt-ic"><Calendar :size="22" /></span>
                  <span class="hg-am-opt-t">Round per day</span>
                  <span class="hg-am-opt-d">Rest between rounds</span>
                  <span class="hg-am-viz">
                    <i class="a"></i><i class="a"></i><i class="gap"></i><i class="b"></i><i class="gap"></i><i class="c"></i>
                  </span>
                </button>
              </div>

              <template v-if="autoMode === 'rounds'">
                <div class="hg-am-row">
                  <span class="hg-am-rl">Rest days</span>
                  <div class="hg-am-chips">
                    <button v-for="o in [{ v: 0, l: '0' }, { v: 1, l: '1' }, { v: 2, l: '2' }, { v: 6, l: '1 wk' }]" :key="o.v"
                      type="button" class="hg-am-chip" :class="{ on: autoGap === o.v }" @click="autoGap = o.v">{{ o.l }}</button>
                  </div>
                </div>
                <div class="hg-am-row">
                  <span class="hg-am-rl">Day start</span>
                  <div class="hg-am-chips">
                    <button type="button" class="hg-am-chip" :class="{ on: autoDayStart === 'same' }" @click="autoDayStart = 'same'"><Clock :size="12" /> Game 1's time</button>
                    <button type="button" class="hg-am-chip" :class="{ on: autoDayStart === 'earliest' }" @click="autoDayStart = 'earliest'"><Zap :size="12" /> Earliest</button>
                  </div>
                </div>
              </template>

              <button type="button" class="hg-am-go" :disabled="autoBusy" @click="runAutoSchedule">
                <Sparkles :size="15" /> {{ autoBusy ? 'Scheduling…' : `Plan ${totalGames(numTeams)} games` }}
              </button>
              <div class="hg-am-foot">You can edit any game after.</div>
            </div>
          </div>
        </template>
      </template>

      <!-- LAST STEP — contact + review -->
      <div v-if="step >= lastStep - 1" class="hg-card">
        <div class="hg-final" :class="{review:step===lastStep}">
        <div v-if="step===lastStep-1" class="hg-final-main">
        <div class="hg-section-title"><UsersRound :size="22" /><div><h3>Your host profile</h3><p>Players use these details to reach you.</p></div></div>
        <div class="hg-row hg-contact-fields">
          <div><label class="hg-l">Your name *</label><input aria-label="Host name" v-model="f.host_name" class="hg-in" /></div>
          <div><label class="hg-l">WhatsApp *</label><PhoneInput v-model="f.host_whatsapp" :default-iso="selectedCountry?.iso_code" placeholder="WhatsApp number" /></div>
        </div>
        <details class="hg-disclosure"><summary>Add another phone number <span>Optional</span></summary><PhoneInput v-model="f.host_phone" :default-iso="selectedCountry?.iso_code" placeholder="Phone number" /></details>

        <details class="hg-disclosure"><summary>Joining deadline &amp; roster lock <span>Optional</span></summary>
        <label class="hg-l">Joining deadline <span class="hg-rec">Recommended</span></label>
        <input v-model="f.request_deadline" type="datetime-local" :max="eventStartLocal || undefined" class="hg-in" />
        <div class="hg-hint">Must be before the {{ type === 'tournament' ? 'tournament' : type === 'event' ? 'hangout' : 'game' }} starts — no new {{ type === 'tournament' ? 'team registrations' : 'players' }} are accepted after it. Leave empty to keep it open until it fills up.</div>

        <!-- Roster lock: when self-serve drops stop (Reclub-style anti-bailing) -->
        <label class="hg-l">Lock the roster <span class="hg-opt">no self-serve drop-outs after this</span></label>
        <div class="hg-lock-chips">
          <button v-for="o in [{ v: 0, l: 'At start' }, { v: 60, l: '1h before' }, { v: 120, l: '2h before' }, { v: 720, l: '12h before' }, { v: 1440, l: '24h before' }]" :key="o.v"
            type="button" class="hg-lock-chip" :class="{ on: Number(f.lock_minutes_before) === o.v }" @click="f.lock_minutes_before = o.v">{{ o.l }}</button>
        </div>
        <div class="hg-hint">Guests can leave before the roster locks. Paid spots are non-refundable if they cancel or do not attend. Refunds apply if you or Bookboll cancel the event.</div>

        </details>
        <!-- Optional live rounds: the game-day matchmaking engine — only for small
             court/racket sports (1–2 per side), never team sports like football. -->
        <details v-if="type === 'game' && supportsRounds" class="hg-disclosure"><summary>Live rounds <span>Optional</span></summary>
          <label class="hg-l">Run live rounds on game day? <span class="hg-opt">optional — auto-mixed matchups on your courts</span></label>
          <div class="hg-format-grid">
            <button type="button" class="hg-format" :class="{ on: !f.play_format }" @click="f.play_format = ''">
              <X :size="18" /><b>No rounds</b><span>Just play</span>
            </button>
            <button v-for="(fm, key) in PLAY_FORMATS" :key="key" type="button" class="hg-format" :class="{ on: f.play_format === key }" @click="f.play_format = key">
              <component :is="key === 'swiss' ? Trophy : key === 'king_court' ? Zap : RefreshCw" :size="18" />
              <b>{{ fm.label }}</b><span>{{ fm.hint }}</span>
            </button>
          </div>
          <div v-if="f.play_format" class="hg-format-opts">
            <div class="hg-am-row">
              <span class="hg-am-rl">Courts</span>
              <div class="hg-am-chips">
                <button v-for="n in [1, 2, 3, 4, 5, 6]" :key="n" type="button" class="hg-am-chip" :class="{ on: Number(f.courts_count) === n }" @click="f.courts_count = n">{{ n }}</button>
              </div>
            </div>
            <div class="hg-am-row">
              <span class="hg-am-rl">Per side</span>
              <div class="hg-am-chips">
                <button type="button" class="hg-am-chip" :class="{ on: Number(f.team_size) === 1 }" @click="f.team_size = 1">1v1</button>
                <button type="button" class="hg-am-chip" :class="{ on: Number(f.team_size) === 2 }" @click="f.team_size = 2">2v2</button>
              </div>
            </div>
            <div class="hg-hint">On game day you'll get a "Run rounds" panel: generate a round, tap the winners per court, and a live leaderboard updates automatically.</div>
          </div>
        </details>
        </div><!-- /hg-final-main -->

        <aside v-if="step===lastStep" class="hg-final-side">
        <div class="hg-review">
          <div class="hg-review-h">Your game <button type="button" class="hg-review-edit" @click="step=4"><Pencil :size="14" /> Edit details</button></div>
          <h3 class="hg-review-title">{{ f.title }}</h3><p v-if="f.sport" class="hg-review-sport">{{ f.sport }}</p>
          <template v-if="isGameLike && gameRange">
            <div v-if="!ownSpot" class="hg-review-row hg-review-venue"><span>Venue</span><b>{{ gVenueName }}</b><button type="button" class="hg-review-edit" @click="step=1">Change</button></div><div v-if="ownSpot" class="hg-review-row"><span>Where</span><b>{{ f.loc_name }}<span v-if="f.hide_location"> · exact spot hidden</span></b></div>
            <div class="hg-review-row"><span>When</span><b>{{ fmtDate(ownSpot ? f.own_date : gDate) }} · {{ fmtTime(gameRange.start) }}–{{ fmtTime(gameRange.end) }}<span v-if="ownSpot" class="hg-review-dur"> ({{ durLabel(gameHours) }})</span></b></div>
            <div class="hg-review-row"><span>{{ type === 'event' ? 'People' : 'Players' }}</span><b>{{ f.max_players }} total · {{ f.manual_participants.length }} confirmed · {{ openSpots }} open</b></div>
            <div v-if="Number(f.price_per_person) > 0" class="hg-review-row"><span>Tickets</span><b>{{ `${effectiveTicketMode === 'full_online' ? 'Full online' : 'Deposit + on arrival'} · ${eventFeeRate}% fee` }}</b></div>
          </template>
          <template v-else-if="type === 'tournament'">
            <div class="hg-review-row"><span>Format</span><b>{{ numTeams }} teams · {{ totalGames(numTeams) }} games</b></div>
            <div class="hg-review-row"><span>Venue slots reserved</span><b>{{ totalGames(numTeams) }} slots</b></div>
            <div class="hg-review-row"><span>Joining</span><b>{{ f.approval_mode === 'instant' ? 'Instant — no approval' : 'You approve registrations' }}</b></div>
            <div v-if="Number(f.price_per_person) > 0" class="hg-review-row"><span>Entry fees</span><b>{{ `${effectiveTicketMode === 'full_online' ? 'Full online' : 'Deposit + on arrival'} · ${eventFeeRate}% fee` }}</b></div>
          </template>
          <div class="hg-review-contact"><b>{{ f.host_name }}</b><span>{{ f.host_whatsapp || f.host_phone }}</span><button type="button" class="hg-review-edit" @click="step=lastStep-1">Edit contact &amp; rules</button></div><div v-if="prizeTotal > 0" class="hg-review-row hg-review-prize"><span><Gift :size="14" /> Prize pot</span><b>{{ currency }} {{ prizeTotal.toLocaleString() }}<span v-if="prizeBreakdown"> · {{ prizeBreakdown }}</span></b></div>
        </div>

        <div class="hg-pay">
          <!-- Only what this venue actually accepts — the same choice a customer
               booking the court would get. Hidden when there's nothing to choose. -->
          <div v-if="!ownSpot && payPlan.methods.length > 1" class="hg-paypick">
            <div class="hg-pay-h">How do you want to pay the venue?</div>
            <label v-for="m in payPlan.methods" :key="m" class="hg-paypick-opt" :class="{ on: payMethod === m }">
              <input type="radio" :value="m" v-model="payMethod" />
              <span class="hg-paypick-txt">
                <span class="hg-paypick-lbl">{{ payLabel[m] }}</span>
                <span class="hg-paypick-sub">
                  <template v-if="m === 'online'">{{ hostCharge.cur }} {{ hostCharge.courtTotal.toLocaleString() }} now</template>
                  <template v-else-if="m === 'cash'">Nothing now — settle it at the venue</template>
                  <template v-else>{{ hostCharge.cur }} {{ splitCourt(hostCharge.courtTotal, 'deposit', payPlan).now.toLocaleString() }} now, the rest at the venue</template>
                </span>
              </span>
            </label>
          </div>

          <div class="hg-pay-h">What you'll pay now</div>
          <div v-if="hostCharge.courtNow > 0" class="hg-pay-row"><span><template v-if="hostCharge.courtArrival > 0">Venue deposit (secures the venue{{ type === 'tournament' ? 's' : '' }}) <span class="hg-pay-nr">non-refundable</span></template><template v-else>Venue — full online</template></span><b>{{ hostCharge.cur }} {{ hostCharge.courtNow.toLocaleString() }}</b></div>
          <div v-else-if="!ownSpot && hostCharge.courtTotal > 0" class="hg-pay-row"><span>Venue — paid on arrival</span><b class="hg-pay-free">{{ hostCharge.cur }} 0</b></div>
          <div class="hg-pay-row hg-pay-total"><span>Total due now</span><b>{{ hostCharge.cur }} {{ hostCharge.dueNow.toLocaleString() }}</b></div>

          <CheckoutRewards v-if="!isWhiteLabel" ref="rewardsControl" v-model="rewardSelection" :kind="type === 'tournament' ? 'host_tournament' : 'host_game'" :country-id="loyaltyCountryId" :currency="hostCharge.cur" :checkout="rewardsCheckout" :total="hostCharge.courtTotal + hostCharge.serviceFee" :due-now="hostCharge.dueNow" :active="step === lastStep && hostCharge.dueNow > 0" />
          <div v-if="loyaltyAmount > 0" class="hg-pay-row hg-pay-charged"><span>Charged today with points off</span><b>{{ hostCharge.cur }} {{ dueNowNet.toLocaleString() }}</b></div>

          <template v-if="arrivalBreakdown.length">
            <div class="hg-pay-sub">Then pay the venue when you arrive<span v-if="arrivalBreakdown.length > 1"> — {{ arrivalBreakdown.length }} separate payments</span></div>
            <div v-for="(a, i) in arrivalBreakdown" :key="i" class="hg-pay-row hg-pay-arr">
              <span><MapPin :size="13" /> {{ a.name }} · {{ fmtDate(a.date) }}<span v-if="a.games > 1" class="hg-pay-g"> · {{ a.games }} games</span></span>
              <span>{{ hostCharge.cur }} {{ a.amount.toLocaleString() }}</span>
            </div>
            <div v-if="arrivalBreakdown.length > 1" class="hg-pay-arrtotal">Balance on arrival, total: {{ hostCharge.cur }} {{ hostCharge.dueArrival.toLocaleString() }}</div>
          </template>

        </div>
        </aside>
        </div><!-- /hg-final -->

        <details v-if="step===lastStep-1" class="hg-signup hg-disclosure"><summary>Sign-up questions <span>Optional</span></summary>

          <p class="hg-signup-sub">Ask people anything when they join (e.g. position, kit size, dietary needs).</p>
          <CustomFormBuilder v-model:fields="signupForm" />
        </details>
      </div>

      <div v-if="err && ![2,3,4].includes(step)" class="hg-err" role="alert">{{ err }}</div>
      <HostFlowActions v-if="!(type === 'tournament' && step === 3 && schedulingMatch)" bottom :context="`Step ${step} of ${lastStep} · ${steps[step-1]}`" :label="actionLabel" :busy="saving || pricingVenue || imgUploading || gCourtLoading" :show-next="!needsSpotChoice || step >= lastStep" @back="back" @next="step >= lastStep ? publish() : next()" />



    </template>

    <!-- "Important bits" waiver — pops up on Publish; must agree to continue -->
    <div v-if="showWaiver" class="hg-wv-back" @click.self="showWaiver = false">
      <div class="hg-wv">
        <button type="button" class="hg-wv-x" @click="showWaiver = false" aria-label="Close"><X :size="18" /></button>
        <LiabilityWaiver v-model="hostWaiver" kind="host" />
        <div class="hg-wv-actions">
          <button type="button" class="hg-wv-cancel" @click="showWaiver = false">Back</button>
          <button type="button" class="hg-wv-go" :disabled="!hostWaiver || saving" @click="confirmPublish">
            {{ saving ? 'Publishing…' : (dueNowNet > 0 ? `Pay ${hostCharge.cur} ${dueNowNet.toLocaleString()} & publish` : (type === 'tournament' ? 'Publish tournament' : type === 'event' ? 'Publish hangout' : 'Publish game')) }}
          </button>
        </div>
      </div>
    </div>

    <!-- Published! Invite-and-share modal -->
    <div v-if="published" class="hg-done-back">
      <div class="hg-done">
        <div class="hg-done-ico"><Check :size="26" /></div>
        <h2 class="hg-done-t">Your {{ publishedLabel }} is live!</h2>
        <p class="hg-done-d">Share the link to invite people directly — and it's also listed on Bookboll for players{{ selectedCity?.name ? ' in ' + selectedCity.name : '' }} to discover and join.</p>
        <div class="hg-done-link">
          <span class="hg-done-url">{{ publishedUrl }}</span>
          <button type="button" class="hg-done-copy" @click="copyPublishedLink"><component :is="linkCopied ? Check : Copy" :size="15" /> {{ linkCopied ? 'Copied!' : 'Copy' }}</button>
        </div>
        <router-link :to="publishedPath + '/requests'" class="hg-manage-players"><UsersRound :size="18" /> Add / Manage participants</router-link><div class="hg-done-actions">
          <button type="button" class="hg-done-share" @click="sharePublished"><Share2 :size="16" /> Share</button>
          <button type="button" class="hg-done-view" @click="goToPublished">View my {{ publishedLabel }}</button>
        </div>
      </div>
    </div>

  </div>
</template>

<style scoped>
.hg-seat-count{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));margin:24px 0;border:1px solid var(--border);border-radius:12px;overflow:hidden}.hg-seat-count>div{display:flex;flex-direction:column;gap:5px;padding:18px;text-align:center}.hg-seat-count b{font-size:28px}.hg-seat-count span{font-size:12px;color:var(--text-muted)}.hg-seat-count .open{background:var(--brand-tint,#eff6ff);color:var(--brand)}.hg-free-note{display:flex;gap:8px;padding:14px;background:var(--success-bg,#ecfdf5);color:var(--success-ink,#047857);border-radius:9px;font-size:13px;line-height:1.5}.hg-free-note svg{flex-shrink:0}.hg-person-row{display:flex;gap:12px;padding:18px 0;border-bottom:1px solid var(--border)}.hg-person-fields{flex:1;min-width:0}.hg-person-fields label{display:block;font-size:12px;margin:8px 0}.hg-person-number{color:var(--brand);font-weight:700;padding-top:14px}.hg-remove-person{align-self:flex-start;border:0;background:none;color:var(--text-muted);padding:12px;cursor:pointer}.hg-small-action{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--brand);background:var(--brand-tint,#eff6ff);color:var(--brand-ink,var(--brand));padding:10px 14px;border-radius:8px;margin-top:14px;font:inherit;font-weight:650;cursor:pointer}.hg-small-action:disabled{opacity:.45;cursor:default}.hg-seat-result{padding:16px 0;font-size:14px;line-height:1.6}.hg-waitlist-label{display:flex;align-items:center;gap:8px;font-size:14px}.hg-deposit-field{margin-top:20px;max-width:360px}.hg-deposit-field small{display:block;margin-top:8px;color:var(--text-muted)}.hg-cover-summary{border-top:1px solid var(--border);padding-top:18px}.hg-cover-summary>div{display:flex;justify-content:space-between;gap:14px;margin-bottom:12px;font-size:14px}.hg-cover-summary small{color:var(--text-muted);line-height:1.5;display:block}.hg-price-warning{display:flex;align-items:flex-start;gap:12px;padding:18px;margin-top:18px;background:var(--warning-bg,#fffbeb);color:var(--warning-ink,#92400e);border:1px solid #f3d18b;border-radius:12px}.hg-price-warning svg{flex-shrink:0}.hg-price-warning p{font-size:13px;line-height:1.5;margin:8px 0}.hg-price-warning .hg-small-action{margin-top:0}.hg-price-warning b{font-size:14px}@media(max-width:600px){.hg-person-fields .hg-row{grid-template-columns:1fr;gap:0}.hg-seat-count>div{padding:14px 6px}.hg-seat-count b{font-size:24px}.hg-person-row{gap:7px}.hg-cover-summary>div{font-size:13px}}

.hg-minimum{font-size:13px;line-height:1.5;color:var(--text-muted);margin:10px 0 20px}.hg-event-payments{margin-top:24px}.hg-event-payments .hg-tk{display:flex;flex-direction:column;gap:10px;min-width:0;text-align:start;padding:18px}.hg-event-payments .hg-tk-t{flex-wrap:wrap;gap:8px}.hg-event-payments .hg-tk>strong{font-size:20px;color:var(--text)}.hg-event-payments .hg-tk-foot{font-size:12px;line-height:1.5;color:var(--text-muted);margin-top:auto}.hg-event-payments .hg-tk-online.on{background:var(--brand-tint,#eff6ff);border-color:var(--brand)}.hg-event-payments .hg-tk-deposit.on{background:var(--warning-bg,#fffbeb);border-color:var(--warning-ink,#b45309)}.hg-event-payments .hg-tk-risk{color:var(--warning-ink,#92400e);background:var(--warning-bg,#fffbeb);white-space:normal}.hg-event-payments .hg-tk:focus-visible{outline:3px solid var(--brand);outline-offset:3px}@media(max-width:600px){.hg-event-payments .hg-tk-grid{grid-template-columns:1fr}.hg-event-payments .hg-tk{padding:16px}.hg-event-payments .hg-tk-t{font-size:15px}}

.hg { max-width: 880px; margin: 0 auto; }
.cback { display: inline-flex; align-items: center; gap: 6px; color: var(--brand-ink, var(--brand)); text-decoration: none; font-weight: 700; font-size: 14px; margin-bottom: 16px; }
.hg h1 { font-size: 27px; font-weight: 900; color: var(--text, #0f172a); margin: 0; }
.hg-sub { font-size: 14.5px; color: var(--text-muted, #64748b); margin: 8px 0 18px; line-height: 1.5; }

/* type chooser */
.hg-choose { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-top: 8px; }
.hg-choice { position: relative; text-align: left; background: var(--surface, #ffffff); border: 2px solid var(--border, #e2e8f0); border-radius: 18px; padding: 22px; cursor: pointer; transition: .12s; }
.hg-choice:hover:not(:disabled) { border-color: var(--brand-accent); transform: translateY(-2px); }
.hg-choice:disabled { opacity: .55; cursor: not-allowed; }
.hg-choice-ico { width: 56px; height: 56px; border-radius: 14px; display: flex; align-items: center; justify-content: center; color: #fff; margin-bottom: 12px; }
.hg-choice-ico.game { background: var(--brand-tint); color: var(--brand-ink); }
.hg-choice-ico.tourn { background: var(--danger-bg); color: var(--danger-ink); }
.hg-choice-ico.event { background: linear-gradient(135deg,#f59e0b,#d97706); }
.hg-choice-t { font-size: 18px; font-weight: 900; color: var(--text, #0f172a); }
.hg-choice-d { font-size: 13.5px; color: var(--text-muted, #64748b); line-height: 1.5; margin-top: 5px; }
.hg-choice-soon { display: inline-block; margin-top: 10px; font-size: 11.5px; font-weight: 800; color: var(--danger-ink, #be123c); background: var(--danger-bg, #fff1f2); padding: 3px 9px; border-radius: 999px; }

/* chooser: how it works + rules */
.hg-how { margin-top: 30px; }
.hg-how-h { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--text-light, #94a3b8); margin-bottom: 14px; text-align: center; }
.hg-how-steps { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
.hg-how-step { display: flex; gap: 11px; align-items: flex-start; }
.hg-how-n { flex-shrink: 0; width: 26px; height: 26px; border-radius: 50%; background: var(--brand); color: var(--brand-contrast, #fff); font-size: 13px; font-weight: 800; display: flex; align-items: center; justify-content: center; }
.hg-how-step b { display: block; font-size: 14px; font-weight: 800; color: var(--text, #0f172a); }
.hg-how-step > div > span { font-size: 12.5px; color: var(--text-muted, #64748b); line-height: 1.45; }
.hg-rules { display: flex; align-items: flex-start; gap: 9px; margin-top: 18px; background: var(--canvas, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 12px 14px; font-size: 12.5px; color: var(--text-secondary, #475569); line-height: 1.5; }
.hg-rules svg { color: var(--brand-ink, var(--brand)); flex-shrink: 0; margin-top: 1px; }
.hg-rules b { color: var(--text, #0f172a); }
@media (max-width: 640px) { .hg-how-steps { grid-template-columns: 1fr; } }

/* stepper */
.hg-steps { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; }
.hg-step { display: inline-flex; align-items: center; gap: 7px; color: var(--text-light, #94a3b8); font-weight: 800; font-size: 13px; }
.hg-step.on { color: var(--text, #0f172a); }
.hg-step-n { width: 24px; height: 24px; flex-shrink: 0; border-radius: 50%; background: var(--border, #e2e8f0); color: var(--text-muted, #64748b); display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 900; }
.hg-step.on .hg-step-n { background: var(--brand); color: #fff; }
.hg-step.done .hg-step-n { background: #16a34a; color: #fff; }
.hg-step-t { white-space: nowrap; }
.hg-step-bar { flex: 1; height: 2px; background: var(--border, #e2e8f0); border-radius: 2px; min-width: 10px; }
.hg-step-bar.done { background: #16a34a; }
@media (max-width: 560px) { .hg-step-t { display: none; } .hg-choose { grid-template-columns: 1fr; } }

/* per-step header */
.hg-stephead { margin-bottom: 18px; }
.hg-steptitle { font-size: 23px; font-weight: 900; color: var(--text, #0f172a); margin: 10px 0 4px; letter-spacing: -.01em; }
.hg-stepsub { font-size: 14.5px; color: var(--text-muted, #64748b); line-height: 1.5; margin: 0; max-width: 620px; }
.hg-format-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 8px; }
.hg-format { display: flex; flex-direction: column; align-items: center; gap: 4px; border: 2px solid var(--border, #e2e8f0); background: none; border-radius: 12px; padding: 12px 8px; cursor: pointer; font: inherit; color: var(--text-secondary, #475569); text-align: center; }
.hg-format b { font-size: 13px; color: var(--text, #0f172a); }
.hg-format span { font-size: 10.5px; color: var(--text-muted, #64748b); line-height: 1.3; }
.hg-format.on { border-color: #0d9488; background: var(--success-bg, #f0fdfa); }
.hg-format.on svg { color: #0d9488; }
.hg-format-opts { background: var(--canvas, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 12px 14px; margin-top: 8px; display: flex; flex-direction: column; gap: 10px; }
.hg-lock-chips { display: flex; gap: 8px; flex-wrap: wrap; }
.hg-lock-chip { border: 1.5px solid var(--border, #e2e8f0); background: none; color: var(--text-secondary, #475569); font-weight: 700; font-size: 12.5px; padding: 8px 14px; border-radius: 999px; cursor: pointer; }
.hg-lock-chip.on { background: #0f172a; border-color: #0f172a; color: #fff; }
.hg-community-chip { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 700; color: #0d9488; background: var(--success-bg, #f0fdfa); border: 1px solid var(--success-border, #99f6e4); padding: 5px 12px; border-radius: 999px; margin-bottom: 10px; }
.hg-community-blocked { display: flex; align-items: flex-start; gap: 8px; font-size: 13px; line-height: 1.5; color: var(--text-secondary, #475569); background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 10px; padding: 10px 14px; margin-bottom: 14px; }
.hg-community-blocked > svg { flex-shrink: 0; margin-top: 2px; }
.hg-community-chip b { font-weight: 900; }
.hg-cv { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.hg-cv-opt { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; text-align: left; background: none; border: 1.5px solid var(--border, #e2e8f0); border-radius: 14px; padding: 13px 14px; cursor: pointer; font: inherit; color: var(--text-secondary, #475569); }
.hg-cv-opt svg { color: var(--text-muted, #64748b); }
.hg-cv-opt b { font-size: 14.5px; font-weight: 800; color: var(--text, #0f172a); margin-top: 2px; }
.hg-cv-opt span { font-size: 12px; color: var(--text-muted, #64748b); line-height: 1.4; }
.hg-cv-opt.on { border-color: #0d9488; background: var(--success-bg, #f0fdfa); }
.hg-cv-opt.on svg, .hg-cv-opt.on b { color: #0d9488; }
@media (max-width: 560px) { .hg-cv { grid-template-columns: 1fr; } }
.hg-hold { display: flex; align-items: center; gap: 9px; flex-wrap: wrap; font-size: 13px; color: var(--info-ink, #0369a1); background: var(--info-bg, #f0f9ff); border: 1px solid var(--info-border, #bae6fd); border-radius: 12px; padding: 9px 12px; margin-bottom: 14px; }
.hg-hold-t { flex: 1; min-width: 180px; line-height: 1.35; }
.hg-hold-t b { font-variant-numeric: tabular-nums; font-weight: 900; }
.hg-hold.warn { color: var(--warning-ink, #b45309); background: var(--warning-bg, #fffbeb); border-color: var(--warning-border, #fde68a); }
.hg-hold-btn { flex-shrink: 0; display: inline-flex; align-items: center; gap: 5px; background: var(--surface, #ffffff); border: 1px solid currentColor; color: inherit; font: inherit; font-weight: 800; font-size: 12px; padding: 6px 11px; border-radius: 999px; cursor: pointer; }
.hg-hold-btn:disabled { opacity: .6; cursor: default; }

.hg-badge { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 800; padding: 5px 12px; border-radius: 999px; margin-bottom: 0; }
.hg-badge.game { background: var(--info-bg, #dbeafe); color: var(--info-ink, #1d4ed8); }
.hg-badge.tournament { background: var(--danger-bg, #ffe4e6); color: var(--danger-ink, #be123c); }
.hg-badge.event { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #b45309); }
/* Hangout "where will you host it?" — the venue flow and the own-spot flow each get
   a screen of their own, chosen on cards in the same language as the type chooser. */
.hg-spotchoose { grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); margin-top: 2px; }
.hg-choice-ico.venue { background: var(--success-bg); color: var(--success-ink); }
.hg-choice-ico.own { background: var(--violet-bg); color: var(--violet-ink); }
.hg-choice-tags { display: flex; flex-direction: column; gap: 6px; margin-top: 13px; }
.hg-choice-tags span { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 700; color: var(--text-muted, #64748b); }
.hg-choice-fee { color: var(--warning-ink, #b45309); }
/* Chosen path, with the way back to the choice */
.hg-modebar { display: flex; align-items: center; justify-content: space-between; gap: 10px; background: var(--bg, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 9px 10px 9px 14px; margin-bottom: 14px; }
.hg-modebar-t { display: inline-flex; align-items: center; gap: 7px; font-size: 13.5px; font-weight: 800; color: var(--text, #0f172a); }
.hg-modebar-x { border: 1px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text, #0f172a); font-weight: 800; font-size: 12.5px; padding: 6px 13px; border-radius: 9px; cursor: pointer; }
.hg-modebar-x:hover { border-color: var(--brand-accent); }

.hg-card { background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 18px; padding: 16px 18px; margin-bottom: 14px; }
.hg-h3 { font-size: 17px; font-weight: 800; color: var(--text, #0f172a); margin: 0 0 14px; }
.hg-signup { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--border, #eef2f6); }
.hg-signup .hg-h3 { margin-bottom: 4px; }
.hg-opt { font-size: 11.5px; font-weight: 700; color: var(--text-muted, #64748b); background: var(--bg, #f1f5f9); border-radius: 999px; padding: 2px 9px; vertical-align: middle; margin-left: 6px; }
.hg-signup-sub { font-size: 13px; color: var(--text-muted, #64748b); margin: 0 0 12px; }
.hg-l { display: block; font-size: 13.5px; font-weight: 700; color: var(--text-secondary, #334155); margin: 10px 0 5px; }
.hg-card > .hg-l:first-child, .hg-final-main > .hg-l:first-child, .hg-twocol > div > .hg-l:first-child { margin-top: 0; }
/* Two-column field layouts — use the horizontal space, cut vertical height. */
.hg-twocol { display: grid; grid-template-columns: 1fr 1fr; gap: 12px 18px; align-items: start; }
.hg-twocol .hg-ta { min-height: 132px; }
.hg-final { display: grid; grid-template-columns: 1.15fr 1fr; gap: 18px 24px; align-items: start; }
.hg-final-main, .hg-final-side { min-width: 0; }
.hg-final-side > .hg-review, .hg-final-side > .hg-pay { margin-top: 0; }
.hg-final-side > .hg-pay { margin-top: 12px; }
@media (max-width: 760px) { .hg-twocol, .hg-final { grid-template-columns: 1fr; } }
.hg-opt { font-size: 11px; font-weight: 700; color: var(--text-light, #94a3b8); background: var(--bg, #f1f5f9); padding: 1px 7px; border-radius: 999px; margin-left: 4px; }
.hg-in { width: 100%; box-sizing: border-box; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; padding: 12px 14px; font-size: 15px; outline: none; background: var(--surface, #ffffff); }
.hg-in:focus { border-color: var(--brand-accent); }
.hg-ta { resize: vertical; font-family: inherit; }
.hg-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.hg-note { position: relative; padding-left: 20px; font-size: 12.5px; color: var(--text-light, #94a3b8); margin-top: 8px; line-height: 1.4; }
.hg-note > svg { position: absolute; left: 0; top: 2px; }
/* Fee preview: it quotes real money, so it sits a shade darker than a plain hint */
.hg-feenote { color: var(--text-muted, #64748b); font-size: 13px; line-height: 1.5; }
.hg-feenote b { color: var(--text, #0f172a); font-weight: 800; }

/* How-players-pay ticket-mode cards (paid games/hangouts) */
.hg-tickets { margin-top: 14px; }
.hg-tk-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 6px; }
.hg-tk { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; text-align: left; padding: 13px 14px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 14px; background: var(--surface, #ffffff); cursor: pointer; transition: border-color .15s, box-shadow .15s; }
.hg-tk:hover { border-color: var(--border-strong, #cbd5e1); }
.hg-tk.on { border-color: var(--brand, #16a34a); box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand, #16a34a) 12%, transparent); }
.hg-tk-t { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; font-size: 13.5px; font-weight: 800; color: var(--text, #0f172a); }
.hg-tk-d { font-size: 12px; color: var(--text-muted, #64748b); line-height: 1.45; }
.hg-tk-chip { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .03em; color: var(--success-ink, #166534); background: var(--success-bg, #dcfce7); padding: 2px 7px; border-radius: 999px; }
.hg-tk-connect { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 10px; padding: 10px 12px; border: 1px dashed var(--border-strong, #cbd5e1); border-radius: 10px; font-size: 12.5px; color: var(--text-secondary, #475569); line-height: 1.45; }
.hg-tk-connect.ok { border-style: solid; border-color: var(--success-border, #bbf7d0); background: var(--success-bg, #f0fdf4); color: var(--success-ink, #166534); font-weight: 700; }
.hg-tk-connect > span:first-child { flex: 1; min-width: 180px; }
.hg-sc-ok { display: flex; gap: 7px; align-items: flex-start; }
.hg-sc-chip { margin-left: 6px; font-size: 11px; padding: 1px 6px; border-radius: 999px; background: rgba(127,127,127,.16); }
.hg-sc-warn { display: flex; gap: 6px; align-items: center; margin-top: 8px; font-size: 12.5px; opacity: .8; }
.hg-sc-links { display: flex; gap: 12px; align-items: center; margin-top: 10px; flex-wrap: wrap; }
.hg-sc-link { background: none; border: 0; padding: 0; font-size: 12.5px; font-weight: 600; text-decoration: underline; cursor: pointer; color: inherit; opacity: .8; }
.hg-sc-tabs { display: flex; gap: 6px; margin: 10px 0; flex-wrap: wrap; }
.hg-sc-tabs button { flex: 1; min-width: 150px; font-size: 12.5px; font-weight: 600; padding: 7px 10px; border-radius: 8px; cursor: pointer; border: 1px solid var(--line, #e5e7eb); background: transparent; color: inherit; }
.hg-sc-tabs button.on { border-color: var(--brand, #0f766e); background: color-mix(in srgb, var(--brand, #0f766e) 8%, transparent); }
.hg-sc-pane { display: flex; flex-direction: column; gap: 6px; }
.hg-sc-p { margin: 0 0 4px; font-size: 12.5px; line-height: 1.55; opacity: .8; }
.hg-sc-lbl { font-size: 12px; font-weight: 600; margin-top: 4px; }
.hg-sc-opt { font-weight: 400; opacity: .6; }
.hg-sc-note { margin: 4px 0 2px; font-size: 11.5px; line-height: 1.5; opacity: .68; }
.hg-sc-err { margin-top: 10px; font-size: 12.5px; color: var(--danger-ink, #dc2626); }
.hg-tk-acct { font-family: ui-monospace, monospace; font-size: 11.5px; font-weight: 600; color: var(--success-ink, #15803d); background: var(--success-bg, #dcfce7); padding: 2px 8px; border-radius: 999px; }
.hg-tk-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border: none; border-radius: 999px; background: #635bff; color: #fff; font-size: 12.5px; font-weight: 800; cursor: pointer; white-space: nowrap; }
.hg-tk-btn:disabled { opacity: .6; cursor: default; }
.hg-pay-free { color: var(--success-ink, #16a34a); }
@media (max-width: 640px) { .hg-tk-grid { grid-template-columns: 1fr; } }
.hg-hint { font-size: 12px; color: var(--text-light, #94a3b8); margin-top: 5px; line-height: 1.45; }
.hg-rec { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--success-ink, #0f766e); background: var(--success-bg, #ccfbf1); border-radius: 999px; padding: 2px 7px; margin-left: 6px; }
.hg-feehint { display: flex; align-items: flex-start; gap: 7px; font-size: 12.5px; color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); border: 1px solid var(--success-border, #99f6e4); border-radius: 10px; padding: 10px 12px; margin-top: 10px; line-height: 1.45; }
.hg-feehint b { color: var(--text, #0f172a); }
.hg-auto { display: flex; align-items: center; gap: 14px; background: linear-gradient(135deg,var(--danger-bg, #fff1f2),var(--danger-bg, #ffe4e6)); border: 1.5px solid #fecdd3; border-radius: 14px; padding: 16px; margin-bottom: 14px; }
.hg-auto-l { flex: 1; min-width: 0; }
.hg-auto-t { display: flex; align-items: center; gap: 7px; font-size: 15px; font-weight: 900; color: var(--danger-ink, #be123c); }
.hg-auto-d { font-size: 12.5px; color: var(--danger-ink, #9f1239); margin-top: 4px; line-height: 1.45; }
.hg-auto-btn { display: inline-flex; align-items: center; gap: 7px; flex-shrink: 0; background: #e11d48; color: #fff; font-weight: 800; font-size: 14px; padding: 12px 18px; border: none; border-radius: 12px; cursor: pointer; }
.hg-auto-btn:disabled { opacity: .5; cursor: not-allowed; }

/* Auto-schedule result plan (informs the host what was decided) */
.hg-ap { background: var(--success-bg, #f0fdf4); border: 1.5px solid var(--success-border, #bbf7d0); border-radius: 14px; padding: 14px 16px; margin-bottom: 14px; }
.hg-ap-h { display: flex; align-items: center; gap: 7px; font-size: 13.5px; font-weight: 900; color: var(--success-ink, #15803d); margin-bottom: 8px; }
.hg-ap-row { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; font-size: 13px; color: var(--success-ink, #166534); padding: 3px 0; }
.hg-ap-row span { font-weight: 700; flex-shrink: 0; }
.hg-ap-row b { font-weight: 600; text-align: right; }
.hg-ap-note { display: flex; align-items: flex-start; gap: 6px; font-size: 12px; color: var(--warning-ink, #92400e); background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 9px; padding: 8px 10px; margin-top: 8px; line-height: 1.45; }

/* Auto-schedule preferences modal */
.hg-am-backdrop { position: fixed; inset: 0; z-index: 1200; background: rgba(15,23,42,.55); display: flex; align-items: center; justify-content: center; padding: 14px; }
.hg-am { width: 100%; max-width: 440px; max-height: 92vh; overflow-y: auto; background: var(--surface, #ffffff); border-radius: 18px; padding: 18px; box-shadow: 0 24px 64px rgba(15,23,42,.35); }
.hg-am-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px; }
.hg-am-head > span { display: inline-flex; align-items: center; gap: 8px; font-size: 15.5px; font-weight: 900; color: var(--text, #0f172a); }
.hg-am-x { background: none; border: none; color: var(--text-muted, #64748b); cursor: pointer; padding: 4px; border-radius: 8px; display: inline-flex; }
.hg-am-x:hover { background: var(--bg, #f1f5f9); color: var(--text, #0f172a); }
.hg-am-opts { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin: 14px 0 12px; }
.hg-am-opt { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 3px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 14px; background: var(--surface, #ffffff); padding: 16px 10px 12px; cursor: pointer; transition: all .12s; }
.hg-am-opt:hover { border-color: #e11d48; }
.hg-am-opt.on { border-color: #e11d48; background: var(--danger-bg, #fff1f2); box-shadow: 0 0 0 3px rgba(225,29,72,.12); }
.hg-am-opt-ic { width: 44px; height: 44px; border-radius: 12px; background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); display: flex; align-items: center; justify-content: center; margin-bottom: 4px; }
.hg-am-opt.on .hg-am-opt-ic { background: #e11d48; color: #fff; }
.hg-am-opt-t { font-size: 13.5px; font-weight: 800; color: var(--text, #0f172a); }
.hg-am-opt.on .hg-am-opt-t { color: var(--danger-ink, #be123c); }
.hg-am-opt-d { font-size: 11.5px; color: var(--text-light, #94a3b8); }
.hg-am-opt.on .hg-am-opt-d { color: var(--danger-ink, #9f1239); }
/* tiny pacing illustration: blocks = games, gaps = days apart */
.hg-am-viz { display: flex; align-items: center; gap: 3px; margin-top: 8px; }
.hg-am-viz i { display: block; width: 12px; height: 8px; border-radius: 2.5px; background: #cbd5e1; }
.hg-am-viz i.gap { width: 5px; height: 2px; border-radius: 1px; }
.hg-am-opt.on .hg-am-viz i.a { background: #e11d48; }
.hg-am-opt.on .hg-am-viz i.b { background: #f43f5e; }
.hg-am-opt.on .hg-am-viz i.c { background: #fb7185; }
.hg-am-opt.on .hg-am-viz i.gap { background: #fecdd3; }
.hg-am-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.hg-am-rl { font-size: 12.5px; font-weight: 800; color: var(--text-secondary, #475569); width: 74px; flex-shrink: 0; }
.hg-am-chips { display: flex; gap: 6px; flex-wrap: wrap; }
.hg-am-chip { display: inline-flex; align-items: center; gap: 5px; padding: 8px 12px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 999px; background: var(--surface, #ffffff); font-size: 12.5px; font-weight: 700; color: var(--text-secondary, #334155); cursor: pointer; }
.hg-am-chip.on { border-color: #e11d48; background: var(--danger-bg, #fff1f2); color: var(--danger-ink, #be123c); }
.hg-am-go { width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 7px; background: #e11d48; color: #fff; font-weight: 800; font-size: 14.5px; padding: 13px; border: none; border-radius: 12px; cursor: pointer; }
.hg-am-go:disabled { opacity: .5; cursor: not-allowed; }
.hg-am-foot { font-size: 12px; color: var(--text-light, #94a3b8); text-align: center; margin-top: 8px; }

/* slots */
.hg-slots { display: grid; grid-template-columns: repeat(auto-fill, minmax(92px, 1fr)); gap: 8px; margin-top: 4px; }
.hg-slots:has(.hg-block) { grid-template-columns: repeat(auto-fill, minmax(132px, 1fr)); }
.hg-block .hg-slot-t { font-size: 12.5px; }
.hg-slot { display: flex; flex-direction: column; align-items: center; gap: 2px; padding: 10px 6px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; background: var(--surface, #ffffff); cursor: pointer; }
.hg-slot:hover:not(:disabled) { border-color: var(--brand-accent); }
.hg-slot.on { border-color: var(--brand); background: var(--brand); }
.hg-slot.on .hg-slot-t { color: #fff; }
.hg-slot.taken { background: var(--canvas, #f8fafc); cursor: not-allowed; opacity: .65; }
.hg-slot-t { font-size: 13.5px; font-weight: 800; color: var(--text, #0f172a); }
.hg-slot-p { font-size: 11px; font-weight: 700; color: var(--brand-ink, var(--brand)); }
.hg-slot.on .hg-slot-p { color: #fff; }
.hg-slot-x { font-size: 10px; font-weight: 700; color: #cbd5e1; }
.hg-slots-msg { display: flex; align-items: center; gap: 8px; color: var(--text-muted, #64748b); font-size: 14px; padding: 8px 0; }
.hg-spin { animation: hgspin 1s linear infinite; } @keyframes hgspin { to { transform: rotate(360deg); } }

/* event photo drop-zone */
.hg-drop { border: 1.5px dashed var(--border-strong, #cbd5e1); border-radius: 12px; padding: 14px; background: var(--canvas, #f8fafc); transition: border-color .12s, background .12s; }
.hg-drop.on { border-color: var(--brand-accent); background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); }
.hg-imgs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
.hg-img { position: relative; width: 86px; height: 86px; border-radius: 10px; background-size: cover; background-position: center; border: 1px solid var(--border, #e2e8f0); }
.hg-img-cover { position: absolute; left: 4px; bottom: 4px; font-size: 9.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .03em; color: #fff; background: rgba(15,23,42,.78); padding: 2px 6px; border-radius: 5px; }
.hg-img-x { position: absolute; top: 3px; right: 3px; width: 20px; height: 20px; border-radius: 50%; border: none; background: rgba(15,23,42,.78); color: #fff; display: flex; align-items: center; justify-content: center; cursor: pointer; }
.hg-img-x:hover { background: #ef4444; }
.hg-drop-btn { display: inline-flex; align-items: center; gap: 7px; background: var(--surface, #ffffff); color: var(--brand-ink, var(--brand)); font-weight: 700; font-size: 13.5px; padding: 9px 14px; border: 1.5px solid var(--success-border, #99f6e4); border-radius: 10px; cursor: pointer; }
.hg-drop-btn:hover:not(:disabled) { background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); }
.hg-drop-btn:disabled { opacity: .6; cursor: default; }
.hg-file { display: none; }
.hg-drop-hint { font-size: 11.5px; color: var(--text-light, #94a3b8); margin-top: 8px; }
.hg-img-err { font-size: 12.5px; color: var(--danger-ink, #dc2626); margin-top: 6px; }
.hg-rangebox { display: flex; align-items: center; gap: 8px; margin-top: 12px; background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); border: 1px solid var(--success-border, #99f6e4); border-radius: 12px; padding: 12px 14px; font-size: 13.5px; color: var(--brand-ink, var(--brand)); }
.hg-rangebox b { color: var(--text, #0f172a); }

/* Court browse cards (game step 2) */
.hg-courts { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 14px; }
.hg-court { text-align: left; background: var(--surface, #ffffff); border: 2px solid var(--border, #e2e8f0); border-radius: 16px; overflow: hidden; cursor: pointer; padding: 0; transition: .12s; }
.hg-court:hover { border-color: var(--brand-accent); transform: translateY(-2px); box-shadow: 0 10px 24px rgba(15,23,42,.10); }
.hg-court.on { border-color: var(--brand); box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 18%, white); }
.hg-court-img { position: relative; height: 120px; background: var(--brand-accent) center/cover no-repeat; display: flex; align-items: center; justify-content: center; color: rgba(255,255,255,.85); }
.hg-court-check { position: absolute; top: 8px; right: 8px; width: 26px; height: 26px; border-radius: 50%; background: var(--brand); color: #fff; display: flex; align-items: center; justify-content: center; }
.hg-court-body { padding: 11px 13px 13px; }
.hg-court-name { font-size: 15px; font-weight: 800; color: var(--text, #0f172a); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hg-court-venue { display: flex; align-items: center; gap: 4px; font-size: 12.5px; color: var(--text-muted, #64748b); margin-top: 3px; }
.hg-court-price { font-size: 13px; font-weight: 800; color: var(--text, #0f172a); margin-top: 7px; }
.hg-court-price span { font-size: 11.5px; font-weight: 600; color: var(--text-light, #94a3b8); }
.hg-court-sel { display: flex; align-items: center; gap: 7px; font-size: 14.5px; font-weight: 800; color: var(--brand-ink, var(--brand)); margin-bottom: 12px; }
.hg-court-sel span { color: var(--text-muted, #64748b); font-weight: 600; font-size: 13px; }
.hg-court-open { display: inline-flex; align-items: center; gap: 4px; font-size: 12.5px; font-weight: 800; color: var(--brand-ink, var(--brand)); margin-top: 9px; }
.hg-court.on .hg-court-open { color: var(--brand-ink, var(--brand)); }

/* Court detail modal */
.hg-modal { position: fixed; inset: 0; z-index: 200; background: rgba(15,23,42,.55); display: flex; align-items: center; justify-content: center; padding: 18px; }
.hg-modal-card { position: relative; width: 460px; max-width: 100%; max-height: 90vh; overflow-y: auto; background: var(--surface, #ffffff); border-radius: 18px; }
.hg-modal-x { position: absolute; top: 12px; right: 12px; z-index: 2; width: 34px; height: 34px; border-radius: 50%; border: none; background: rgba(255,255,255,.9); color: var(--text, #0f172a); display: flex; align-items: center; justify-content: center; cursor: pointer; }
.hg-modal-hero { height: 180px; background: var(--brand-accent) center/cover no-repeat; border-radius: 18px 18px 0 0; display: flex; align-items: center; justify-content: center; color: rgba(255,255,255,.85); }
.hg-modal-body { padding: 18px 20px 6px; }
.hg-modal-name { font-size: 21px; font-weight: 900; color: var(--text, #0f172a); margin: 0; }
.hg-modal-tags { display: flex; flex-wrap: wrap; align-items: center; gap: 9px; margin: 10px 0; }
.hg-modal-tag { font-size: 12.5px; font-weight: 700; color: var(--brand-ink, var(--brand)); background: color-mix(in srgb, var(--brand) 18%, var(--surface, white)); padding: 3px 11px; border-radius: 999px; text-transform: capitalize; }
.hg-modal-fact { display: flex; align-items: center; gap: 5px; font-size: 13px; color: var(--text-muted, #64748b); font-weight: 600; }
.hg-modal-desc { font-size: 14px; color: var(--text-secondary, #334155); line-height: 1.55; margin: 12px 0; }
.hg-modal-where { display: flex; align-items: flex-start; gap: 9px; color: var(--brand-ink, var(--brand)); margin: 12px 0; }
.hg-modal-where b { display: block; font-size: 14.5px; color: var(--text, #0f172a); }
.hg-modal-where span { font-size: 13px; color: var(--text-muted, #64748b); }
.hg-modal-price { font-size: 17px; font-weight: 900; color: var(--text, #0f172a); margin: 12px 0 2px; }
.hg-modal-price span { font-size: 12.5px; font-weight: 600; color: var(--text-light, #94a3b8); }
.hg-modal-foot { display: flex; align-items: center; gap: 10px; padding: 14px 20px 18px; position: sticky; bottom: 0; background: var(--surface, #ffffff); }
.hg-modal-foot .hg-next { margin-left: auto; }

/* tournament teams + preview */
.hg-teams { display: flex; gap: 10px; flex-wrap: wrap; }
.hg-team { width: 64px; height: 56px; border: 2px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); border-radius: 14px; font-size: 20px; font-weight: 900; color: var(--text-secondary, #334155); cursor: pointer; }
.hg-team.on { border-color: #e11d48; background: var(--danger-bg, #fff1f2); color: var(--danger-ink, #be123c); }
.hg-len { width: auto; min-width: 58px; padding: 0 14px; height: 52px; font-size: 18px; display: inline-flex; align-items: baseline; justify-content: center; gap: 3px; }
.hg-len-u { font-size: 11px; font-weight: 700; color: var(--text-light, #94a3b8); }
.hg-len.on .hg-len-u { color: #e11d48; }
.hg-preview { margin-top: 16px; background: var(--danger-bg, #fff1f2); border: 1px solid #fecdd3; border-radius: 14px; padding: 14px 16px; }
.hg-preview-h { display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 900; color: var(--danger-ink, #be123c); }
.hg-preview-rounds { margin: 10px 0 4px; }
.hg-preview-r { display: flex; align-items: center; justify-content: space-between; font-size: 13.5px; color: var(--danger-ink, #9f1239); padding: 4px 0; border-top: 1px dashed #fecdd3; }
.hg-preview-r:first-child { border-top: none; }
.hg-preview-r b { color: var(--text, #0f172a); }

/* tournament rounds */
.hg-round-h { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; }
.hg-round-name { font-size: 16px; font-weight: 900; color: var(--text, #0f172a); }
.hg-round-games { font-size: 12px; font-weight: 800; color: var(--danger-ink, #be123c); background: var(--danger-bg, #ffe4e6); padding: 3px 9px; border-radius: 999px; }
.hg-round-ok { color: var(--success-ink, #16a34a); margin-left: auto; }
.hg-game { border-top: 1px dashed var(--border, #e2e8f0); padding-top: 14px; margin-top: 14px; }
.hg-game:first-of-type { border-top: none; padding-top: 6px; margin-top: 6px; }
.hg-game-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 2px; }
.hg-game-n { font-size: 14px; font-weight: 800; color: var(--text-secondary, #334155); }
.hg-game-when { display: inline-flex; align-items: center; gap: 4px; font-size: 12.5px; font-weight: 700; color: var(--success-ink, #16a34a); background: var(--success-bg, #f0fdf4); padding: 3px 9px; border-radius: 999px; }
.hg-roundwarn { display: flex; align-items: flex-start; gap: 6px; font-size: 12.5px; color: var(--danger-ink, #be123c); background: var(--danger-bg, #fff1f2); border: 1px solid #fecdd3; border-radius: 10px; padding: 10px; margin-top: 8px; }
.hg-matches { margin-top: 12px; border: 1px solid var(--border, #eef2f6); border-radius: 12px; overflow: hidden; }
.hg-match { display: flex; align-items: center; justify-content: space-between; font-size: 13.5px; color: var(--text-secondary, #334155); padding: 9px 14px; }
.hg-match + .hg-match { border-top: 1px solid var(--border, #f1f5f9); }
.hg-match b { color: var(--text, #0f172a); }

/* tournament bracket chart (setup) */
.hg-wide { max-width: 1000px; }
.hg-chart-back { display: inline-flex; align-items: center; gap: 6px; background: none; border: none; color: var(--brand-ink, var(--brand)); font-weight: 800; font-size: 14px; cursor: pointer; padding: 0; margin-bottom: 12px; }
.hg-chart-bar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.hg-chart-prog { display: inline-flex; align-items: center; gap: 7px; font-size: 13px; font-weight: 800; color: var(--danger-ink, #be123c); background: var(--danger-bg, #ffe4e6); border: 1px solid #fecdd3; padding: 7px 13px; border-radius: 999px; }
.hg-chart-prog.done { color: var(--success-ink, #15803d); background: var(--success-bg, #f0fdf4); border-color: var(--success-border, #bbf7d0); }
.hg-chart-hint { display: inline-flex; align-items: center; gap: 5px; font-size: 12.5px; font-weight: 700; color: var(--text-muted, #64748b); }
.hg-bracket { display: flex; gap: 18px; overflow-x: auto; padding: 4px 2px 14px; align-items: stretch; }
.hg-bcol { flex: 0 0 200px; min-width: 200px; display: flex; flex-direction: column; }
.hg-bcol-h { display: flex; align-items: center; gap: 7px; margin-bottom: 12px; padding-bottom: 8px; border-bottom: 2px solid #fecdd3; }
.hg-bcol-h .hg-round-name { font-size: 14.5px; }
.hg-bcol-h .hg-round-ok { color: var(--success-ink, #16a34a); margin-left: auto; }
.hg-bcol-games { flex: 1; display: flex; flex-direction: column; justify-content: space-around; gap: 12px; }
.hg-mcard { position: relative; text-align: left; background: var(--surface, #ffffff); border: 2px solid var(--border, #e2e8f0); border-radius: 14px; padding: 12px 13px; cursor: pointer; transition: .12s; }
.hg-mcard:hover { border-color: var(--brand-accent); transform: translateY(-1px); box-shadow: 0 8px 20px rgba(15,23,42,.09); }
.hg-mcard.done { border-color: var(--success-border, #86efac); background: var(--success-bg, #f0fdf4); }
.hg-mcard.done:hover { border-color: #22c55e; }
.hg-mcard-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.hg-mcard-n { font-size: 14px; font-weight: 900; color: var(--text, #0f172a); }
.hg-mcard-badge { width: 22px; height: 22px; flex-shrink: 0; border-radius: 50%; background: #16a34a; color: #fff; display: flex; align-items: center; justify-content: center; }
.hg-mcard-badge.todo { background: var(--danger-bg, #ffe4e6); color: #e11d48; }
.hg-mcard-line { display: flex; align-items: center; gap: 6px; font-size: 12px; color: var(--text-secondary, #475569); margin-top: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hg-mcard-line.venue { color: var(--text, #0f172a); font-weight: 700; }
.hg-mcard-line :deep(svg) { flex-shrink: 0; color: var(--text-light, #94a3b8); }
.hg-mcard-edit { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 800; color: var(--brand-ink, var(--brand)); margin-top: 9px; }
.hg-mcard-empty { display: flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 700; color: #e11d48; margin-top: 10px; }
/* Slot-clash warning reads as a hard blocker (heavier than the round-order hint). */
.hg-clashwarn { border-color: var(--danger-border, #fda4af); background: var(--danger-bg, #fff1f2); font-weight: 700; }
/* Mobile round-by-round bracket: hidden on desktop (columns stay untouched ≥761px). */
.hg-mb { display: none; }
@media (max-width: 1020px) { .hg-wide { max-width: 100%; } }

/* review */
.hg-review { margin-top: 16px; border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 14px 16px; background: var(--canvas, #f8fafc); }
.hg-review-h { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--text-light, #94a3b8); margin-bottom: 6px; }
.hg-review-row { display: flex; align-items: center; justify-content: space-between; font-size: 14px; color: var(--text-secondary, #475569); padding: 4px 0; }
.hg-review-row b { color: var(--text, #0f172a); }
.hg-review-dur { color: var(--text-light, #94a3b8); font-weight: 600; font-size: 12px; }
.hg-review-prize span:first-child { display: inline-flex; align-items: center; gap: 5px; color: var(--warning-ink, #b45309); font-weight: 700; }
.hg-review-prize b { color: var(--warning-ink, #b45309); }

/* prize pot toggle + per-place rows */
.hg-prize-toggle { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-top: 14px; padding: 13px 16px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 14px; background: var(--surface, #ffffff); }
.hg-prize-tt { display: flex; align-items: center; gap: 7px; font-size: 15px; font-weight: 800; color: var(--text, #0f172a); }
.hg-prize-td { font-size: 12.5px; color: var(--text-light, #94a3b8); margin-top: 3px; }
.hg-switch { flex-shrink: 0; width: 48px; height: 28px; border-radius: 999px; border: none; background: #cbd5e1; cursor: pointer; padding: 0; position: relative; transition: background .15s; }
.hg-switch.on { background: #16a34a; }
.hg-switch-k { position: absolute; top: 3px; left: 3px; width: 22px; height: 22px; border-radius: 50%; background: var(--surface, #ffffff); transition: transform .15s; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
.hg-switch.on .hg-switch-k { transform: translateX(20px); }
.hg-prize-box { margin-top: 10px; border: 1.5px solid var(--warning-border, #fde68a); background: var(--warning-bg, #fffbeb); border-radius: 14px; padding: 14px 16px; }
.hg-prize-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.hg-prize-badge { flex-shrink: 0; width: 26px; height: 26px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--warning-bg, #fde68a); font-size: 13px; font-weight: 900; color: var(--warning-ink, #92400e); }
.hg-prize-place { flex-shrink: 0; width: 70px; font-size: 13.5px; font-weight: 700; color: var(--warning-ink, #92400e); }
.hg-prize-amt { flex: 1; display: flex; align-items: center; gap: 6px; border: 1.5px solid var(--warning-border, #fcd34d); border-radius: 10px; padding: 0 12px; background: var(--surface, #ffffff); }
.hg-prize-amt:focus-within { border-color: #f59e0b; }
.hg-prize-cur { font-size: 13px; font-weight: 700; color: var(--text-light, #94a3b8); }
.hg-prize-amt input { flex: 1; min-width: 0; border: none; outline: none; padding: 11px 0; font-size: 15px; background: none; color: var(--text, #0f172a); }
.hg-prize-x { flex-shrink: 0; width: 30px; height: 30px; border-radius: 8px; border: none; background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #b45309); display: flex; align-items: center; justify-content: center; cursor: pointer; }
.hg-prize-x:hover { background: var(--warning-bg, #fde68a); }
.hg-prize-x.ghost { background: none; cursor: default; }
.hg-prize-add { display: inline-flex; align-items: center; gap: 6px; background: none; border: 1.5px dashed var(--warning-border, #fcd34d); color: var(--warning-ink, #b45309); font-weight: 800; font-size: 13.5px; padding: 9px 14px; border-radius: 10px; cursor: pointer; }
.hg-prize-add:hover { background: var(--warning-bg, #fef3c7); }
.hg-prize-total { display: flex; align-items: center; justify-content: space-between; margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--warning-border, #fcd34d); font-size: 14px; font-weight: 700; color: var(--warning-ink, #92400e); }
.hg-prize-total b { font-size: 19px; font-weight: 900; color: var(--warning-ink, #b45309); }
.hg-pay { margin-top: 14px; border: 1.5px solid var(--success-border, #99f6e4); border-radius: 12px; padding: 14px 16px; background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); }
.hg-pay-h { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--brand-ink, var(--brand)); margin-bottom: 8px; }
.hg-pay-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 14px; color: var(--text-secondary, #334155); padding: 5px 0; }
/* The amount never breaks across lines — "USD" above "5.00" read as two numbers. */
.hg-pay-row b { color: var(--text, #0f172a); font-weight: 800; white-space: nowrap; }
.hg-paypick { margin-bottom: 14px; }
.hg-paypick-opt { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--line, #e5e7eb); border-radius: 10px; margin-top: 8px; cursor: pointer; }
.hg-paypick-opt.on { border-color: var(--brand, #0f766e); background: color-mix(in srgb, var(--brand, #0f766e) 6%, transparent); }
.hg-paypick-txt { display: flex; flex-direction: column; gap: 2px; }
.hg-paypick-lbl { font-weight: 600; font-size: 13px; }
.hg-paypick-sub { font-size: 12px; opacity: .7; }
.hg-pay-nr { font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .03em; color: var(--danger-ink, #b91c1c); background: var(--danger-bg, #fee2e2); padding: 2px 7px; border-radius: 999px; margin-left: 6px; }
.hg-pay-total { border-top: 1px solid var(--success-border, #99f6e4); margin-top: 4px; padding-top: 9px; font-size: 15px; }
.hg-pay-total b { font-size: 19px; font-weight: 900; }
.hg-pay-arr { color: var(--text-muted, #64748b); font-size: 13px; }
.hg-pay-arr > span:first-child { display: inline-flex; align-items: center; gap: 5px; }
.hg-pay-sub { font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--text-light, #94a3b8); margin: 10px 0 2px; padding-top: 9px; border-top: 1px dashed var(--success-border, #99f6e4); }
.hg-pay-g { color: var(--text-light, #94a3b8); font-weight: 600; }
.hg-pay-arrtotal { font-size: 12px; color: var(--text-light, #94a3b8); text-align: right; margin-top: 3px; }
.hg-pay-warn { position: relative; font-size: 12.5px; color: var(--warning-ink, #92400e); background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 10px; padding: 10px 12px 10px 31px; margin-top: 10px; line-height: 1.45; }
.hg-pay-warn > svg { position: absolute; left: 11px; top: 11px; }
.hg-pay-warn b { color: var(--text, #0f172a); }
.hg-pay-warn-stripe { color: var(--violet-ink, #4338ca); background: var(--violet-bg, #eef2ff); border-color: var(--violet-border, #c7d2fe); }
.hg-pay-warn-stripe b { color: #312e81; }
/* Host loyalty redemption toggle (Bookboll marketplace) */
.hg-loy { display: flex; align-items: flex-start; gap: 10px; background: var(--warning-bg, #fffbeb); border: 1px solid var(--warning-border, #fde68a); border-radius: 12px; padding: 10px 12px; margin-top: 10px; cursor: pointer; }
.hg-loy-cb { margin-top: 2px; width: 17px; height: 17px; accent-color: var(--brand); flex-shrink: 0; }
.hg-loy-txt { display: flex; flex-direction: column; gap: 2px; }
.hg-loy-lbl { display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px; font-weight: 800; color: var(--warning-ink, #92400e); }
.hg-loy-sub { font-size: 12px; color: var(--warning-ink, #b45309); font-weight: 600; }
.hg-pay-charged { border-top: 1px dashed var(--success-border, #99f6e4); margin-top: 4px; padding-top: 8px; font-weight: 800; }
.hg-pay-charged b { color: var(--success-ink, #16a34a); }

.hg-err { font-size: 14px; color: var(--danger-ink, #dc2626); background: var(--danger-bg, #fef2f2); border-radius: 10px; padding: 12px; margin-bottom: 12px; }
.hg-actions { display: flex; align-items: center; gap: 10px; margin-top: 18px; position: sticky; bottom: 0; padding: 14px 0 10px; background: linear-gradient(to top, var(--canvas, #f8fafc) 72%, rgba(248,250,252,0)); z-index: 5; }
.hg-back { display: inline-flex; align-items: center; gap: 6px; background: var(--surface, #ffffff); border: 1.5px solid var(--border, #e2e8f0); color: var(--text-secondary, #334155); font-weight: 700; padding: 13px 18px; border-radius: 12px; cursor: pointer; }
.hg-next { margin-left: auto; display: inline-flex; align-items: center; gap: 7px; background: var(--brand); color: #fff; font-weight: 800; font-size: 15px; padding: 14px 24px; border: none; border-radius: 12px; cursor: pointer; }
.hg-submit { margin-left: auto; background: #059669; color: #fff; font-weight: 800; font-size: 15.5px; padding: 14px 24px; border: none; border-radius: 12px; cursor: pointer; }
.hg-submit:hover:not(:disabled) { background: #047857; }
.hg-submit:disabled { opacity: .6; }
.hg-signin { text-align: center; padding: 50px 20px; color: var(--brand-ink, var(--brand)); }
.hg-signin h2 { font-size: 22px; color: var(--text, #0f172a); margin: 14px 0 6px; }
.hg-signin p { font-size: 14.5px; color: var(--text-muted, #64748b); margin: 0 0 20px; }
.hg-signin-btn { display: inline-block; background: var(--brand); color: #fff; font-weight: 800; font-size: 15px; padding: 13px 24px; border-radius: 999px; text-decoration: none; border: none; cursor: pointer; }

/* Published! share modal */
/* "Important bits" waiver modal */
.hg-wv-back { position: fixed; inset: 0; z-index: 200; background: rgba(15,23,42,.5); display: flex; align-items: center; justify-content: center; padding: 20px; }
.hg-wv { position: relative; background: var(--surface, #ffffff); border-radius: 18px; padding: 22px; max-width: 480px; width: 100%; box-shadow: 0 24px 60px rgba(0,0,0,.3); max-height: 90vh; overflow-y: auto; }
.hg-wv :deep(.wv) { margin: 0; }
.hg-wv-x { position: absolute; top: 12px; right: 12px; width: 30px; height: 30px; border-radius: 8px; border: none; background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); display: flex; align-items: center; justify-content: center; cursor: pointer; }
.hg-wv-x:hover { background: var(--border, #e2e8f0); color: var(--text, #0f172a); }
.hg-wv-actions { display: flex; gap: 10px; margin-top: 16px; }
.hg-wv-cancel { flex-shrink: 0; background: var(--bg, #f1f5f9); color: var(--text-secondary, #334155); border: none; border-radius: 12px; padding: 13px 18px; font-size: 14.5px; font-weight: 800; cursor: pointer; }
.hg-wv-cancel:hover { background: var(--border, #e2e8f0); }
.hg-wv-go { flex: 1; background: var(--brand); color: #fff; border: none; border-radius: 12px; padding: 13px 18px; font-size: 14.5px; font-weight: 800; cursor: pointer; }
.hg-wv-go:disabled { opacity: .5; cursor: not-allowed; }

.hg-done-back { position: fixed; inset: 0; z-index: 200; background: rgba(15,23,42,.5); display: flex; align-items: center; justify-content: center; padding: 20px; }
.hg-done { background: var(--surface, #ffffff); border-radius: 18px; padding: 26px 24px; max-width: 420px; width: 100%; text-align: center; box-shadow: 0 24px 60px rgba(0,0,0,.3); }
.hg-done-ico { width: 56px; height: 56px; border-radius: 50%; background: linear-gradient(135deg,#10b981,#059669); color: #fff; display: flex; align-items: center; justify-content: center; margin: 0 auto 14px; }
.hg-done-t { font-size: 21px; font-weight: 900; color: var(--text, #0f172a); margin: 0 0 8px; }
.hg-done-t::first-letter { text-transform: uppercase; }
.hg-done-d { font-size: 14px; color: var(--text-secondary, #475569); line-height: 1.55; margin: 0 0 18px; }
.hg-done-link { display: flex; align-items: center; gap: 8px; background: var(--canvas, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 8px 8px 8px 12px; margin-bottom: 14px; }
.hg-done-url { flex: 1; min-width: 0; font-size: 12.5px; color: var(--text-muted, #64748b); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: left; }
.hg-done-copy { display: inline-flex; align-items: center; gap: 5px; background: var(--surface, #ffffff); border: 1.5px solid var(--border, #e2e8f0); border-radius: 9px; padding: 7px 11px; font-size: 13px; font-weight: 700; color: var(--brand-ink, var(--brand)); cursor: pointer; flex-shrink: 0; }
.hg-done-copy:hover { background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); border-color: var(--success-border, #99f6e4); }
.hg-done-actions { display: flex; gap: 10px; }
.hg-done-share { flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 7px; background: var(--surface, #ffffff); border: 1.5px solid var(--border-strong, #cbd5e1); border-radius: 12px; padding: 12px; font-size: 14.5px; font-weight: 800; color: var(--text-secondary, #334155); cursor: pointer; }
.hg-done-share:hover { border-color: var(--brand-accent); color: var(--brand-ink, var(--brand)); }
.hg-done-view { flex: 1; background: linear-gradient(135deg,#10b981,#059669); color: #fff; border: none; border-radius: 12px; padding: 12px; font-size: 14.5px; font-weight: 800; cursor: pointer; }
.hg-done-view:hover { opacity: .93; }

/* create-event venue filter bar + onboard */
.hg-vbar { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; flex-wrap: wrap; }
.hg-vsearch { display: flex; align-items: center; gap: 8px; background: var(--surface, #ffffff); border: 1.5px solid var(--border, #e2e8f0); border-radius: 10px; padding: 8px 13px; color: var(--text-light, #94a3b8); flex: 1; min-width: 170px; max-width: 320px; }
.hg-vsearch input { flex: 1; min-width: 0; border: none; outline: none; font-size: 14px; color: var(--text, #0f172a); background: transparent; }
.hg-vchips { display: flex; flex-wrap: wrap; gap: 6px; }
.hg-vchips button { border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text-secondary, #475569); font-weight: 700; font-size: 13px; padding: 6px 12px; border-radius: 999px; cursor: pointer; }
.hg-vchips button:hover { border-color: var(--brand-accent); }
.hg-vchips button.on { background: var(--brand); border-color: var(--brand); color: #fff; }
.hg-onboard { display: inline-flex; align-items: center; gap: 7px; margin-top: 16px; background: var(--canvas, #f8fafc); border: 1.5px dashed var(--border-strong, #cbd5e1); border-radius: 12px; padding: 12px 16px; font-size: 14px; color: var(--text-secondary, #475569); cursor: pointer; }
.hg-onboard b { color: var(--brand-ink, var(--brand)); }
.hg-onboard:hover { border-color: var(--brand-accent); background: color-mix(in srgb, var(--brand) 8%, var(--surface, white)); }
.hg-onboard-form { text-align: left; }
.hg-onboard-foot { display: flex; gap: 10px; margin-top: 16px; }
.hg-onboard-cancel { flex: 1; background: var(--bg, #f1f5f9); color: var(--text-secondary, #334155); font-weight: 800; font-size: 14px; padding: 11px; border: none; border-radius: 12px; cursor: pointer; }
.hg-onboard-send { flex: 1; background: linear-gradient(135deg,#10b981,#059669); color: #fff; font-weight: 800; font-size: 14px; padding: 11px; border: none; border-radius: 12px; cursor: pointer; }
.hg-onboard-send:disabled { opacity: .6; cursor: default; }

/* ────────────────────────────────────────────────────────────────────────
   MOBILE (≤760px) — dock the wizard CTA flush to the viewport bottom
   (/host-game is a flow route: the floating bottom nav is hidden and the
   shell reserves calc(92px + safe-area) clearance on .cust-main), 16px
   inputs (no iOS zoom), bigger tap targets, and de-emphasised secondary
   buttons. Presentation-only; no markup/logic changes. Desktop is
   untouched (all rules scoped here). */
@media (max-width: 760px) {
  /* [1] Action bar: fixed full-bleed dock at the true viewport bottom.
     No page-local scroll clearance needed — the shell's flow-route
     padding on .cust-main already clears the bar. */
  .hg-actions {
    position: fixed;
    left: 0; right: 0; bottom: 0;
    z-index: 90;
    margin: 0;
    gap: 8px;
    padding: 10px 14px calc(10px + env(safe-area-inset-bottom, 0px));
    background: var(--surface, #ffffff);
    border-top: 1px solid var(--border, #e2e8f0);
    border-radius: 0;
    box-shadow: 0 -8px 24px rgba(15,23,42,.10);
  }
  /* [P3-1] 360px: the primary button shrinks/wraps instead of pushing the row
     past the viewport edge (the Pay label is data-driven and unbounded). */
  .hg-next, .hg-submit {
    flex: 1 1 auto; min-width: 0; justify-content: center;
    padding: 14px 14px; font-size: 15px; white-space: normal;
  }

  /* [2] Text-entry controls at 16px so iOS doesn't zoom the viewport on focus.
     Covers native fields, the prize amount, and the PhoneInput inner input. */
  .hg-in, .hg-ta, .hg-prize-amt input { font-size: 16px; }
  .hg :deep(.pin-num) { font-size: 16px; }

  /* [4] Tighten the per-step header — smaller title, less chrome above the form. */
  .cback { margin-bottom: 10px; }
  .hg-stephead { margin-bottom: 12px; }
  .hg-steptitle { font-size: 20px; margin: 6px 0 3px; }
  .hg-stepsub {
    font-size: 12.5px;
    display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden;
  }

  /* [6] Paired fields stack full-width (matches .hg-twocol/.hg-final collapse). */
  .hg-row { grid-template-columns: 1fr; }

  /* [3] Trim vertical rhythm on the last step so the CTA is closer. */
  .hg-card { padding: 14px 14px; }
  .hg-l { margin: 8px 0 4px; }
  .hg-note, .hg-hint { line-height: 1.4; }
  .hg-review { padding: 12px; margin-top: 12px; }
  /* [P3-3] Review rows: long values (titles, When ranges, prize breakdowns)
     wrap onto their own line instead of crushing against the label. */
  .hg-review-row { padding: 3px 0; flex-wrap: wrap; gap: 2px 10px; }
  .hg-review-row b { text-align: right; overflow-wrap: anywhere; margin-left: auto; }
  .hg-pay { padding: 12px; margin-top: 12px; }
  .hg-pay-row { padding: 3px 0; }
  .hg-pay-warn { padding: 9px 11px 9px 31px; margin-top: 8px; }
  /* Optional sign-up questions read as clearly secondary (less top emphasis). */
  .hg-signup { margin-top: 12px; padding-top: 12px; }

  /* [7] Type chooser: denser cards so all three + "How it works" fit sooner. */
  .hg h1 { font-size: 22px; }
  .hg-sub { margin: 6px 0 14px; }
  .hg-choice { padding: 16px; }
  .hg-choice-ico { width: 44px; height: 44px; border-radius: 12px; margin-bottom: 10px; }
  .hg-choice-d { font-size: 13px; line-height: 1.45; }
  .hg-how { margin-top: 22px; }

  /* [5] Tournament bracket: swap the side-scrolling round columns for a round-by-round
     tabbed view (Google-knockout style) — tap a round to bring its games forward. */
  .hg-bracket { display: none; }
  .hg-mb { display: block; }
  .hg-mb-tabs { display: flex; gap: 8px; overflow-x: auto; padding: 2px 2px 12px; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
  .hg-mb-tabs::-webkit-scrollbar { display: none; }
  .hg-mb-tab {
    flex: 0 0 auto; display: inline-flex; align-items: center; gap: 7px; white-space: nowrap;
    border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text-muted, #64748b);
    font: inherit; font-weight: 800; font-size: 12.5px; padding: 8px 13px; border-radius: 999px; cursor: pointer;
  }
  .hg-mb-tab.on { background: #e11d48; border-color: #e11d48; color: #fff; }
  .hg-mb-tab-c { display: inline-flex; align-items: center; justify-content: center; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; font-size: 11px; font-weight: 800; background: var(--danger-bg, #fee2e2); color: var(--danger-ink, #be123c); }
  .hg-mb-tab.on .hg-mb-tab-c { background: rgba(255,255,255,.25); color: #fff; }
  .hg-mb-tab.done:not(.on) { border-color: var(--success-border, #86efac); color: var(--success-ink, #15803d); }
  .hg-mb-tab.done:not(.on) .hg-mb-tab-c { background: var(--success-bg, #dcfce7); color: var(--success-ink, #15803d); }
  .hg-mb-area { touch-action: pan-y; }
  .hg-mb-col { display: flex; flex-direction: column; gap: 12px; }
  /* Subtle slide/fade as the active round changes; direction follows the tap/swipe. */
  .hgm-enter-active, .hgm-leave-active,
  .hgm-back-enter-active, .hgm-back-leave-active { transition: transform .18s ease, opacity .18s ease; }
  .hgm-enter-from { opacity: 0; transform: translateX(16px); }
  .hgm-leave-to { opacity: 0; transform: translateX(-16px); }
  .hgm-back-enter-from { opacity: 0; transform: translateX(-16px); }
  .hgm-back-leave-to { opacity: 0; transform: translateX(16px); }

  /* Tournament bracket cards: bigger tap targets; empty state = ≥44px pill. */
  .hg-mcard { padding: 14px; min-height: 64px; }
  .hg-mcard-empty {
    font-size: 13px; padding: 8px 10px; margin-top: 10px;
    justify-content: center; border-radius: 10px;
    background: var(--danger-bg, #fff1f2); border: 1px dashed #fecdd3; min-height: 40px;
  }

  /* [9] Prize rows: let the place label shrink and the amount take the width;
     allow wrap so nothing overflows sideways at 375px. */
  .hg-prize-row { flex-wrap: wrap; }
  .hg-prize-place { width: auto; }

  /* [8] De-emphasise secondary buttons so the primary clearly dominates. */
  .hg-back {
    background: none; border-color: transparent; color: var(--text-muted, #64748b);
    font-weight: 700; padding: 12px 10px;
    flex-shrink: 0;
  }
  .hg-wv-cancel { background: none; color: var(--text-muted, #64748b); padding: 12px 14px; }
  .hg-wv-cancel:hover { background: var(--bg, #f1f5f9); }

  /* [10] Waiver + published modals become bottom sheets (app convention). */
  .hg-wv-back, .hg-done-back { align-items: flex-end; padding: 0; }
  .hg-wv, .hg-done {
    max-width: 100%; width: 100%;
    border-radius: 18px 18px 0 0; max-height: 90vh; overflow-y: auto;
  }

  /* [11] Published-share buttons stay comfortable ≥44px tap targets. */
  .hg-done-share, .hg-done-view { min-height: 44px; padding: 13px; }
  .hg-done-copy { flex-shrink: 0; min-height: 40px; }

  /* ── Pass 2: first-glance clarity ─────────────────────────────────────── */

  /* [P2-1] Auto-schedule banner: stack vertically instead of squeezing the
     long title + description beside a fixed-width button; clamp the blurb. */
  .hg-auto { flex-direction: column; align-items: stretch; gap: 10px; }
  .hg-auto-btn { width: 100%; justify-content: center; }
  .hg-auto-d {
    display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden;
  }

  /* [P2-2] Reserve weight 900 for the page h1 + step title only; everything
     else drops to 800 so one heading clearly leads each screen. Money totals
     stay the biggest numbers in their cards, just not shouting. */
  .hg-choice-t, .hg-auto-t, .hg-preview-h, .hg-round-name,
  .hg-mcard-n, .hg-team, .hg-done-t { font-weight: 800; }
  .hg-prize-total b, .hg-pay-total b { font-size: 17px; font-weight: 800; }

  /* [P2-3] Nothing below the 11px floor; calm the twice-repeated red
     "non-refundable" chip (the amber .hg-pay-warn keeps the full rule). */
  .hg-rec, .hg-pay-nr, .hg-img-cover, .hg-slot-x { font-size: 11px; }
  .hg-pay-nr { text-transform: none; letter-spacing: 0; }

  /* [P2-4] Flatten card-inside-card: tinted fills alone carry the grouping.
     (Amber .hg-prize-box keeps its border — it sits on white.) */
  .hg-prize-toggle { border: none; border-radius: 0; padding: 10px 0; border-top: 1px solid var(--border, #eef2f6); }
  .hg-review { border-color: transparent; }
  .hg-pay { border-width: 1px; }

  /* [P2-5] Type chooser: clamp descriptions + "How it works" sentences to two
     lines. .hg-rules (conduct/safety copy) intentionally untouched. */
  .hg-choice-d, .hg-how-step > div > span {
    display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden;
  }

  /* [P2-8] Photo thumbnails: 4/3 like covers elsewhere, not cropped squares. */
  .hg-img { width: 104px; height: auto; aspect-ratio: 4/3; }

  /* [P2-9] Drop-zone hint talks about drag & drop on touch and repeats the
     button label + Cover badge — hide it on phones. */
  .hg-drop-hint { display: none; }
}
.hg-resume { display: flex; align-items: center; gap: 8px; background: color-mix(in srgb, var(--brand, #0d9488), transparent 92%); border: 1px solid color-mix(in srgb, var(--brand, #0d9488), transparent 75%); color: var(--text, #0f172a); font-size: 13px; font-weight: 600; border-radius: 12px; padding: 9px 12px; margin-bottom: 12px; }
.hg-resume-btn { margin-inline-start: auto; border: none; background: none; color: var(--brand, #0d9488); font-weight: 800; font-size: 13px; cursor: pointer; text-decoration: underline; }
.hg-resume-x { border: none; background: none; color: var(--text-muted, #64748b); cursor: pointer; display: inline-flex; padding: 2px; }
.hg-sport-wrap { position: relative; }
.hg-sport-dd { position: absolute; top: 100%; left: 0; right: 0; z-index: 30; margin-top: 4px; background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; box-shadow: 0 14px 36px rgba(15,23,42,.16); max-height: 232px; overflow-y: auto; padding: 5px; }
.hg-sport-opt { display: block; width: 100%; text-align: start; border: none; background: none; font: inherit; font-size: 14px; font-weight: 600; color: var(--text, #0f172a); padding: 9px 11px; border-radius: 8px; cursor: pointer; }
.hg-sport-opt:hover { background: color-mix(in srgb, var(--brand, #0d9488), transparent 92%); }
.hg-sport-opt.on { color: var(--brand, #0d9488); background: color-mix(in srgb, var(--brand, #0d9488), transparent 90%); }
.hg-draft { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; background: color-mix(in srgb, var(--brand, #0d9488), transparent 92%); border: 1.5px solid color-mix(in srgb, var(--brand, #0d9488), transparent 70%); border-radius: 14px; padding: 13px 15px; margin: 14px 0 18px; }
.hg-draft-txt { flex: 1; min-width: 200px; display: flex; flex-direction: column; gap: 2px; }
.hg-draft-txt b { font-size: 14px; color: var(--text, #0f172a); }
.hg-draft-txt small { font-size: 12px; color: var(--text-muted, #64748b); }
.hg-draft-btns { display: flex; gap: 8px; }
.hg-draft-go { border: none; background: var(--brand, #0d9488); color: #fff; font-weight: 800; font-size: 13px; padding: 9px 15px; border-radius: 10px; cursor: pointer; }
.hg-draft-x { border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text-muted, #64748b); font-weight: 700; font-size: 13px; padding: 9px 13px; border-radius: 10px; cursor: pointer; }
.hg-postas { border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); border-radius: 14px; padding: 13px 15px; margin: 14px 0 18px; display: flex; flex-direction: column; gap: 9px; }
.hg-postas-l { font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--text-light, #94a3b8); }
.hg-postas-chips { display: flex; gap: 8px; flex-wrap: wrap; }
.hg-pa { border: 1.5px solid var(--border, #e2e8f0); background: var(--surface, #ffffff); color: var(--text-secondary, #475569); font-weight: 700; font-size: 13px; padding: 8px 14px; border-radius: 999px; cursor: pointer; }
.hg-pa.on { border-color: var(--brand, #0d9488); background: color-mix(in srgb, var(--brand, #0d9488), transparent 90%); color: var(--brand, #0d9488); }
.hg-postas-hint { font-size: 12px; color: var(--text-muted, #64748b); }
.hg-wl { grid-column: 1 / -1; display: flex; align-items: center; justify-content: space-between; gap: 12px; border: 1px dashed var(--border, #e2e8f0); border-radius: 12px; padding: 11px 13px; }

/* A guided journey, with optional details out of the main decision path. */
.hg { max-width: 860px; padding-bottom: 24px; }.hg.hg-choosing,.hg.hg-wide,.hg.hg-reviewing { max-width: 1160px; }.hg > h1 { font-size: clamp(28px,3.5vw,40px); line-height: 1.2; letter-spacing: -.03em; max-width: 24ch; margin-top: 24px; }.hg-sub { max-width: 64ch; line-height: 1.7; font-size: 15px; margin-bottom: 30px; }
.hg-choose { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 22px; margin-top: 24px; }.hg-choice { display: flex; flex-direction: column; align-items: stretch; justify-content: flex-start; padding: 28px; border-radius: 16px; background: var(--surface); border: 1px solid var(--border); text-align: start; }.hg-choice:hover { border-color: var(--brand-ink); transform: none; }.hg-choice-ico { width: 54px; height: 54px; background: var(--brand-tint,var(--bg)); color: var(--brand-ink); border-radius: 14px; margin-bottom: 22px; }.hg-choice-ico.event { background: var(--warning-bg); color: var(--warning-ink); }.hg-choice-t { font-size: 24px; margin-bottom: 10px; }.hg-choice-d { font-size: 14px; line-height: 1.7; display: block; -webkit-line-clamp: unset; color: var(--text-secondary); }.hg-choice-go { display: flex; align-items: center; justify-content: space-between; margin-top: 28px; padding-top: 18px; border-top: 1px solid var(--border); color: var(--brand-ink); font-size: 14px; font-weight: 700; }
.hg-how { margin-top: 34px; padding-top: 24px; border-top: 1px solid var(--border); }.hg-how-h { text-align: start; font-size: 18px; text-transform: none; letter-spacing: 0; color: var(--text); }.hg-how-steps { gap: 26px; }.hg-how-step b { font-size: 14px; }.hg-how-step > div > span { font-size: 13px; line-height: 1.7; display: block; -webkit-line-clamp: unset; }.hg-rules { margin-top: 26px; font-size: 12px; }
.hg-steps { margin: 18px 0 28px; gap: 10px; padding: 12px 0 20px; border-bottom: 1px solid var(--border); }.hg-step { border: 0; background: none; font: inherit; text-align: start; padding: 4px 0; color: var(--text-muted); cursor: pointer; }.hg-step:disabled { cursor: default; opacity: 1; }.hg-step.on { color: var(--brand-ink); }.hg-step-t { font-size: 13px; }.hg-stepcount { display: block; color: var(--text-muted); font-size: 12px; margin: 12px 0 8px; }.hg-steptitle { scroll-margin-top: 160px; font-size: 29px; letter-spacing: -.025em; }.hg-card { padding: 28px; border: 1px solid var(--border); border-radius: 14px; box-shadow: none; }.hg-l { font-size: 14px; font-weight: 650; margin-top: 22px; }.hg-l:first-child { margin-top: 0; }.hg-in { padding: 12px 14px; min-height: 46px; font-size: 16px; border-radius: 9px; background: var(--bg); color: var(--text); }.hg-row { gap: 20px; }.hg-note { line-height: 1.7; font-size: 13px; }
.hg-disclosure { border-block-start: 1px solid var(--border); margin-top: 24px; padding-top: 18px; }.hg-disclosure summary { cursor: pointer; font-size: 15px; font-weight: 650; color: var(--text); padding: 6px 0; }.hg-disclosure summary > span { font-weight: 400; color: var(--text-muted); font-size: 12px; margin-left: 8px; }.hg-disclosure[open] summary { margin-bottom: 18px; }.hg-final { display: block; }.hg-final.review .hg-final-side { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); align-items: start; gap: 24px; }.hg-review-edit { display: inline-flex; align-items: center; gap: 6px; border: 0; background: none; color: var(--brand-ink); font-size: 12px; cursor: pointer; padding: 6px; margin-inline-start: auto; }.hg-review-h { display: flex; justify-content: space-between; align-items: center; gap: 10px; }.hg-review-contact { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; font-size: 13px; padding: 14px 0; border-bottom: 1px solid var(--border); }.hg-review-contact span { color: var(--text-muted); }.hg-review-title { font-size: 22px; margin: 16px 0 8px; overflow-wrap: anywhere; }.hg-review-sport { font-size: 13px; color: var(--brand-ink); margin-bottom: 16px; }.hg-final.review .hg-final-side > .hg-pay { margin-top: 0; }
.hg-actions { position: sticky; bottom: 12px; z-index: 20; border: 1px solid var(--border); background: var(--surface); border-radius: 12px; padding: 14px; margin-top: 20px; box-shadow: 0 6px 22px #0000000d; }.hg-back,.hg-next,.hg-submit { min-height: 46px; border-radius: 9px; }.hg-next,.hg-submit { background: var(--brand); }.hg :is(button,a,input,textarea,select,summary):focus-visible { outline: 2px solid var(--brand-ink); outline-offset: 3px; }
@media(max-width:760px) { .hg > h1 { font-size: 29px; }.hg-choose { grid-template-columns: 1fr; gap: 14px; }.hg-choice { display: block; padding: 22px; }.hg-choice-ico { width: 44px; height: 44px; margin-bottom: 16px; }.hg-choice-t { font-size: 22px; }.hg-choice-d { display: block; font-size: 14px; -webkit-line-clamp: unset; }.hg-choice-go { margin-top: 18px; padding-top: 14px; }.hg-how-steps { grid-template-columns: 1fr; gap: 18px; }.hg-how-step > div > span { display: block; -webkit-line-clamp: unset; }.hg-card { padding: 20px 16px; }.hg-steptitle { font-size: 25px; scroll-margin-top: 90px; }.hg-step-t { display: none; }.hg-step.on .hg-step-t { display: inline; font-size: 12px; }.hg-steps { gap: 8px; }.hg-step-bar { min-width: 8px; }.hg-final.review .hg-final-side { grid-template-columns: 1fr; }.hg-actions { bottom: 12px; padding: 10px; }.hg-actions button { font-size: 14px; }.hg-row { gap: 14px; }.hg-reviewing .hg-card { border: 0; padding: 0; background: none; }.hg-sub { display: block; } }
@media(prefers-reduced-motion:reduce) { .hg * { transition: none !important; animation: none !important; } }


.hg .hg-actions{position:static;margin:0 0 20px;box-shadow:none}.hg-floating-notices{position:fixed;bottom:max(16px,env(safe-area-inset-bottom));right:20px;z-index:45;display:grid;gap:8px;max-width:min(440px,calc(100vw - 32px))}.hg-floating-notices :is(.hg-resume,.hg-hold){margin:0;box-shadow:0 4px 20px #15284418;padding:10px 12px;font-size:12px}.hg{padding-bottom:120px}.hg-seat-count input{width:100%;max-width:100px;align-self:center;font:inherit;font-size:28px;font-weight:750;text-align:center;border:2px solid var(--brand);border-radius:8px;background:var(--surface);color:var(--brand);padding:8px}.hg-tip{display:inline-flex;position:relative;vertical-align:middle;color:var(--text-muted);cursor:help}.hg-tip>span{display:none;position:absolute;top:25px;left:-130px;width:220px;padding:12px;background:var(--text);color:var(--surface);border-radius:8px;font-size:12px;line-height:1.5;z-index:30}.hg-tip:hover>span,.hg-tip:focus>span{display:block}.hg-manage-players{display:flex;align-items:center;justify-content:center;gap:8px;background:var(--brand);color:white;padding:14px;border-radius:10px;margin-bottom:12px;text-decoration:none;font-weight:700}.hg [aria-invalid="true"]{border-color:#dc2626;background:#fff7f7}


</style>

<style scoped>
.hg-seat-count{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));margin:24px 0;border:1px solid var(--border);border-radius:12px;overflow:hidden}.hg-seat-count>div{display:flex;flex-direction:column;gap:5px;padding:18px;text-align:center}.hg-seat-count b{font-size:28px}.hg-seat-count span{font-size:12px;color:var(--text-muted)}.hg-seat-count .open{background:var(--brand-tint,#eff6ff);color:var(--brand)}.hg-free-note{display:flex;gap:8px;padding:14px;background:var(--success-bg,#ecfdf5);color:var(--success-ink,#047857);border-radius:9px;font-size:13px;line-height:1.5}.hg-free-note svg{flex-shrink:0}.hg-person-row{display:flex;gap:12px;padding:18px 0;border-bottom:1px solid var(--border)}.hg-person-fields{flex:1;min-width:0}.hg-person-fields label{display:block;font-size:12px;margin:8px 0}.hg-person-number{color:var(--brand);font-weight:700;padding-top:14px}.hg-remove-person{align-self:flex-start;border:0;background:none;color:var(--text-muted);padding:12px;cursor:pointer}.hg-small-action{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--brand);background:var(--brand-tint,#eff6ff);color:var(--brand-ink,var(--brand));padding:10px 14px;border-radius:8px;margin-top:14px;font:inherit;font-weight:650;cursor:pointer}.hg-small-action:disabled{opacity:.45;cursor:default}.hg-seat-result{padding:16px 0;font-size:14px;line-height:1.6}.hg-waitlist-label{display:flex;align-items:center;gap:8px;font-size:14px}.hg-deposit-field{margin-top:20px;max-width:360px}.hg-deposit-field small{display:block;margin-top:8px;color:var(--text-muted)}.hg-cover-summary{border-top:1px solid var(--border);padding-top:18px}.hg-cover-summary>div{display:flex;justify-content:space-between;gap:14px;margin-bottom:12px;font-size:14px}.hg-cover-summary small{color:var(--text-muted);line-height:1.5;display:block}.hg-price-warning{display:flex;align-items:flex-start;gap:12px;padding:18px;margin-top:18px;background:var(--warning-bg,#fffbeb);color:var(--warning-ink,#92400e);border:1px solid #f3d18b;border-radius:12px}.hg-price-warning svg{flex-shrink:0}.hg-price-warning p{font-size:13px;line-height:1.5;margin:8px 0}.hg-price-warning .hg-small-action{margin-top:0}.hg-price-warning b{font-size:14px}@media(max-width:600px){.hg-person-fields .hg-row{grid-template-columns:1fr;gap:0}.hg-seat-count>div{padding:14px 6px}.hg-seat-count b{font-size:24px}.hg-person-row{gap:7px}.hg-cover-summary>div{font-size:13px}}


.hg-media { border-top:1px solid var(--border); margin-top:24px; padding-top:24px; }
.hg-media h2 { margin:0; font-size:18px; font-weight:700; color:var(--text); }
.hg-media-help { margin:8px 0 20px; color:var(--text-muted); line-height:1.6; font-size:14px; }
.hg-required { font-size:11px; font-weight:500; color:var(--text-muted); margin-inline-start:5px; }
.hg-field-error { margin:8px 0 0; color:var(--danger-ink, #b91c1c); font-size:13px; line-height:1.5; }
.hg-in[aria-invalid="true"] { border-color:var(--danger-ink, #b91c1c); background:color-mix(in srgb, var(--danger-ink, #b91c1c) 5%, var(--bg)); }.hg-in[aria-invalid="true"]:focus { outline-color:var(--danger-ink, #b91c1c); box-shadow:0 0 0 3px color-mix(in srgb, var(--danger-ink, #b91c1c) 18%, transparent); }
.hg-drop-btn { min-height:44px; }
@media(max-width:600px) { .hg-media .hg-twocol { grid-template-columns:minmax(0,1fr); } }

/* Game setup: clear controls, compact forecasts and a focused venue checkout. */
.hg-player-control{display:flex;align-items:center;gap:12px;max-width:360px;padding:10px;background:var(--brand-tint,#eff6ff);border:2px solid var(--brand,#1a6aff);border-radius:16px}
.hg-player-control button{width:44px;height:44px;border:0;border-radius:10px;background:var(--surface,#fff);color:var(--brand,#1a6aff);font-size:26px;cursor:pointer;flex-shrink:0}
.hg-player-control button:disabled{opacity:.4}
.hg-player-control .hg-in{width:80px;min-width:0;background:transparent;border:0;padding:0;text-align:center;font-size:30px;font-weight:750;appearance:textfield;box-shadow:none}
.hg-player-control input::-webkit-inner-spin-button{appearance:none}
.hg-player-control>span{flex:1;font-size:14px;color:var(--text-muted)}
.hg-contact-required{font-size:12px;font-weight:650;color:var(--brand-ink,var(--brand));margin:4px 0}
.hg-waitlist-label{flex-wrap:wrap;padding:16px;background:var(--canvas,#f8fafc);border-radius:12px}
.hg-waitlist-label small{flex-basis:100%;padding-left:22px;color:var(--text-muted);font-size:12px}
.hg-in.invalid{border:2px solid #dc2626;background:#fff5f5}
.hg-deposit-field .hg-field-error{color:#b91c1c}
.hg-community-callout{display:flex;align-items:center;gap:12px;margin:22px 0;padding:16px;background:var(--brand-tint,#eff6ff);border-radius:12px}
.hg-community-callout>svg{color:var(--brand);flex-shrink:0}
.hg-community-callout>div{flex:1}
.hg-community-callout b,.hg-community-callout span{display:block;font-size:13px}
.hg-community-callout span{margin-top:4px;color:var(--text-muted)}
.hg-community-callout a{display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;color:var(--brand)}
.hg-coverage{padding:20px;background:var(--canvas,#f8fafc);border:1px solid var(--border);border-radius:14px}
.hg-coverage h3{margin:0 0 16px;font-size:16px}
.hg-coverage-figures{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.hg-coverage-figures>div{padding:16px;background:var(--surface,#fff);border-radius:10px}
.hg-coverage-figures span{font-size:12px;color:var(--text-muted);display:block}
.hg-coverage-figures b{font-size:24px;display:block;margin-top:8px;font-variant-numeric:tabular-nums}
.hg-coverage-figures .hg-coverage-return{background:var(--success-bg,#ecfdf5);color:var(--success-ink,#047857)}
.hg-coverage p{font-size:13px;margin:14px 0}
.hg-coverage small{display:block;font-size:12px;color:var(--text-muted);line-height:1.5}
.hg-contribution{display:flex;gap:8px;align-items:flex-start;font-size:13px;line-height:1.5;margin:14px 0}
.hg-section-title{display:flex;gap:12px;align-items:center;margin-bottom:24px}
.hg-section-title>svg{color:var(--brand);box-sizing:content-box;background:var(--brand-tint,#eff6ff);padding:12px;border-radius:12px;flex-shrink:0}
.hg-section-title h3{margin:0;font-size:20px}
.hg-section-title p{margin:5px 0 0;font-size:13px;color:var(--text-muted)}
.hg-game-details>.hg-l{margin-top:20px}
.hg-contact-fields{align-items:start;gap:20px}
.hg-final.review .hg-final-side{align-items:start;gap:24px}
.hg-review{background:var(--canvas,#f8fafc);border:1px solid var(--border);padding:24px;border-radius:16px}
.hg-review-row{align-items:start;gap:14px;padding:12px 0}
.hg-review-row>b{min-width:0;overflow-wrap:anywhere;line-height:1.5}
.hg-review-venue{display:grid;grid-template-columns:1fr auto}
.hg-review-venue>span{grid-column:1/-1}
.hg-review-venue>b{text-align:left}
.hg-review-contact{flex-wrap:wrap;gap:8px;font-size:13px}
.hg-pay{padding:24px;border:1px solid var(--border);border-radius:16px}
.hg-pay-total{background:var(--brand-tint,#eff6ff);color:var(--brand-ink,var(--brand));padding:16px;border-radius:10px}
.hg-review-title{overflow-wrap:anywhere}
@media(max-width:650px){.hg-community-callout{flex-wrap:wrap}.hg-community-callout>div{flex-basis:calc(100% - 36px)}
.hg-community-callout a{margin-left:32px}
.hg-contact-fields{grid-template-columns:1fr}
.hg-coverage{padding:14px}
.hg-coverage-figures>div{padding:12px}
.hg-coverage-figures b{font-size:20px}
.hg-review,.hg-pay{padding:18px}
.hg-final.review .hg-final-side{grid-template-columns:1fr}
.hg-review-row{font-size:13px}
.hg-player-control{max-width:none}}


.hg .hg-actions{position:static;margin:0 0 20px;box-shadow:none}.hg-floating-notices{position:fixed;bottom:max(16px,env(safe-area-inset-bottom));right:20px;z-index:45;display:grid;gap:8px;max-width:min(440px,calc(100vw - 32px))}.hg-floating-notices :is(.hg-resume,.hg-hold){margin:0;box-shadow:0 4px 20px #15284418;padding:10px 12px;font-size:12px}.hg{padding-bottom:120px}.hg-seat-count input{width:100%;max-width:100px;align-self:center;font:inherit;font-size:28px;font-weight:750;text-align:center;border:2px solid var(--brand);border-radius:8px;background:var(--surface);color:var(--brand);padding:8px}.hg-tip{display:inline-flex;position:relative;vertical-align:middle;color:var(--text-muted);cursor:help}.hg-tip>span{display:none;position:absolute;top:25px;left:-130px;width:220px;padding:12px;background:var(--text);color:var(--surface);border-radius:8px;font-size:12px;line-height:1.5;z-index:30}.hg-tip:hover>span,.hg-tip:focus>span{display:block}.hg-manage-players{display:flex;align-items:center;justify-content:center;gap:8px;background:var(--brand);color:white;padding:14px;border-radius:10px;margin-bottom:12px;text-decoration:none;font-weight:700}.hg [aria-invalid="true"]{border-color:#dc2626;background:#fff7f7}

.hg-audience{margin:26px 0}.hg-audience>h2{font-size:20px;margin:0 0 18px}.hg-audience-options{display:grid;grid-template-columns:1fr 1fr;gap:20px}.hg-audience-options>div{padding:24px;border:1px solid var(--border);border-radius:16px;background:var(--surface);display:flex;flex-direction:column;align-items:flex-start}.hg-audience-options>div>svg{color:var(--brand)}.hg-audience-options h3{font-size:18px;margin:16px 0 8px}.hg-audience-options p{font-size:14px;line-height:1.6;color:var(--text-muted);margin:0 0 20px}.hg-audience-options .hg-next{width:100%;justify-content:center;margin-top:auto}.hg-audience-options .hg-audience-community{background:var(--brand-tint,#eff6ff)}.hg-audience-open,.hg-audience-create{display:flex;align-items:center;justify-content:center;gap:8px;padding:12px 16px;min-height:44px;border:1px solid var(--brand);border-radius:10px;color:var(--brand);background:var(--surface);font:inherit;font-weight:650;text-decoration:none;cursor:pointer}.hg-audience-open{width:100%;margin-top:auto}.hg-audience-picker{width:100%}.hg-audience-picker label{display:block;font-size:13px;font-weight:650;margin-bottom:8px}.hg-audience-picker select{width:100%;padding:12px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font:inherit}.hg-audience-create{margin-top:12px;font-size:13px}.hg-audience-picker .hg-audience-selected{font-size:12px;margin:12px 0}
.hg-confirmed-control{display:flex;align-items:center;justify-content:center;gap:6px;width:100%}.hg-confirmed-control button{flex:0 0 36px;min-height:40px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--brand);font-size:22px;cursor:pointer}.hg-confirmed-control button:disabled{opacity:.35;cursor:default}.hg-seat-count .hg-confirmed-control input{width:56px;min-width:0;padding:6px 0;appearance:textfield;-moz-appearance:textfield}.hg-confirmed-control input::-webkit-inner-spin-button,.hg-confirmed-control input::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}.hg-price-tip{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:10px 0 0;padding:10px 12px;border-radius:8px;background:var(--warning-bg,#fffbeb);color:var(--warning-ink,#92400e);font-size:12px;line-height:1.5}.hg-price-tip>svg{flex-shrink:0}.hg-price-tip>span{flex:1;min-width:140px}.hg-price-tip button{border:0;background:none;color:inherit;text-decoration:underline;text-underline-offset:3px;font:inherit;font-weight:700;padding:6px;cursor:pointer}
@media(max-width:650px){.hg-audience-options{grid-template-columns:1fr}.hg-audience-options>div{padding:20px}.hg-seat-count{grid-template-columns:1fr 1fr}.hg-seat-count>.hg-confirmed{grid-column:1/-1;border-bottom:1px solid var(--border);padding:14px}.hg-confirmed-control button{flex-basis:44px;min-height:44px}.hg-seat-count .hg-confirmed-control input{width:72px}.hg-price-tip{padding:10px}.hg-price-tip button{min-height:40px}}

/* Flow controls have their own component; keep notices in the form, clear of navigation. */
.hg .hg-floating-notices{position:static;max-width:none;margin:0 0 20px;gap:8px}
.hg .hg-floating-notices :is(.hg-resume,.hg-hold){box-shadow:none}
.hg .hg-player-control{background:var(--surface);border:1px solid var(--border);gap:8px}
.hg .hg-player-control .hg-in{color:var(--text);flex:0 1 90px;font-size:28px}
.hg .hg-player-control .hg-in::placeholder{color:var(--text-muted);opacity:1}
.hg .hg-player-control button,.hg .hg-confirmed-control button{color:var(--brand-ink);background:color-mix(in srgb,var(--brand-ink) 10%,var(--surface));border:1px solid var(--border)}
.hg .hg-seat-count{grid-template-columns:minmax(0,1.2fr) minmax(0,1fr)}
.hg .hg-seat-count>.hg-confirmed{grid-column:auto;border:0;border-right:1px solid var(--border)}
.hg .hg-seat-count input{color:var(--text);border:1px solid var(--border);font-size:24px}
.hg .hg-seat-count .open{color:var(--brand-ink);background:color-mix(in srgb,var(--brand-ink) 10%,var(--surface))}
.hg .hg-seat-count .open span{color:var(--text-secondary,var(--text-muted))}
.hg .hg-capacity-help{margin:0 0 18px}
.hg [aria-invalid="true"]{border-color:var(--danger-ink,#c62828);background:var(--danger-bg,var(--surface))}
.hg .hg-waitlist-label{border:1px solid var(--border);background:var(--surface);line-height:1.5}
.hg .hg-waitlist-label input{width:18px;height:18px;accent-color:var(--brand);flex-shrink:0}
@media(max-width:760px){.hg{padding-bottom:150px}.hg .hg-confirmed-control{gap:4px}.hg .hg-confirmed-control button{flex-basis:36px;min-height:44px}.hg .hg-seat-count .hg-confirmed-control input{width:44px;font-size:23px}.hg .hg-seat-count>div{padding:16px 8px}.hg .hg-hold{flex-wrap:wrap}.hg .hg-resume{flex-wrap:wrap}}

</style>
