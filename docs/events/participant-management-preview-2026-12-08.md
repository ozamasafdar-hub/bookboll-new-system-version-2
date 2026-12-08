# Event participants and creation — preview acceptance, 8 December 2026

## Delivered behavior

- Creation uses total players and editable already-added count. Unnamed host-added places consume capacity without payments or platform fees. Invitations are sent from participant management after publication.
- Host management shows confirmed/awaiting-payment/removed players, online payments, arrival amounts and refunds. Hosts can add free places, invite them by email/WhatsApp/both, copy a private invitation code/link, remove free players, and remove/refund paid players.
- Invitation claims are single-place and idempotent. Removed invitations cannot be redeemed. Joining a waitlist is free; a released place produces a timed payment offer through the existing email/in-app path and the new WhatsApp job.
- Host removal uses the Bookboll refund policy and reverses host earnings. The original bank-processing costs remain Bookboll's responsibility.
- Creation navigation sits above the card; resumed-draft and reservation notices float at the bottom; expiration replaces the countdown. Price guidance is a tooltip. Deposit must be entered explicitly and cannot exceed the spot price or be below the fee. Photos are optional. Success includes participant management navigation.
- Pending native-currency event earnings appear as **Under process** in the customer account wallet. They remain unavailable until the event ends and backing funds clear.
- Removed the misleading arrival-collection note from game details. Invitation telephone inputs use the existing country selector with regional/browser fallback.

## Railway and real Stripe sandbox evidence

Implementation commit: `955b7315f1723afcea6bafa26ae91eb5213c8664` (plus the validation/empty-invitation follow-up accompanying this report).

Both backend/admin and marketplace deployments of the implementation reached SUCCESS. Tests used isolated private QA events; user-created events were not changed. Stripe Checkout was completed with a sandbox card, and Stripe API amounts were verified afterward.

| Scenario | Payment | Customer paid/refunded | Host credit | Result |
| --- | --- | --- | --- | --- |
| Deposit, QAR 100 spot / QAR 40 deposit / 10% fee | PAY-026310 | QAR 40 / QAR 40 | QAR 30 granted, then QAR 30 reversed | Pass; refund #217 |
| Full online, QAR 100 spot / 10% fee | PAY-026311 | QAR 100 / QAR 100 | QAR 90 under process, then QAR 90 reversed | Pass; refund #218 |

- Deposit roster displayed QAR 40 paid online and QAR 60 due on arrival.
- Host removal was exercised through the actual deployed roster and refund confirmation UI for the deposit case.
- Repeated removal left exactly one refund record and the original refund amount in Stripe for both payments. No remaining spendable or pending host credit survived either refund.
- Deposit processing cost was verified from Stripe: AUD 1.21, allocated to Bookboll. No additional customer payment was created by adding or claiming a free place.
- Deployed-service rollback checks verified repeated invitation claims, removed-code rejection, free waitlisting, and promotion to a reserved payment offer.
- Both email and WhatsApp invitation delivery states were verified as `preview`; waitlist WhatsApp was also blocked from external delivery in preview.

## UI and automated validation

- Mobile 390 × 844 and desktop roster inspected. Mobile forms and checkout had no document horizontal overflow.
- Editable count: 10 total / 3 already added / 7 public places.
- Blank deposit prevented advancement. QAR 21 deposit against QAR 20 price showed an inline error and `aria-invalid=true`. QAR 5 allowed advancement.
- Creation reached checkout with no photos and no participant contact fields.
- Wallet visibly showed QAR 90 Under process and QAR 0 available before refund.
- 57 backend tests / 291 assertions passed across event payments, media ownership, customer credit and event-credit accounting.
- 13 JavaScript tests passed; Vite production build passed.
- Follow-up: 26 event lifecycle tests / 181 assertions and another production build passed after the empty-invitation queue and validation reset refinements.

## Delivery limits and operational notes

Railway preview deliberately blocks real email/WhatsApp delivery. This verifies queue/delivery states, not receipt on a real device. The invitation and waitlist WhatsApp templates in this directory are prepared for Meta approval; approved templates and configured production delivery are required before real WhatsApp messages can be sent.

The preview test runner initially created a queue lock as root. Its two test-owned cache paths were repaired and the runner now executes PHP as `www-data`, matching the application. Invitation handling succeeded afterward. No production permissions or data were changed.

The two sandbox receipts/refunds remain as auditable QA records. This test did not initiate Wise transfers or production money movement.
