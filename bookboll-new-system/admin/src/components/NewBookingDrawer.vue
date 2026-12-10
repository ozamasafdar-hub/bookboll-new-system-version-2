<script setup>
import { supportSession } from '../lib/businessSupport.js'
const inBusinessSupport = Boolean(supportSession())
import { ref, computed, watch, nextTick } from 'vue'
import { useRouter } from 'vue-router'
import {
  fetchBookingLookups, fetchBookingOccupancy, createDashboardBooking, registerCustomer, firstError,
} from '../lib/bookings.js'
import { validatePromo } from '../lib/promocodes.js'
import { fetchCustomersDashboard } from '../lib/customers.js'
import {
  X, MapPin, ChevronDown, Clock, User, Plus, Check, Loader,
  CircleAlert as AlertCircle, Calendar, ChevronLeft, ChevronRight,
  RefreshCw, Tag, Package, Users, ToggleLeft, ToggleRight, Minus,
  Link2, CalendarX as CalendarX2, Info, Banknote, CreditCard, Landmark, FileCheck,
} from 'lucide-vue-next'
import { slotConflicts, toMinutes, fmt12, fmtRange12 } from '../lib/slots.js'
import { dayWindows, slotsForWindows, slotInWindows, applySpecialDayPrice } from '../lib/specialDays.js'
import { notifyBookingConfirmation } from '../customer/notificationDispatch.js'
import { markDirty, clearDirty, confirmDiscardIfDirty } from '../lib/unsavedGuard.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { useJurisdiction } from '../lib/jurisdiction.js'
import { localCalendarDate } from '../lib/calendarDate.js'
import { CAP } from '../lib/permissions.js'
import BusinessPhoneInput from './BusinessPhoneInput.vue'
import BookingPaymentSuggestion from './BookingPaymentSuggestion.vue'
import PickerSelect from './PickerSelect.vue'
import BookingLinkSetup from './BookingLinkSetup.vue'
import { scheduledSlots, slotKey, weeklyDates } from '../lib/bookingSelection.js'
import { pushToast } from '../lib/toast.js'

const { isProviderScoped, role, isSuperAdmin, isCountryAdmin, currentOwnerUserId, can } = useCurrentUser()
const isBookbollSide = computed(() => isSuperAdmin.value || isCountryAdmin.value || role.value === 'platform_staff')

const props = defineProps({
  open: Boolean,
  // Optional prefill (e.g. when opened from a calendar slot)
  presetVenueId:   { type: String, default: '' },
  presetListingId: { type: String, default: '' },
  presetDate:      { type: String, default: '' },
  presetStartTime: { type: String, default: '' },
})
const emit  = defineEmits(['close', 'saved'])
const savedBookings = ref([])
const savedLinks=ref([]),linkPlan=ref(null),linkSetup=ref(null)
const linkRows=computed(()=>picks.value.map((p,index)=>({index,date:p.booking_date,start_time:p.start_time,end_time:p.end_time,amount:Math.max(0,slotTotal(p)-slotDiscount(p))})))
function finishSaved(){const ids=savedBookings.value.map(b=>b.id);savedBookings.value=[];emit('saved',ids)}

// ── Master data ───────────────────────────────────────────────────────────────
const locations     = ref([])
const listings      = ref([])
const customers     = ref([])
const countries = ref([])
const loadingMaster = ref(false)
const masterError = ref('')

// Providers can only book at their own venues (no owner link → none). Platform:
// super admin books anywhere; country_admin/platform_staff only in jurisdiction.
// (MUST come after `locations` above — referencing it earlier was a
// temporal-dead-zone crash that killed the whole drawer on mount.)
const { inJurisdictionLoc } = useJurisdiction({ locations })
const venueOptions = computed(() =>
  isBookbollSide.value
    ? locations.value.filter(l => inJurisdictionLoc(l.id))
    : locations.value.filter(l => currentOwnerUserId.value && String(l.owner_user_id) === String(currentOwnerUserId.value))
)

async function loadMaster() {
  loadingMaster.value = true
  masterError.value = ''
  // Venues and listings only. Customers used to come down here too — the
  // whole marketplace, unscoped, ~1.9 MB on every open, of which the picker
  // then showed twelve. They are now searched server-side as the user types
  // (see searchCustomers), through the same scoped endpoint the Customers
  // page uses, so the two can never disagree.
  const res = await fetchBookingLookups()
  if (!res.success) masterError.value = firstError(res, 'Booking options could not load. Please try again.')
  const d = res.success ? (res.data || {}) : {}
  countries.value = d.countries || []
  locations.value = (d.locations || []).filter(l => l.status === 'active').map(l=>({...l,id:String(l.id)}))
  listings.value = (d.listings || []).filter(l => l.status === 'active').map(l=>({...l,id:String(l.id),location_id:String(l.location_id)}))
  loadingMaster.value = false
}

watch(() => props.open, async (v) => {
  if (!v) { clearDirty(); return }
  resetForm()
  await loadMaster()
  // Apply calendar/quick presets after master data is available
  if (props.presetDate)    bookingDate.value = props.presetDate
  if (props.presetVenueId && locations.value.some(l => l.id === props.presetVenueId)) {
    venueId.value = props.presetVenueId
    // Setting venueId triggers a watch that resets listingId; wait for it to
    // flush, then apply the preset listing so it survives.
    if (props.presetListingId) {
      await nextTick()
      if (listings.value.some(l => l.id === props.presetListingId && l.location_id === venueId.value)) {
        listingId.value = props.presetListingId
      }
    }
  }
  if (props.presetStartTime) pendingPresetSlot.value = props.presetStartTime
})

// Holds a preset start time until the slot list is generated (watch added below `slots`)
const pendingPresetSlot = ref('')

// ── Form state ────────────────────────────────────────────────────────────────
const venueId       = ref('')
const listingId     = ref('')
const customerId    = ref('')
const bookingDate   = ref(localCalendarDate())
const paymentMethod = ref('')
const paymentChoice = ref('')
const notes         = ref('')
const selectedSlot  = ref(null)
const players       = ref(1)
const saving        = ref(false)
const saveError     = ref('')
const offlineAccepted=ref(false),scheduleChoice=ref(false)
const router=useRouter()
const offlineRate=computed(()=>Number(selectedListing.value?.offline_fee_rate??4))
function schedule(kind){scheduleChoice.value=false;clearDirty();emit('close');router.push(kind==='special'?{path:'/special-days',query:{new:'1',location_id:venueId.value,listing_id:listingId.value}}:{path:'/listings',query:{schedule:kind,id:kind==='venue'?venueId.value:listingId.value}})}

// ── Add new customer inline ───────────────────────────────────────────────────
const showAddCustomer  = ref(false)
const newCustomerName  = ref('')
const newCustomerPhone = ref('')
const newCustomerEmail = ref('')
const savingCustomer   = ref(false)

async function createCustomer() {
  if (!newCustomerName.value.trim()) return
  savingCustomer.value = true
  const res = await registerCustomer({
    name: newCustomerName.value.trim(),
    phone: newCustomerPhone.value.trim() || null,
    email: newCustomerEmail.value.trim() || `c-${Date.now()}@placeholder.local`,
  })
  savingCustomer.value = false
  const user = res.success ? (res.data?.user || res.data?.customer) : null
  if (user) {
    const data = { id: String(user.id), full_name: user.name || user.full_name || '', phone: user.phone, email: user.email, status: user.status }
    selectedCustomerObj.value = data
    customerId.value = data.id
    showAddCustomer.value = false
    newCustomerName.value = ''
    newCustomerPhone.value = ''
    newCustomerEmail.value = ''
  }
}

// ── Derived ───────────────────────────────────────────────────────────────────
const venueListings = computed(() =>
  venueId.value ? listings.value.filter(l => l.location_id === venueId.value) : []
)

const selectedListing = computed(() => listings.value.find(l => l.id === listingId.value) || null)

const isPerPerson = computed(() => {
  const t = selectedListing.value?.listing_type
  return t && t !== 'per_space' && t !== 'court'
})

const maxPlayers = computed(() => selectedListing.value?.capacity || 99)

watch(venueId, () => { listingId.value = ''; picks.value = []; selectedSlot.value = null })
watch(listingId, () => { offlineAccepted.value = false; selectedSlot.value = null; picks.value = []; addonQty.value = {}; loadListingAddons() })
watch(bookingDate, () => { selectedSlot.value = null; slotError.value = '' })

// ── Available time slots ──────────────────────────────────────────────────────
const slotsLoading     = ref(false)
const existingBookings = ref([])
const pricingCells     = ref([])
const pricingGroups    = ref([])
const listingHours     = ref([])   // weekly listing_hours rows for the selected listing
const specialRows      = ref([])   // special_days rows for the venue on the picked date

const slotError = ref('')
let slotRequest = 0
async function loadSlots() {
  const seq = ++slotRequest, lid = listingId.value, date = bookingDate.value
  existingBookings.value = []; pricingCells.value = []; pricingGroups.value = []; listingHours.value = []; specialRows.value = []
  slotError.value = ''; slotsLoading.value = !!(lid && date)
  if (!lid || !date) return
  try {
    const occ = await fetchBookingOccupancy(lid, date)
    if (seq !== slotRequest) return
    if (!occ.success) throw new Error(firstError(occ, 'Could not load available times. Try again.'))
    const d = occ.data || {}
    existingBookings.value = d.existing_bookings || []; pricingCells.value = d.pricing_cells || []
    pricingGroups.value = d.pricing_groups || []; listingHours.value = d.listing_hours || []; specialRows.value = d.special_days || []
  } catch (e) { if (seq === slotRequest) slotError.value = e.message }
  finally { if (seq === slotRequest) slotsLoading.value = false }
}
watch([listingId, bookingDate], loadSlots)

// The day's schedule (special-day override → weekly hours → default window).
// Slot prices are untouched — special days only change availability.
const daySched = computed(() => {
  if (!selectedListing.value || !bookingDate.value) return null
  return dayWindows({
    date: bookingDate.value,
    listing: selectedListing.value,
    hoursRows: listingHours.value,
    specialRows: specialRows.value,
  })
})

