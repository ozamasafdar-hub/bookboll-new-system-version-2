export const publicFeeTypes = [
  { key: 'facility', label: 'Marketplace bookings', basis: 'Venue bookings on Bookboll' },
  { key: 'program', label: 'Marketplace memberships', basis: 'Every paid enrolment and renewal on Bookboll' },
  { key: 'site', label: 'Your website', basis: 'Bookings, memberships and dashboard membership links or QR codes' },
  { key: 'booking_offline', label: 'Staff offline', basis: 'Staff-created bookings and membership payments collected offline' },
]
export const formatFee = value => value == null || value === '' || !Number.isFinite(Number(value)) ? '—' : Number(value) + '%'
