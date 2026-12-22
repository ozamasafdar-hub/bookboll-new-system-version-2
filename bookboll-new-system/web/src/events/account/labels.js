import { appLang } from '../../lib/autoTranslate.js'
import { formatServiceMoney } from '../../lib/customerTerms.js'
import { computed } from 'vue'

export const arabic = computed(() => appLang.value === 'ar')
export const t = (en,ar) => arabic.value ? ar : en
export const local = path => (arabic.value ? '/ar' : '') + path
export const money = (amount, currency) => amount == null || !/^[A-Z]{3}$/.test(currency || '')
  ? t('Unavailable','غير متوفر') : formatServiceMoney(amount,currency)
export const sum = (rows,key) => {
  const grouped = new Map()
  for (const r of rows) {
    if (r[key]==null) return t('Unavailable','غير متوفر')
    grouped.set(r.currency,(grouped.get(r.currency)||0)+r[key])
  }
  return Array.from(grouped,([currency,value])=>money(value,currency)).join(' + ')
}
export const label = key => ({
  upcoming:['Upcoming','القادمة'],past:['Past','السابقة'],cancelled:['Cancelled','ملغاة'],canceled:['Cancelled','ملغاة'],
  all:['All','الكل'],booked:['I booked','حجزتها'],hosting:['Hosting','أستضيفها'],joined:['Joined','انضممت إليها'],
  events:['Events','الفعاليات'], bookings:['Bookings','الحجوزات'],confirmed:['Confirmed','مؤكد'],completed:['Completed','مكتمل'],
  pending:['Pending confirmation','بانتظار التأكيد'],partial:['Deposit paid','تم دفع العربون'],paid:['Paid in full','مدفوع بالكامل'],
  refunded:['Refunded','تم استرداد المبلغ'],refund_pending:['Refund pending','بانتظار الاسترداد'],skipped:['Payment skipped','تم تخطي الدفع'],
  accepted:['Joined','تم الانضمام'],rejected:['Not accepted','لم تتم الموافقة'],declined:['Declined','مرفوض'],
  payment_pending:['Payment needed','الدفع مطلوب'],waitlisted:['Waitlisted','في قائمة الانتظار'],expired:['Expired','منتهي الصلاحية'],
  removed:['Removed by Bookboll','أزالها بوكبول'],left:['Left event','غادرت الفعالية'],withdrawn:['Withdrawn','تم السحب'],
  open:['Open','مفتوح'], full:['Full','مكتملة العدد'],archived:['Ended','انتهت'],closed:['Closed','مغلق'],
  online:['Online','عبر الإنترنت'],cash:['Cash','نقدًا'],account_credit:['Booking credit','رصيد الحجز'],
  receipt:['Receipt','إيصال'],invoice:['Invoice','فاتورة'],payment:['Receipt','إيصال'],multiple:['Mixed status','حالات متعددة'],
}[key]?.[arabic.value?1:0] || key?.replaceAll('_',' '))
export function paymentLabel(r) {
  if (r.payment_status==='pending') {
    if (r.period==='cancelled') return label('cancelled')
    return r.paymentMethod==='cash_on_arrival' ? t('Pay on arrival','الدفع عند الوصول') : t('Payment pending','بانتظار الدفع')
  }
  return label(r.payment_status)
}
export const statusTone = status =>
  ['cancelled','canceled','removed','rejected','expired','declined'].includes(status) ? 'red'
  : ['pending','payment_pending','waitlisted','partial','refund_pending'].includes(status) ? 'amber'
  : ['confirmed','paid','accepted','open'].includes(status) ? 'green' : 'blue'
