export const publicFeeTypes = [
  { key: 'facility', label: 'Marketplace bookings', basis: 'Venue bookings on Bookboll' },
  { key: 'program', label: 'Marketplace memberships', basis: 'Every paid enrolment and renewal on Bookboll' },
  { key: 'site', label: 'Your website', basis: 'Bookings and memberships on your website' },
  { key: 'booking_collection', label: 'Booking links', basis: 'Online booking payments collected through the dashboard' },
  { key: 'membership_collection', label: 'Membership links', basis: 'Membership payments collected by dashboard link or QR code' },
]
export const formatFee = value => value == null || value === '' || !Number.isFinite(Number(value)) ? '—' : Number(value) + '%'