function resolveSlotPrice(startTime) {
  // A special day may override pricing for the date (flat price or multiplier).
  const listPrice = (() => {
    if (!bookingDate.value || !selectedListing.value) return Number(selectedListing.value?.base_price) || 0
    const dow  = new Date(bookingDate.value + 'T00:00:00').getDay()
    const cell = pricingCells.value.find(c => Number(c.day_of_week) === dow && c.slot_time?.slice(0,5) === startTime.slice(0,5))
    if (cell) {
      if (cell.direct_price != null) return Number(cell.direct_price)
      if (cell.pricing_group_id) {
        const group = pricingGroups.value.find(g => String(g.id) === String(cell.pricing_group_id))
        if (group) return Number(group.price)
      }
    }
    return Number(selectedListing.value?.base_price) || 0
  })()
  return applySpecialDayPrice(listPrice, daySched.value, startTime)
}

function isBooked(slot, bookingsList) {
  const buffer = Number(selectedListing.value?.buffer_time) || 0
  return slotConflicts(slot, bookingsList || existingBookings.value, buffer)
}

const slots = computed(() => {
  if (!selectedListing.value) return []
  const sched = daySched.value
  if (!sched) return []
  if (sched.closed) return []
  // buffer is baked into the slot step via the shared helper
  return slotsForWindows(selectedListing.value, sched.windows, bookingDate.value)
})

// Auto-select the slot matching a calendar-preset start time once slots are ready.
// The clicked calendar time is snapped to 15 min, which may not line up exactly
// with this listing's slot grid (e.g. hourly courts), so fall back to the
// nearest available slot start.
// Waits for slotsLoading: while the hours/special-days fetch is in flight the
// grid is an interim default (06:00–23:00) — selecting from it could pin a time
// that the real schedule (special day / weekly hours) doesn't allow.
watch([slots, slotsLoading], ([list, loading]) => {
  if (loading || !pendingPresetSlot.value || !list?.length) return
  const target = toMinutes(pendingPresetSlot.value)
  let best = list.find(s => s.start_time === pendingPresetSlot.value)
  if (!best) {
    best = list.reduce((a, s) =>
      Math.abs(toMinutes(s.start_time) - target) < Math.abs(toMinutes(a.start_time) - target) ? s : a
    )
  }
  if (best && !isBooked(best)) { toggleSlot(best); pendingPresetSlot.value = '' }
})

// A slot picked before the schedule fetch resolved (or kept across a data
// refresh) may not exist in the final grid — drop it once loading settles.
watch(slotsLoading, (loading) => {
  if (loading || !selectedSlot.value) return
  if (!slots.value.some(s => s.start_time === selectedSlot.value.start_time)) selectedSlot.value = null
})

function fmtTime(t) {
  if (!t) return ''
  return fmt12(t)
}

// ── Add-ons ───────────────────────────────────────────────────────────────────
const listingAddons = ref([])
const addonQty      = ref({})
const addonsLoading = ref(false)

async function loadListingAddons() {
  listingAddons.value = []
  addonQty.value = {}
  if (!listingId.value) return
  const fromListing = selectedListing.value?.add_ons
  if (fromListing?.length) {
    listingAddons.value = fromListing.filter(a => a && (a.status || 'active') === 'active')
    return
  }
  addonsLoading.value = true
  const occ = await fetchBookingOccupancy(listingId.value, bookingDate.value || localCalendarDate())
  addonsLoading.value = false
  listingAddons.value = ((occ.success ? occ.data?.add_ons : null) || []).filter(a => a && (a.status || 'active') === 'active')
}

function addonMax(addon) { return addon.stock != null ? addon.stock : 99 }

function setAddonQty(addonId, delta) {
  const addon = listingAddons.value.find(a => a.id === addonId)
  if (!addon) return
  const current = addonQty.value[addonId] || 0
  const next    = Math.max(0, Math.min(addonMax(addon), current + delta))
  if (next === 0) {
    const copy = { ...addonQty.value }
    delete copy[addonId]
    addonQty.value = copy
  } else {
    addonQty.value = { ...addonQty.value, [addonId]: next }
  }
}

const addonTotal = computed(() =>
  listingAddons.value.reduce((sum, a) => sum + (addonQty.value[a.id] || 0) * Number(a.price), 0)
)

const selectedAddons = computed(() =>
  listingAddons.value.filter(a => (addonQty.value[a.id] || 0) > 0)
)

// ── Promo code ────────────────────────────────────────────────────────────────
const showPromo    = ref(false)
const promoInput   = ref('')
const promoApplied = ref(null)
const promoError   = ref('')
const promoLoading = ref(false)

async function applyPromo() {
  promoError.value   = ''
  promoApplied.value = null
  if (!promoInput.value.trim()) return
  promoLoading.value = true
  const result = await validatePromo(promoInput.value, {
    amount: basePrice.value + addonTotal.value,
    applicableTo: 'facility',
    locationId: venueId.value,
    listingId: listingId.value,
    customerEmail: selectedCustomer.value?.email || '',
  })
  promoLoading.value = false
  if (!result.ok) { promoError.value = result.reason || 'Promo code not found.'; return }
  promoApplied.value = result.code
}

function removePromo() {
  promoApplied.value = null
  promoInput.value   = ''
  promoError.value   = ''
}

const discountAmount = computed(() => {
  if (!promoApplied.value) return 0
  const subtotal = basePrice.value + addonTotal.value
  if (promoApplied.value.discount_type === 'percentage') {
    return Math.round((subtotal * Number(promoApplied.value.discount_value) / 100) * 100) / 100
  }
  return Math.min(Number(promoApplied.value.discount_value), subtotal)
})

// ── Price calculation ─────────────────────────────────────────────────────────
const basePrice = computed(() => {
  if (!selectedSlot.value) return 0
  const slotPrice = resolveSlotPrice(selectedSlot.value.start_time)
  return isPerPerson.value ? slotPrice * players.value : slotPrice
})

const grandTotal = computed(() =>
  Math.max(0, basePrice.value + addonTotal.value - discountAmount.value)
)

// ── Multi-date selection and focused steps ──────────────────────────────────
const steps = ['Venue', 'Times', 'Customer', 'Payment']
const step = ref(0), fieldErrors = ref({}), panel = ref(null)
const picks = ref([]), batchId = ref(crypto.randomUUID()), recurringEnabled = ref(false)
const repeatDays = ref([]), repeatWeeks = ref(4), recurringLoading = ref(false), repeatNotice = ref('')
const todayIso = computed(() => { props.open; return localCalendarDate() })
const DAYS = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']
const customerMode = ref('skip')
const defaultPhoneIso = computed(() => {
  const venue = locations.value.find(l=>l.id===venueId.value)
  const region = countries.value.find(c=>String(c.id)===String(venue?.country_id))?.iso_code
  return region || new Intl.Locale(navigator.language || 'en').region || ''
})
const paymentOptions = [{value:'paid_cash',label:'Cash',icon:Banknote},{value:'paid_card',label:'Card at venue',icon:CreditCard},{value:'paid_cheque',label:'Cheque',icon:FileCheck},{value:'paid_wire',label:'Bank transfer',icon:Landmark}]
const datePicks = computed(()=>picks.value.filter(p=>p.booking_date===bookingDate.value))
const singleSelectedDate = computed(()=>new Set(picks.value.map(p=>p.booking_date)).size===1)
function picked(slot) { return picks.value.some(p=>slotKey(p)===slotKey({...slot,booking_date:bookingDate.value})) }
function toggleSlot(slot) {
  const pick = {...slot, booking_date:bookingDate.value, price:resolveSlotPrice(slot.start_time)}
  if (picked(slot)) picks.value = picks.value.filter(p=>slotKey(p)!==slotKey(pick))
  else if (picks.value.length < 100) picks.value = [...picks.value,pick].sort((a,b)=>slotKey(a).localeCompare(slotKey(b)))
  else { fail('times','Choose up to 100 slots per booking request.',1); return }
  selectedSlot.value=slot; if (fieldErrors.value.times) saveError.value=''; fieldErrors.value.times=''; markDirty()
}
function slotTotal(p) { return Number(p.price)*(isPerPerson.value ? players.value : 1)+addonTotal.value }
function slotDiscount(p) { const total=slotTotal(p); return !promoApplied.value ? 0 : Math.min(total,promoApplied.value.discount_type==='percentage' ? Math.round(total*Number(promoApplied.value.discount_value))/100 : Number(promoApplied.value.discount_value)) }
const batchTotal = computed(()=>picks.value.reduce((sum,p)=>sum+Math.max(0,slotTotal(p)-slotDiscount(p)),0))
function chooseCustomerMode(mode) {
  customerMode.value=mode; customerId.value=''; walkIn.value=mode==='invite'; showAddCustomer.value=false
  fieldErrors.value.customer=''; walkInError.value=''
}
async function fail(field,message,target=step.value) {
  step.value=target; fieldErrors.value={ [field]:message }; saveError.value=message
  await nextTick()
  const el=panel.value?.querySelector('[data-field="'+field+'"]')
  el?.scrollIntoView({block:'center',behavior:'smooth'})
  el?.querySelector('input,select,button')?.focus({preventScroll:true})
  return false
}
function validateStep() {
  saveError.value='';fieldErrors.value={}
  if(step.value===0) {
    if(!venueId.value) return fail('venue','Choose a venue.',0),false
    if(!listingId.value) return fail('listing','Choose a listing.',0),false
  }
  if(step.value===1 && !picks.value.length) return fail('times','Select at least one available time.',1),false
  if(step.value===2) {
    if(customerMode.value==='existing' && !customerId.value) return fail('customer','Select a customer, or choose Skip for now.',2),false
    if(customerMode.value==='invite') {
      const value=walkInContact.value.trim().replace(/[\s().-]/g,'')
      if(walkInChannel.value==='phone' ? !/^\+[1-9]\d{7,14}$/.test(value) : !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(walkInContact.value.trim())) {
        walkInError.value=walkInChannel.value==='phone'?'Enter a valid phone number.':'Enter a valid email address.'
        return fail('customer',walkInError.value,2),false
      }
    }
  }
  if(step.value===3) {
    if(paymentChoice.value==='link' && !linkPlan.value?.valid) { linkSetup.value?.validate(); return false }
    if(!paymentMethod.value) return fail('payment','Choose how this booking will be paid.',3),false
    if(isProviderScoped.value && !inBusinessSupport && offlineRate.value>0 && !offlineAccepted.value) return fail('fee','Accept the system fee before creating the bookings.',3),false
  }
  return true
}
function nextStep() { if(validateStep()) {step.value++; panel.value?.querySelector('.nbm-body')?.scrollTo(0,0)} }
async function addRecurring() {
  repeatNotice.value=''
  if(!singleSelectedDate.value || !datePicks.value.length || !repeatDays.value.length || !weeklyDates(bookingDate.value,repeatDays.value,Number(repeatWeeks.value)).length) {
    repeatNotice.value='Select times on the starting date, weekdays and 1–12 weeks.'; return
  }
  const lid=listingId.value, listing=selectedListing.value, templates=[...datePicks.value]
  const added=[], unavailable=[]
  recurringLoading.value=true
  try {
    for(const date of weeklyDates(bookingDate.value,repeatDays.value,Number(repeatWeeks.value))) {
      const r=await fetchBookingOccupancy(lid,date)
      if(!r.success) throw new Error(firstError(r,'Could not check '+date+'. Try again.'))
      const available=scheduledSlots(listing,date,r.data || {})
      for(const t of templates) {
        const slot=available.find(s=>s.start_time===t.start_time && s.end_time===t.end_time && !s.blocked)
        if(slot) added.push(slot)
        else unavailable.push(date+' '+fmtTime(t.start_time))
      }
    }
    if(listingId.value!==lid) return
    const all=[...new Map([...picks.value,...added].map(s=>[slotKey(s),s])).values()]
    if(all.length>100) throw new Error('Choose fewer weeks or times. Maximum 100 slots.')
    picks.value=all.sort((a,b)=>slotKey(a).localeCompare(slotKey(b)))
    repeatNotice.value=unavailable.length ? 'Unavailable — not added: '+unavailable.join(', ') : 'Recurring slots added. Review your selected times below.'
    recurringEnabled.value=false;markDirty()
  } catch(e) { repeatNotice.value=e.message } finally { recurringLoading.value=false }
}

