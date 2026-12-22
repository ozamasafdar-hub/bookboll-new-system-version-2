<script setup>
import RefundAttribution from './RefundAttribution.vue'
import { supportSession } from '../lib/businessSupport.js'
const inBusinessSupport = Boolean(supportSession())
import { ref, computed, watch, onBeforeUnmount, nextTick } from 'vue'
import BusinessPhoneInput from './BusinessPhoneInput.vue'
import RecordLinks from './RecordLinks.vue'
import ReceiptDocumentActions from './ReceiptDocumentActions.vue'
import { fetchBookingCrm, fetchBookingOccupancy, fetchBookingLookups, updateDashboardBooking, cancelDashboardBooking, registerCustomer, collectDashboardPayment, generateDashboardPaymentLink, closeOnlineCollection, firstError } from '../lib/bookings.js'
import { ArrowLeft, ChevronLeft, Search, LockKeyhole, Moon, Sun, Sunrise, Sunset, UserPlus, Users, TicketCheck, CalendarClock, CircleCheck, CircleX, History, Printer, X, MapPin, Calendar, Clock, Star, CreditCard, Send, Tag, Check, CircleAlert as AlertCircle, Loader, Pencil, StickyNote, ChevronRight, ChevronDown, Plus, User, Banknote } from 'lucide-vue-next'
import TransactionCustomer from './TransactionCustomer.vue'
import { slotConflicts, fmt12 } from '../lib/slots.js'
import { bookingRefLabel } from '../lib/bookingRef.js'
import { bookingInstallmentStatus, bookingInstallmentLabel } from '../lib/bookingActivity.js'
import { bookingStatusDescription } from '../lib/bookingStatusDescription.js'
import { dayWindows, slotsForWindows, slotInWindows, applySpecialDayPrice } from '../lib/specialDays.js'
import { useCurrentUser } from '../lib/currentUser.js'
import { bookingChannel, bookingCreatorLabel } from '../lib/bookingMeta.js'
import { logAudit, AUDIT } from '../lib/audit.js'
import { CAP } from '../lib/permissions.js'
import { recordRedemption, validatePromo } from '../lib/promocodes.js'
import { hasActivePayoutMethodFor, isAutomaticPayout, isWalletReady } from '../lib/walletSetup.js'
import { appBaseUrl } from '../lib/appBase.js'
import { pushToast } from '../lib/toast.js'
import { apiFetch } from '../lib/api.js'
import QRCode from 'qrcode'

const { can, isProviderScoped } = useCurrentUser()

const props = defineProps({
  returnLabel: { type:String, default:'' },
  bookingId:   { type: String,  default: null },
  startInEdit: { type: Boolean, default: false },
  // Open straight into the Accept Payment sheet for this pending payment row
  // (used by the Payments table's Accept button — one collect flow everywhere).
  collectPaymentId: { type: String, default: null },
})
// `updated` carries the fresh booking row after a change made in here
// (payment collected, edit saved, pay-link paid) so the list behind the
// modal can patch its row instead of showing the old status until a reload.
const emit = defineEmits(['close', 'viewBooking', 'updated'])

// ── Data ──────────────────────────────────────────────────────────────────────
const claimBusy=ref(false), claimPreview=ref('')
watch(() => props.bookingId,()=>{claimPreview.value=''})
async function resendClaim() {
  claimBusy.value=true
  const result=await apiFetch('/admin/bookings/'+booking.value.id+'/claim-invitation',{method:'POST',body:{}})
  claimBusy.value=false
  if(!result.success){pushToast(firstError(result,'Could not resend invitation.'),'error');return}
  const delivery=result.data.claim_delivery
  booking.value.claim_invitation.delivery_status=delivery.status
  claimPreview.value=delivery.preview_url || ''
  pushToast(delivery.message,delivery.status==='failed' ? 'error' : 'success',8000)
}
const booking    = ref(null)
const customer   = ref(null)
const contact    = ref(null)
const listing    = ref(null)
const location   = ref(null)
const payments   = ref([])
const auditLogs  = ref([])
const loading    = ref(false)
const loadError = ref('')
let bookingRequest = 0
const cancelOpen=ref(false),cancelReason=ref(''),cancelBusy=ref(false),cancelError=ref('')
async function cancelBooking(){
  if(cancelBusy.value||inBusinessSupport||!cancelReason.value.trim())return
  cancelBusy.value=true;cancelError.value=''
  try{
    const response=await cancelDashboardBooking({booking_id:booking.value.id,cancel_reason:cancelReason.value.trim()})
    if(!response.success)throw Error(firstError(response,'Could not cancel the booking.'))
    const crm=await fetchBookingCrm(booking.value.id)
    if(!crm.success)throw Error('Booking cancelled. Reopen it to refresh the details.')
    booking.value=crm.data.booking;payments.value=crm.data.payments||[];auditLogs.value=crm.data.audit_logs||[]
    cancelOpen.value=false;emit('updated',booking.value);pushToast('Booking cancelled. Unpaid balances are no longer due.','success')
  }catch(e){cancelError.value=e.message}finally{cancelBusy.value=false}
}
const recordedStatus = computed(() => booking.value?.recorded_booking_status || booking.value?.booking_status)
const activeBooking = computed(() => booking.value && recordedStatus.value !== 'cancelled' && booking.value.booking_status !== 'cancelled')
const bookingTone = computed(() => recordedStatus.value !== 'cancelled' && booking.value?.payment_deadline ? 'pending' : recordedStatus.value)
const allowEdit = computed(() => booking.value && !booking.value.history_readonly && !booking.value.fulfillment_only && can(CAP.MANAGE_BOOKINGS))
const showBookingTotal = computed(() => booking.value?.total != null && (can(CAP.VIEW_PAYMENTS) || can(CAP.ACCEPT_PAYMENTS)))
const cancellationPanel = ref(null)
const cancellationTrigger = ref(null)
async function toggleCancellation() {
  cancelOpen.value = !cancelOpen.value
  await nextTick()
  const target = cancelOpen.value ? cancellationPanel : cancellationTrigger
  target.value?.focus()
}
const bookingState = computed(() => bookingStatusDescription(booking.value, payments.value))
onBeforeUnmount(() => { bookingRequest++; clearInterval(payQrTimer) })

// ── Promocode ─────────────────────────────────────────────────────────────────
const promoCode      = ref('')
const promoOpen      = ref(false)
const promoApplied   = ref(null)
// Promo already redeemed on this booking (discount baked into the total) —
// shown read-only instead of the apply input. { code, discount_amount }
const existingPromo  = ref(null)
const promoError     = ref('')
const promoLoading   = ref(false)

// ── Customer history ──────────────────────────────────────────────────────────

// ── Edit booking ──────────────────────────────────────────────────────────────
const editing      = ref(false)
const editScope=ref('all'), editPrefilling=ref(false)
const editPhoneIso=computed(()=>new Intl.Locale(navigator.language || 'en').region || '')
const editSaving   = ref(false)
const editError    = ref('')

// Edit form fields mirroring the create drawer flow
const editVenueId       = ref('')
const editListingId     = ref('')
const editCustomerId    = ref('')
const editDate          = ref('')
const editBookingStatus = ref('confirmed')
const editPaymentMethod = ref('')
const editNotes         = ref('')
const editSelectedSlot  = ref(null)

// Edit master data
const editLocations     = ref([])
const editListings      = ref([])
const editCustomers     = ref([])
const editExistingBookings = ref([])
const editPricingCells  = ref([])
const editPricingGroups = ref([])
const editListingHours  = ref([])
const editSpecialRows   = ref([])
const editSlotsLoading  = ref(false)

// Edit add-new-customer inline
const editShowAddCustomer  = ref(false)
const editNewCustomerName  = ref('')
const editNewCustomerPhone = ref('')
const editNewCustomerEmail = ref('')
const editSavingCustomer   = ref(false)

// Edit customer search
const editCustomerSearch   = ref('')
const editShowCustDropdown = ref(false)
const editCustomerInput = ref(null)

const editVenueListings = computed(() =>
  editVenueId.value ? editListings.value.filter(l => l.location_id === editVenueId.value) : []
)
const editSelectedListing = computed(() => editListings.value.find(l => l.id === editListingId.value) || null)
const editSelectedCustomer = computed(() => {
  if (!editCustomerId.value) return null
  const found = editCustomers.value.find(c => c.id === editCustomerId.value)
  if (found) return found
  if (editCustomerId.value === booking.value?.customer_id && customer.value) {
    const c = customer.value
    return { ...c, full_name:c.full_name || c.name || 'Walk-in customer' }
  }
  return null
})
function editCustomerName(c) { return c.email === 'walkin@bookboll.local' ? 'Walk-in customer' : (c.full_name || 'Customer') }
function editCustomerContact(c) { return c.email === 'walkin@bookboll.local' ? 'No customer linked' : (c.phone || c.email || '') }
async function chooseEditCustomer() {
  editCustomerId.value = ''
  editShowCustDropdown.value = true
  await nextTick()
  editCustomerInput.value?.focus()
}
const editFilteredCustomers = computed(() => {
  const q = editCustomerSearch.value.trim().toLowerCase()
  return editCustomers.value.filter(c => c.email !== 'walkin@bookboll.local' &&
    (!q || c.full_name?.toLowerCase().includes(q) || c.phone?.includes(q) || c.email?.toLowerCase().includes(q)))
})


const editSlotsError = ref('')
const editLookupError = ref('')
const editLoading = ref(false)
const editWindow = ref('')
const editBand = ref('')
const editRetry = ref(0)
const editBands = [
  { name:'Night', start:0, end:6, icon:Moon },
  { name:'Morning', start:6, end:12, icon:Sunrise },
  { name:'Afternoon', start:12, end:17, icon:Sun },
  { name:'Evening', start:17, end:24, icon:Sunset },
]
const slotBand = slot => {
  const hour = Number(slot.start_time.slice(0,2))
  return editBands.find(b => hour >= b.start && hour < b.end)?.name
}
const editTimes = computed(() => editBands.map(band => ({
  ...band,
  slots:editSlots.value.filter(slot => slotBand(slot) === band.name),
})).filter(band => band.slots.length))
const activeBand = computed(() => editTimes.value.find(b => b.name === editBand.value) || editTimes.value[0])
const slotSelected = slot => editSelectedSlot.value?.start_time?.slice(0,5) === slot.start_time.slice(0,5)
  && editSelectedSlot.value?.end_time?.slice(0,5) === slot.end_time.slice(0,5)

function shiftDay(iso, delta) {
  const date = new Date(iso + 'T12:00:00Z')
  date.setUTCDate(date.getUTCDate() + delta)
  return date.toISOString().slice(0,10)
}
const editWeek = computed(() => {
  if (!editWindow.value) return []
  const offset = (new Date(editWindow.value + 'T12:00:00Z').getUTCDay()+6)%7
  return Array.from({length:7},(_,idx)=>{
    const iso = shiftDay(editWindow.value,idx-offset)
    return { iso, name:['Mon','Tue','Wed','Thu','Fri','Sat','Sun'][idx], day:Number(iso.slice(-2)) }
  })
})
const weekCaption = computed(() => {
  const week = editWeek.value
  if (!week.length) return ''
  const month = iso => new Date(iso+'T12:00:00Z').toLocaleDateString('en-US',{month:'short',timeZone:'UTC'})
  const first = week[0].iso, last = week[6].iso
  if (first.slice(0,7) === last.slice(0,7)) return month(first)+' '+first.slice(0,4)
  return month(first)+(first.slice(0,4) !== last.slice(0,4) ? ' '+first.slice(0,4) : '')+' – '+month(last)+' '+last.slice(0,4)
})
function pickEditDay(iso) {
  if (editDate.value === iso) return
  editDate.value = iso
  editSelectedSlot.value = null
}
function changeEditWeek(days) {
  editWindow.value = shiftDay(editWindow.value,days)
}
watch(editVenueId, () => { if(!editPrefilling.value){editListingId.value = ''; editSelectedSlot.value = null} })
watch([editListingId,editDate], () => {
  if(!editPrefilling.value) editSelectedSlot.value = null
  if(editDate.value) editWindow.value = editDate.value
  editError.value = ''
})
watch([editListingId, editDate, editing, editScope, editRetry], async ([lid, date, open, scope], _, onCleanup) => {
  let stale = false
  onCleanup(() => { stale = true })
  editExistingBookings.value = []
  editPricingCells.value = []
  editPricingGroups.value = []
  editListingHours.value = []
  editSpecialRows.value = []
  editSlotsError.value = ''
  editSlotsLoading.value = false
  if (!open || scope === 'customer' || !lid || !date) return
  editSlotsLoading.value = true
  try {
    const occ = await fetchBookingOccupancy(lid, date)
    if (stale) return
    if (!occ.success || !occ.data) throw new Error()
    const data = occ.data
    editExistingBookings.value = (data.existing_bookings || []).filter(b => String(b.id) !== String(booking.value?.id))
    editPricingCells.value = data.pricing_cells || []
    editPricingGroups.value = data.pricing_groups || []
    editListingHours.value = data.listing_hours || []
    editSpecialRows.value = data.special_days || []
  } catch {
    if (!stale) editSlotsError.value = 'Could not load availability for this date.'
  } finally {
    if (!stale) editSlotsLoading.value = false
  }
})

function editResolvePrice(startTime) {
  return applySpecialDayPrice(editListPrice(startTime), editDaySched.value, startTime)
}
function editListPrice(startTime) {
  if (!editDate.value || !editSelectedListing.value) return Number(editSelectedListing.value?.base_price) || 0
  const dow = new Date(editDate.value + 'T00:00:00').getDay()
  const cell = editPricingCells.value.find(c => c.day_of_week === dow && c.slot_time === startTime)
  if (cell) {
    if (cell.direct_price != null) return Number(cell.direct_price)
    if (cell.pricing_group_id) {
      const group = editPricingGroups.value.find(g => g.id === cell.pricing_group_id)
      if (group) return Number(group.price)
    }
  }
  return Number(editSelectedListing.value?.base_price) || 0
}

// Special-day override → weekly hours → default window (reschedule must respect
// the target date's actual schedule, not a fixed grid).
const editDaySched = computed(() => {
  if (!editSelectedListing.value || !editDate.value) return null
  return dayWindows({
    date: editDate.value,
    listing: editSelectedListing.value,
    hoursRows: editListingHours.value,
    specialRows: editSpecialRows.value,
  })
})

const editSlots = computed(() => {
  if (!editSelectedListing.value) return []
  const sched = editDaySched.value
  if (!sched || sched.closed) return []
  return slotsForWindows(editSelectedListing.value, sched.windows, editDate.value)   // buffer baked into the slot step
})

function isOriginalSlot(slot) {
  const current = booking.value
  return current && current.listing_id === editListingId.value && current.location_id === editVenueId.value
    && current.booking_date === editDate.value && slot?.start_time?.slice(0,5) === current.start_time?.slice(0,5)
    && slot?.end_time?.slice(0,5) === current.end_time?.slice(0,5)
}

function editIsBooked(slot) {
  if (isOriginalSlot(slot)) return false
  const buffer = Number(editSelectedListing.value?.buffer_time) || 0
  return slotConflicts(slot, editExistingBookings.value, buffer)
}


const editLockedPrice = computed(() => inBusinessSupport || editScope.value === 'reservation' || editListingId.value === booking.value?.listing_id)
const editTotal = computed(() => editLockedPrice.value
  ? Number(booking.value?.total || 0)
  : (editSelectedSlot.value ? editResolvePrice(editSelectedSlot.value.start_time) : 0))
const editCurrency = computed(() => editLockedPrice.value ? currency.value
  : editLocations.value.find(l => l.id === editVenueId.value)?.currency_override || '')
const editSaveLabel = computed(() => ({customer:'Save customer',reservation:'Save reservation',all:'Save changes'})[editScope.value])
const editCustomerValid = computed(() => editCustomerId.value && editCustomerId.value !== booking.value?.customer_id
  && editSelectedCustomer.value && editSelectedCustomer.value.email !== 'walkin@bookboll.local')
const editBusy = computed(() => editSaving.value || editSavingCustomer.value)
const missingEditCustomer = computed(() => editScope.value === 'all' && booking.value?.customer_id && !editCustomerId.value)
const editReady = computed(() => !missingEditCustomer.value && !editBusy.value && !editLoading.value && !editLookupError.value && !editShowAddCustomer.value
  && (editScope.value === 'customer' ? editCustomerValid.value :
      editSelectedSlot.value && editDate.value && editSelectedListing.value && !editSlotsLoading.value && !editSlotsError.value))
const paymentOptions = [
  ['payment_skipped','Skip payment'],['cash','Pay on arrival'],['paid_cash','Paid in cash'],
  ['paid_cheque','Paid by cheque'],['paid_card','Paid by card'],['paid_wire','Paid by bank transfer'],
]
let lookupRequest = 0
async function loadEditOptions() {
  const request = ++lookupRequest
  editLoading.value = true
  editLookupError.value = ''
  try {
    const dash = await fetchBookingLookups({withCustomers:editScope.value !== 'reservation'})
    if(request !== lookupRequest || !editing.value) return
    if(!dash.success || !dash.data) throw new Error()
    const d = dash.data
    // Keep the current selection visible when an older venue or listing is inactive.
    editLocations.value = (d.locations || []).filter(l => l.status === 'active' || l.id === booking.value.location_id)
    editListings.value = (d.listings || []).filter(l => l.status === 'active' || l.id === booking.value.listing_id)
    editCustomers.value = d.customers || []
  } catch {
    if(request === lookupRequest) editLookupError.value = 'Could not load booking details.'
  } finally {
    if(request === lookupRequest) editLoading.value = false
  }
}
function closeEdit() {
  if (editBusy.value) return
  editing.value = false
}

