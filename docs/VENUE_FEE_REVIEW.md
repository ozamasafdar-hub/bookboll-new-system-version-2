# Venue fee review and landing-page clarity

Design: retain Bookboll's typography, white #ffffff, ink #102a38, pale mint #edf7f2,
marketplace blue #2563eb, website teal #075e54 and muted #658095. Keep settings
left aligned. Use a venue/listing tree for scope, followed by an actual before/after
table. The landing illustration is a compact calendar workspace, with blue and teal
bookings sharing the same court columns; reuse the official Bookboll glyph.

    Fee channels → Default / all children / selected items → Review → Confirm
    Business / venue     Current rate → New rate     Fixed deposit retained

    Marketplace (blue)       Own website (teal)
                  ↓ shared calendar ↓
    Calendar sidebar | Court 1 | Court 2 | Studio | Today's arrivals

Review against the brief: a decorative banner cannot demonstrate a shared calendar.
Use visible times, resource columns, customer names and booking sources instead.
Remove repeated fees from plan cards and the redundant membership placement banner.

Fee precedence is listing → venue → business → city → country → global, independently
for marketplace and website. Null inherits, zero is explicit. Selected-only changes
never alter the parent default. Selecting a whole venue includes its current and
future inheriting listings; selected individual listings get their own overrides.
All-children replaces percentage overrides only for explicitly selected channels.
Fixed deposits remain listing-specific and are disclosed in the review. Historical
booking amounts remain snapshots. API review tokens bind scope, rates, reason and
the complete fee tree; stale review or cross-business selections are rejected.

Validation: 188 MySQL tests / 39,663 assertions cover the hierarchy, both plans and
operators, two-slot deposit/full-online checkouts on both channels, saved payment
and analytics splits, explicit zero, fixed deposits, selected/all/default scopes,
stale review, tampering and unauthorized access. Stripe transport is simulated;
booking, settlement and reporting use the application and isolated MySQL database.
22 admin checks and four public rate-directory checks pass. Admin and business
production builds pass. Desktop and 390px mobile layouts were inspected in-browser.