async function save() {
  if(saving.value || !validateStep()) return
  if(!picks.value.length) { fail('times','Select at least one available time.',1); return }
  saving.value=true;saveError.value=''
  try {
    const res=await createDashboardBooking({batch_id:batchId.value,
      listing_id:listingId.value,location_id:venueId.value,customer_id:customerMode.value==='existing' ? customerId.value : null,
      ...(customerMode.value==='invite' ? {walk_in_channel:walkInChannel.value,walk_in_contact:walkInContact.value.trim()} : {}),
      players:players.value,payment_method:paymentMethod.value,offline_fee_accepted:offlineAccepted.value,
      ...(isProviderScoped.value && !inBusinessSupport ? {expected_offline_fee_rate:offlineRate.value} : {}),
      ...(paymentChoice.value==='link'?{payment_link_plan:linkPlan.value}:{}),
      notes:notes.value.trim(),promocode_id:promoApplied.value?.id || null,
      addons:selectedAddons.value.map(a=>({id:a.id,quantity:addonQty.value[a.id] || 1,unit_price:Number(a.price)})),
      slots:picks.value.map(p=>({booking_date:p.booking_date,start_time:p.start_time.slice(0,5),end_time:p.end_time.slice(0,5),total:Math.max(0,slotTotal(p)-slotDiscount(p)),discount:slotDiscount(p)}))
    })
    if(!res.success) throw new Error(firstError(res,'Could not create these bookings.'))
    const created=res.data?.bookings || []
    if(customerMode.value==='existing' && selectedCustomer.value && created.length) {
      const c=selectedCustomer.value,location=locations.value.find(l=>l.id===venueId.value),first=picks.value[0]
      try { notifyBookingConfirmation({ownerId:location?.owner_user_id || null,
        customer:{id:c.id,name:c.full_name,email:c.email,phone:c.phone},
        booking:{listing:selectedListing.value?.name,venue:location?.name,business_name:location?.name,
          date:first.booking_date,start_time:fmt12(first.start_time),end_time:fmt12(first.end_time),
          code:created[0].booking_id,amount:batchTotal.value,balance_due:paymentChoice.value==='paid'?0:batchTotal.value,currency:currency.value}
      }) } catch { /* Booking is saved even if notification delivery fails. */ }
    }
    savedLinks.value=res.data?.payment_links || []
    clearDirty();pushToast('Bookings created.','success');
    if(['arrival','link'].includes(paymentChoice.value) && can(CAP.ACCEPT_PAYMENTS) && !inBusinessSupport && created.length) savedBookings.value=created
    else emit('saved',created.map(b=>b.id))
  } catch(e) { saveError.value=e.message } finally { saving.value=false }
}

// Guarded close — prompt if the user has unsaved edits.
async function requestClose() {
  if (saving.value || recurringLoading.value) return
  if (await confirmDiscardIfDirty()) emit('close')
}

function resetForm() {
  savedBookings.value=[];savedLinks.value=[];linkPlan.value=null
  step.value=0; fieldErrors.value={}; picks.value=[]; batchId.value=crypto.randomUUID(); customerMode.value='skip'; repeatDays.value=[]; repeatWeeks.value=4; repeatNotice.value=''
  walkIn.value=false; walkInChannel.value='phone'; walkInContact.value=''; walkInError.value=''
  offlineAccepted.value=false; scheduleChoice.value=false
  clearDirty()
  venueId.value = ''; listingId.value = ''; customerId.value = ''
  customerSearch.value = ''; customers.value = []; customerTotal.value = 0
  bookingDate.value = localCalendarDate()
  paymentMethod.value = ''; paymentChoice.value = ''; notes.value = ''; selectedSlot.value = null
  players.value = 1; saveError.value = ''; showAddCustomer.value = false
  existingBookings.value = []; listingAddons.value = []; addonQty.value = {}
  showPromo.value = false; promoInput.value = ''; promoApplied.value = null; promoError.value = ''
  recurringEnabled.value = false
  newCustomerName.value = ''; newCustomerPhone.value = ''; newCustomerEmail.value = ''
}

// ── Customer search ───────────────────────────────────────────────────────────
const walkIn = ref(false), walkInChannel = ref('phone'), walkInContact = ref(''), walkInError = ref('')
function chooseWalkIn() { walkIn.value=true; customerId.value=''; showAddCustomer.value=false; showCustomerDropdown.value=false }
const customerSearch       = ref('')
const showCustomerDropdown = ref(false)

// Server-side, scoped typeahead against /admin/customers/dashboard — the
// endpoint the Customers page already uses, so the picker shows exactly the
// people that page shows and nothing from another business. `customers` is
// only ever the current page of results, never a full directory.
const CUSTOMER_PAGE = 12
const customerTotal   = ref(0)
const customerLoading = ref(false)
let customerSeq = 0, customerTimer = null

async function searchCustomers() {
  const seq = ++customerSeq
  customerLoading.value = true
  const res = await fetchCustomersDashboard({
    search: customerSearch.value.trim(), page: 1, records_per_page: CUSTOMER_PAGE,
    sort: 'created_at', sort_dir: 'desc', include_lookups: 0,
  })
  if (seq !== customerSeq) return            // a newer keystroke already answered
  const page = res.success ? (res.data?.customers || {}) : {}
  // The shared walk-in placeholder account is never a pickable person —
  // "Walk-in customer" is its own choice below (codex: walk-in flow).
  customers.value = (page.data || [])
    .filter(c => c.email !== 'walkin@bookboll.local')
    .map(c => ({
      id: String(c.id), full_name: c.full_name || '', email: c.email || '', phone: c.phone || '', status: c.status,
    }))
  customerTotal.value = Number(page.total ?? customers.value.length) || 0
  customerLoading.value = false
}

// Debounced: one request per pause in typing, not per keystroke.
watch(customerSearch, () => {
  clearTimeout(customerTimer)
  customerTimer = setTimeout(searchCustomers, 250)
})
function openCustomerDropdown() {
  showCustomerDropdown.value = true
  if (!customers.value.length && !customerLoading.value) searchCustomers()
}

// The selection is held on its own: the search page it came from is gone the
// moment the user types again, and a customer created from this drawer was
// never in any page at all.
const selectedCustomerObj = ref(null)
const selectedCustomer = computed(() => customerId.value ? selectedCustomerObj.value : null)
watch(customerId, v => { if (!v) selectedCustomerObj.value = null })

function selectCustomer(c) {
  walkIn.value = false
  selectedCustomerObj.value = c
  customerId.value = c.id
  customerSearch.value = ''
  showCustomerDropdown.value = false
}

const currency = computed(() => {
  const venue=locations.value.find(l => l.id === venueId.value)
  return venue?.currency || venue?.currency_override || countries.value.find(c=>String(c.id)===String(venue?.country_id))?.currency_code || ''
})
function fmt(n) { return Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }
</script>