async function openEdit(scope='all') {
  if (booking.value?.history_readonly || booking.value?.fulfillment_only) return
  editScope.value=scope;editPrefilling.value=true
  editError.value = ''
  editVenueId.value       = booking.value.location_id || ''
  editListingId.value     = booking.value.listing_id  || ''
  editCustomerId.value    = booking.value.customer_id || ''
  editDate.value          = booking.value.booking_date || new Date().toISOString().slice(0,10)
  editBookingStatus.value = booking.value.booking_status || 'confirmed'
  editPaymentMethod.value = booking.value.payment_method || ''
  editNotes.value         = booking.value.notes || ''
  editShowAddCustomer.value = false
  editCustomerSearch.value  = ''
  editNewCustomerName.value = editNewCustomerPhone.value = editNewCustomerEmail.value = ''
  editWindow.value = editDate.value
  editBand.value = slotBand({start_time:booking.value.start_time || '09:00'})
  editShowCustDropdown.value = false
  editLocations.value = []
  editListings.value = []
  editCustomers.value = []
  if (scope === 'customer') editCustomerId.value = ''

  // Pre-select the current slot
  editSelectedSlot.value = {
    start_time: booking.value.start_time,
    end_time:   booking.value.end_time,
  }

  editing.value = true
  await nextTick();editPrefilling.value=false

  await loadEditOptions()
}

async function createEditCustomer() {
  if (!editNewCustomerName.value.trim() || editBusy.value) return
  editError.value = ''
  editSavingCustomer.value = true
  const res = await registerCustomer({
    name: editNewCustomerName.value.trim(),
    phone: editNewCustomerPhone.value.trim() || null,
    email: editNewCustomerEmail.value.trim() || `c-${Date.now()}@placeholder.local`,
  })
  editSavingCustomer.value = false
  const user = res.success ? (res.data?.user || res.data?.customer) : null
  if (user) {
    const row = { id: String(user.id), full_name: user.name || user.full_name, phone: user.phone, email: user.email }
    editCustomers.value = [...editCustomers.value, row].sort((a,b) => (a.full_name||'').localeCompare(b.full_name||''))
    editCustomerId.value = row.id
    editShowAddCustomer.value = false
    editNewCustomerName.value = editNewCustomerPhone.value = editNewCustomerEmail.value = ''
  } else { editError.value=firstError(res,'Could not add this customer. Check their details and try again.') }
}

function selectEditCustomer(c) {
  editCustomerId.value = c.id
  editCustomerSearch.value = ''
  editShowCustDropdown.value = false
}

async function saveEdit() {
  if (editBusy.value || editLoading.value || editLookupError.value || editShowAddCustomer.value) return
  editError.value = ''
  const before = booking.value
  const moved = !isOriginalSlot(editSelectedSlot.value)
  const customerChanged = (before.customer_id || null) !== (editCustomerId.value || null)
  const statusChanged = (before.booking_status || 'confirmed') !== editBookingStatus.value
  const methodChanged = !inBusinessSupport && (before.payment_method || '') !== editPaymentMethod.value
  const notesChanged = (before.notes || '') !== editNotes.value
  // Walk-ins use the customer-only update so the server can transfer receipts and close claim links.
  const assigningWalkIn = editScope.value === 'all' && customerChanged && editCustomerId.value && customer.value?.email === 'walkin@bookboll.local'
  if (assigningWalkIn && (moved || statusChanged || methodChanged || notesChanged)) {
    editError.value = 'Save the walk-in customer separately from other booking changes.'
    return
  }
  if (editScope.value === 'customer' || assigningWalkIn) {
    if(!editCustomerValid.value){editError.value='Choose or add a customer.';return}
    editSaving.value=true
    const result=await updateDashboardBooking(booking.value.id,{customer_id:editCustomerId.value})
    if(!result.success){editError.value=firstError(result,'Could not update the customer.');editSaving.value=false;return}
    const crm=await fetchBookingCrm(booking.value.id)
    if(crm.success){booking.value=crm.data.booking;customer.value=crm.data.customer;contact.value=crm.data.customer_contact;payments.value=crm.data.payments;auditLogs.value=crm.data.audit_logs;onlineCollection.value=crm.data.online_collection || null}
    emit('updated',booking.value);editSaving.value=false;editing.value=false;return
  }
  if (missingEditCustomer.value) { editError.value = 'Choose a customer or keep the current customer.'; return }
  if (editSlotsLoading.value || editSlotsError.value) return
  if (!editDate.value) { editError.value = 'Choose a booking date.'; return }
  if (!editVenueId.value)        { editError.value = 'Please select a venue.'; return }
  if (!editListingId.value)      { editError.value = 'Please select a listing.'; return }
  if (!editSelectedSlot.value)   { editError.value = 'Please select a time slot.'; return }
  // Only a move needs a new availability check. An existing booking can share a slot.
  if (moved) {
    const sched = editDaySched.value
    if (!sched || sched.closed) {
      editError.value = 'That date is closed (special day). Please pick another date.'; return
    }
    if (!slotInWindows(editSelectedSlot.value, sched.windows)) {
      editError.value = 'The selected time is outside that date’s schedule. Please pick a slot from the list.'; return
    }
  }
  if (editIsBooked(editSelectedSlot.value)) { editError.value = 'That time is unavailable. Choose another slot.'; return }
  if (editScope.value === 'all' && methodChanged && !editPaymentMethod.value)  { editError.value = 'Please select a payment method.'; return }
  if (!moved && !statusChanged && !methodChanged && !notesChanged && !customerChanged) {
    editing.value = false
    return
  }
  editSaving.value = true
  // Field-level change summary for the activity trail (compare BEFORE the write).
  const changes = []
  if (before.booking_date !== editDate.value) changes.push(`date ${fmtDate(before.booking_date)} → ${fmtDate(editDate.value)}`)
  if (before.start_time !== editSelectedSlot.value.start_time || before.end_time !== editSelectedSlot.value.end_time)
    changes.push(`time ${fmt12(before.start_time)}–${fmt12(before.end_time)} → ${fmt12(editSelectedSlot.value.start_time)}–${fmt12(editSelectedSlot.value.end_time)}`)
  if (before.location_id !== editVenueId.value) changes.push('venue changed')
  if (before.listing_id !== editListingId.value) changes.push('listing changed')
  if (customerChanged) changes.push('customer changed')
  if (statusChanged) changes.push(`status ${before.booking_status} → ${editBookingStatus.value}`)
  if (methodChanged) changes.push(`payment method → ${editPaymentMethod.value}`)
  if (Number(before.total) !== Number(editTotal.value)) changes.push(`total ${Number(before.total).toLocaleString()} → ${Number(editTotal.value).toLocaleString()}`)
  if (notesChanged) changes.push('notes updated')
  const fields = {}
  if (moved || customerChanged) {
    Object.assign(fields, {
      location_id: editVenueId.value, listing_id: editListingId.value,
      booking_date: editDate.value, start_time: editSelectedSlot.value.start_time, end_time: editSelectedSlot.value.end_time,
    })
  }
  if (editScope.value === 'all') {
    if (customerChanged) fields.customer_id = editCustomerId.value || null
    if (!editLockedPrice.value) fields.total = editTotal.value
    if (methodChanged) fields.payment_method = editPaymentMethod.value
    if (statusChanged) fields.booking_status = editBookingStatus.value
    if (notesChanged || (statusChanged && editBookingStatus.value === 'cancelled')) fields.notes = editNotes.value.trim()
  }
  const upd = await updateDashboardBooking(before.id, fields)
  if (!upd.success) {
    editSaving.value = false
    editError.value = firstError(upd, 'Could not save booking.')
    return
  }

  const crm = await fetchBookingCrm(booking.value.id)
  const d = crm.success ? (crm.data || {}) : {}
  booking.value  = d.booking || upd.data?.booking
  if (booking.value) emit('updated', booking.value)
  if (crm.success) contact.value = d.customer_contact || null
  customer.value = d.customer || customer.value
  listing.value  = d.listing || listing.value
  location.value = d.location || location.value
  payments.value = d.payments || payments.value
  auditLogs.value = d.audit_logs || auditLogs.value

  // Activity trail: what changed, who did it, exactly when (best-effort, never blocks).
  await logAudit({
    action: AUDIT.UPDATED, entity_type: 'booking', entity_id: before.id,
    details: `Booking edited in the admin dashboard${changes.length ? ' — ' + changes.join(', ') : ''}`,
  })
  const crmLogs = await fetchBookingCrm(before.id)
  if (crmLogs.success) auditLogs.value = crmLogs.data?.audit_logs || auditLogs.value

  editSaving.value = false
  editing.value    = false
}

// ── Mark as paid ──────────────────────────────────────────────────────────────
const collectFor  = ref(null)   // pending payment row open in the Accept Payment sheet
const collectChecking = ref(false), collectNotice = ref(''), collectNoticeError = ref(false)
const markMethod  = ref('')     // collection method — staff must pick one, nothing preselected
const markSaving  = ref(false)
const COLLECT_METHODS = [
  { value: 'cash',          label: 'Cash' },
  { value: 'card',          label: 'Card' },
  { value: 'cheque',        label: 'Cheque' },
  { value: 'wire_transfer', label: 'Wire Transfer' },
]

// Pay-by-QR state must be declared before the bookingId watch (it resets these).
const ownerWallets = ref([])
const onlinePaymentReady = ref(false)
const collectMode = ref(''), collectionAmount = ref(''), collectionFee = ref(null), onlineCollection = ref(null), collectionBusy = ref(false), collectionError = ref('')
const collectionRate = computed(() => Number(onlineCollection.value?.status === 'open' ? onlineCollection.value.fee_rate : collectionFee.value?.rate ?? 5))
const collectionRemaining = computed(() => Math.max(0, Number(collectFor.value ? collectAmountFor(collectFor.value) : 0) - Number(collectionAmount.value || 0)))
const collectionIncrease = computed(() => Math.max(0, Number(collectionAmount.value || 0) - Number(collectFor.value ? collectAmountFor(collectFor.value) : 0)))
const payQrImg = ref('')
const linkCopied = ref(false)
let payQrTimer = null
const payLinkOverride = ref('')

/** The booking's own reference — see lib/bookingRef.js. */
const makeRef = (b) => (b ? bookingRefLabel(b) : '')

watch(() => props.bookingId, async (id) => {
  const request = ++bookingRequest
  collectChecking.value=false;collectNotice.value='';collectNoticeError.value=false
  cancelOpen.value=false;cancelReason.value='';cancelError.value=''
  loadError.value = ''
  if (!id) { booking.value = null; loading.value = false; clearInterval(payQrTimer); return }
  loading.value = true
  try {
    booking.value = null
    payments.value = []
    auditLogs.value = []



    promoApplied.value = null
    promoError.value = ''
    promoCode.value = ''
    existingPromo.value = null
    collectFor.value = null
    payQrImg.value = ''
    ownerWallets.value = []
    onlinePaymentReady.value = false
    clearInterval(payQrTimer)

    editing.value = false

    const res = await fetchBookingCrm(id)
    if (request !== bookingRequest) return
    if (!res.success) throw new Error(firstError(res, 'Could not load this booking.'))
    const d = res.success ? (res.data || {}) : {}
    booking.value = d.booking || null
    payments.value = d.payments || []
    auditLogs.value = d.audit_logs || []
    existingPromo.value = d.existing_promo || (d.booking && Number(d.booking.discount) > 0
      ? { code: '', discount_amount: Number(d.booking.discount) || 0 }
      : null)
    customer.value = d.customer || null
    contact.value = d.customer_contact || null
    listing.value = d.listing || null
    location.value = d.location || null
    ownerWallets.value = d.wallets || []
    onlinePaymentReady.value = d.online_payment_ready === true
    collectionFee.value = d.collection_fee
    onlineCollection.value = d.online_collection

    if (request !== bookingRequest) return
    // If opened from the edit shortcut, jump straight into edit mode
    if (props.startInEdit && booking.value) {
      openEdit()
    }
    // Opened from the Payments table's Accept button → jump straight into the
    // Accept Payment sheet for that pending installment.
    if (props.collectPaymentId && booking.value) {
      const want = String(props.collectPaymentId)
      const row = payments.value.find(p => String(p.id) === want) || { id: want }
      openCollect(row)
    }
  } catch (e) {
    if (request === bookingRequest) loadError.value = e.message
  } finally {
    if (request === bookingRequest) loading.value = false
  }
}, { immediate: true })

// ── Formatters ────────────────────────────────────────────────────────────────
function fmtDate(d) {
  if (!d) return '—'
  return new Date(d + 'T00:00:00').toLocaleDateString('en-US', { day: 'numeric', month: 'short', year: 'numeric' })
}

function fmtTime(t) {
  if (!t) return ''
  return fmt12(t)
}

function fmtDateTime(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  const timeZone = booking.value?.created_zone || undefined
  return d.toLocaleDateString('en-US', { timeZone, day: 'numeric', month: 'short', year: 'numeric' })
    + ' · ' + d.toLocaleTimeString('en-US', { timeZone, hour: 'numeric', minute: '2-digit' })
}

// ── Activity timeline ─────────────────────────────────────────────────────────
// Everything that happened to this booking, in order, each with an exact
// date+time: created (and WHERE — marketplace / provider site / dashboard),
// every payment collected, every admin edit (audit log), cancellation, check-in.
function createdSourceText(b) {
  const o = b?.origin || ''
  const ch = bookingChannel(b)
  if (ch === 'provider_site') return "on the provider's own website"
  if (ch === 'manual') return 'manually in the admin dashboard'
  if (ch === 'auto') return 'automatically (membership schedule)'
  if (ch === 'marketplace') return o === 'bookboll_app' ? 'on the Bookboll app' : o === 'customer_game' ? 'from a hosted event' : 'on the Bookboll marketplace'
  return 'through an unrecorded channel'
}
const PMT_LABELS = { booking: 'Full payment', full: 'Full payment', deposit: 'Deposit', balance: 'Balance', remaining: 'Balance' }
const METHOD_LABELS = { cash: 'cash', card: 'card', cheque: 'cheque', wire_transfer: 'wire transfer', online: 'online' }
function fmtAmt(p) { return `${p.currency || currency.value} ${Number(p.amount || 0).toLocaleString(undefined, { minimumFractionDigits: 2 })}` }
const timeline = computed(() => {
  const b = booking.value
  if (!b) return []
  const ev = []
  ev.push({
    key: 'created', ts: b.created_at, tone: 'create',
    text: `Booking created · ${bookingCreatorLabel(b)}`,
    sub: `Booked ${createdSourceText(b)}`,
  })
  if (b.creation_context?.history_description) {
    ev[0].recorded = b.creation_context.history_description
  }
  for (const p of payments.value) {
    // Customer-facing installments only — commission/earning ledger splits are internal.
    if (/_commission$|_earning$/.test(p.payment_type || '')) continue
    const label = PMT_LABELS[p.payment_type] || 'Payment'
    const paymentState = bookingInstallmentStatus(b, p)
    if (p.status === 'paid') {
      ev.push({
        key: 'pmt' + p.id, ts: p.paid_at || p.created_at, tone: 'paid',
        text: `${label} of ${fmtAmt(p)} ${p.method === 'online' ? 'paid online' : `collected in ${METHOD_LABELS[p.method] || p.method || 'person'}`}`,
        sub: p.collection ? `Recorded by ${p.collection.recorded_by}` : p.paid_at ? '' : 'Recorded with the booking',
      })
    } else {
      ev.push({
        key: 'pmt' + p.id, ts: p.refund?.updated_at || p.created_at, tone: 'muted',
        text: paymentState === 'refunded' ? `${label} of ${fmtAmt(p)} refunded` : ['cancelled','failed'].includes(paymentState) ? `${label} of ${fmtAmt(p)} — ${paymentState}` : `${label} of ${fmtAmt(p)} recorded — awaiting payment`,
        sub: p.refund ? `${p.refund.requested_for_label}-requested · Submitted by ${p.refund.submitted_by}` : paymentState==='refunded'?'Refund initiator not recorded':'',
      })
    }
  }
  for (const log of auditLogs.value) {
    ev.push({
      key: 'log' + log.id, ts: log.created_at, tone: 'log',
      text: log.details || log.action,
      sub: log.actor ? `By ${log.actor}${log.role ? ` (${String(log.role).replace(/_/g, ' ')})` : ''}` : '',
    })
  }
  if (b.booking_status === 'cancelled') {
    ev.push({ key: 'cancel', ts: b.cancelled_at || b.updated_at || b.created_at, tone: 'cancel', text: 'Booking cancelled', sub: '' })
  }
  if (b.checked_in_at) {
    ev.push({ key: 'checkin', ts: b.checked_in_at, tone: 'paid', text: 'Customer checked in', sub: '' })
  }
  return ev.filter(e => e.ts).sort((a, z) => new Date(a.ts) - new Date(z.ts))
})

const duration = computed(() => {
  if (!booking.value?.start_time || !booking.value?.end_time) return '—'
  const [sh, sm] = booking.value.start_time.split(':').map(Number)
  const [eh, em] = booking.value.end_time.split(':').map(Number)
  let mins = (eh * 60 + em) - (sh * 60 + sm)
  if (mins < 0) mins += 1440
  if (mins <= 0) return '—'
  const h = Math.floor(mins / 60)
  const m = mins % 60
  return h > 0 ? (m > 0 ? `${h}h ${m}m` : `${h} hour${h > 1 ? 's' : ''}`) : `${m} min`
})

const currency = computed(() => booking.value?.currency || booking.value?.recorded_payment_summary?.currency || location.value?.currency_override || '')

const bookingRef = computed(() => makeRef(booking.value))

