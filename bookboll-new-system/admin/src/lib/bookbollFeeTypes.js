// Shared labels for reporting; stored payment allocations remain unchanged.
export const bookbollFeeTypes = [
  ['online_collection_fee', 'Online collection platform fee'],
  ['booking_platform_fee', 'Booking commission platform fee'],
  ['membership_platform_fee', 'Membership commission platform fee'],
  ['retained_refund_fee', 'Retained refund fee'],
  ['event_fee', 'Events fee'],
  ['offline_system_fee', 'Offline booking & membership system fee'],
].map(([value, label]) => ({ value, label }))
export const bookbollFeeLabel = value => bookbollFeeTypes.find(type => type.value === value)?.label || ''