<template>
  <Teleport to="body">
    <div v-if="open && !savedBookings.length" class="nbm-backdrop" @click.self="requestClose">
      <div ref="panel" class="nbm-panel" v-dialog="requestClose" @input="markDirty" @change="markDirty">
        <header class="nbm-header"><div><div class="nbm-title">New booking</div><div class="nbm-subtitle">{{ steps[step] }} · Step {{step+1}} of 4</div></div><button class="nbm-close" aria-label="Close booking form" :disabled="saving" @click="requestClose"><X :size="18" /></button></header>
        <nav class="nbm-steps" aria-label="Booking steps"><button v-for="(label,i) in steps" :key="label" :aria-current="i===step?'step':undefined" :disabled="i>step || saving" @click="step=i; saveError=''; fieldErrors={}"><b>{{i+1}}</b><span>{{label}}</span></button></nav>
        <div v-if="saveError" class="nbm-error nbm-error-top" role="alert"><AlertCircle :size="16"/><span>{{saveError}}</span></div>
        <div class="nbm-body">
          <section v-if="step===0">
            <h2 class="nbm-step-title">Where are you booking?</h2>
            <div v-if="masterError" class="nbm-error" role="alert">{{masterError}}<button @click="loadMaster">Try again</button></div>
            <div class="nbm-field" data-field="venue" :class="{invalid:fieldErrors.venue}"><label class="nbm-label" for="nbm-venue">Venue</label><PickerSelect class="nbm-place-picker" input-id="nbm-venue" v-model="venueId" aria-label="Venue" :options="venueOptions.map(v=>({value:v.id,label:v.name}))" :placeholder="loadingMaster?'Loading venues…':'Choose a venue'" :disabled="loadingMaster" searchable><template #icon><span class="nbm-picker-icon"><MapPin :size="20"/></span></template></PickerSelect><small v-if="fieldErrors.venue" class="nbm-field-error">{{fieldErrors.venue}}</small></div>
            <div class="nbm-field" data-field="listing" :class="{invalid:fieldErrors.listing}"><label class="nbm-label" for="nbm-listing">Listing</label><PickerSelect class="nbm-place-picker" input-id="nbm-listing" v-model="listingId" aria-label="Listing" :options="venueListings.map(l=>({value:l.id,label:l.name,sub:l.slot_duration?l.slot_duration+' minute slots':''}))" :placeholder="venueId?'Choose a listing':'Choose a venue first'" :disabled="!venueId" searchable><template #icon><span class="nbm-picker-icon"><Calendar :size="20"/></span></template></PickerSelect><small v-if="fieldErrors.listing" class="nbm-field-error">{{fieldErrors.listing}}</small></div>
            <div v-if="selectedListing" class="nbm-info-card"><MapPin :size="20"/><div><strong>{{selectedListing.name}}</strong><p>Choose one or more times in the next step.</p></div></div>
          </section>
          <section v-if="step===1" data-field="times" :class="{invalid:fieldErrors.times}">
            <template v-if="!recurringEnabled">
              <h2 class="nbm-step-title">Choose dates &amp; times</h2>
              <label class="nbm-label" for="nbm-date">Date</label><input id="nbm-date" type="date" v-model.lazy="bookingDate" :min="todayIso" class="nbm-input" :disabled="recurringLoading"/>
              <p class="nbm-subtitle">Your selections stay saved when you change the date.</p>
              <div v-if="slotsLoading" class="nbm-slots-placeholder"><Loader :size="16" class="nbm-spin"/>Loading times…</div>
              <div v-else-if="slotError" class="nbm-error" role="alert">{{slotError}}<button @click="loadSlots">Retry</button></div>
              <div v-else-if="!slots.length || daySched?.closed" class="nbm-slots-placeholder">No available times for this date. Choose another date.</div>
              <div v-else class="nbm-slots-grid"><button v-for="slot in slots" :key="slot.start_time" class="nbm-slot" :class="{'nbm-slot-selected':picked(slot),'nbm-slot-taken':isBooked(slot)}" :aria-pressed="picked(slot)" :disabled="isBooked(slot)" @click="toggleSlot(slot)"><span class="nbm-slot-heading"><span class="nbm-slot-time"><Clock :size="14"/>{{fmtTime(slot.start_time)}}</span><span class="nbm-slot-check" aria-hidden="true"><Check v-if="picked(slot)" :size="13"/></span></span><span class="nbm-slot-end">to {{fmtTime(slot.end_time)}}</span><span class="nbm-slot-price">{{isBooked(slot)?'Unavailable':currency+' '+fmt(resolveSlotPrice(slot.start_time))}}</span></button></div>
              <button v-if="singleSelectedDate && datePicks.length" class="nbm-repeat-launch" @click="recurringEnabled=true;repeatDays=[new Date(bookingDate+'T12:00:00').getDay()];repeatNotice=''"><RefreshCw :size="16"/><span>Repeat selected times weekly</span><ChevronRight :size="16"/></button>
            </template>
            <template v-else>
              <button class="nbm-add-link" @click="recurringEnabled=false" :disabled="recurringLoading"><ChevronLeft :size="15"/>Back to dates</button><h2 class="nbm-step-title">Repeat every week</h2>
              <p class="nbm-subtitle">Starting {{bookingDate}} · {{datePicks.map(p=>fmtTime(p.start_time)+'–'+fmtTime(p.end_time)).join(', ')}}</p>
              <div class="nbm-weekdays" role="group" aria-label="Repeat on weekdays"><button v-for="(day,i) in DAYS" :key="day" :aria-pressed="repeatDays.includes(i)" :disabled="recurringLoading" @click="repeatDays=repeatDays.includes(i)?repeatDays.filter(d=>d!==i):[...repeatDays,i]">{{day}}</button></div>
              <label class="nbm-label" for="repeat-weeks">Number of weeks</label><input id="repeat-weeks" v-model.number="repeatWeeks" class="nbm-input" type="number" min="1" max="12" :disabled="recurringLoading"/>
              <button class="nbm-btn-save nbm-repeat-add" :disabled="recurringLoading" @click="addRecurring">{{recurringLoading?'Checking availability…':'Add recurring slots'}}</button>
            </template>
            <p v-if="repeatNotice" class="nbm-hint" role="status">{{repeatNotice}}</p>
            <small v-if="fieldErrors.times" class="nbm-field-error">{{fieldErrors.times}}</small>
            <div v-if="picks.length" class="nbm-picks"><h3>{{picks.length}} selected time{{picks.length===1?'':'s'}}</h3><div v-for="p in picks" :key="slotKey(p)"><span><strong>{{p.booking_date}}</strong><small>{{fmtTime(p.start_time)}} – {{fmtTime(p.end_time)}}</small></span><b>{{currency}} {{fmt(p.price)}}</b><button :aria-label="'Remove '+p.booking_date+' '+p.start_time" :disabled="recurringLoading" @click="picks=picks.filter(s=>slotKey(s)!==slotKey(p))"><X :size="16"/></button></div></div>
          </section>
          <section v-if="step===2" data-field="customer" :class="{invalid:fieldErrors.customer}">
            <h2 class="nbm-step-title">Who is it for? <small>Optional</small></h2>
            <div class="nbm-customer-modes"><button v-for="m in [{id:'skip',title:'Skip for now',hint:'Save as a walk-in booking'},{id:'existing',title:'Choose a customer',hint:'Find or add a customer'},{id:'invite',title:'Send a claim link',hint:'By WhatsApp or email'}]" :key="m.id" :aria-pressed="customerMode===m.id" @click="chooseCustomerMode(m.id)"><Check v-if="customerMode===m.id" :size="18"/><User v-else :size="18"/><span><strong>{{m.title}}</strong><small>{{m.hint}}</small></span></button></div>
            <div v-if="customerMode!=='skip'" class="nbm-field">
              <button v-if="customerMode==='existing'" class="nbm-add-link nbm-new-customer" @click="showAddCustomer=!showAddCustomer"><Plus :size="14"/>{{showAddCustomer?'Back to search':'Add new customer'}}</button>
                          <div v-if="showAddCustomer" class="nbm-add-customer">
              <input v-model="newCustomerName" placeholder="Full name *" class="nbm-input" />
              <div class="nbm-grid-2">
                <BusinessPhoneInput v-model="newCustomerPhone" input-id="new-customer-phone" :default-iso="defaultPhoneIso" />
                <input v-model="newCustomerEmail" placeholder="Email" class="nbm-input" type="email" />
              </div>
              <button class="nbm-btn-save-customer" :disabled="!newCustomerName.trim() || savingCustomer" @click="createCustomer">
                <Check :size="13" />{{ savingCustomer ? 'Saving...' : 'Save Customer' }}
              </button>
            </div>

            <div v-else-if="walkIn" class="nbm-walkin">
              <div class="nbm-walkin-head"><User :size="18"/><strong>Walk-in customer</strong><button type="button" class="nbm-add-link" @click="chooseCustomerMode('existing'); showCustomerDropdown=true">Change</button></div>
              <div class="nbm-contact-method" role="group" aria-label="Send claim link by"><button v-for="method in ['phone','email']" :key="method" type="button" :aria-pressed="walkInChannel===method" @click="walkInChannel=method; walkInContact=''; walkInError=''">{{ method==='phone' ? 'WhatsApp' : 'Email' }}</button></div>
              <label class="nbm-label" for="walk-in-contact">{{walkInChannel==='phone' ? 'Customer phone number' : 'Customer email'}}</label>
              <BusinessPhoneInput v-if="walkInChannel==='phone'" v-model="walkInContact" input-id="walk-in-contact" :default-iso="defaultPhoneIso" :invalid="!!walkInError" /><input v-else id="walk-in-contact" v-model="walkInContact" class="nbm-input" type="email" placeholder="customer@example.com" :aria-invalid="!!walkInError" />
              <p v-if="walkInError" class="nbm-walkin-error" role="alert">{{walkInError}}</p>
              <p id="walk-in-help">We’ll send a private claim link. Until claimed, this stays under Walk-in customer.</p>
            </div>
            <div v-else class="nbm-customer-picker">

              <div v-if="selectedCustomer" class="nbm-customer-selected" @click="customerId = ''; showCustomerDropdown = true">
                <div class="nbm-customer-avatar">{{ selectedCustomer.full_name.split(' ').map(n=>n[0]).slice(0,2).join('') }}</div>
                <div class="nbm-customer-info">
                  <div class="nbm-customer-name">{{ selectedCustomer.full_name }}</div>
                  <div class="nbm-customer-sub">{{ selectedCustomer.phone || selectedCustomer.email || '' }}</div>
                </div>
                <button class="nbm-customer-clear" aria-label="Remove selected customer" @click.stop="customerId = ''"><X :size="13" /></button>
              </div>
              <div v-else>
                <input
                  v-model="customerSearch"
                  placeholder="Search by name, phone or email..." aria-label="Search customers"
                  class="nbm-input"
                  @focus="openCustomerDropdown"
                  @blur="setTimeout(() => showCustomerDropdown = false, 180)"
                />
                <div v-if="showCustomerDropdown && (customers.length || customerLoading || customerSearch.trim())" class="nbm-customer-dropdown">
                  <div v-if="customerLoading && !customers.length" class="nbm-customer-hint">Searching…</div>
                  <div
                    v-for="c in customers"
                    :key="c.id"
                    class="nbm-customer-option"
                    @mousedown.prevent="selectCustomer(c)"
                  >
                    <div class="nbm-customer-avatar sm">{{ (c.full_name || '?').split(' ').map(n=>n[0]).slice(0,2).join('') }}</div>
                    <div>
                      <div class="nbm-customer-name">{{ c.full_name || c.email || c.phone }}</div>
                      <div class="nbm-customer-sub">{{ c.phone || c.email || '' }}</div>
                    </div>
                  </div>
                  <div v-if="!customerLoading && !customers.length" class="nbm-customer-hint">No customers match — use <strong>Add New</strong> to register them.</div>
                  <div v-else-if="customerTotal > customers.length" class="nbm-customer-hint">Showing {{ customers.length }} of {{ customerTotal }} — keep typing to narrow it down.</div>
                </div>
              </div>
            </div>

            </div>
            <small v-if="fieldErrors.customer" class="nbm-field-error">{{fieldErrors.customer}}</small>
          </section>
          <section v-if="step===3">
            <h2 class="nbm-step-title">Payment &amp; confirmation</h2>
            <div class="nbm-info-card"><Calendar :size="20"/><div><strong>{{selectedListing?.name}}</strong><p>{{picks.length}} slot{{picks.length===1?'':'s'}} · {{customerMode==='existing'?selectedCustomer?.full_name:'Walk-in customer'}}</p></div></div>
            <div v-if="isPerPerson" class="nbm-field"><label class="nbm-label" for="nbm-players">Players per booking</label><input id="nbm-players" class="nbm-input" type="number" v-model.number="players" min="1" :max="maxPlayers"/></div>
            <div class="nbm-field" data-field="payment" :class="{invalid:fieldErrors.payment}"><label class="nbm-label">Payment status</label><div class="nbm-payment-choice"><button :aria-pressed="paymentChoice==='arrival'" :class="{active:paymentChoice==='arrival'}" @click="paymentChoice='arrival';paymentMethod='cash'"><Clock :size="18"/>Pay on arrival</button><button v-if="!inBusinessSupport && can(CAP.ACCEPT_PAYMENTS)" :aria-pressed="paymentChoice==='paid'" :class="{active:paymentChoice==='paid'}" @click="paymentChoice='paid';paymentMethod=''"><Check :size="18"/>Already paid</button><button v-if="!inBusinessSupport && can(CAP.ACCEPT_PAYMENTS)" :aria-pressed="paymentChoice==='link'" :class="{active:paymentChoice==='link'}" @click="paymentChoice='link';paymentMethod='cash'"><Link2 :size="18"/>Create payment link</button></div>
              <div v-if="paymentChoice==='paid'" class="nbm-payment-methods" role="group" aria-label="How was it paid?"><button v-for="m in paymentOptions" :key="m.value" :aria-pressed="paymentMethod===m.value" @click="paymentMethod=m.value"><component :is="m.icon" :size="19"/>{{m.label}}</button></div>
              <BookingLinkSetup ref="linkSetup" v-if="paymentChoice==='link'" :rows="linkRows" :currency="currency" :rate="Number(selectedListing?.collection_fee_rate??5)" @change="linkPlan=$event"/>
              <div v-if="paymentMethod && paymentChoice!=='link'" class="nbm-info-card" :class="{'nbm-payment-pending':paymentChoice==='arrival'}" role="status"><Clock v-if="paymentChoice==='arrival'" :size="20"/><Check v-else :size="18"/><div><strong>{{paymentChoice==='arrival'?'Payment pending':'Payment already received'}}</strong><p>{{paymentChoice==='arrival'?'No payment received. Collect when the customer arrives.':'Records money already received. No online charge is made.'}}</p></div></div>
              <small v-if="fieldErrors.payment" class="nbm-field-error">{{fieldErrors.payment}}</small>
            </div>
                      <!-- ── Add-ons ── -->
          <template v-if="selectedListing && (listingAddons.length > 0 || addonsLoading)">
            <div class="nbm-section-label">Add-ons</div>
            <div v-if="addonsLoading" class="nbm-slots-placeholder">
              <Loader :size="16" class="nbm-spin" />Loading add-ons...
            </div>
            <div v-else class="nbm-addons-list">
              <div
                v-for="addon in listingAddons"
                :key="addon.id"
                class="nbm-addon-row"
                :class="{ 'nbm-addon-oos': addon.stock === 0 }"
              >
                <div class="nbm-addon-info">
                  <div class="nbm-addon-name">
                    <Package :size="13" class="nbm-addon-icon" />
                    {{ addon.name }}
                    <span v-if="addon.stock === 0" class="nbm-badge-oos">Out of stock</span>
                    <span v-else-if="addon.stock != null && addon.stock <= 5" class="nbm-badge-low">{{ addon.stock }} left</span>
                  </div>
                  <div v-if="addon.description" class="nbm-addon-desc">{{ addon.description }}</div>
                  <div class="nbm-addon-price">{{ currency }} {{ fmt(addon.price) }} each</div>
                </div>
                <div class="nbm-stepper" :class="{ 'nbm-stepper-disabled': addon.stock === 0 }">
                  <button class="nbm-step-btn" :disabled="!addonQty[addon.id] || addon.stock === 0"
                    @click="setAddonQty(addon.id, -1)"><Minus :size="13" /></button>
                  <span class="nbm-step-val">{{ addonQty[addon.id] || 0 }}</span>
                  <button class="nbm-step-btn"
                    :disabled="addon.stock === 0 || (addonQty[addon.id] || 0) >= addonMax(addon)"
                    @click="setAddonQty(addon.id, 1)"><Plus :size="13" /></button>
                </div>
              </div>
            </div>
          </template>


                      <section v-if="selectedListing && isProviderScoped && !inBusinessSupport" class="nbm-field" data-field="fee" :class="{invalid:fieldErrors.fee}"><label v-if="offlineRate>0" class="nbm-hint" style="display:flex;gap:10px;align-items:flex-start"><input v-model="offlineAccepted" type="checkbox" style="width:18px;flex:none"/><span>I understand {{offlineRate}}% of each booking’s total will be charged to my online wallet. The fee is not recalculated or refunded after a price change or cancellation. A negative balance will be recovered from future earnings.</span></label><p v-else class="nbm-hint">Your business is exempt from the offline booking fee for this listing.</p><p class="nbm-hint">Only blocking hours? Change availability without creating a booking or booking fee. <button type="button" class="btn" @click="scheduleChoice=!scheduleChoice">Update schedule</button></p><div v-if="scheduleChoice" class="nbm-field" role="dialog" aria-label="Choose schedule"><strong>Which schedule?</strong><button type="button" class="btn" :disabled="!venueId" @click="schedule('venue')">This venue’s schedule</button><button type="button" class="btn" :disabled="!listingId" @click="schedule('listing')">This listing’s schedule</button><button type="button" class="btn" @click="schedule('special')">Schedule exceptions</button></div></section>

                      <!-- Promo code -->
          <div class="nbm-field">
            <div class="nbm-toggle-row nbm-toggle-row-sm" @click="showPromo = !showPromo">
              <div class="nbm-toggle-label">
                <Tag :size="14" />
                Have a promo code?
              </div>
              <component :is="showPromo ? ToggleRight : ToggleLeft" :size="24"
                :class="['nbm-toggle-icon', showPromo ? 'nbm-toggle-on' : '']" />
            </div>

            <div v-if="showPromo" class="nbm-promo-wrap">
              <div v-if="promoApplied" class="nbm-promo-applied">
                <div class="nbm-promo-applied-info">
                  <Tag :size="13" />
                  <div>
                    <div class="nbm-promo-code">{{ promoApplied.code }}</div>
                    <div class="nbm-promo-savings">
                      {{ promoApplied.discount_type === 'percentage' ? promoApplied.discount_value + '% off' : currency + ' ' + fmt(promoApplied.discount_value) + ' off' }}
                      · saving {{ currency }} {{ fmt(discountAmount) }}
                    </div>
                  </div>
                </div>
                <button class="nbm-promo-remove" @click="removePromo" aria-label="Close"><X :size="13" /></button>
              </div>
              <div v-else class="nbm-promo-input-row">
                <input v-model="promoInput" placeholder="Enter promo code" class="nbm-input nbm-promo-input"
                  @keydown.enter="applyPromo" />
                <button class="nbm-btn-apply-promo" :disabled="!promoInput.trim() || promoLoading" @click="applyPromo">
                  <Loader v-if="promoLoading" :size="13" class="nbm-spin" />
                  <span v-else>Apply</span>
                </button>
              </div>
              <div v-if="promoError" class="nbm-promo-error">{{ promoError }}</div>
            </div>
          </div>

          <!-- Notes -->
          <div class="nbm-field">
            <label class="nbm-label">Notes (Optional)</label>
            <textarea v-model="notes" placeholder="Add any notes for this booking..." class="nbm-textarea" rows="3"></textarea>
          </div>


            <details class="nbm-price-summary nbm-total-breakdown"><summary><span><strong>Total · {{picks.length}} booking{{picks.length===1?'':'s'}}</strong><small>View breakdown</small></span><b>{{currency}} {{fmt(batchTotal)}}</b><ChevronDown :size="18"/></summary><div class="nbm-total-items" tabindex="0" role="region" aria-label="Booking price breakdown"><article v-for="p in picks" :key="slotKey(p)"><div><strong>{{p.booking_date}}</strong><b>{{currency}} {{fmt(Math.max(0,slotTotal(p)-slotDiscount(p)))}}</b></div><p>{{fmtTime(p.start_time)}} – {{fmtTime(p.end_time)}}</p><dl><div><dt>Slot{{isPerPerson?' × '+players:''}}</dt><dd>{{currency}} {{fmt(Number(p.price)*(isPerPerson?players:1))}}</dd></div><div v-if="addonTotal>0"><dt>Add-ons</dt><dd>{{currency}} {{fmt(addonTotal)}}</dd></div><div v-if="slotDiscount(p)>0"><dt>Discount</dt><dd>−{{currency}} {{fmt(slotDiscount(p))}}</dd></div></dl></article></div></details>
          </section>
        </div>
        <footer class="nbm-footer"><button class="nbm-btn-cancel" :disabled="saving || recurringLoading" @click="step>0 ? (step--,saveError='',fieldErrors={}) : requestClose()">{{step>0?'Back':'Cancel'}}</button><button v-if="step<3" class="nbm-btn-save" :disabled="loadingMaster || recurringLoading || (step===1 && slotsLoading)" @click="nextStep">{{step===2 && customerMode==='skip'?'Skip & continue':'Continue'}}<ChevronRight :size="16"/></button><button v-else class="nbm-btn-save" :disabled="saving" @click="save"><Loader v-if="saving" :size="16" class="nbm-spin"/>{{saving?'Creating…':(paymentChoice==='link'?'Create bookings & links':'Create '+picks.length+' booking'+(picks.length===1?'':'s'))}}</button></footer>
      </div>
    </div>
  </Teleport>
  <BookingPaymentSuggestion v-if="open && savedBookings.length" :booking-ids="savedBookings.map(b=>b.id)" :initial-links="savedLinks" @done="finishSaved"/>