function statusClass(s) {
  return {
    confirmed: 'status-confirmed', completed: 'status-completed',
    cancelled: 'status-cancelled', pending: 'status-pending',
    paid: 'status-paid', deposit_paid: 'status-deposit', no_show: 'status-noshow',
    on_hold: 'status-hold', available_for_payout: 'status-payout', refunded: 'status-refunded',
    skipped: 'status-skipped',
  }[s] || 'status-neutral'
}

function methodLabel(m) {
  return { online: 'Online', online_payment: 'Full payment online', deposit_remaining_on_arrival: 'Deposit + on arrival', cash_on_arrival: 'Pay on arrival', cash: 'Pay on Arrival', card: 'Card', cheque: 'Cheque', wire_transfer: 'Wire Transfer', wire: 'Wire Transfer', payment_skipped: 'Payment Skipped' }[m] || m || '—'
}

function paymentTypeLabel(t) {
  return { full: 'Full Payment', deposit: 'Deposit', remaining: 'Remaining Balance', booking: 'Full Payment' }[t] || t
}

const pendingPayments = computed(() => visiblePayments.value.filter(p => p.status === 'pending'))
const totalPending    = computed(() => pendingPayments.value.reduce((s, p) => s + Number(p.amount || 0), 0))

// The host "service fee" is Bookboll's non-refundable platform fee (recipient 'bookboll').
// It's recorded against this booking only because booking_payments needs a booking_id —
// it has nothing to do with the court booking's payment breakdown, so it's hidden here.
// (It still shows in the Payments page as Bookboll revenue.)
const visiblePayments = computed(() => payments.value.filter(p => p.payment_type !== 'service_fee' && !/_commission$|_earning$/.test(p.payment_type || '')))

// ── Promo ─────────────────────────────────────────────────────────────────────
async function applyPromo() {
  if (!promoCode.value.trim()) return
  promoLoading.value = true
  promoError.value = ''
  const isProgram = booking.value?.origin === 'class_program'
  const result = await validatePromo(promoCode.value, {
    amount: Number(booking.value?.total || 0),
    applicableTo: isProgram ? 'program' : 'facility',
    locationId: booking.value?.location_id,
    listingId: booking.value?.listing_id,
    customerEmail: customer.value?.email || '',
  })
  promoLoading.value = false
  if (!result.ok) { promoError.value = result.reason || 'Invalid or expired promocode.'; return }
  promoApplied.value = result.code
  if(collectFor.value) collectionAmount.value=collectAmountFor(collectFor.value)
}

// Which pool of money this promo draws from
const promoRecipientLabel = computed(() => {
  if (!promoApplied.value) return ''
  return promoApplied.value.recipient === 'bookboll'
    ? 'Bookboll absorbs this discount from its platform fee'
    : "Provider absorbs this discount from their share of the payment"
})
const promoRecipientClass = computed(() =>
  promoApplied.value?.recipient === 'bookboll' ? 'promo-absorbed-bookboll' : 'promo-absorbed-provider'
)

// Discount is capped to the relevant recipient's share of the booking total
const discountAmount = computed(() => {
  if (!promoApplied.value || !booking.value) return 0
  const total     = Number(booking.value.total || 0)
  const commAmt   = Number(booking.value.commission_amount || 0)

  // Determine the cap based on who absorbs the cost
  let cap = total
  if (promoApplied.value.recipient === 'bookboll') {
    // Can only discount up to Bookboll's platform fee
    cap = commAmt > 0 ? commAmt : total
  } else if (promoApplied.value.recipient === 'provider') {
    // Can only discount up to provider's share (total minus platform fee)
    cap = commAmt > 0 ? Math.max(0, total - commAmt) : total
  }

  let discount = 0
  if (promoApplied.value.discount_type === 'percentage')
    discount = Math.round(total * Number(promoApplied.value.discount_value) / 100 * 100) / 100
  else
    discount = Number(promoApplied.value.discount_value)

  return Math.min(discount, cap, total)
})

const amountAfterDiscount = computed(() => {
  return Math.max(0, totalPending.value - discountAmount.value)
})
const paidSoFar = computed(() =>
  booking.value?.recorded_payment_summary ? booking.value.recorded_payment_summary.paid : payments.value.filter(p => p.status === 'paid').reduce((s, p) => s + Number(p.amount || 0), 0))

// ── Pay by QR: the customer scans and pays the balance online ─────────────────
// Availability follows the current online-payment configuration for this booking.
const qrPayAvailable = computed(() => {
  if ((booking.value?.history_readonly && !booking.value?.can_collect_remaining) || booking.value?.fulfillment_only || !(totalPending.value > 0) || !location.value || !can(CAP.ACCEPT_PAYMENTS)) return false
  return onlinePaymentReady.value
})
const payLink = computed(() => payLinkOverride.value)
const collectRowPaid = computed(() => !!collectFor.value && (onlineCollection.value?.status === 'paid' && payLink.value || payments.value.find(p => p.id === collectFor.value.id)?.status === 'paid'))
async function openCollect(pmt) {
  if (collectChecking.value || inBusinessSupport || !booking.value || !can(CAP.ACCEPT_PAYMENTS)) return
  const request = bookingRequest, bookingId = booking.value.id
  collectChecking.value=true;collectNotice.value='';collectNoticeError.value=false
  try {
    // The detail drawer may predate a successful checkout in another tab.
    // Never show collection choices until the server confirms this receipt is still due.
    const crm = await fetchBookingCrm(bookingId)
    if (request !== bookingRequest || booking.value?.id !== bookingId) return
    if (!crm.success || !crm.data?.booking) throw new Error(firstError(crm, 'Could not check payment status. Please try again.'))
    const d = crm.data
    booking.value=d.booking;payments.value=d.payments || [];auditLogs.value=d.audit_logs || []
    customer.value=d.customer || null;contact.value=d.customer_contact || null
    listing.value=d.listing || null;location.value=d.location || null
    ownerWallets.value=d.wallets || [];onlinePaymentReady.value=d.online_payment_ready===true
    collectionFee.value=d.collection_fee;onlineCollection.value=d.online_collection || null
    existingPromo.value=d.existing_promo || (Number(d.booking.discount)>0 ? {code:'',discount_amount:Number(d.booking.discount)} : null)
    emit('updated',booking.value)
    if (!activeBooking.value || booking.value.fulfillment_only || (booking.value.history_readonly && !booking.value.can_collect_remaining)) {
      collectNotice.value='This booking is no longer available for payment collection. Details updated.'
      return
    }
    const fresh = payments.value.find(p=>String(p.id)===String(pmt.id))
    if (!fresh || !['pending','unpaid'].includes(fresh.status) || fresh.method==='online' || (Number(fresh.amount)<=0 && Number(pmt.amount)>0)) {
      const onlinePaid = fresh?.status==='paid' && fresh.method==='online' || (totalPending.value===0 && payments.value.some(p=>p.status==='paid' && p.method==='online'))
      collectNotice.value=onlinePaid ? 'Already paid online. Booking details updated.' : fresh?.status==='paid' ? 'Payment already received. Booking details updated.' : 'Payment status changed. Booking details updated; no payment was collected.'
      pushToast(collectNotice.value, 'success', 6000)
      return
    }
    pmt = fresh
  } catch (e) {
    if (request === bookingRequest && booking.value?.id === bookingId) {collectNotice.value=e.message || 'Could not check payment status. Please try again.';collectNoticeError.value=true}
    return
  } finally {
    if (request === bookingRequest) collectChecking.value=false
  }
  promoApplied.value=null;promoCode.value='';promoError.value='';promoOpen.value=false
  collectFor.value = pmt; markMethod.value = ''; collectMode.value = ''; collectionError.value = ''; linkCopied.value = false
  payQrImg.value = ''; payLinkOverride.value = ''; collectionAmount.value = Number(pmt.amount)
  if (['offered','open','creating'].includes(onlineCollection.value?.status)) {
    collectMode.value = 'online'; collectionAmount.value = onlineCollection.value.total_amount
    payLinkOverride.value = onlineCollection.value.link || ''
    if (payLink.value) payQrImg.value = await QRCode.toDataURL(payLink.value, { width: 300, margin: 1 })
    startPayPoll()
  } else onlineCollection.value = null
}
async function createCollection() {
  collectionBusy.value = true; collectionError.value = ''
  try {
    if (!(Number(collectionAmount.value) > 0)) throw new Error('Enter the amount to collect.')
    const r = await generateDashboardPaymentLink({ booking_id: booking.value.id, payment_id: collectFor.value.id, amount: Number(collectionAmount.value), expected_fee_rate: collectionRate.value })
    if (!r.success || !r.data?.link) throw new Error(firstError(r, 'Could not create payment link.'))
    onlineCollection.value = r.data; payLinkOverride.value = r.data.link
    payQrImg.value = await QRCode.toDataURL(r.data.link, { width: 300, margin: 1 }); startPayPoll()
  } catch (e) { collectionError.value = e.message || 'Could not create payment link.' } finally { collectionBusy.value = false }
}
async function discardCollection() {
  collectionBusy.value = true; collectionError.value = ''
  try {
    const r = await closeOnlineCollection(booking.value.id)
    if (!r.success) throw new Error(firstError(r, 'Could not close payment link.'))
    onlineCollection.value = null; payLinkOverride.value = ''; payQrImg.value = ''; clearInterval(payQrTimer)
  } catch (e) { collectionError.value = e.message } finally { collectionBusy.value = false }
}
function startPayPoll() {
  clearInterval(payQrTimer)
  const request = bookingRequest
  const bookingId = booking.value?.id
  const paymentId = collectFor.value?.id
  let polling = false
  payQrTimer = setInterval(async () => {
    if (polling) return
    if (!collectFor.value || !booking.value) { clearInterval(payQrTimer); return }
    polling = true
    const crm = await fetchBookingCrm(bookingId)
    polling = false
    // A completed request from a closed sheet must never overwrite another booking.
    if (request !== bookingRequest || booking.value?.id !== bookingId || collectFor.value?.id !== paymentId) return
    if (crm.success) {
      payments.value = crm.data?.payments || payments.value
      collectionFee.value = crm.data?.collection_fee
      if (onlineCollection.value?.id === crm.data?.online_collection?.id) onlineCollection.value = crm.data.online_collection
      if (crm.data?.booking) { booking.value = crm.data.booking; emit('updated', booking.value) }
    }
    if (collectRowPaid.value || !payments.value.some(p => p.status === 'pending')) {
      clearInterval(payQrTimer)
    }
  }, 4000)
}
function closeCollect() { collectFor.value = null; clearInterval(payQrTimer) }
async function copyPayLink() {
  try {
    await navigator.clipboard.writeText(payLink.value)
    linkCopied.value = true
    setTimeout(() => { linkCopied.value = false }, 2000)
  } catch { /* clipboard unavailable — the link is selectable in the field */ }
}

/** The amount a pending row's Collect button will actually take — the desk promo
 *  (if one is entered) comes off the FIRST pending installment, capped at it. */
function collectAmountFor(pmt) {
  let amt = Number(pmt.amount) || 0
  if (promoApplied.value && discountAmount.value > 0 && pendingPayments.value[0]?.id === pmt.id) {
    amt = Math.max(0, +(amt - Math.min(discountAmount.value, amt)).toFixed(2))
  }
  return amt
}

// ── Mark as paid ──────────────────────────────────────────────────────────────
async function markPaid(pmtId) {
  if ((booking.value?.history_readonly && !booking.value?.can_collect_remaining) || booking.value?.fulfillment_only || !activeBooking.value || !can(CAP.ACCEPT_PAYMENTS)) return
  if(markSaving.value) return
  collectionError.value=''
  if(!markMethod.value || !(Number(collectionAmount.value)>0 || collectAmountFor(collectFor.value)===0)) {collectionError.value='Choose a payment method and enter the collected amount.';return}
  markSaving.value = true

  const pmtRow = payments.value.find(p => String(p.id) === String(pmtId))
  let deskDiscount = 0
  const codeUsed = promoApplied.value
  if (promoApplied.value && discountAmount.value > 0 && pmtRow) {
    deskDiscount = Math.min(discountAmount.value, Number(pmtRow.amount) || 0)
  }

  const res = await collectDashboardPayment(booking.value.id, pmtId, {
    method: markMethod.value,
    amount: Number(collectionAmount.value),
    expected_amount: Number(pmtRow.amount),
    discount: deskDiscount || undefined,
    promocode_id: deskDiscount > 0 ? (codeUsed?.id || null) : null,
  })

  if (!res.success) {
    markSaving.value = false
    collectionError.value=firstError(res, 'Could not accept payment.')
    return
  }

  if (deskDiscount > 0 && codeUsed) {
    try {
      await recordRedemption({
        code: codeUsed,
        customer: { email: customer.value?.email || '', name: customer.value?.full_name || '' },
        source: { type: 'booking', id: booking.value.id, countryId: booking.value.country_id || null },
        amount: Number(pmtRow.amount) || 0, discount: deskDiscount,
        currency: pmtRow.currency || currency.value,
      })
    } catch { /* best-effort */ }
    existingPromo.value = { code: codeUsed.code || '', discount_amount: deskDiscount }
    promoApplied.value = null
    promoCode.value = ''
  }

  payments.value = res.data?.payments || payments.value
  if (res.data?.booking) { booking.value = res.data.booking; emit('updated', booking.value) }
  if (res.data?.audit_logs) auditLogs.value = res.data.audit_logs

  const allPaid = payments.value.every(p => p.status === 'paid')

  {
    const pmt = payments.value.find(p => String(p.id) === String(res.data?.collected_payment_id || pmtId))
    if (pmt) {
      await logAudit({
        action: 'collected', entity_type: 'booking', entity_id: booking.value.id,
        details: `${PMT_LABELS[pmt.payment_type] || 'Payment'} of ${fmtAmt(pmt)} collected via ${METHOD_LABELS[markMethod.value] || markMethod.value}${allPaid ? ' — booking fully paid' : ''}`,
      })
      const crmLogs = await fetchBookingCrm(booking.value.id)
      if (crmLogs.success) auditLogs.value = crmLogs.data?.audit_logs || auditLogs.value
    }
  }

  collectFor.value = null
  clearInterval(payQrTimer)
  markSaving.value = false
  pushToast('Payment accepted.', 'success')
}

