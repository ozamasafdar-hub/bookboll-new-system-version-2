# Business fees and complimentary plan expiry

Two independent booking rates: marketplace and own website (shared by Free and Premium).
Resolve each as listing → venue → business → city → country → global. Null inherits; zero is a valid override.
Business and venue edits use the reviewed scope workflow in [VENUE_FEE_REVIEW.md](VENUE_FEE_REVIEW.md).
Existing fixed marketplace deposits stay explicit listing overrides for deposit bookings only.
The website tab has its own independent `payment_options.site_deposit_amount` override,
shared by Free and Premium. Zero uses the resolved percentage. Each fixed deposit applies
per booked slot and is capped at that slot's price; full-online payments keep the percentage.
Only superadmin can change either fixed amount. Ordinary provider edits preserve them.
Every booking freezes the rate, source, fee type and monetary split. Historical receipts are never repriced.

## Interface plan

Keep Bookboll's existing font and theme tokens: white #ffffff / navy #172334 surfaces,
ink #102a38, muted #658095, blue #2563eb actions and teal #0d9488 confirmations.
Left aligned settings use two labelled rows rather than pricing cards:

    Booking fees — business name
    Marketplace       [inherit / custom] [15.00 %]
    Own website       [inherit / custom] [10.00 %]
    Applies to Free and Premium. Listing overrides take priority.
    Venue             Marketplace       Own website
    Reason for change [                             ]
                                    Cancel   Save fees

The listing editor keeps its channel switch and money examples. A fixed deposit has its
own labelled amount and per-slot explanation on each channel, distinct from the full-online percentage.
An optional Premium expiry date is adjacent to the complimentary plan choice; the summary
states the last included date and automatic return to Free. Empty means no expiry.

Review: a generic three-plan pricing layout would obscure this task. Use the existing
management dialog and a compact venue rate table so geography and exceptions remain visible.

## Verification and operations

MySQL migration adds nullable override columns; it changes no existing rates or fixed deposits.
Complimentary Premium includes the selected date in Asia/Qatar and returns to Free at the next
midnight. Expiry runs every minute and on business retrieval, with a single audit entry.
An expired grant returns to normal billing, allowing the provider to buy Premium itself.
Active Stripe subscriptions must be resolved before a complimentary grant.

Local validation: 212 fee/account/reporting tests (32,412 assertions); 87 access, website and
report-cache checks (321 assertions); 33 final listing-save and copy checks (146 assertions).
The checkout matrix covers two slots, both channels and methods, both plans and operators,
all geography levels, business/listing overrides, explicit zero and fixed marketplace deposits.
Stripe HTTP is simulated in the MySQL suite; production application validation, snapshots,
settlement and analytics run normally. Frontend checks and the dashboard production build pass.

The 11v11 Al Waab listing was inspected read-only on Railway: QAR 350 base price,
QAR 100 fixed deposit, inherited marketplace percentage. The mismatch was the editor's
percentage-only example and its reset-to-zero save payload. Both are corrected.

Railway QA verified business overrides, zero listing overrides, preserved fixed deposits,
provider permission denials, dated complimentary Premium and unchanged historical payment
totals. Temporary changes were limited to QA business 25 / venue 24 / listing 68; original
settings were restored. Browser verification also caught a missing API import that prevented
the payout readiness check from opening external-business listing editors; this is repaired.

Website fixed deposits: 192 MySQL checkout, reporting, promotion, permission and listing
regressions pass (32,230 assertions), including different fixed amounts on the two channels,
both plans/operators, and saved splits after later edits. Customer checkout and conversion
checks pass; both storefront and dashboard production builds pass. No new migration is needed
for the website amount: it uses the existing MySQL JSON payment-options column.