</template>
<style>
.nbm-payment-choice{flex-wrap:wrap}.nbm-payment-choice button:last-child:nth-child(3){flex-basis:100%}
.nbm-payment-choice{display:flex;gap:10px;margin:8px 0 14px}.nbm-payment-choice button{flex:1;border:1px solid #d6e1e9;border-radius:10px;padding:13px;background:#f7f9fc;color:#294052;font-weight:600;cursor:pointer}.nbm-payment-choice button.active{color:#1455d9;border-color:#2463eb;background:#edf4ff}

.nbm-walkin{padding:16px;border:1px solid var(--border);border-radius:12px;background:var(--surface)}.nbm-walkin-head{display:flex;gap:8px;align-items:center;margin-bottom:14px}.nbm-walkin-head .nbm-add-link{margin-inline-start:auto}.nbm-contact-method{display:flex;gap:4px;background:var(--bg);padding:4px;border-radius:8px;margin-bottom:14px}.nbm-contact-method button{flex:1;border:0;padding:8px;border-radius:6px;background:transparent;color:var(--text);font:inherit;cursor:pointer}.nbm-contact-method button[aria-pressed=true]{background:var(--primary);color:white}.nbm-walkin p{font-size:12px;color:var(--text-muted);line-height:1.5;margin:10px 0 0}.nbm-walkin .nbm-walkin-error{color:#dc2626}.nbm-panel .nbm-walkin input[aria-invalid=true]{border-color:#dc2626}.nbm-walkin-choice{display:flex;width:100%;align-items:center;gap:8px;border:1px solid var(--border);border-radius:8px;padding:12px;margin-bottom:8px;background:var(--surface);font:inherit;color:var(--text);cursor:pointer}.nbm-walkin-choice span{margin-inline-start:auto;color:var(--text-muted);font-size:12px}

/* ── Backdrop & Panel ─────────────────────────────────────────────────────── */
.nbm-backdrop {
  position: fixed; inset: 0; background: rgba(15,23,42,.45);
  z-index: 1000; display: flex; justify-content: flex-end;
  backdrop-filter: blur(2px);
}
.nbm-panel {
  width: 100%; max-width: 520px; height: 100%; background: var(--surface, #ffffff);
  display: flex; flex-direction: column;
  box-shadow: -8px 0 40px rgba(0,0,0,.18);
  animation: nbmSlide .22s cubic-bezier(.22,1,.36,1);
}
@keyframes nbmSlide { from { transform: translateX(40px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }

.nbm-header {
  display: flex; align-items: flex-start; justify-content: space-between;
  padding: 20px 20px 16px; border-bottom: 1px solid var(--border, #e2e8f0); flex-shrink: 0;
}
.nbm-title { font-size: 17px; font-weight: 700; color: var(--text, #0f172a); }
.nbm-subtitle { font-size: 12px; color: var(--text-light, #94a3b8); margin-top: 2px; }
.nbm-close {
  width: 32px; height: 32px; border-radius: 8px; border: none; background: var(--bg, #f1f5f9);
  display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-muted, #64748b);
}
.nbm-close:hover { background: var(--border, #e2e8f0); color: var(--text, #0f172a); }

.nbm-body { flex: 1; overflow-y: auto; padding: 20px; display: flex; flex-direction: column; gap: 20px; }

.nbm-section-label {
  font-size: 11px; font-weight: 700; color: var(--text-light, #94a3b8);
  text-transform: uppercase; letter-spacing: .07em;
  padding-bottom: 4px; border-bottom: 1px solid var(--border, #f1f5f9);
}

.nbm-field { display: flex; flex-direction: column; gap: 7px; }
.nbm-label { font-size: 13px; font-weight: 600; color: var(--text-secondary, #374151); display: flex; align-items: center; gap: 6px; }
.nbm-label-hint { font-size: 11px; font-weight: 400; color: var(--text-light, #94a3b8); }
.nbm-label-row { display: flex; align-items: center; justify-content: space-between; }
.nbm-req { color: var(--danger-ink, #ef4444); }
.nbm-add-link {
  display: flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 500;
  color: var(--info-ink, #3b82f6); background: none; border: none; cursor: pointer; padding: 0;
}
.nbm-add-link:hover { text-decoration: underline; }

.nbm-input {
  width: 100%; padding: 9px 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 9px;
  font-size: 13.5px; color: var(--text, #0f172a); background: var(--surface, #ffffff); box-sizing: border-box;
  transition: border-color .15s, box-shadow .15s;
}
.nbm-input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
.nbm-input-wrap { position: relative; }
.nbm-input-with-icon { padding-left: 36px; }
.nbm-field-icon { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: var(--text-light, #94a3b8); pointer-events: none; }
.nbm-textarea {
  width: 100%; padding: 9px 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 9px;
  font-size: 13.5px; color: var(--text, #0f172a); background: var(--surface, #ffffff); box-sizing: border-box;
  resize: vertical; font-family: inherit; min-height: 72px;
  transition: border-color .15s, box-shadow .15s;
}
.nbm-textarea:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
.nbm-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }

.nbm-select-wrap { position: relative; }
.nbm-select {
  width: 100%; padding: 9px 36px 9px 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 9px;
  font-size: 13.5px; color: var(--text, #0f172a); background: var(--surface, #ffffff); appearance: none; cursor: pointer;
  transition: border-color .15s, box-shadow .15s; box-sizing: border-box;
}
.nbm-select-with-icon { padding-left: 36px; }
.nbm-select:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,.1); }
.nbm-select:disabled { opacity: .5; cursor: not-allowed; }
.nbm-select-arrow { position: absolute; right: 11px; top: 50%; transform: translateY(-50%); color: var(--text-light, #94a3b8); pointer-events: none; }

/* Stepper */
.nbm-stepper { display: flex; align-items: center; gap: 4px; }
.nbm-stepper-disabled { opacity: .4; pointer-events: none; }
.nbm-step-btn {
  width: 30px; height: 30px; border-radius: 8px; border: 1px solid var(--border, #e2e8f0);
  background: var(--surface-hover, #f8fafc); display: flex; align-items: center; justify-content: center;
  cursor: pointer; color: var(--text-secondary, #374151); transition: all .15s;
}
.nbm-step-btn:hover:not(:disabled) { background: var(--border, #e2e8f0); border-color: var(--border-strong, #cbd5e1); }
.nbm-step-btn:disabled { opacity: .4; cursor: not-allowed; }
.nbm-step-val { min-width: 28px; text-align: center; font-size: 14px; font-weight: 700; color: var(--text, #0f172a); }
.nbm-step-hint { font-size: 11px; color: var(--text-light, #94a3b8); margin-left: 4px; }

/* Add customer */
.nbm-add-customer {
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
  padding: 14px; display: flex; flex-direction: column; gap: 8px;
}
.nbm-btn-save-customer {
  display: flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px;
  background: #0f172a; color: #fff; font-size: 13px; font-weight: 600; border: none;
  cursor: pointer; align-self: flex-start;
}
.nbm-btn-save-customer:disabled { opacity: .6; cursor: not-allowed; }

/* Customer picker */
.nbm-customer-selected {
  display: flex; align-items: center; gap: 10px; padding: 10px 12px;
  border: 1px solid var(--border, #e2e8f0); border-radius: 9px; background: var(--surface-hover, #f8fafc); cursor: pointer;
}
.nbm-customer-avatar {
  width: 34px; height: 34px; border-radius: 50%; background: #0f172a; color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 12px; font-weight: 700; flex-shrink: 0;
}
.nbm-customer-avatar.sm { width: 30px; height: 30px; font-size: 11px; }
.nbm-customer-info { flex: 1; }
.nbm-customer-name { font-size: 13.5px; font-weight: 600; color: var(--text, #0f172a); }
.nbm-customer-sub { font-size: 12px; color: var(--text-muted, #64748b); }
.nbm-customer-clear {
  background: none; border: none; cursor: pointer; color: var(--text-light, #94a3b8); padding: 4px;
  display: flex; align-items: center;
}
.nbm-customer-clear:hover { color: var(--danger-ink, #ef4444); }
.nbm-customer-hint { padding: 10px 12px; font-size: 12px; color: var(--text-muted, #64748b); }
.nbm-customer-dropdown {
  position: absolute; z-index: 100; background: var(--surface, #ffffff); border: 1px solid var(--border, #e2e8f0);
  border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.1);
  max-height: 240px; overflow-y: auto; margin-top: 4px; width: 100%;
}
.nbm-customer-picker { position: relative; }
.nbm-customer-option {
  display: flex; align-items: center; gap: 10px; padding: 10px 14px; cursor: pointer; transition: background .1s;
}
.nbm-customer-option:hover { background: var(--surface-hover, #f8fafc); }

/* Slots */
.nbm-slots-placeholder {
  display: flex; align-items: center; gap: 8px; padding: 14px 16px;
  background: var(--surface-hover, #f8fafc); border: 1px dashed var(--border, #e2e8f0); border-radius: 10px; font-size: 13px; color: var(--text-light, #94a3b8);
}
.nbm-closed-note {
  display: flex; align-items: flex-start; gap: 8px; padding: 12px 14px;
  background: var(--danger-bg, #fef2f2); border: 1px solid var(--danger-border, #fecaca); border-radius: 10px; font-size: 13px; color: var(--danger-ink, #b91c1c); font-weight: 600;
}
.nbm-special-note {
  display: flex; align-items: center; gap: 6px; padding: 7px 11px; margin-bottom: 8px;
  background: var(--info-bg, #eef2ff); border: 1px solid var(--purple-border, #c7d2fe); border-radius: 8px; font-size: 12px; color: var(--purple-ink, #4338ca); font-weight: 600;
}
.nbm-slots-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
.nbm-slot {
  display: flex; flex-direction: column; align-items: center; padding: 9px 6px;
  border: 1.5px solid var(--border, #e2e8f0); border-radius: 9px; background: var(--surface, #ffffff); cursor: pointer; transition: all .15s;
}
.nbm-slot:hover:not(:disabled) { border-color: #3b82f6; background: var(--info-bg, #eff6ff); }
.nbm-slot-selected { border-color: #2463eb; background: #2463eb; }
.nbm-slot-taken { background: var(--surface-hover, #f8fafc); border-color: var(--border, #f1f5f9); cursor: not-allowed; opacity: .45; }
.nbm-slot-time  { font-size: 12.5px; font-weight: 700; color: inherit; }
.nbm-slot-end   { font-size: 11px; color: var(--text-light, #94a3b8); margin-top: 1px; }
.nbm-slot-price { font-size: 11px; font-weight: 600; color: var(--positive-ink, #16a34a); margin-top: 3px; }
.nbm-slot-summary {
  display: flex; align-items: center; gap: 6px; padding: 8px 12px;
  background: var(--info-bg, #eff6ff); border-radius: 8px; font-size: 13px; color: var(--info-ink, #1e40af); margin-top: 4px;
}
.nbm-spin { animation: nbmSpinAnim 1s linear infinite; }
@keyframes nbmSpinAnim { to { transform: rotate(360deg); } }

/* Toggle row */
.nbm-toggle-row {
  display: flex; align-items: center; justify-content: space-between; padding: 10px 14px;
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
  cursor: pointer; user-select: none; transition: background .15s;
}
.nbm-toggle-row:hover { background: var(--bg, #f1f5f9); }
.nbm-toggle-row-sm { padding: 8px 12px; }
.nbm-toggle-label { display: flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; color: var(--text-secondary, #374151); }
.nbm-toggle-icon { color: var(--text-light, #cbd5e1); transition: color .2s; }
.nbm-toggle-on   { color: var(--info-ink, #3b82f6); }

/* Calendar */
.nbm-calendar-wrap {
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 14px; margin-top: 4px;
}
.nbm-cal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
.nbm-cal-month { font-size: 13.5px; font-weight: 700; color: var(--text, #0f172a); }
.nbm-cal-nav {
  width: 28px; height: 28px; border-radius: 7px; border: 1px solid var(--border, #e2e8f0); background: var(--surface, #ffffff);
  display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-muted, #64748b); transition: all .15s;
}
.nbm-cal-nav:hover { background: var(--border, #e2e8f0); }
.nbm-cal-days-header { display: grid; grid-template-columns: repeat(7, 1fr); margin-bottom: 4px; }
.nbm-cal-day-name { text-align: center; font-size: 11px; font-weight: 600; color: var(--text-light, #94a3b8); padding: 2px 0; }
.nbm-cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
.nbm-cal-cell { aspect-ratio: 1; }
.nbm-cal-empty { width: 100%; height: 100%; }
.nbm-cal-btn {
  width: 100%; height: 100%; border-radius: 7px; border: none; background: transparent; cursor: pointer;
  font-size: 12px; font-weight: 500; color: var(--text-secondary, #374151);
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  position: relative; transition: all .15s;
}
.nbm-cal-btn:hover:not(:disabled) { background: var(--border, #e2e8f0); }
.nbm-cal-today       { font-weight: 700; color: var(--info-ink, #3b82f6); }
.nbm-cal-primary     { background: #0f172a !important; color: #fff !important; font-weight: 700; cursor: default; }
.nbm-cal-selected    { background: #3b82f6 !important; color: #fff !important; font-weight: 700; }
.nbm-cal-available   { background: var(--positive-bg, #dcfce7); color: var(--positive-ink, #16a34a); font-weight: 600; }
.nbm-cal-available:hover { background: #bbf7d0 !important; }
.nbm-cal-unavailable { background: var(--danger-bg, #fff1f2) !important; color: #fca5a5 !important; cursor: not-allowed !important; }
.nbm-cal-past        { opacity: .35; cursor: not-allowed !important; }
.nbm-cal-x           { position: absolute; font-size: 9px; bottom: 2px; color: #f87171; line-height: 1; }
.nbm-cal-legend {
  display: flex; align-items: center; gap: 10px; margin-top: 10px;
  font-size: 11px; color: var(--text-muted, #64748b); flex-wrap: wrap;
}
.nbm-leg           { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
.nbm-leg-primary   { background: #0f172a; }
.nbm-leg-selected  { background: #3b82f6; }
.nbm-leg-unavail   { background: var(--danger-bg, #fff1f2); border: 1px solid var(--danger-border, #fca5a5); }
.nbm-recurring-summary {
  display: flex; align-items: center; gap: 6px; margin-top: 10px; padding: 8px 12px;
  background: var(--info-bg, #eff6ff); border-radius: 8px; font-size: 12px; color: var(--info-ink, #1e40af);
}

/* Add-ons */
.nbm-addons-list { display: flex; flex-direction: column; gap: 8px; }
.nbm-addon-row {
  display: flex; align-items: center; justify-content: space-between; padding: 10px 12px;
  border: 1px solid var(--border, #e2e8f0); border-radius: 10px; background: var(--surface, #ffffff); gap: 10px;
}
.nbm-addon-oos { opacity: .5; background: var(--surface-hover, #f8fafc); }
.nbm-addon-info { flex: 1; min-width: 0; }
.nbm-addon-name { display: flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--text, #0f172a); }
.nbm-addon-icon { color: var(--text-light, #94a3b8); flex-shrink: 0; }
.nbm-addon-desc { font-size: 11.5px; color: var(--text-muted, #64748b); margin-top: 2px; }
.nbm-addon-price { font-size: 12px; font-weight: 500; color: var(--positive-ink, #16a34a); margin-top: 3px; }
.nbm-badge-oos {
  font-size: 10px; font-weight: 600; color: var(--danger-ink, #ef4444); background: var(--danger-bg, #fef2f2);
  border-radius: 4px; padding: 1px 6px; border: 1px solid var(--danger-border, #fecaca);
}
.nbm-badge-low {
  font-size: 10px; font-weight: 600; color: var(--warning-ink, #d97706); background: var(--warning-bg, #fffbeb);
  border-radius: 4px; padding: 1px 6px; border: 1px solid var(--warning-border, #fde68a);
}

/* Promo code */
.nbm-promo-wrap { display: flex; flex-direction: column; gap: 6px; margin-top: 2px; }
.nbm-promo-input-row { display: flex; gap: 8px; }
.nbm-promo-input { flex: 1; }
.nbm-btn-apply-promo {
  padding: 9px 16px; border-radius: 9px; border: none; background: #0f172a; color: #fff;
  font-size: 13px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 6px;
  white-space: nowrap; transition: background .15s;
}
.nbm-btn-apply-promo:hover:not(:disabled) { background: #1e293b; }
.nbm-btn-apply-promo:disabled { opacity: .5; cursor: not-allowed; }
.nbm-promo-applied {
  display: flex; align-items: center; justify-content: space-between; padding: 10px 12px;
  background: var(--positive-bg, #f0fdf4); border: 1px solid var(--positive-border, #bbf7d0); border-radius: 9px;
}
.nbm-promo-applied-info { display: flex; align-items: flex-start; gap: 8px; color: var(--positive-ink, #166534); }
.nbm-promo-code { font-size: 13px; font-weight: 700; color: var(--positive-ink, #166534); }
.nbm-promo-savings { font-size: 11.5px; color: var(--positive-ink, #16a34a); margin-top: 1px; }
.nbm-promo-remove {
  background: none; border: none; cursor: pointer; color: #86efac; padding: 2px; display: flex; align-items: center;
}
.nbm-promo-remove:hover { color: var(--danger-ink, #ef4444); }
.nbm-promo-error { font-size: 12px; color: var(--danger-ink, #dc2626); padding: 0 2px; }

/* Price summary */
.nbm-price-summary {
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 14px;
  display: flex; flex-direction: column; gap: 8px;
}
.nbm-price-row { display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: var(--text-secondary, #475569); }
.nbm-price-discount { color: var(--positive-ink, #16a34a); }
.nbm-price-total {
  font-size: 15px; font-weight: 700; color: var(--text, #0f172a);
  padding-top: 8px; border-top: 1px solid var(--border, #e2e8f0); margin-top: 2px;
}
.nbm-price-recurring {
  font-size: 13px; font-weight: 600; color: var(--info-ink, #3b82f6);
  padding-top: 6px; border-top: 1px dashed var(--info-border, #bfdbfe); margin-top: 2px;
}

/* Error */
.nbm-error {
  display: flex; align-items: center; gap: 8px; padding: 10px 14px;
  background: var(--danger-bg, #fef2f2); border: 1px solid var(--danger-border, #fecaca); border-radius: 9px; font-size: 13px; color: var(--danger-ink, #dc2626);
}

/* Footer */
.nbm-footer {
  display: flex; gap: 10px; padding: 16px 20px; border-top: 1px solid var(--border, #e2e8f0); flex-shrink: 0;
}
.nbm-btn-cancel {
  flex: 1; padding: 10px; border-radius: 9px; border: 1px solid var(--border, #e2e8f0);
  background: var(--surface-hover, #f8fafc); color: var(--text-secondary, #475569); font-size: 14px; font-weight: 500; cursor: pointer; transition: all .15s;
}
.nbm-btn-cancel:hover { background: var(--bg, #f1f5f9); }
.nbm-btn-save {
  flex: 2; display: flex; align-items: center; justify-content: center; gap: 8px;
  padding: 10px; border-radius: 9px; border: none; background: #0f172a; color: #fff;
  font-size: 14px; font-weight: 600; cursor: pointer; transition: background .15s;
}
.nbm-btn-save:hover:not(:disabled) { background: #1e293b; }
.nbm-btn-save:disabled { opacity: .6; cursor: not-allowed; }

/* ── Phone (≤600px) — mobile-only adjustments, no desktop impact ──────────── */
@media (max-width: 600px) {
  /* 16px controls prevent iOS auto-zoom on focus */
  .nbm-input, .nbm-select, .nbm-textarea { font-size: 16px; }
  /* Tighter side gutters on narrow phones (360/344px) */
  .nbm-header { padding: 16px 14px 12px; }
  .nbm-body   { padding: 16px 14px; }
  .nbm-footer { padding: 12px 14px; }
  /* 3-col slot grid gets cramped between 344-375px → 2 columns */
  .nbm-slots-grid { grid-template-columns: repeat(2, 1fr); }
  /* New-customer Phone/Email side-by-side → stack */
  .nbm-grid-2 { grid-template-columns: 1fr; }
  /* ≥44px touch targets */
  .nbm-footer .nbm-btn-cancel,
  .nbm-footer .nbm-btn-save { padding: 13px 10px; }
  .nbm-btn-apply-promo   { padding: 12px 16px; }
  .nbm-btn-save-customer { padding: 12px 16px; }
  .nbm-step-btn { width: 38px; height: 38px; }
  .nbm-cal-nav  { width: 44px; height: 44px; }
  .nbm-cal-cell { min-height:40px; aspect-ratio:auto; }
  .nbm-recurring-summary { display:block; line-height:1.6; overflow-wrap:anywhere; }
}

.nbm-panel{max-width:640px;overflow:hidden}.nbm-panel *{box-sizing:border-box}.nbm-steps{display:flex;flex:none;padding:12px 20px;gap:4px;border-bottom:1px solid var(--border,#dbe4ec)}.nbm-steps button{flex:1;display:flex;align-items:center;gap:7px;padding:9px 4px;border:0;background:none;color:var(--text-secondary,#53677b);font-size:12px}.nbm-steps b{border-radius:50%;background:var(--bg,#f0f4f8);width:25px;height:25px;display:grid;place-items:center}.nbm-steps [aria-current=step]{color:#1659d6;font-weight:700}.nbm-steps [aria-current=step] b{background:#2463eb;color:#fff}.nbm-step-title{font-size:21px;font-weight:700;margin:0 0 24px}.nbm-step-title small{font-size:12px;font-weight:400;color:var(--text-muted);margin-left:8px}.nbm-field{margin-bottom:22px}.nbm-error-top{flex:none;margin:12px 16px 0!important;max-height:100px;overflow:auto}.nbm-field-error{display:block;color:#b42318;margin-top:8px;font-size:12px}.nbm-panel .invalid input,.nbm-panel .invalid select,.nbm-panel .invalid .nbm-slots-grid{border:1px solid #d92d20}.nbm-info-card{display:flex;align-items:flex-start;gap:12px;border:1px solid #cfe5e1;background:#f0f9f7;padding:16px;border-radius:12px;margin:16px 0 24px;color:#183549}.nbm-info-card svg{flex:none;color:#087f76}.nbm-info-card p{font-size:13px;line-height:1.5;margin:5px 0 0;color:#53677b}.nbm-customer-modes{display:grid;gap:10px;margin-bottom:24px}.nbm-customer-modes button{display:flex;align-items:center;gap:12px;text-align:left;padding:16px;border:1px solid var(--border,#dbe4ec);border-radius:12px;background:var(--surface,#fff);color:var(--text);cursor:pointer;min-height:72px}.nbm-customer-modes [aria-pressed=true],.nbm-payment-methods [aria-pressed=true]{border-color:#2463eb;background:#edf4ff;color:#174daf}.nbm-customer-modes strong,.nbm-customer-modes small{display:block}.nbm-customer-modes small{font-size:12px;color:#53677b;margin-top:4px}.nbm-new-customer{margin:0 0 16px}.nbm-payment-methods{display:grid;grid-template-columns:1fr 1fr;gap:10px}.nbm-payment-methods button{display:flex;align-items:center;gap:10px;min-height:56px;border:1px solid var(--border,#dbe4ec);background:var(--surface,#fff);color:var(--text);border-radius:10px;padding:12px;font:inherit;font-size:13px;cursor:pointer}.nbm-payment-choice button{display:flex;justify-content:center;align-items:center;gap:8px}.nbm-repeat-launch{display:flex;width:100%;align-items:center;gap:10px;padding:16px;margin:20px 0;border:1px solid #c4d7ef;border-radius:10px;background:#edf4ff;color:#174daf;font:inherit;font-size:13px;cursor:pointer}.nbm-repeat-launch span{flex:1;text-align:left}.nbm-repeat-launch:disabled{opacity:.5;cursor:default}.nbm-weekdays{display:flex;flex-wrap:wrap;gap:6px;margin:24px 0}.nbm-weekdays button{flex:1;min-width:52px;min-height:44px;border:1px solid #c4d7ef;border-radius:8px;background:var(--surface,#fff);color:var(--text)}.nbm-weekdays [aria-pressed=true]{background:#2463eb;color:#fff}.nbm-repeat-add{width:100%;margin-top:18px}.nbm-picks{margin-top:24px;border:1px solid var(--border,#dbe4ec);border-radius:12px;overflow:hidden}.nbm-picks h3{font-size:13px;background:var(--bg,#f5f8fb);padding:12px 14px;margin:0}.nbm-picks>div{display:flex;align-items:center;gap:10px;padding:10px 14px;border-top:1px solid var(--border,#dbe4ec);font-size:12px}.nbm-picks span{flex:1}.nbm-picks small{display:block;margin-top:4px;color:var(--text-secondary)}.nbm-picks button{border:0;background:none;min-width:44px;min-height:44px;color:#53677b;cursor:pointer}.nbm-slots-grid{margin-top:20px}.nbm-footer button,.nbm-close{min-height:44px}.nbm-footer{padding-bottom:max(16px,env(safe-area-inset-bottom))}.nbm-body{min-height:0;overscroll-behavior:contain}.nbm-panel :focus-visible{outline:2px solid #2463eb;outline-offset:2px}
@media(max-width:600px){.nbm-panel{height:100dvh}.nbm-header{padding:16px}.nbm-body{padding:20px 16px}.nbm-steps{padding:8px 12px}.nbm-steps button{flex-direction:column;font-size:11px}.nbm-panel input,.nbm-panel select,.nbm-panel textarea{font-size:16px}.nbm-slots-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.nbm-footer{padding-inline:16px}.nbm-step-title{font-size:20px}.nbm-price-row{gap:10px}.nbm-price-row strong{white-space:nowrap}}
.nbm-info-card.nbm-payment-pending{background:#fff8e8;border-color:#ecd79d;color:#805008}.nbm-info-card.nbm-payment-pending svg,.nbm-info-card.nbm-payment-pending p{color:#805008}
.nbm-place-picker .psel-trigger{min-height:64px;height:auto;padding:12px 14px;gap:12px;border-radius:12px;border-color:#cbd9e6;background:var(--surface,#fff);font-size:14px}.nbm-picker-icon{width:36px;height:36px;display:grid;place-items:center;border-radius:10px;background:#edf4ff;color:#2463eb;flex:none}.nbm-place-picker .psel-value{white-space:normal;line-height:1.5}.nbm-field.invalid .psel-trigger{border-color:#d92d20}
.nbm-slots-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.nbm-slots-grid .nbm-slot{display:flex;flex-direction:column;align-items:stretch;gap:8px;text-align:left;padding:14px 12px;border:1px solid #cad9e7;border-radius:12px;background:var(--surface,#fff);color:var(--text,#183549);min-width:0}.nbm-slot-heading{display:flex;align-items:center;justify-content:space-between;gap:6px}.nbm-slot-heading .nbm-slot-time{display:flex;align-items:center;gap:5px;font-size:14px;white-space:nowrap}.nbm-slot-time svg{color:#668098;flex:none}.nbm-slot-check{width:18px;height:18px;display:grid;place-items:center;flex:none;border:1px solid #a6bacb;border-radius:5px}.nbm-slots-grid .nbm-slot-end{font-size:12px;color:#61788b}.nbm-slots-grid .nbm-slot-price{display:block;width:100%;border-top:1px solid #e0e8ef;padding-top:10px;margin-top:2px;font-size:14px;font-weight:700;color:#087e65}.nbm-slots-grid .nbm-slot:hover:not(:disabled){border-color:#2463eb;background:#f2f7ff}.nbm-slots-grid .nbm-slot-selected,.nbm-slots-grid .nbm-slot-selected:hover:not(:disabled){background:#2463eb;border-color:#2463eb;color:#fff;box-shadow:0 0 0 2px #d9e6ff}.nbm-slots-grid .nbm-slot-selected :is(.nbm-slot-time svg,.nbm-slot-end,.nbm-slot-price){color:#fff}.nbm-slots-grid .nbm-slot-selected .nbm-slot-price{border-color:#ffffff40}.nbm-slot-selected .nbm-slot-check{color:#2463eb;background:#fff;border-color:#fff}.nbm-slots-grid .nbm-slot-taken{background:#f2f4f6;border-color:#e0e6ec;opacity:.6}.nbm-slot-taken .nbm-slot-check{visibility:hidden}.nbm-slots-grid .nbm-slot-taken .nbm-slot-price{color:#61788b}
.nbm-total-breakdown{padding:0;overflow:hidden}.nbm-total-breakdown summary{display:flex;align-items:center;gap:12px;padding:16px;cursor:pointer;list-style:none}.nbm-total-breakdown summary::-webkit-details-marker{display:none}.nbm-total-breakdown summary>span{flex:1}.nbm-total-breakdown summary strong{font-size:14px}.nbm-total-breakdown summary small{display:block;font-size:11px;color:#526f85;margin-top:5px}.nbm-total-breakdown summary>b{white-space:nowrap;font-variant-numeric:tabular-nums;font-size:15px}.nbm-total-breakdown summary>svg{flex:none;color:#526f85}.nbm-total-breakdown[open] summary>svg{transform:rotate(180deg)}.nbm-total-items{max-height:320px;overflow-y:auto;overscroll-behavior:contain;border-top:1px solid var(--border,#dbe4ec);background:var(--surface,#fff);padding:0 16px}.nbm-total-items article{padding:16px 0;border-bottom:1px solid var(--border,#dbe4ec)}.nbm-total-items article:last-child{border:0}.nbm-total-items article>div,.nbm-total-items dl>div{display:flex;justify-content:space-between;gap:10px;font-size:13px}.nbm-total-items p{font-size:12px;color:#61788b;margin:6px 0 12px}.nbm-total-items dl{display:grid;gap:6px;margin:0;color:#61788b}.nbm-total-items dd{margin:0;white-space:nowrap}.nbm-total-items b{white-space:nowrap}@media(max-width:600px){.nbm-slots-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.nbm-place-picker .psel-trigger{font-size:15px}.nbm-total-breakdown summary{padding:14px 12px;gap:8px}}@media(max-width:360px){.nbm-slots-grid .nbm-slot{padding:12px 9px}.nbm-slot-heading .nbm-slot-time{font-size:13px}.nbm-slot-time svg{display:none}.nbm-total-breakdown summary{flex-wrap:wrap}}
</style>
