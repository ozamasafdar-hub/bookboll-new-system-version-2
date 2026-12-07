# Booking and membership checkout acceptance — 7 December 2026

## Scope and deployment

Railway preview, Stripe sandbox only. Customer browser tests used the marketplace and the provider-branded preview storefront (`b=qa-self-transfer-20261117`). No production charges, payouts, business approvals, or fee settings were changed.

Recovery fix: `2f88078df4e4300dee10477a7d30a55cc0b319a3`.
Backend deployment: `d6a887f3-7415-4f58-b422-8a8395bc11ad`, verified SUCCESS.

## Completed purchases

All four purchases charged QAR 100 through the actual hosted Stripe sandbox checkout and returned to a successful customer screen.

| Customer journey | Receipt | Completed record | Result |
| --- | --- | --- | --- |
| Marketplace booking, Bookboll-owned venue | PAY-025654 | Booking 21098 / BKN_2026_12_00038 | Confirmed, paid, QAR 0 due |
| Provider-site booking | PAY-025655 | Booking 21099 / BKN_2026_12_00039 | Confirmed, paid, QAR 0 due; provider branding retained |
| Marketplace membership, Bookboll-owned programme | PAY-025652 | Collection 754 / member 704 | Active, five visits, four-week access |
| Provider-site membership | PAY-025653 | Collection 755 / member 705 | Active, five visits; provider branding retained |

Provider membership checkout was cancelled, reopened, declined with Stripe's test card, then successfully retried. It reused the same checkout session and produced one payment and one membership receipt. Reloading the paid receipt did not duplicate the payment or wallet entries.

## Settlement reconciliation

Amounts below are AUD settlement amounts, independently compared with Stripe's charge balance transaction.

| Receipt | Gross | Stripe fee | Provider wallet net | Bookboll wallet net |
| --- | ---: | ---: | ---: | ---: |
| PAY-025652 | 41.61 | 2.59 | 0.00 | 39.02 |
| PAY-025653 | 41.62 | 2.59 | 34.87 | 4.16 |
| PAY-025654 | 41.62 | 2.59 | 0.00 | 39.03 |
| PAY-025655 | 41.62 | 2.59 | 34.87 | 4.16 |

For each receipt, provider net + Bookboll net = Stripe gross − Stripe fee, exactly. Each charge was captured once and has one local receipt. Bookboll-owned purchases created no provider-wallet entries. All new funds stayed unavailable for payout pending settlement evidence. The one-cent difference between two gross settlements is the actual per-charge Stripe conversion, not an application rounding adjustment.

## Issue fixed

The cancelled membership receipt told customers to return to the original payment link but provided no way to do so. It now offers **Resume payment**, reusing the existing Stripe session through the existing validated payment-link route. The customer can also return to My memberships with provider context preserved.

The button only appears for open checkouts with a trusted HTTPS Stripe URL. It is absent for paid, expired, and unsafe links. The deployed button was followed successfully back to the same QAR 100 Stripe session. Its 390px mobile layout had no horizontal overflow.

## Other validation

- Actual preview API rejected checkout without accepted terms, stale terms fingerprints, and the wrong provider context.
- Inactive membership listings rejected new billing quotes.
- Hidden booking listings returned no public listing detail, as required by the catalogue API contract.
- The unpaid recovery test created one collection, no payment and no member; its Stripe session was explicitly expired after testing.
- 150 backend regression tests passed (2,041 assertions), covering membership plans and instalments, quote acceptance, storefront returns, currencies, booking slots, paid confirmation, payment states and multi-booking settlement.
- 26 frontend checkout/terms/promotion/rewards tests passed.
- Seven focused membership receipt tests passed after the fix (31 assertions; five cases newly added).

## Cleanup and limits

Temporary booking listings 186/187 were hidden. Membership programmes 788/789/811 were deactivated. Financial records were retained as QA evidence; no customer credits were minted or spent in these four purchases.

The browser purchases exercised full card booking payments and one-time membership packs. Recurring membership behaviour, deposits and further payment-state variants were covered by the focused automated regression suite, not by advancing live Stripe billing periods in this run. This validates Railway preview, not production custom domains or live-bank settlement. Preview blocks customer messages, so delivery of the booking email was not asserted despite the confirmation page's generic email wording.