// ── Invoice & confirmation ──────────────────────────────────────────────────
function fmtMoney(n) {
  return `${currency.value} ${Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}
/** total / amount paid / balance still pending for this booking */
function invoiceTotals() {
  const total   = Number(booking.value?.total || 0)
  const pending = activeBooking.value ? totalPending.value : 0
  const paid = paidSoFar.value
  const status = booking.value?.recorded_payment_summary?.status || (activeBooking.value ? booking.value?.payment_status : 'Cancelled') || 'Needs review'
  return { total, pending, paid, status }
}

/**
 * Generate a clean, customer-facing invoice and open the browser print dialog
 * (which lets the user Save as PDF). No backend / PDF library required.
 * Deliberately omits Bookboll's internal platform/provider commission split.
 */
function generateInvoice() {
  if (!booking.value) return
  const b = booking.value
  const { total, pending, paid, status } = invoiceTotals()
  const cust = customer.value || {}
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]))
  const rowsHtml = []
  rowsHtml.push(`<tr><td>${esc(listing.value?.name || 'Booking')} <span class="muted">(${esc(duration.value)})</span></td><td class="r">${esc(fmtMoney(b.base_price))}</td></tr>`)
  if (b.addon_total) rowsHtml.push(`<tr><td>Add-ons</td><td class="r">${esc(fmtMoney(b.addon_total))}</td></tr>`)
  if (b.discount)    rowsHtml.push(`<tr><td>Discount</td><td class="r">− ${esc(fmtMoney(b.discount))}</td></tr>`)

  const html = `<!doctype html><html><head><meta charset="utf-8"><title>Invoice ${esc(bookingRef.value)}</title>
<style>


  * { box-sizing: border-box; }
  body { font-family: -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: var(--text, #0f172a); margin: 0; padding: 40px; }
  .wrap { max-width: 640px; margin: 0 auto; }
  .top { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f766e; padding-bottom: 16px; margin-bottom: 24px; }
  .brand { font-size: 24px; font-weight: 800; letter-spacing: -.02em; color: var(--primary-ink, #0f766e); }
  .brand small { display:block; font-size: 11px; font-weight: 600; color:var(--text-muted, #64748b); letter-spacing:.08em; text-transform:uppercase; margin-top:2px; }
  .doc { text-align: right; }
  .doc .t { font-size: 20px; font-weight: 700; letter-spacing:.04em; }
  .doc .ref { font-size: 13px; color:var(--text-secondary, #475569); margin-top:4px; }
  .doc .date { font-size: 12px; color:var(--text-light, #94a3b8); }
  .cols { display:flex; gap:32px; margin-bottom:24px; }
  .col { flex:1; }
  .col h4 { font-size: 11px; text-transform: uppercase; letter-spacing:.06em; color:var(--text-light, #94a3b8); margin:0 0 6px; }
  .col p { margin:0; font-size: 13.5px; line-height: 1.5; }
  table { width:100%; border-collapse: collapse; margin-bottom: 8px; }
  th { text-align:left; font-size: 11px; text-transform: uppercase; letter-spacing:.06em; color:var(--text-light, #94a3b8); border-bottom:1px solid var(--border, #e2e8f0); padding:8px 0; }
  td { padding: 10px 0; font-size: 14px; border-bottom: 1px solid var(--border, #f1f5f9); }
  td.r, th.r { text-align: right; }
  .muted { color:var(--text-light, #94a3b8); font-weight:400; }
  .totals { margin-left:auto; width: 260px; margin-top: 10px; }
  .totals .row { display:flex; justify-content:space-between; padding:6px 0; font-size: 14px; }
  .totals .grand { border-top:2px solid #0f172a; margin-top:4px; padding-top:10px; font-weight:800; font-size: 16px; }
  .totals .paid { color:var(--positive-ink, #059669); font-weight:600; }
  .totals .bal  { color:var(--danger-ink, #dc2626); font-weight:700; }
  .status { display:inline-block; padding:3px 10px; border-radius:20px; font-size:12px; font-weight:700; }
  .pill-paid { background:var(--positive-bg, #d1fae5); color:var(--positive-ink, #065f46); }
  .pill-due  { background:var(--danger-bg, #fee2e2); color:var(--danger-ink, #991b1b); }
  .foot { margin-top: 40px; padding-top:16px; border-top:1px solid var(--border, #e2e8f0); font-size: 12px; color:var(--text-light, #94a3b8); text-align:center; }
  @media print { body { padding: 0; } .noprint { display:none; } }
  .noprint { text-align:center; margin-bottom: 24px; }
  .btn { background:#0f766e; color:#fff; border:none; padding:10px 22px; border-radius:8px; font-size:14px; font-weight:600; cursor:pointer; }

.bdm-info-label{text-transform:none!important;letter-spacing:0!important}.bdm-ref{font-family:inherit}.bdm-info-value{overflow-wrap:anywhere}.bdm-view-history{text-decoration:none;font-size:12px}.bdm-pmt-date{font-size:11px}.bdm-section{padding:20px 24px}.bdm-summary-row{font-variant-numeric:tabular-nums}@media(prefers-reduced-motion:reduce){.bdm-panel{animation:none}}
.bdm-info-label{text-transform:none;letter-spacing:0}.bdm-info-value{overflow-wrap:anywhere}.bdm-ref{font-family:inherit}.bdm-summary-row{padding-block:11px}.bdm-pmt-amount{font-variant-numeric:tabular-nums}
@media(prefers-reduced-motion:reduce){.bdm-panel{animation:none}.bdm-panel *{scroll-behavior:auto}}

</style></head><body>
<div class="wrap">
  <div class="noprint"><button class="btn" onclick="window.print()">Print / Save as PDF</button></div>
  <div class="top">
    <div class="brand">Bookboll<small>Booking Invoice</small></div>
    <div class="doc">
      <div class="t">INVOICE</div>
      <div class="ref">${esc(bookingRef.value)}</div>
      <div class="date">Issued ${esc(fmtDateTime(new Date().toISOString()))}</div>
    </div>
  </div>
  <div class="cols">
    <div class="col">
      <h4>Billed to</h4>
      <p><strong>${esc(cust.full_name || '—')}</strong><br>${esc(cust.email || '')}<br>${esc(cust.phone || '')}</p>
    </div>
    <div class="col">
      <h4>Booking</h4>
      <p><strong>${esc(location.value?.name || '—')}</strong><br>${esc(fmtDate(b.booking_date))}<br>${esc(fmtTime(b.start_time))} – ${esc(fmtTime(b.end_time))}</p>
    </div>
  </div>
  <table>
    <thead><tr><th>Description</th><th class="r">Amount</th></tr></thead>
    <tbody>${rowsHtml.join('')}</tbody>
  </table>
  <div class="totals">
    <div class="row"><span>Total</span><span>${esc(fmtMoney(total))}</span></div>
    <div class="row paid"><span>Paid</span><span>${paid == null ? 'Needs review' : esc(fmtMoney(paid))}</span></div>
    ${pending > 0 ? `<div class="row bal"><span>Balance due</span><span>${esc(fmtMoney(pending))}</span></div>` : ''}
    <div class="row grand"><span>${pending > 0 ? 'Amount due' : 'Status'}</span><span>${pending > 0 ? esc(fmtMoney(pending)) : `<span class="status">${esc(status)}</span>`}</span></div>
  </div>
  <div class="foot">Thank you for booking with Bookboll · ${esc(bookingRef.value)}</div>
</div>
</body></html>`

  const w = window.open('', '_blank', 'width=760,height=920')
  if (!w) { alert('Please allow pop-ups for this site to generate the invoice.'); return }
  w.document.write(html)
  w.document.close()
  w.focus()
}

/**
 * Open the user's mail client with a pre-filled booking-confirmation email.
 * The platform has no transactional-email backend, so we hand off to the
 * user's own mail app — they review and send (never sent automatically).
 */
function sendConfirmationEmail() {
  if (!customer.value?.email || !booking.value) return
  const b = booking.value
  const { total, pending, status } = invoiceTotals()
  const venue   = listing.value?.name ? `${listing.value.name} (${location.value?.name || ''})` : (location.value?.name || 'your booking')
  const dateStr = fmtDate(b.booking_date)
  const timeStr = `${fmtTime(b.start_time)}–${fmtTime(b.end_time)}`
  const payLine = pending > 0
    ? `Total: ${fmtMoney(total)} — Balance due on arrival: ${fmtMoney(pending)}.`
    : `Total: ${fmtMoney(total)} — Payment status: ${status}.`
  const subject = `Booking confirmed — ${bookingRef.value}`
  const body = [
    `Hi ${customer.value.full_name || 'there'},`,
    ``,
    `Your booking at ${venue} on ${dateStr}, ${timeStr} is confirmed.`,
    `Reference: ${bookingRef.value}`,
    payLine,
    ``,
    `See you there!`,
    `— Bookboll`,
  ].join('\n')
  window.location.href = `mailto:${encodeURIComponent(customer.value.email)}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`
}
function paymentStatusLabel(status) {
  const labels = { deposit_paid: 'Partly paid', paid: 'Paid in full', pending: 'Pending payment', refunded: 'Refunded' }
  return labels[status] || String(status || '').replaceAll('_', ' ')
}
</script>

<template>
  <Teleport to="body">
    <div v-if="bookingId" class="bdm-backdrop" @click.self="editing ? closeEdit() : emit('close')">
      <div class="bdm-panel" aria-labelledby="bdm-title" v-dialog="() => emit('close')">

        <!-- Header -->
        <header class="bdm-header" :inert="editing">
          <span class="bdm-ticket"><TicketCheck :size="23" /></span>
          <div class="bdm-header-left">
            <button v-if="returnLabel" class="bdm-view-history bdm-back-payment" @click="emit('close')">‹ {{returnLabel}}</button>
            <h2 class="bdm-title" id="bdm-title">Booking details</h2>
            <span v-if="booking" class="bdm-ref">{{ bookingRef }}</span>
          </div>
          <button v-if="allowEdit && !editing" class="bdm-edit-btn bdm-primary-edit" aria-label="Edit booking" @click="openEdit()">
            <Pencil :size="15"/><span>Edit<span class="bdm-wide-label"> booking</span></span>
          </button>
          <button class="bdm-close" @click="emit('close')" aria-label="Close"><X :size="19" /></button>
        </header>

        <!-- Loading -->
        <div v-if="loading" class="bdm-loading">
          <Loader :size="22" class="spin" />
          <span>Loading booking…</span>
        </div>

        <div v-else-if="booking" class="bdm-body" :inert="editing">

          <!-- ── Venue & Listing ─────────────────────────────── -->
          <p v-if="booking.fulfillment_only" class="bdm-section">Service details for your business. Historical payments remain with the original seller.</p>
          <p v-else-if="booking.history_readonly" class="bdm-section">Historical booking record. This venue is now operated by another business.</p>
          <section class="bdm-reservation" aria-label="Reservation">
            <div class="bdm-reservation-head">
              <span class="bdm-status-chip bdm-header-status" :class="statusClass(bookingTone)">
                <CircleX v-if="['cancelled', 'no_show'].includes(bookingTone)" :size="15"/>
                <CircleCheck v-else-if="['confirmed','completed'].includes(bookingTone)" :size="15"/>
                <Clock v-else :size="15"/>
                {{bookingState.label}}
              </span>
              <button v-if="allowEdit" aria-label="Change slot" @click="openEdit('reservation')"><CalendarClock :size="16"/><span class="bdm-wide-label">Change slot</span></button>
            </div>
            <div class="bdm-court">
              <svg class="bdm-court-art" aria-hidden="true" viewBox="0 0 186 118" fill="none">
                <path d="m4 118 80-66 102-25v91" fill="#63bcff" opacity=".32"/>
                <g stroke="#bee7ff" stroke-width="1.6" opacity=".65">
                  <path d="m4 118 80-66 102-25M36 118l69-71m-44 46 125-38M103 118l31-49m24 49 32-91"/>
                  <path d="m76 118 110-38" stroke-width="3"/>
                </g>
                <path d="M4 23Q42 9 78 75q10-30 47-42" stroke="white" stroke-width="2" stroke-dasharray="4 5" stroke-linecap="round"/>
                <ellipse cx="78" cy="78" rx="12" ry="3" fill="#133397" opacity=".6"/>
                <circle cx="143" cy="25" r="18" fill="#d8fa57"/>
                <path d="M126 19q18 0 18 24m-4-35q0 18 20 22" stroke="white" stroke-width="2.4"/>
                <path d="m163 13 10-7m-7 14 14-3" stroke="#deff7d" stroke-width="2.4" stroke-linecap="round"/>
              </svg>
              <h3>{{listing?.name || 'Reservation'}}</h3>
              <p><MapPin :size="16"/>{{location?.name || '—'}}</p>
            </div>
            <div class="bdm-reservation-time">
              <div><Calendar :size="17"/><span>Booking date<strong>{{fmtDate(booking.booking_date)}}</strong></span></div>
              <div><Clock :size="17"/><span>Time <template v-if="duration !== '—'">· {{ duration }}</template><strong>{{fmtTime(booking.start_time)}} – {{fmtTime(booking.end_time)}}</strong></span></div>
            </div>
            <div v-if="booking.created_date" class="bdm-recorded">
              <History :size="14"/>
              <span>Recorded {{fmtDate(booking.created_date)}} · {{fmtTime(booking.created_time)}} · {{booking.created_zone}}</span>
            </div>
            <p v-if="bookingState.note" class="bdm-status-note" :class="{ 'bdm-cancel-note': bookingTone === 'cancelled' }">
              <AlertCircle :size="16"/>
              <span v-if="/^Host cancelled event [a-f0-9-]{36}$/i.test(bookingState.note)" :title="bookingState.note">The host cancelled this event.</span>
              <span v-else>{{bookingState.note}}</span>
            </p>
          </section>

          <!-- ── Customer ───────────────────────────────────────── -->
          <section v-if="customer" class="bdm-section bdm-customer">
            <div v-if="customer.email==='walkin@bookboll.local'" class="bdm-walkin-card">
              <div class="bdm-walkin-title"><User :size="22"/><div><strong>Walk-in customer</strong><span>{{booking.claim_invitation?.contact || 'No contact details added'}}</span></div><button v-if="!booking.history_readonly && !booking.fulfillment_only && can(CAP.MANAGE_BOOKINGS)" class="bdm-customer-edit" @click="openEdit('customer')"><Pencil :size="14"/>Edit customer</button></div>
              <template v-if="booking.claim_invitation && !booking.claim_invitation.claimed_at">
                <span class="bdm-invite-tag" :class="{failed:booking.claim_invitation.delivery_status==='failed'}">{{booking.claim_invitation.delivery_status==='failed'?'Invitation failed':booking.claim_invitation.delivery_status==='preview'?'Preview · messages disabled':'Invitation sent · awaiting claim'}}</span>
                <div class="bdm-invite-actions"><button v-if="can(CAP.MANAGE_BOOKINGS) && activeBooking" :disabled="claimBusy" @click="resendClaim">{{claimBusy?'Sending…':booking.claim_invitation.delivery_status==='preview'?'Get preview claim link':'Resend invitation'}}</button><a v-if="claimPreview" :href="claimPreview" target="_blank" rel="noopener noreferrer">Open preview claim</a></div>
              </template>
            </div>
            <template v-else><TransactionCustomer :record="contact" booking-profile @navigate="emit('close',{navigating:true})"/><small v-if="!isProviderScoped && !inBusinessSupport && customer.loyalty_points != null" class="bdm-loyalty"><Star :size="13"/> {{customer.loyalty_points}} loyalty points</small></template>
          </section>

          <!-- ── Booking Payments ───────────────────────────────── -->
          <section v-if="!booking.fulfillment_only" class="bdm-section bdm-payments">
            <div class="bdm-section-bar">
              <h3 class="bdm-section-header"><CreditCard :size="18" />Booking payments</h3>
              <ReceiptDocumentActions v-if="can(CAP.ACCEPT_PAYMENTS) && can(CAP.MANAGE_BOOKINGS)" invoice :path="'/admin/bookings/'+booking.id+'/invoice'" title="Booking invoice" :description="[bookingRef,listing?.name].filter(Boolean).join(' · ')"/>
            </div>
            <div v-if="showBookingTotal" class="bdm-price">
              <span>Booking total <strong>{{ fmtMoney(booking.total) }}</strong></span>
              <span>{{ methodLabel(booking.payment_method) }}</span>
            </div>
            <p v-if="collectNotice" :role="collectNoticeError?'alert':'status'" class="bdm-collection-notice" :class="{error:collectNoticeError}"><AlertCircle v-if="collectNoticeError" :size="18"/><Check v-else :size="18"/>{{collectNotice}}</p>

            <div v-if="!visiblePayments.length" class="bdm-empty-state">No payment records found</div>

            <div v-for="pmt in visiblePayments" :key="pmt.id" class="bdm-pmt-card">
              <div class="bdm-pmt-top">
                <div class="bdm-pmt-type">{{ paymentTypeLabel(pmt.payment_type) }}</div>
                <span class="bdm-status-chip" :class="statusClass(bookingInstallmentStatus(booking,pmt))">{{ bookingInstallmentLabel(booking,pmt) }}</span>
              </div>
              <div v-if="!showBookingTotal || pmt.method !== booking.payment_method" class="bdm-pmt-meta">
                {{ methodLabel(pmt.method) }}
              </div>
              <div v-if="!activeBooking && ['pending','unpaid'].includes(pmt.status)" class="bdm-pmt-ref">
                No payment is due for this cancelled booking. The original amount is shown for reference.
              </div>
              <div v-else-if="pmt.status === 'pending'" class="bdm-pmt-ref">
                {{ pmt.method==='online' ? 'This receipt is awaiting online payment.' : 'The customer pays this amount to the venue on arrival.' }}
              </div>
              <div class="bdm-pmt-row">
                <span class="bdm-pmt-amount">{{ pmt.currency }} {{ Number(pmt.amount).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</span>
                <span class="bdm-pmt-date">{{ pmt.paid_at ? 'Paid' : 'Recorded' }} {{ fmtDateTime(pmt.paid_at || pmt.created_at) }}</span>
              </div>

              <ReceiptDocumentActions v-if="can(CAP.ACCEPT_PAYMENTS) && pmt.status==='paid' && ['booking','remaining','deposit'].includes(pmt.payment_type)" :path="'/admin/payments/'+pmt.id+'/invoice'" :filename="'booking-receipt-'+pmt.id+'.pdf'" title="Booking payment receipt" :description="[bookingRef,listing?.name,pmt.currency+' '+Number(pmt.amount).toFixed(2),fmtDateTime(pmt.paid_at || pmt.created_at)].filter(Boolean).join(' · ')" />
              <RefundAttribution :refund="pmt.refund" show-receipt/>
              <p v-if="pmt.collection" class="bdm-activity-sub">Collected by {{pmt.collection.recorded_by}} · {{fmtDateTime(pmt.collection.recorded_at)}}</p>
              <p v-if="inBusinessSupport&&activeBooking&&pmt.status==='pending'&&pmt.method!=='online'" class="bdm-activity-sub">Payment collection is restricted in support sessions. Use your authorised business or superadmin account.</p>
              <!-- ONE collect button → the Accept Payment sheet (methods + link + QR) -->
              <div v-if="(!booking.history_readonly || booking.can_collect_remaining) && !booking.fulfillment_only && !inBusinessSupport && activeBooking && pmt.status === 'pending' && pmt.method !== 'online' && can(CAP.ACCEPT_PAYMENTS)" class="bdm-mark-paid">
                <button class="bdm-btn-mark" :disabled="collectChecking" :aria-busy="collectChecking" @click="openCollect(pmt)">
                  <template v-if="collectChecking"><Loader :size="15"/>Checking payment…</template>
                  <template v-else><Banknote :size="17"/>Collect {{ pmt.currency }} {{ collectAmountFor(pmt).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</template>
                  <template v-if="collectAmountFor(pmt) !== Number(pmt.amount)"> (promo applied)</template>
                </button>
              </div>
              <RecordLinks @navigate="emit('close',{navigating:true})" :booking-id="booking.id" :payment-id="pmt.id" current="booking"/>
            </div>
            <RecordLinks @navigate="emit('close',{navigating:true})" :booking-id="booking.id" :booking-ref="bookingRef" current="booking" class="bdm-related"/>
          </section>

          <!-- ── Activity History ───────────────────────────────── -->
          <details class="bdm-section bdm-disclosure">
            <summary class="bdm-section-header"><History :size="17" />Activity history <ChevronDown :size="14"/></summary>
            <div class="bdm-activity-list">
              <div v-for="e in timeline" :key="e.key" class="bdm-activity-item">
                <div class="bdm-activity-dot" :class="'tone-' + e.tone"></div>
                <div>
                  <div class="bdm-activity-text" :class="{ muted: e.tone === 'muted' }">{{ e.text }}</div>
                  <div v-if="e.sub" class="bdm-activity-sub">{{ e.sub }}</div>
                  <details v-if="e.recorded" class="bdm-activity-sub"><summary>Original creation log</summary>{{ e.recorded }}</details>
                  <div class="bdm-activity-date">{{ fmtDateTime(e.ts) }}</div>
                </div>
              </div>
            </div>
          </details>

          <!-- ── Notes ─────────────────────────────────────────── -->
          <section v-if="booking.notes" class="bdm-section">
            <div class="bdm-section-header"><StickyNote :size="15" />Notes</div>
            <div class="bdm-notes-box">{{ booking.notes }}</div>
          </section>


          <!-- ── Actions ────────────────────────────────────────── -->
          <section v-if="!booking.fulfillment_only" class="bdm-actions-section" aria-label="Booking actions">
            <button class="bdm-action-btn" @click="generateInvoice">
              <Printer :size="16" />Print invoice
            </button>
            <button v-if="customer?.email && customer.email !== 'walkin@bookboll.local' && activeBooking" class="bdm-action-btn" @click="sendConfirmationEmail">
              <Send :size="16" />Email confirmation
            </button>
            <button v-if="activeBooking && allowEdit && !editing" ref="cancellationTrigger" class="bdm-action-btn bdm-cancel-booking" :aria-expanded="cancelOpen" :disabled="cancelBusy" @click="toggleCancellation">
              <CircleX :size="16"/>Cancel booking
            </button>
          </section>
          <section v-if="cancelOpen" ref="cancellationPanel" tabindex="-1" class="bdm-section bdm-cancel-confirm" aria-label="Cancel booking"><h3>Cancel this booking?</h3><p v-if="inBusinessSupport">Booking cancellation is restricted during a support session. Return to superadmin or sign in as an authorised business team member.</p><template v-else><p v-if="isProviderScoped">Cancelling releases the slot. Contact the customer and check for any previous refund before arranging repayment offline. For a booking paid with credit, contact Bookboll first.</p><p v-else>Unpaid balances will be voided. Eligible wallet credit returns automatically. Review online payments separately in Payments.</p><label>Reason for cancellation<textarea v-model="cancelReason" maxlength="255" rows="2" :disabled="cancelBusy" placeholder="Tell your team why this booking is cancelled"/></label><p v-if="cancelError" role="alert">{{cancelError}}</p><div><button class="bdm-edit-btn" :disabled="cancelBusy" @click="toggleCancellation">Keep booking</button><button class="bdm-edit-btn bdm-cancel-booking" :disabled="cancelBusy||!cancelReason.trim()" @click="cancelBooking">{{cancelBusy?'Cancelling…':'Confirm cancellation'}}</button></div></template></section>

        </div>
        <div v-else-if="!loading" class="bdm-loading" role="alert">{{ loadError || 'Booking not found.' }}</div>

        <!-- ── Edit Booking overlay ──────────────────────────────── -->
        <div v-if="editing" class="bdm-edit-overlay" v-dialog="closeEdit" aria-labelledby="bdm-edit-heading">
          <header class="bdm-edit-header">
            <button class="bdm-close" :disabled="editBusy" @click="closeEdit" aria-label="Back to booking"><ArrowLeft :size="19"/></button>
            <h2 id="bdm-edit-heading" class="bdm-edit-title">{{editScope==='customer'?'Edit customer':editScope==='reservation'?'Edit reservation':'Edit booking'}}</h2>
            <span class="bdm-ref">{{bookingRef}}</span>
          </header>

          <div class="bdm-edit-body">
            <section class="be-current" aria-label="Current reservation">
              <span><CalendarClock :size="16"/>Current reservation</span>
              <strong>{{fmtDate(booking.booking_date)}} <span>·</span> {{fmtTime(booking.start_time)}} – {{fmtTime(booking.end_time)}}</strong>
              <p>{{[listing?.name,location?.name].filter(Boolean).join(' · ')}}</p>
              <svg aria-hidden="true" viewBox="0 0 152 105" fill="none">
                <path d="M0 106 152 29M48 106l104-52m-35 53L90 60M85 105 65 73" stroke="#87baff" stroke-width="1.5" opacity=".65"/>
                <g transform="rotate(-9 77 54)">
                  <rect x="36" y="24" width="73" height="64" rx="9" fill="#1640ad"/>
                  <rect x="39" y="19" width="73" height="64" rx="9" fill="#f1f7ff"/>
                  <path d="M39 38V28a9 9 0 0 1 9-9h55a9 9 0 0 1 9 9v10" fill="#76c4ff"/>
                  <path d="M56 14v11m39-11v11" stroke="#163aa0" stroke-width="5" stroke-linecap="round"/>
                  <path d="M51 49h43M51 60h24M51 71h24" stroke="#95bcff" stroke-width="6" stroke-linecap="round" stroke-dasharray="1 12"/>
                  <rect x="59" y="55" width="10" height="10" rx="3" fill="#225deb"/>
                </g>
                <circle cx="110" cy="68" r="24" fill="#133faf"/><circle cx="110" cy="66" r="21" fill="#d8fa57"/>
                <path d="M110 52v15l10 5" stroke="#123b81" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M126 24l7-7m-3 15 11-2M24 57l-8 6m10-15h-9" stroke="#dfef9f" stroke-width="2.5" stroke-linecap="round"/>
              </svg>
            </section>

            <div v-if="editLoading" class="be-notice" role="status"><Loader class="bdm-edit-spin" :size="17"/>Loading booking details…</div>
            <div v-else-if="editLookupError" class="be-notice" role="alert"><AlertCircle :size="17"/>{{editLookupError}}<button @click="loadEditOptions">Retry</button></div>
            <template v-else>
              <section v-if="editScope!=='customer'" class="be-card">
                <h3><MapPin :size="17"/>Venue and listing</h3>
                <div class="bdm-edit-row">
                  <label>Venue
                    <select v-model="editVenueId" class="bdm-edit-select" required>
                      <option value="">Select venue</option>
                      <option v-for="loc in editLocations" :key="loc.id" :value="loc.id">{{loc.name}}</option>
                    </select>
                  </label>
                  <label>Listing
                    <select v-model="editListingId" class="bdm-edit-select" :disabled="!editVenueId" required>
                      <option value="">{{editVenueId ? 'Select listing' : 'Select a venue first'}}</option>
                      <option v-for="l in editVenueListings" :key="l.id" :value="l.id">{{l.name}}</option>
                    </select>
                  </label>
                </div>
              </section>

              <section v-if="editScope!=='customer'" class="be-card be-schedule">
                <div class="be-row">
                  <h3><Calendar :size="17"/>Booking date</h3>
                  <input type="date" v-model="editDate" aria-label="Booking date" class="bdm-edit-input be-date" required />
                </div>
                <div class="be-week-head">
                  <button aria-label="Previous week" @click="changeEditWeek(-7)"><ChevronLeft :size="18"/></button>
                  <strong aria-live="polite">{{weekCaption}}</strong>
                  <button aria-label="Next week" @click="changeEditWeek(7)"><ChevronRight :size="18"/></button>
                </div>
                <div class="be-week" role="group" aria-label="Choose a booking day">
                  <button v-for="d in editWeek" :key="d.iso" :aria-label="d.name+', '+fmtDate(d.iso)" :aria-pressed="editDate===d.iso" @click="pickEditDay(d.iso)">
                    {{d.name}}<strong>{{d.day}}</strong>
                  </button>
                </div>

                <div class="be-row be-time-head">
                  <h3><Clock :size="17"/>Time slot</h3>
                  <span v-if="editDate">{{fmtDate(editDate)}}</span>
                </div>
                <div v-if="!editListingId || !editDate" class="be-notice">Select a listing and date to see available times.</div>
                <div v-else-if="editSlotsLoading" role="status" class="be-notice"><Loader :size="17" class="bdm-edit-spin"/>Checking availability…</div>
                <div v-else-if="editSlotsError" class="be-notice" role="alert">{{editSlotsError}} <button @click="editRetry++">Retry</button></div>
                <div v-else-if="editDaySched?.closed || !editSlots.length" class="be-notice">
                  <AlertCircle :size="17"/>No times available on this date. Choose another day.
                </div>
                <template v-else>
                  <div class="be-bands" role="group" aria-label="Time of day">
                    <button v-for="band in editTimes" :key="band.name" :aria-pressed="activeBand.name===band.name" @click="editBand=band.name">
                      <component :is="band.icon" :size="15"/>{{band.name}}
                    </button>
                  </div>
                  <div class="bdm-edit-slots-grid" role="group" aria-label="Time slots">
                    <button v-for="slot in activeBand.slots" :key="slot.start_time" class="bdm-edit-slot" :aria-pressed="slotSelected(slot)"
                      :disabled="editIsBooked(slot)" @click="editSelectedSlot=slot;editError=''">
                      <span>{{fmtTime(slot.start_time)}}</span>
                      <small v-if="editIsBooked(slot)">Unavailable</small>
                      <small v-else>to {{fmtTime(slot.end_time)}}</small>
                      <small v-if="!editLockedPrice && !editIsBooked(slot)">{{editCurrency}} {{editResolvePrice(slot.start_time).toLocaleString(undefined,{minimumFractionDigits:2})}}</small>
                    </button>
                  </div>
                </template>
              </section>

              <section v-if="editScope!=='reservation'" class="be-card be-customer">
                <div class="be-row">
                  <h3><Users :size="17"/>Customer</h3>
                  <button class="bdm-edit-add-link" :disabled="editBusy" @click="editShowAddCustomer=!editShowAddCustomer;editError=''">
                    <ArrowLeft v-if="editShowAddCustomer" :size="16"/><UserPlus v-else :size="16"/>
                    {{editShowAddCustomer ? 'Back to customers' : 'Add customer'}}
                  </button>
                </div>
                <form v-if="editShowAddCustomer" class="be-new" @submit.prevent="createEditCustomer">
                  <label>Full name<input v-model="editNewCustomerName" autocomplete="off" placeholder="Customer name" class="bdm-edit-input" required /></label>
                  <label for="edit-customer-phone">Phone</label>
                  <BusinessPhoneInput v-model="editNewCustomerPhone" input-id="edit-customer-phone" :default-iso="editPhoneIso" />
                  <label>Email<input v-model="editNewCustomerEmail" placeholder="name@example.com" class="bdm-edit-input" type="email" /></label>
                  <small>Creating a customer adds them to your directory. Save the booking to link them.</small>
                  <button class="bdm-edit-save-customer-btn" :disabled="!editNewCustomerName.trim() || editSavingCustomer">
                    <UserPlus :size="16"/>{{editSavingCustomer ? 'Creating…' : 'Create customer'}}
                  </button>
                </form>
                <div v-else-if="editSelectedCustomer" class="bdm-edit-cust-selected">
                  <span class="be-avatar"><User :size="18"/></span>
                  <div><strong>{{editCustomerName(editSelectedCustomer)}}</strong><small>{{editCustomerContact(editSelectedCustomer)}}</small></div>
                  <button class="bdm-edit-add-link" @click="chooseEditCustomer">Change</button>
                </div>
                <div v-else>
                  <label class="be-search">
                    <Search :size="16"/>
                    <input ref="editCustomerInput" v-model="editCustomerSearch" class="bdm-edit-input" type="search" aria-label="Search customers"
                      placeholder="Search name, phone or email" @focus="editShowCustDropdown=true" @keydown.esc.stop="editShowCustDropdown=false"/>
                  </label>
                  <div v-if="editShowCustDropdown || editScope==='customer'" class="be-results">
                    <button v-for="c in editFilteredCustomers.slice(0,12)" :key="c.id" class="bdm-edit-cust-option" @click="selectEditCustomer(c); editError=''">
                      <span class="be-avatar">{{editCustomerName(c).split(' ').map(n=>n[0]).slice(0,2).join('')}}</span>
                      <span><strong>{{editCustomerName(c)}}</strong><small>{{editCustomerContact(c)}}</small></span>
                      <ChevronRight :size="16"/>
                    </button>
                    <p v-if="!editFilteredCustomers.length" class="be-notice">No customers found. Try a different search or add a customer.</p>
                    <small v-else-if="editFilteredCustomers.length>12">Showing 12 results. Type more to narrow the list.</small>
                  </div>
                  <button v-if="editScope==='all' && booking.customer_id" class="bdm-edit-add-link" @click="editCustomerId=booking.customer_id;editCustomerSearch=''">Keep current customer</button>
                </div>
              </section>

              <section v-if="editScope==='all'" class="be-card be-details">
                <h3><CreditCard :size="17"/>Status and payment</h3>
                <div class="bdm-edit-row">
                  <label>Booking status
                    <select v-model="editBookingStatus" class="bdm-edit-select">
                      <option value="confirmed">Confirmed</option>
                      <option value="completed">Completed</option>
                      <option v-if="!inBusinessSupport || booking.booking_status==='cancelled'" value="cancelled">Cancelled</option>
                      <option value="no_show">No-show</option>
                      <option value="pending">Pending</option>
                    </select>
                  </label>
                  <label>Payment method
                    <select v-model="editPaymentMethod" :disabled="inBusinessSupport" class="bdm-edit-select" required>
                      <option value="" disabled>Select payment method</option>
                      <option v-if="booking.payment_method && !paymentOptions.some(o=>o[0]===booking.payment_method)" :value="booking.payment_method">{{methodLabel(booking.payment_method)}}</option>
                      <option v-for="[value,name] in paymentOptions" :key="value" :value="value">{{name}}</option>
                    </select>
                  </label>
                </div>
                <label class="be-notes">Notes <small>Optional</small>
                  <textarea v-model="editNotes" placeholder="Add booking notes" class="bdm-edit-textarea" maxlength="1000" rows="3"></textarea>
                </label>
              </section>
            </template>
          </div>
          <footer class="bdm-edit-footer">
            <div v-if="editError" class="bdm-edit-error" role="alert"><AlertCircle :size="16"/>{{editError}}</div>
            <div v-if="editScope!=='customer'" class="be-summary" aria-live="polite">
              <span><CalendarClock :size="17"/>{{fmtDate(editDate)}}<strong>{{editSelectedSlot ? fmtTime(editSelectedSlot.start_time)+' – '+fmtTime(editSelectedSlot.end_time) : 'Choose a time'}}</strong></span>
              <span v-if="showBookingTotal && (editLockedPrice || editSelectedSlot)" class="be-amount">
                <LockKeyhole v-if="editLockedPrice" :size="14"/>{{editLockedPrice ? 'Price unchanged' : 'New total'}}
                <strong>{{editCurrency}} {{editTotal.toLocaleString(undefined,{minimumFractionDigits:2})}}</strong>
              </span>
            </div>
            <div class="be-buttons">
              <button class="bdm-edit-btn-cancel" :disabled="editBusy" @click="closeEdit">Cancel</button>
              <button class="bdm-edit-btn-save" :disabled="!editReady" @click="saveEdit">
                <Loader v-if="editSaving" :size="16" class="bdm-edit-spin"/><Check v-else :size="16"/>
                {{editSaving ? 'Saving…' : editSaveLabel}}
              </button>
            </div>
          </footer>
        </div>

      </div>
    </div>

    <!-- ── Accept Payment sheet — one place to collect: method chips + pay-online link/QR ── -->
    <div v-if="collectFor" class="bdm-collect-backdrop" @click.self="closeCollect">
      <div class="bdm-collect" role="dialog" aria-modal="true" aria-labelledby="collection-title" v-dialog="closeCollect">
        <div class="bdm-collect-head">
          <span id="collection-title"><CreditCard :size="18" /> Collect payment</span>
          <button type="button" class="bdm-collect-x" @click="closeCollect" aria-label="Close"><X :size="17" /></button>
        </div>

        <div class="bdm-collect-body">
          <template v-if="!collectRowPaid">
            <div class="bdm-collect-amt">
              <div class="bdm-collect-amt-l">Outstanding balance</div>
              <div class="bdm-collect-amt-v">{{ collectFor.currency }} {{ collectAmountFor(collectFor).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</div>
              <div v-if="collectAmountFor(collectFor) !== Number(collectFor.amount)" class="bdm-collect-amt-promo">
                <Tag :size="12" /> Promocode discount already deducted
              </div>
            </div>

            <div class="collection-choices">
              <button type="button" :class="{selected:collectMode==='offline'}" :disabled="(!!payLink && onlineCollection?.status!=='offered') || collectionBusy" @click="collectMode='offline'"><strong>Mark as paid</strong></button>
              <button v-if="qrPayAvailable" type="button" :class="{selected:collectMode==='online'}" @click="collectMode='online'; promoApplied=null; promoCode=''; collectionAmount=onlineCollection?.total_amount ?? Number(collectFor.amount)"><strong><CreditCard :size="18"/>Online payment</strong><small class="collection-fee-tag online">{{ collectionRate }}% Bookboll fee</small><span class="collection-gateway">+ payment gateway fees</span></button>
            </div>
            <template v-if="collectMode==='offline'">
              <label class="collection-label">How was it paid?</label>
              <div class="bdm-collect-methods"><button v-for="m in COLLECT_METHODS" :key="m.value" type="button" class="bdm-collect-method" :class="{on:markMethod===m.value}" :aria-pressed="markMethod===m.value" @click="markMethod=m.value"><CreditCard v-if="m.value==='card'" :size="18"/><Banknote v-else :size="18"/>{{m.label}}</button></div>
                          <!-- Promocode. A booking whose total already carries a discount shows
                 WHICH code was used (read-only) — offering the input again invited
                 double-discounting and read as a bug. Applying a code changes the
                 money collected, so the input is part of ACCEPT_PAYMENTS — read-only
                 roles (Viewer) see an already-applied code but never the apply box. -->
            <button v-if="!existingPromo && !booking.history_readonly" class="bdm-promo-toggle" :aria-expanded="promoOpen" @click="promoOpen=!promoOpen; promoApplied=null; promoCode=''; promoError=''"><Tag :size="16"/>Add a promo code<ChevronDown :size="16" :class="{expanded:promoOpen}"/></button>
            <div v-if="promoOpen && !existingPromo && !booking.history_readonly" class="bdm-promo-block">
              <div class="bdm-promo-header"><Tag :size="14" />{{ existingPromo ? 'Promocode' : 'Apply Promocode' }}</div>
              <div v-if="existingPromo" class="bdm-promo-applied">
                <Check :size="14" />
                <div style="flex:1;min-width:0">
                  <div>
                    <strong>{{ booking?.provider_discount ? 'Provider rewards' : existingPromo.code || 'Promocode' }}</strong> applied
                    <span style="font-weight:600"> — saved {{ currency }} {{ Number(existingPromo.discount_amount || booking?.discount || 0).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</span>
                  </div>
                  <div class="bdm-promo-absorbed">Already included in this booking's total.</div>
                </div>
              </div>
              <div v-else-if="promoApplied" class="bdm-promo-applied">
                <Check :size="14" />
                <div style="flex:1;min-width:0">
                  <div>
                    <strong>{{ promoApplied.code }}</strong>
                    — {{ promoApplied.discount_type === 'percentage' ? `${promoApplied.discount_value}% off` : `${currency} ${promoApplied.discount_value} off` }}
                    <span style="font-weight:600"> (saving {{ currency }} {{ discountAmount.toFixed(2) }})</span>
                  </div>
                  <div class="bdm-promo-absorbed" :class="promoRecipientClass">
                    {{ promoRecipientLabel }}
                  </div>
                </div>
                <button class="bdm-promo-remove" @click="promoApplied = null; promoCode = ''" aria-label="Close"><X :size="13" /></button>
              </div>
              <template v-else-if="can(CAP.ACCEPT_PAYMENTS)">
                <div class="bdm-promo-input-row">
                  <input v-model="promoCode" placeholder="Enter promocode" class="bdm-promo-input" @keyup.enter="applyPromo" />
                  <button class="bdm-btn-promo" :disabled="promoLoading" @click="applyPromo">
                    {{ promoLoading ? '…' : 'Apply' }}
                  </button>
                </div>
                <div v-if="promoError" class="bdm-promo-error"><AlertCircle :size="13" />{{ promoError }}</div>
                <div class="bdm-promo-hint">Enter a valid code to apply a discount to this booking</div>
              </template>
            </div>

            </template>
            <template v-if="collectMode">
              <label class="collection-amount" for="collection-amount">{{collectMode==='offline'?'Amount received':'Amount to collect'}} ({{collectFor.currency}})<input id="collection-amount" v-model="collectionAmount" type="number" inputmode="decimal" min="0" step="any" :disabled="(!!payLink && collectMode==='online') || collectionBusy || markSaving" :aria-invalid="!!collectionError" /></label>
              <div v-if="Number(collectionAmount)>0 && collectionRemaining>0" class="collection-preview"><span>Left to collect on arrival<b>{{collectFor.currency}} {{collectionRemaining.toFixed(2)}}</b></span></div>
              <p v-if="collectionIncrease>0" class="collection-total" role="status">{{collectMode==='offline'?'Recording this payment':'After payment'}} increases the booking total by {{collectFor.currency}} {{collectionIncrease.toFixed(2)}}.</p>
              <p v-if="collectionError" role="alert" class="collection-error">{{collectionError}}</p>
              <button v-if="collectMode==='offline'" type="button" class="bdm-collect-confirm" :disabled="!markMethod || markSaving || !(Number(collectionAmount)>0 || collectAmountFor(collectFor)===0)" @click="markPaid(collectFor.id)">{{markSaving?'Saving…':'Mark '+collectFor.currency+' '+Number(collectionAmount || 0).toFixed(2)+' as paid'}}</button>
            </template>
            <template v-if="collectMode==='online'">
              <button v-if="!payLink" type="button" class="bdm-collect-confirm" :disabled="collectionBusy || !(Number(collectionAmount)>0)" @click="createCollection">{{collectionBusy ? 'Creating…' : 'Create payment link & QR'}}</button>
              <template v-else>
                <div class="bdm-collect-link"><label for="collection-link">Customer payment link</label><input id="collection-link" readonly :value="payLink" aria-label="Payment link" @focus="$event.target.select()" /></div>
                <p v-if="onlineCollection?.booking_count>1" class="collection-total">Combined link · {{onlineCollection.booking_count}} bookings · {{collectFor.currency}} {{Number(onlineCollection.checkout_total_amount).toFixed(2)}} total</p>
                <div class="bdm-collect-link-btns"><a class="bdm-collect-open" :href="payLink" target="_blank" rel="noopener">Open payment</a><button type="button" class="bdm-collect-copy" @click="copyPayLink">{{linkCopied ? 'Copied!' : 'Copy link'}}</button></div>
                <div v-if="payQrImg" class="bdm-collect-qrwrap"><img :src="payQrImg" class="bdm-collect-qr" alt="Scan to pay online"/><p class="bdm-collect-qr-hint">Waiting for payment. This screen updates automatically.</p></div>
                <button type="button" class="collection-close" :disabled="collectionBusy" @click="discardCollection">{{onlineCollection?.booking_count>1 ? `Close combined link (${onlineCollection.booking_count} bookings)` : 'Close link to change amount'}}</button>
              </template>
            </template>
          </template>

          <div v-else class="bdm-collect-done">
            <div class="bdm-collect-done-badge"><Check :size="22" /></div>
            <div class="bdm-collect-done-t">Payment received</div>
            <div class="bdm-collect-done-s">Payment confirmed. Remaining on arrival: {{collectFor.currency}} {{Number(onlineCollection?.remaining_amount ?? 0).toFixed(2)}}.</div>
            <button type="button" class="bdm-collect-confirm" @click="closeCollect">Done</button>
          </div>
        </div>
      </div>
    </div>

  </Teleport>
</template>

<style>
.collection-choices{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:16px 0}.collection-choices button{border:1px solid #d7e1eb;background:#f8fafc;padding:16px 12px;border-radius:12px;text-align:left;color:#183549;cursor:pointer}.collection-choices button.selected{border-color:#2463eb;background:#edf4ff;box-shadow:0 0 0 1px #2463eb}.collection-choices strong,.collection-choices small{display:block}.collection-choices small{margin-top:6px;font-size:12px;line-height:1.4}.collection-amount{display:block;font-weight:600;margin:18px 0 12px}.collection-amount input{display:block;width:100%;box-sizing:border-box;padding:14px;margin-top:8px;border:1px solid #9fb9da;border-radius:10px;font-size:22px}.collection-preview{padding:14px;background:#f0f8f6;border-radius:10px;display:grid;gap:12px;font-size:13px}.collection-preview span{display:flex;justify-content:space-between;gap:16px}.collection-preview small{color:#52677a;line-height:1.5}.collection-total{background:#fff4dd;border-left:3px solid #c18419;padding:12px;font-size:13px;line-height:1.5}.collection-close{background:none;border:0;color:#31567e;text-decoration:underline;font-size:12px;cursor:pointer;padding:12px 0}.collection-error{color:#b42318;background:#fff1ef;padding:12px;border-radius:8px;font-size:13px}.bdm-collect{max-height:90dvh;overflow:auto}.collection-choices button:disabled{opacity:.5;cursor:default}
/* ── Backdrop & Panel ─────────────────────────────────────────────────────── */
.bdm-backdrop {
  position: fixed; inset: 0; background: rgba(15, 23, 42, 0.45);
  z-index: 1000; display: flex; justify-content: flex-end;
  backdrop-filter: blur(2px);
}
.bdm-panel {
  position: relative;
  width: 100%; max-width: 620px; height: 100%;
  background: var(--surface, #ffffff); display: flex; flex-direction: column;
  box-shadow: -8px 0 40px rgba(0,0,0,.18);
  animation: slideInRight .22s cubic-bezier(.22,1,.36,1);
  overflow: hidden;
}
@keyframes slideInRight { from { transform: translateX(40px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }

/* ── Header ──────────────────────────────────────────────────────────────── */
.bdm-header {
  display:flex; align-items:center; gap:12px; padding:16px 20px;
  background:var(--surface); border-bottom:1px solid var(--border); flex:none;
}
.bdm-ticket {
  flex:none; display:grid; place-items:center; width:42px; height:42px;
  background:var(--primary-soft); color:var(--primary-ink); border-radius:13px;
}
.bdm-header-left { display:flex; flex-direction:column; gap:4px; flex:1; min-width:0; overflow-wrap:anywhere }
.bdm-header .bdm-title { margin:0; font-weight:700; font-size:20px; letter-spacing:-.03em; line-height:1.2; color:var(--text) }
.bdm-ref { font-size:12px; line-height:1.4; font-variant-numeric:tabular-nums; color:var(--text-secondary) }
.bdm-header .bdm-primary-edit { background:#2159d8; color:white; border-color:transparent; min-height:40px; font-weight:600; flex:none; gap:7px }
.bdm-header .bdm-primary-edit:hover { background:#1547b9; color:white }
.bdm-close {
  flex:none;
  width: 32px; height: 32px; border-radius: 8px; border: none; background: var(--bg, #f1f5f9);
  display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--text-muted, #64748b);
}
.bdm-close:hover { background: var(--border, #e2e8f0); color: var(--text, #0f172a); }

/* ── Loading ──────────────────────────────────────────────────────────────── */
.bdm-loading {
  flex: 1; display: flex; align-items: center; justify-content: center;
  gap: 10px; color: var(--text-muted, #64748b); font-size: 14px;
}
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

/* ── Body ─────────────────────────────────────────────────────────────────── */
.bdm-body {
  flex:1; min-height:0; overflow:auto; overscroll-behavior:contain;
  padding:16px 18px max(24px,env(safe-area-inset-bottom)); background:var(--bg);
  color:var(--text); overflow-wrap:anywhere; line-height:1.45;
}
.bdm-body > * + * { margin-top:14px }
.bdm-body svg { flex:none }
.bdm-body :is(a,button,summary):focus-visible, .bdm-header button:focus-visible {
  outline:3px solid var(--primary); outline-offset:3px;
}
.bdm-section, .bdm-reservation {
  padding:17px; background:var(--surface); border:1px solid var(--border);
  border-radius:16px; box-shadow:0 2px 4px rgba(14,44,83,.035);
}
.bdm-section-bar, .bdm-price { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px }
.bdm-section-header {
  display:flex; align-items:center; gap:9px; font-size:15px; line-height:1.35;
  font-weight:700; color:var(--text); margin:0; letter-spacing:-.015em;
}
.bdm-section-header > svg:first-child {
  box-sizing:content-box; border-radius:10px; padding:8px;
  color:var(--primary-ink); background:var(--primary-soft);
}
.bdm-section-bar .bdm-section-header > svg { background:var(--positive-bg); color:var(--positive-ink) }
.bdm-section-bar .receipt-tools { margin:0; padding:0 }
.bdm-section-bar .document-trigger { margin:0 }
.bdm-section:has(.bdm-notes-box) .bdm-section-header svg { background:var(--warning-bg); color:var(--warning-ink) }
.bdm-price { padding:14px 0 12px; font-size:13px; color:var(--text-secondary) }
.bdm-price strong { margin-inline-start:7px; color:var(--text); font-size:17px; font-variant-numeric:tabular-nums }
.bdm-view-history {
  margin-left: auto; font-size: 12px; font-weight: 500; color: var(--info-ink, #3b82f6);
  text-decoration: none; text-transform: none; letter-spacing: 0;
}
.bdm-loyalty {
  display:flex; gap:6px; align-items:center; margin:12px 0 0; color:var(--warning-ink);
  font-weight:600; font-size:12px;
}
.bdm-loyalty svg { fill:currentColor }
.bdm-customer .transaction-customer, .bdm-customer .bdm-walkin-card { background:none; border:0; padding:0 }
.bdm-customer .tc-identity .tc-avatar, .bdm-customer .bdm-walkin-title>svg {
  background:color-mix(in srgb,#8853ef 12%,var(--surface));
  color:color-mix(in srgb,#9157ff 74%,var(--text));
}
.bdm-customer .bdm-walkin-title>svg { padding:9px; border-radius:12px; box-sizing:content-box }
.bdm-customer .tc-identity p { display:none }
.bdm-customer .tc-contact span { min-width:0 }
.bdm-customer .tc-records a { background:transparent; color:var(--primary-ink); padding-inline:4px }
.bdm-customer .tc-records { gap:4px 16px; padding-top:6px; margin-bottom:-6px }
.bdm-customer .tc-channels a { flex:1; border-radius:9px; white-space:nowrap }
.bdm-customer .tc-channels .tc-email { background:var(--primary-soft); color:var(--primary-ink) }
.bdm-view-history:hover { text-decoration: underline; }
.bdm-header-left .bdm-back-payment{margin:0;align-self:flex-start;padding:0 0 5px;text-align:left}

/* ── Info grid ────────────────────────────────────────────────────────────── */
.bdm-info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 20px; }
.bdm-info-item { display: flex; flex-direction: column; gap: 4px; }
.bdm-info-label {
  display: flex; align-items: center; gap: 5px;
  font-size: 11px; font-weight: 600; color: var(--text-light, #94a3b8);
  text-transform: uppercase; letter-spacing: .05em;
}
.bdm-info-value { font-size: 13.5px; font-weight: 500; color: var(--text, #0f172a); }
.bdm-cust-link { background: none; border: none; padding: 0; font: inherit; font-weight: 500; color: var(--primary-ink, #0f766e); cursor: pointer; }
.bdm-cust-link:hover { text-decoration: underline; }
.bdm-time-range { display: block; font-size: 12px; color: var(--text-muted, #64748b); margin-top: 2px; }

/* ── Status chips ─────────────────────────────────────────────────────────── */
.bdm-status-chip {
  display:inline-flex; align-items:center; gap:6px; padding:5px 10px;
  border-radius:8px; font-size:12px; line-height:1.4; font-weight:600;
}
.bdm-status-chip.status-confirmed  { background: var(--info-bg, #dbeafe); color: var(--info-ink, #1e40af); }
.bdm-status-chip.status-completed  { background: var(--positive-bg, #d1fae5); color: var(--positive-ink, #065f46); }
.bdm-status-chip.status-cancelled { background:var(--danger-bg,#ffe5e7); color:var(--danger-ink,#b42335) }
.bdm-status-chip.status-pending    { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #92400e); }
.bdm-status-chip.status-paid       { background: var(--positive-bg, #d1fae5); color: var(--positive-ink, #065f46); }
.bdm-status-chip.status-deposit    { background: var(--info-bg, #dbeafe); color: var(--info-ink, #1e40af); }
.bdm-status-chip.status-noshow     { background: var(--danger-bg, #fee2e2); color: var(--danger-ink, #991b1b); }
.bdm-status-chip.status-hold       { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #92400e); }
.bdm-status-chip.status-payout     { background: var(--primary-soft, #ccfbf1); color: var(--primary-ink, #0f766e); }
.bdm-status-chip.status-refunded { background:var(--purple-bg); color:var(--purple-ink) }
.bdm-status-chip.status-skipped    { background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); }
.bdm-status-chip.status-neutral    { background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b); }

/* ── Activity ─────────────────────────────────────────────────────────────── */
.bdm-activity-list, .bdm-empty-state { display: flex; flex-direction: column; gap: 10px; }
.bdm-activity-item { display: flex; gap: 12px; align-items: flex-start; }
.bdm-activity-dot {
  width: 8px; height: 8px; border-radius: 50%; background: #3b82f6;
  margin-top: 4px; flex-shrink: 0;
}
.bdm-activity-dot.tone-paid   { background: #16a34a; }
.bdm-activity-dot.tone-cancel { background: #dc2626; }
.bdm-activity-dot.tone-log    { background: #7c3aed; }
.bdm-activity-dot.tone-muted  { background: #cbd5e1; }
.bdm-activity-text { font-size: 13px; color: var(--text, #0f172a); font-weight: 500; }
.bdm-activity-text.muted { color: var(--text-muted, #64748b); font-weight: 500; }
.bdm-activity-sub { font-size: 12px; color: var(--text-muted, #64748b); margin-top: 1px; }
.bdm-activity-date { font-size: 12px; color: var(--text-light, #94a3b8); margin-top: 2px; }

/* ── Payment cards ────────────────────────────────────────────────────────── */
.bdm-pmt-card {
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
  padding: 12px 14px; margin-bottom: 10px;
}
.bdm-pmt-card:last-child { margin-bottom: 0; }
.bdm-pmt-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; }
.bdm-pmt-type { font-size: 13px; font-weight: 600; color: var(--text, #0f172a); text-transform: capitalize; }
.bdm-pmt-meta { font-size: 12px; color: var(--text-muted, #64748b); margin-bottom: 4px; }
.bdm-pmt-ref { font-size: 11px; color: var(--text-light, #94a3b8); margin-bottom: 6px; font-family: 'SF Mono', Monaco, monospace; }
.bdm-pmt-row { display: flex; justify-content: space-between; align-items: center; }
.bdm-pmt-amount { font-size: 15px; font-weight: 700; color: var(--text, #0f172a); }
.bdm-pmt-date { font-size: 12px; color: var(--text-light, #94a3b8); }

/* Other pending payments (scoped) */

/* Mark paid inline */
.bdm-mark-paid { display: flex; gap: 6px; align-items: center; margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--border, #e2e8f0); flex-wrap: wrap; }
.bdm-btn-mark {
  width: 100%; padding: 8px 14px; border-radius: 8px;
  background: #0f172a; color: #fff; font-size: 13px; font-weight: 600;
  border: none; cursor: pointer; transition: background .15s;
}
.bdm-btn-mark:hover { background: #1e293b; }
.bdm-select-sm {
  padding: 5px 8px; border-radius: 6px; border: 1px solid var(--border, #e2e8f0);
  font-size: 13px; background: var(--surface, #ffffff); color: var(--text, #0f172a);
}
.bdm-btn-confirm {
  display: flex; align-items: center; gap: 5px;
  padding: 6px 14px; border-radius: 6px; background: #16a34a; color: #fff;
  font-size: 13px; font-weight: 600; border: none; cursor: pointer;
}
.bdm-btn-confirm:disabled { opacity: .6; }
.bdm-btn-cancel-sm {
  padding: 6px 10px; border-radius: 6px; background: var(--bg, #f1f5f9); color: var(--text-muted, #64748b);
  font-size: 13px; border: 1px solid var(--border, #e2e8f0); cursor: pointer;
}

/* ── Payment summary ──────────────────────────────────────────────────────── */
.bdm-summary-table { display: flex; flex-direction: column; gap: 0; border: 1px solid var(--border, #e2e8f0); border-radius: 10px; overflow: hidden; margin-bottom: 14px; }
.bdm-summary-row {
  display: flex; justify-content: space-between; align-items: center;
  padding: 10px 14px; font-size: 13.5px; border-bottom: 1px solid var(--border, #f1f5f9);
}
.bdm-summary-row:last-child { border-bottom: none; }
.bdm-summary-row span:first-child { color: var(--text-muted, #64748b); }
.bdm-summary-row span:last-child { font-weight: 500; color: var(--text, #0f172a); }
.total-row { background: var(--surface-hover, #f8fafc); }
.total-row span { font-weight: 700 !important; font-size: 14px !important; color: var(--text, #0f172a) !important; }
.due-row span { font-weight: 800 !important; color: var(--warning-ink, #b45309) !important; }

/* ── Accept Payment sheet ─────────────────────────────────────────────────── */
.bdm-collect-backdrop {
  position: fixed; inset: 0; z-index: 1300; background: rgba(15,23,42,.55);
  display: flex; align-items: center; justify-content: center; padding: 14px;
}
.bdm-collect {
  width: 100%; max-width: 420px; max-height: 92vh; display: flex; flex-direction: column;
  background: var(--surface, #ffffff); border-radius: 18px; box-shadow: 0 24px 64px rgba(15,23,42,.35); overflow: hidden;
}
.bdm-collect-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; border-bottom: 1px solid var(--border, #e2e8f0); flex-shrink: 0;
}
.bdm-collect-head > span { display: inline-flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 800; color: var(--text, #0f172a); }
.bdm-collect-x { background: none; border: none; color: var(--text-muted, #64748b); cursor: pointer; padding: 4px; border-radius: 8px; display: inline-flex; }
.bdm-collect-x:hover { background: var(--bg, #f1f5f9); color: var(--text, #0f172a); }
.bdm-collect-body { padding: 16px; overflow-y: auto; }
.bdm-collect-amt { background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 12px; padding: 12px 14px; margin-bottom: 14px; }
.bdm-collect-amt-l { font-size: 12px; font-weight: 700; color: var(--text-muted, #64748b); text-transform: uppercase; letter-spacing: .03em; }
.bdm-collect-amt-v { font-size: 24px; font-weight: 800; color: var(--primary-ink, #0f766e); margin-top: 2px; }
.bdm-collect-amt-promo { display: inline-flex; align-items: center; gap: 5px; margin-top: 6px; font-size: 12px; font-weight: 700; color: var(--positive-ink, #16a34a); }
.bdm-collect-sub { font-size: 13.5px; font-weight: 700; color: var(--text, #0f172a); margin-bottom: 8px; }
.bdm-collect-methods { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 12px; }
.bdm-collect-method {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  padding: 11px 8px; border: 1.5px solid var(--border, #e2e8f0); border-radius: 11px; background: var(--surface, #ffffff);
  font-size: 13.5px; font-weight: 700; color: var(--text-secondary, #334155); cursor: pointer; transition: all .12s;
}
.bdm-collect-method:hover { border-color: var(--primary, #0f766e); }
.bdm-collect-method.on { border-color: var(--primary, #0f766e); background: var(--primary-soft, #f0fdfa); color: var(--primary-ink, #0f766e); box-shadow: 0 0 0 3px rgba(15,118,110,.12); }
.bdm-collect-confirm {
  width: 100%; padding: 12px; border: none; border-radius: 11px;
  background: #0f172a; color: #fff; font-size: 14px; font-weight: 800; cursor: pointer;
}
.bdm-collect-confirm:hover:not(:disabled) { background: #1e293b; }
.bdm-collect-confirm:disabled { opacity: .5; cursor: not-allowed; }
.bdm-collect-or { display: flex; align-items: center; gap: 10px; margin: 16px 0 12px; color: var(--text-light, #94a3b8); font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
.bdm-collect-or::before, .bdm-collect-or::after { content: ''; flex: 1; height: 1px; background: var(--border, #e2e8f0); }
.bdm-collect-link-l { font-size: 12.5px; font-weight: 700; color: var(--text-secondary, #475569); margin-bottom: 5px; }
.bdm-collect-link input {
  width: 100%; padding: 9px 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
  font-size: 12.5px; color: var(--text-secondary, #334155); background: var(--surface-hover, #f8fafc);
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.bdm-collect-link-btns { display: flex; gap: 8px; margin-top: 8px; }
.bdm-collect-open, .bdm-collect-copy {
  flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  padding: 9px; border-radius: 10px; font-size: 13px; font-weight: 800; cursor: pointer; text-decoration: none;
}
.bdm-collect-open { background: var(--primary, #0f766e); color: #fff; border: 1.5px solid var(--primary, #0f766e); }
.bdm-collect-open:hover { opacity: .92; }
.bdm-collect-copy { background: var(--surface, #ffffff); color: var(--primary-ink, #0f766e); border: 1.5px solid var(--primary, #0f766e); }
.bdm-collect-copy:hover { background: var(--primary-soft, #f0fdfa); }
.bdm-collect-qrwrap { margin-top: 14px; padding: 14px; border: 1.5px dashed var(--primary, #0f766e); border-radius: 14px; text-align: center; background: var(--surface, #ffffff); }
.bdm-collect-qr { width: 200px; height: 200px; max-width: 65vw; border-radius: 10px; }
.bdm-collect-qr-hint { font-size: 12px; color: var(--text-muted, #64748b); line-height: 1.5; margin-top: 6px; }
.bdm-collect-done { text-align: center; padding: 10px 4px 4px; }
.bdm-collect-done-badge { width: 52px; height: 52px; margin: 0 auto 10px; border-radius: 50%; background: var(--positive-bg, #f0fdf4); border: 1.5px solid var(--positive-border, #bbf7d0); color: var(--positive-ink, #15803d); display: flex; align-items: center; justify-content: center; }
.bdm-collect-done-t { font-size: 17px; font-weight: 800; color: var(--text, #0f172a); }
.bdm-collect-done-s { font-size: 13px; color: var(--text-muted, #64748b); margin: 4px 0 16px; }
.discount-row span:last-child { color: var(--positive-ink, #16a34a) !important; }

/* Collect button */
.bdm-collect-block { margin-bottom: 14px; }
.bdm-btn-collect {
  width: 100%; padding: 11px; border-radius: 10px;
  background: #0f172a; color: #fff; font-size: 14px; font-weight: 600;
  border: none; cursor: pointer; transition: background .15s;
}
.bdm-btn-collect:hover { background: #1e293b; }

/* ── Promocode ────────────────────────────────────────────────────────────── */
.bdm-promo-block {
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0); border-radius: 10px; padding: 14px;
}
.bdm-promo-header {
  display: flex; align-items: center; gap: 6px;
  font-size: 13px; font-weight: 600; color: var(--text, #0f172a); margin-bottom: 10px;
}
.bdm-promo-input-row { display: flex; gap: 8px; }
.bdm-promo-input {
  flex: 1; padding: 8px 12px; border: 1px solid var(--border, #e2e8f0); border-radius: 8px;
  font-size: 13px; color: var(--text, #0f172a); background: var(--surface, #ffffff); text-transform: uppercase;
}
.bdm-promo-input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,.12); }
.bdm-btn-promo {
  padding: 8px 16px; border-radius: 8px; background: #3b82f6; color: #fff;
  font-size: 13px; font-weight: 600; border: none; cursor: pointer;
}
.bdm-btn-promo:disabled { opacity: .6; }
.bdm-promo-hint { font-size: 12px; color: var(--text-light, #94a3b8); margin-top: 8px; }

/* Who absorbs the promo cost */
.bdm-promo-absorbed {
  font-size: 11.5px; font-weight: 500; margin-top: 4px;
  display: inline-flex; align-items: center; gap: 4px;
  padding: 2px 7px; border-radius: 99px;
}
.promo-absorbed-bookboll { background: var(--purple-bg, #ede9fe); color: var(--purple-ink, #4f46e5); }
.promo-absorbed-provider  { background: var(--positive-bg, #d1fae5); color: var(--positive-ink, #059669); }
.bdm-promo-error {
  display: flex; align-items: center; gap: 5px;
  font-size: 12px; color: var(--danger-ink, #dc2626); margin-top: 6px;
}
.bdm-promo-applied {
  display: flex; align-items: center; gap: 8px;
  background: var(--positive-bg, #d1fae5); border-radius: 8px; padding: 8px 10px;
  font-size: 13px; color: var(--positive-ink, #065f46);
}
.bdm-promo-remove {
  margin-left: auto; background: none; border: none; cursor: pointer; color: var(--positive-ink, #065f46); padding: 2px;
  display: flex; align-items: center;
}

/* ── Actions ──────────────────────────────────────────────────────────────── */
.bdm-actions-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.bdm-action-btn {
  display: flex; align-items: center; justify-content: center; gap: 7px;
  padding: 10px 14px; border-radius: 10px;
  background: var(--surface-hover, #f8fafc); border: 1px solid var(--border, #e2e8f0);
  font-size: 13px; font-weight: 500; color: var(--text-secondary, #334155); cursor: pointer;
  transition: all .15s;
}
.bdm-action-btn:hover { background: var(--bg, #f1f5f9); border-color: var(--border-strong, #cbd5e1); color: var(--text, #0f172a); }

/* ── Header actions ───────────────────────────────────────────────────────── */
.bdm-cancel-booking{color:var(--danger-ink,#b42318)!important}.bdm-cancel-confirm{background:var(--surface);border-bottom:1px solid var(--border)}.bdm-cancel-confirm h3{margin:0;font-size:16px}.bdm-cancel-confirm p{font-size:13px;line-height:1.6}.bdm-cancel-confirm label{display:grid;gap:8px;font-size:13px}.bdm-cancel-confirm textarea{font:inherit;padding:10px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text)}.bdm-cancel-confirm>div{display:flex;gap:10px;margin-top:14px}
.bdm-edit-btn {
  display: flex; align-items: center; gap: 5px;
  padding: 6px 12px; border-radius: 8px;
  border: 1px solid var(--border, #e2e8f0); background: var(--surface-hover, #f8fafc);
  font-size: 13px; font-weight: 500; color: var(--text-secondary, #374151); cursor: pointer;
  transition: all .15s;
}
.bdm-edit-btn:hover { background: var(--bg, #f1f5f9); border-color: #94a3b8; color: var(--text, #0f172a); }

/* ── Notes ────────────────────────────────────────────────────────────────── */
.bdm-notes-box { white-space:pre-wrap; line-height:1.6; font-size:13px; color:var(--text-secondary); margin-top:10px }

/* Booking editor */
.bdm-edit-overlay {
  position:absolute; inset:0; z-index:2; display:flex; flex-direction:column;
  background:var(--bg); color:var(--text); font-size:14px; line-height:1.45;
  overflow:hidden; overflow-wrap:anywhere; isolation:isolate;
}
.bdm-edit-overlay * { box-sizing:border-box; min-width:0 }
.bdm-edit-overlay svg { flex:none }
.bdm-edit-overlay button {
  display:inline-flex; align-items:center; justify-content:center; gap:7px;
  font:inherit; font-weight:600; font-size:13px; cursor:pointer; color:var(--text);
  border:1px solid var(--border); background:var(--surface); border-radius:9px;
  padding:8px 12px; min-height:38px;
}
.bdm-edit-overlay button:hover:not(:disabled) { background:var(--primary-soft); color:var(--primary-ink) }
.bdm-edit-overlay button:disabled { cursor:not-allowed; opacity:.55 }
.bdm-edit-overlay :focus-visible { outline:3px solid var(--primary); outline-offset:2px }
.bdm-edit-header,.bdm-edit-footer { background:var(--surface); padding:16px 20px; flex:none }
.bdm-edit-header { display:flex; align-items:center; gap:13px; border-bottom:1px solid var(--border) }
.bdm-edit-header .bdm-close { background:var(--bg); padding:6px; width:40px; height:40px }
.bdm-edit-title { font-size:20px; font-weight:700; letter-spacing:-.035em; margin:0; line-height:1.25 }
.bdm-edit-header .bdm-ref { margin-inline-start:auto }
.bdm-edit-body { overflow:auto; flex:1; min-height:0; overscroll-behavior:contain; padding:16px 18px 22px }
.bdm-edit-body > * + * { margin-top:14px }
.be-current {
  isolation:isolate; position:relative; overflow:hidden;
  color:white; background:linear-gradient(116deg,#1038ad,#225ddd 70%,#3985fa);
  padding:17px 26% 17px 18px; border-radius:16px;
}
.be-current > span { display:flex; align-items:center; gap:7px; color:#e6f1ff; font-size:12px; font-weight:600 }
.be-current strong { display:block; margin-top:6px; font-size:17px; line-height:1.4; letter-spacing:-.02em }
.be-current p { margin:4px 0 0; font-size:13px; color:#e6f1ff }
.be-current>svg { position:absolute; z-index:-1; bottom:0; right:0; width:26%; max-width:150px }
.be-card {
  border:1px solid var(--border); border-radius:16px;
  padding:17px; background:var(--surface); box-shadow:0 2px 4px rgb(14 44 83 / 3%);
}
.be-card h3 { margin:0; display:flex; align-items:center; gap:9px; font-size:15px; letter-spacing:-.015em; color:var(--text) }
.be-card h3>svg { box-sizing:content-box; padding:8px; border-radius:10px; background:var(--primary-soft); color:var(--primary-ink) }
.be-customer h3>svg,.be-avatar { background:var(--purple-bg); color:var(--purple-ink) }
.be-details h3>svg { background:var(--positive-bg); color:var(--positive-ink) }
.be-row { display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap }
.bdm-edit-row { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; margin-top:14px }
.bdm-edit-overlay label { display:block; font-size:13px; font-weight:600; color:var(--text-secondary) }
.bdm-edit-overlay :is(.bdm-edit-input,.bdm-edit-textarea,.bdm-edit-select) {
  display:block; width:100%; min-height:42px; padding:9px 10px; margin-top:6px;
  border:1px solid var(--border-strong,var(--border)); border-radius:9px;
  background-color:var(--surface); color:var(--text); font:inherit; font-weight:500;
  text-overflow:ellipsis; resize:vertical;
}
.bdm-edit-overlay select:disabled { background-color:var(--bg); color:var(--text-secondary) }
.bdm-edit-overlay input.be-date { margin:0; width:158px; min-height:38px; padding:6px 9px; font-size:13px; font-weight:600 }
.be-week-head { display:flex; justify-content:space-between; align-items:center; margin:10px 0 6px; font-size:13px }
.be-week-head button { border:0; color:var(--primary-ink); background:var(--primary-soft); padding:7px; min-height:34px; width:36px }
.be-week { display:grid; grid-template-columns:repeat(7,1fr); gap:6px }
.be-week button { flex-direction:column; gap:1px; font-weight:500; font-size:12px; padding:7px 2px; color:var(--text-secondary) }
.be-week strong { font-size:16px; font-variant-numeric:tabular-nums }
.be-time-head { border-top:1px solid var(--border); margin:16px 0 12px; padding-top:16px }
.be-time-head span,.be-card small,.be-notice { font-size:12px; color:var(--text-secondary) }
.be-notice,.bdm-edit-error { display:flex; align-items:center; justify-content:center; flex-wrap:wrap; gap:8px; padding:14px; background:var(--bg); border-radius:9px }
.be-bands { display:flex; gap:3px; padding:4px; margin-bottom:12px; background:var(--bg); border-radius:12px }
.be-bands button { flex:1; border:0; background:none; gap:5px; padding:5px 2px; color:var(--text-secondary); font-size:12px; min-height:34px }
.be-bands button[aria-pressed=true] { background:var(--surface); color:var(--primary-ink); box-shadow:0 1px 4px rgb(14 44 83 / 14%) }
.bdm-edit-slots-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px }
.bdm-edit-slots-grid .bdm-edit-slot { flex-direction:column; gap:1px; font-size:13px; padding:8px 2px; font-variant-numeric:tabular-nums }
.bdm-edit-slot small { font-weight:500 }
.bdm-edit-slots-grid .bdm-edit-slot:disabled { background:var(--bg); color:var(--text-secondary); opacity:.8; border-style:dashed }
.bdm-edit-slot:disabled span { text-decoration:line-through }
.bdm-edit-overlay :is(.be-week,.bdm-edit-slots-grid) button[aria-pressed=true]:enabled,
.bdm-edit-overlay :is(.bdm-edit-btn-save,.bdm-edit-save-customer-btn) {
  background:#2159d8; border-color:#2159d8; color:white;
}
.bdm-edit-overlay .bdm-edit-slot[aria-pressed=true]:enabled small { color:#eef6ff }
.bdm-edit-overlay :is(.bdm-edit-btn-save,.bdm-edit-save-customer-btn):hover:enabled {
  background:#1643af; color:white;
}
.be-customer .bdm-edit-add-link { border:0; font-size:13px; padding:7px 9px; background:var(--primary-soft); color:var(--primary-ink) }
.be-customer .bdm-edit-cust-selected,.be-results .bdm-edit-cust-option {
  display:flex; align-items:center; justify-content:flex-start; text-align:start; gap:10px;
  width:100%; padding:10px; border-radius:10px; background:var(--bg); font-size:14px;
}
.be-customer .bdm-edit-cust-selected,.be-customer .be-search,.be-new,.be-notes { margin-top:13px }
.be-customer :is(.bdm-edit-cust-selected,.bdm-edit-cust-option)>:last-child { margin-inline-start:auto; flex:none }
.be-avatar { display:grid; place-items:center; flex:none; width:34px; height:34px; border-radius:50%; font-size:12px; font-weight:700 }
.be-customer small { display:block; font-weight:500; line-height:1.45 }
.be-search { position:relative }
.be-search>svg { position:absolute; top:50%; inset-inline-start:13px; transform:translateY(-50%) }
.bdm-edit-overlay .be-search .bdm-edit-input { padding-inline-start:38px }
.be-results { display:grid; gap:5px; padding:6px 3px; margin-top:6px; max-height:325px; overflow:auto; overscroll-behavior:contain }
.be-results .bdm-edit-cust-option { background:var(--surface); border:0; border-radius:8px }
.be-new { display:grid; gap:10px }
.be-new label[for=edit-customer-phone] { margin-bottom:-5px }
.be-notes small { font-weight:400; margin-inline-start:5px }
.bdm-edit-footer { border-top:1px solid var(--border); padding:13px 20px max(16px,env(safe-area-inset-bottom)); box-shadow:0 -4px 14px rgb(0 0 0 / 4%) }
.be-summary,.be-buttons { display:flex; align-items:center; justify-content:space-between; gap:10px }
.be-summary { padding-bottom:11px; font-size:12px; color:var(--text-secondary); font-variant-numeric:tabular-nums }
.be-summary svg { vertical-align:-3px; margin-inline-end:6px; color:var(--primary-ink) }
.be-summary strong { display:block; color:var(--text); font-size:14px; padding-top:2px }
.be-amount { text-align:end }
.be-amount svg { color:var(--positive-ink) }
.be-buttons button { min-height:44px; padding:10px 18px }
.bdm-edit-error { justify-content:flex-start; margin-bottom:10px; color:var(--danger-ink); background:var(--danger-bg); font-size:13px; max-height:18dvh; overflow:auto }
@media(max-width:540px) {
  .bdm-edit-body { padding:12px 10px 18px }
  .bdm-edit-header { flex-wrap:wrap; padding:12px; gap:9px }
  .bdm-edit-header .bdm-ref { font-size:11px }
  .bdm-edit-title { font-size:17px }
  .bdm-edit-footer { padding:10px 14px max(12px,env(safe-area-inset-bottom)) }
  .be-current { padding:15px 24% 15px 14px }
  .be-current strong { font-size:15px }
  .be-card { padding:14px }
  .bdm-edit-body > * + * { margin-top:11px }
  .bdm-edit-overlay .bdm-edit-row { grid-template-columns:1fr }
  .bdm-edit-overlay :is(.bdm-edit-input,.bdm-edit-textarea,.bdm-edit-select) { font-size:16px }
  .bdm-edit-overlay input.be-date { width:151px; font-size:14px; min-height:42px }
  .be-week { gap:3px }
  .be-week button { font-size:11px }
  .be-bands button { flex-direction:column; gap:3px; min-height:46px }
  .bdm-edit-overlay .bdm-edit-slots-grid { grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px }
  .be-buttons button { flex:1 0 auto }
  .be-customer .bdm-edit-add-link { min-height:42px }
  .be-week-head button { height:40px; width:40px }
}
@media(max-width:360px) {
  .bdm-edit-overlay .bdm-edit-slots-grid { grid-template-columns:repeat(2,minmax(0,1fr)) }
  .bdm-edit-overlay input.be-date { width:100% }
  .be-bands { flex-wrap:wrap }
  .be-bands button { flex:1 0 43%; flex-direction:row }
  .bdm-edit-header .bdm-ref { display:none }
  .be-summary strong { font-size:13px }
}
@media(max-height:520px) {
  .bdm-edit-header,.bdm-edit-footer { padding-block:6px }
  .be-summary { display:none }
}
.bdm-edit-spin { animation: bdmSpin 1s linear infinite; }
@keyframes bdmSpin { to { transform: rotate(360deg); } }

.bdm-disclosure>summary{cursor:pointer;list-style:none;margin-bottom:0}.bdm-disclosure[open]>summary{margin-bottom:16px}.bdm-disclosure>summary::-webkit-details-marker{display:none}.bdm-disclosure>summary>svg:last-child{margin-left:auto}.bdm-disclosure[open]>summary>svg:last-child{transform:rotate(180deg)}.bdm-panel{width:min(660px,100vw)}
@media(max-width:540px){
 .bdm-header{gap:8px;padding:12px}.bdm-header .bdm-primary-edit,.bdm-header .bdm-close{min-height:44px}
 .bdm-body{padding:12px 10px max(20px, env(safe-area-inset-bottom))}
 .bdm-section{padding:14px}
 .bdm-ticket{display:none}
 .bdm-header .bdm-title{font-size:17px}
 .bdm-header .bdm-primary-edit{padding:8px 10px}
 .bdm-header .bdm-ref{font-size:11px}
 .bdm-body > * + *{margin-top:11px}
 .bdm-body .record-links a,.bdm-body .bdm-action-btn,.bdm-body .bdm-customer-edit{min-height:44px}
 .bdm-walkin-title{flex-wrap:wrap}
 .bdm-cancel-confirm>div{flex-wrap:wrap}
}
/* Phone-first collection: fixed header, one scroll region and no horizontal overflow. */
.bdm-collect-backdrop{padding:20px;box-sizing:border-box}.bdm-collect{display:flex;flex-direction:column;width:min(100%,480px);max-height:calc(100dvh - 40px);overflow:hidden;box-sizing:border-box}.bdm-collect *{box-sizing:border-box}.bdm-collect-head{flex:none}.bdm-collect-body{min-height:0;overflow-y:auto;overscroll-behavior:contain;padding:20px}.bdm-collect input{min-width:0;max-width:100%}.bdm-collect-x{min-height:44px;min-width:44px}.bdm-collect-amt{padding:18px}.bdm-collect-methods{grid-template-columns:repeat(2,minmax(0,1fr));display:grid;gap:8px}.bdm-collect-method{display:flex;align-items:center;justify-content:center;gap:7px;min-height:48px}.collection-choices{grid-template-columns:repeat(2,minmax(0,1fr))}.collection-choices button{min-width:0;padding:14px 12px}.collection-fee-tag{display:inline-block!important;width:fit-content;padding:4px 7px;border-radius:6px;font-size:11px!important;line-height:1.45!important;font-weight:600}.collection-fee-tag.free{color:#087443;background:#dcf7e7}.collection-fee-tag.online{color:#855007;background:#fff0cc}.collection-label{display:block;font-size:13px;font-weight:600;margin:18px 0 8px}.collection-preview b{white-space:nowrap}.bdm-collect-link{margin-top:20px;padding:14px;background:#f3f7fc;border:1px solid #dbe5ef;border-radius:12px;min-width:0}.bdm-collect-link label{display:block;font-size:12px;font-weight:700;color:#40546b;margin-bottom:8px}.bdm-collect-link input{display:block;width:100%;font-size:14px;white-space:nowrap;text-overflow:ellipsis;padding:12px;border:1px solid #c7d8eb;border-radius:8px}.bdm-collect-link-btns>*{min-height:44px;min-width:0;flex:1;display:flex;align-items:center;justify-content:center}.bdm-collect-confirm{min-height:48px;margin-top:16px;white-space:normal}.collection-close{min-height:44px;line-height:1.5}.bdm-collect :focus-visible{outline:2px solid #2463eb;outline-offset:2px}.bdm-walkin-card{border:1px solid var(--border,#dbe4ec);border-radius:14px;padding:18px;background:var(--surface,#fff)}.bdm-walkin-title{display:flex;gap:12px;align-items:center}.bdm-walkin-title>svg{color:#2463eb;flex:none}.bdm-walkin-title strong,.bdm-walkin-title span{display:block}.bdm-walkin-title span{font-size:13px;color:var(--text-secondary);margin-top:5px;overflow-wrap:anywhere}.bdm-invite-tag{display:inline-block;background:#edf4ff;color:#325d96;font-size:12px;border-radius:6px;padding:6px 9px;margin:16px 0}.bdm-invite-tag.failed{background:#fff0ee;color:#b42318}.bdm-invite-actions{display:flex;gap:8px;flex-wrap:wrap}.bdm-invite-actions>*{min-height:44px;padding:10px 14px;border:1px solid #c8d9eb;border-radius:8px;color:#1554be;background:#f2f7ff;cursor:pointer;font-size:13px;text-decoration:none}
@media(max-width:600px){.bdm-collect-backdrop{padding:10px;align-items:center}.bdm-collect{max-height:calc(100dvh - 20px);border-radius:16px;width:100%}.bdm-collect-body{padding:16px;padding-bottom:max(20px,env(safe-area-inset-bottom))}.bdm-collect-head{padding:10px 16px}.bdm-collect input,.bdm-collect select{font-size:16px}.bdm-collect-amt-v{font-size:26px}.bdm-collect-qr{width:180px;height:auto;max-width:100%;aspect-ratio:1}.bdm-promo-input-row{min-width:0}.bdm-promo-input{min-width:0}.bdm-panel{height:100dvh}.bdm-body{min-height:0;overscroll-behavior:contain}}
@media(max-width:360px){.collection-choices{grid-template-columns:1fr}.collection-choices button{display:flex;align-items:center;justify-content:space-between;gap:8px}.collection-choices small{max-width:135px;margin:0}.bdm-collect-body{padding:12px}}
.bdm-reservation { padding:0; overflow:hidden }
.bdm-reservation-head {
  display:flex; align-items:center; justify-content:space-between; gap:8px;
  padding:10px 16px; flex-wrap:wrap;
}
.bdm-reservation-head button,.bdm-customer-edit {
  display:inline-flex; align-items:center; justify-content:center; gap:6px;
  min-height:36px; border:1px solid var(--border); background:var(--surface);
  color:var(--primary-ink); border-radius:9px; padding:6px 10px;
  cursor:pointer; font-size:13px; font-weight:600;
}
.bdm-reservation-head button:hover, .bdm-customer-edit:hover { background:var(--primary-soft) }
.bdm-customer-edit { margin-inline-start:auto; flex:none }
.bdm-court {
  position:relative; isolation:isolate; overflow:hidden;
  padding:20px min(30%,150px) 20px 18px; min-height:96px; box-sizing:border-box; color:white;
  background:linear-gradient(110deg,#1139b4 0%,#1652d0 65%,#3b85fa 100%);
}
.bdm-court-art { position:absolute; z-index:-1; bottom:0; right:0; height:auto; width:31%; max-width:144px }
.bdm-court h3 { margin:0; color:inherit; font-size:20px; font-weight:700; line-height:1.25; letter-spacing:-.025em }
.bdm-court p { display:flex; align-items:flex-start; gap:6px; color:#f1f6ff; font-size:13px; line-height:1.45; margin:8px 0 0 }
.bdm-court p svg { margin-top:1px }
.bdm-reservation-time { display:grid; grid-template-columns:1fr 1.25fr; gap:12px; padding:16px 18px }
.bdm-reservation-time>div { display:flex; gap:10px; align-items:center; color:var(--primary-ink) }
.bdm-reservation-time>div+div { padding-inline-start:18px; border-inline-start:1px solid var(--border) }
.bdm-reservation-time span { font-size:12px; color:var(--text-secondary) }
.bdm-reservation-time strong { display:block; color:var(--text); font-size:14px; margin-top:2px; font-variant-numeric:tabular-nums }
.bdm-recorded { display:flex; align-items:center; gap:7px; color:var(--text-secondary); font-size:12px; padding:0 18px 14px }
.bdm-status-note { display:flex; align-items:flex-start; gap:8px; margin:0; padding:12px 16px; font-size:13px; color:var(--warning-ink); background:var(--warning-bg) }
.bdm-status-note svg { margin-top:2px }
.bdm-cancel-note { background:var(--danger-bg); color:var(--danger-ink) }
.bdm-body .record-links { gap:6px 10px; margin:10px 0 0 }
.bdm-body .record-links a { color:var(--primary-ink); font-size:12px; overflow-wrap:anywhere; min-width:0 }
.bdm-body .bdm-related a { border-radius:8px; padding:7px 10px; background:var(--primary-soft) }
.bdm-payments .bdm-pmt-card { background:var(--bg); border-radius:12px; padding:14px }
.bdm-payments .bdm-pmt-card:has(.status-refunded) .refund-attribution { background:var(--surface); border-color:#935cec }
.bdm-pmt-row,.bdm-pmt-top { flex-wrap:wrap; gap:6px 10px }
.bdm-payments .bdm-pmt-ref { font:inherit; font-size:13px; line-height:1.5; margin:8px 0; color:var(--text-secondary) }
.bdm-payments .bdm-pmt-date,.bdm-activity-list .bdm-activity-date { color:var(--text-secondary); line-height:1.5 }
.bdm-payments .bdm-btn-mark {
  display:flex; align-items:center; justify-content:center; gap:7px;
  background:#067553; min-height:44px; border-radius:9px;
}
.bdm-payments .bdm-btn-mark:hover { background:#005c43 }
.bdm-actions-section { display:flex; flex-wrap:wrap; gap:8px }
.bdm-actions-section .bdm-action-btn { flex:1 0 auto; background:var(--surface); min-height:40px; font-weight:600; color:var(--text) }
.bdm-actions-section .bdm-action-btn:hover { color:var(--primary-ink); background:var(--primary-soft) }
.bdm-actions-section .bdm-cancel-booking, .bdm-body .bdm-cancel-confirm { border-color:color-mix(in srgb,var(--danger-ink) 30%,var(--border)) }
.bdm-actions-section .bdm-cancel-booking:hover, .bdm-body .bdm-cancel-confirm { background:var(--danger-bg) }
.bdm-cancel-confirm:focus { outline:2px solid var(--danger-ink); outline-offset:2px }
.bdm-cancel-confirm textarea { width:100%; min-width:0; box-sizing:border-box }
.bdm-cancel-confirm .bdm-edit-btn { min-height:40px }

.bdm-activity-item>div:last-child { min-width:0 }
@media(max-width:540px) {
  .bdm-reservation-head { padding:10px 12px }
  .bdm-reservation-head button { min-height:44px }
  .bdm-court { padding:16px 26% 16px 14px }
  .bdm-court h3 { font-size:18px }
  .bdm-court-art { width:27% }
  .bdm-reservation-time { padding:14px; gap:8px }
  .bdm-reservation-time>div { flex-direction:column; align-items:flex-start; gap:4px }
  .bdm-reservation-time>div+div { padding-inline-start:12px }
  .bdm-reservation-time strong { font-size:13px }
  .bdm-recorded { padding-inline:14px }
  .bdm-section-bar .document-trigger { font-size:12px; padding:8px; gap:4px; min-height:44px }
  .bdm-section-bar .document-trigger svg:last-child { display:none }
  .bdm-body .tc-records a { min-height:44px }
  .bdm-body .tc-records { gap:4px 8px }
  .bdm-body .bdm-actions-section .bdm-action-btn { min-height:44px }
}
@media(max-width:360px) {
  .bdm-wide-label { display:none }
  .bdm-reservation-head button { min-width:44px }
  .bdm-customer .tc-channels a { flex:auto; padding-inline:6px; font-size:12px }
  .bdm-header .bdm-primary-edit { font-size:13px; padding:8px }
  .bdm-reservation-time { grid-template-columns:1fr }
  .bdm-reservation-time>div { flex-direction:row; align-items:center; gap:10px }
  .bdm-reservation-time>div+div { padding:0; border:0 }
}
@media(prefers-reduced-motion:reduce) { .bdm-panel { animation:none } }
.bdm-promo-toggle{display:flex;align-items:center;gap:8px;width:100%;padding:12px;margin:18px 0 0;border:1px solid var(--border,#dbe4ec);border-radius:9px;background:var(--surface,#fff);color:inherit;cursor:pointer;font-size:13px}.bdm-promo-toggle svg:last-child{margin-left:auto}.bdm-promo-toggle .expanded{transform:rotate(180deg)}.collection-choices strong{display:flex;align-items:center;gap:7px;font-size:14px}.collection-choices strong svg{flex:none}.collection-choices .collection-fee-tag.online{margin-top:10px;white-space:nowrap;padding:5px 8px}.collection-gateway{display:block;margin-top:6px;color:#6b5a39;font-size:11px;line-height:1.4}@media(max-width:360px){.collection-choices button{display:block}.collection-choices .collection-fee-tag.online{max-width:none}.bdm-walkin-title{flex-wrap:wrap}}
</style>

<style scoped>
.bdm-deadline{display:block;font-size:12px;color:#94600c;line-height:1.5;margin-top:5px}
.bdm-collection-notice{display:flex;align-items:flex-start;gap:8px;padding:12px 14px;border:1px solid #b9e2d2;border-radius:10px;background:#edf9f3;color:#176044;font-size:13px;line-height:1.5}.bdm-collection-notice svg{flex:none;margin-top:1px}.bdm-collection-notice.error{background:#fff3ef;color:#a33220;border-color:#f1cabf}.bdm-btn-mark:disabled{opacity:.65;cursor:wait}</style>
