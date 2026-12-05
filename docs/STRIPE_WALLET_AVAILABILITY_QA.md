# Stripe-backed provider wallet availability — 5 December 2026

The provider wallet now separates its existing accounting amounts from processor availability evidence.

- **Under process** is the provider share of unreleased receipts. The next Wednesday amount is a forecast from Stripe balance transaction availability dates, not the entire Stripe transaction or pooled bank payout.
- **Monthly payout** includes only released provider earnings, minus recorded debts, refunds, payouts and reservations. It no longer includes expected future clearing.
- Release requires the exact payment charge and balance transaction to match a reconciled, successful automatic Stripe bank payout. Pending, in-transit, failed, canceled, incomplete, manual and unverified transfers cannot release funds.
- Bank arrival can be later than Wednesday. A previously tracked transfer that succeeds late is credited when success is observed, not backdated into a closed month. Historic successful payouts use Stripe's recorded arrival date.
- The Wednesday date is a forecast in STRIPE_PAYOUT_TIMEZONE (UTC by default). It never controls release or changes the Stripe payout schedule.
- Bookboll's original settlement allocations and provider amounts remain the accounting source. Stripe payout totals are neither stored nor used as provider entitlement.

## Reconciliation

New status tables store charge, balance transaction and automatic-payout identities, currency, status, dates and verification timestamps. Financial ledger amounts, event keys and original receipt dates are unchanged. The migration classifies legacy held credits and reversals; immediate costs and payout debits remain separate.

The read-only business-wallets:sync-stripe command runs every five minutes in the normal scheduler and in the preview maintenance loop. Existing charge-cost and membership reconciliation also record clearing evidence. Signed payout webhooks fetch current Stripe state; polling covers missed webhooks. Payout transaction pagination must complete before any release. Replays do not add wallet credits or send money. Connected-account payout webhooks are excluded.

Synthetic QA references and missing processor evidence remain unconfirmed. No fake clearing is added to existing preview records. Existing synthetic payout-fixture generation no longer invents an eligible payout request.

Actual refund costs remain payable once. Membership refunds unwind their held share and move non-returned processing costs into posted deductions without changing net wallet totals.

## Validation

- Backend: 313 tests passed (2,980 assertions); the final atomic-balance change passed 99 focused regression tests (627 assertions). Coverage: own-share allocation; missing and pending status; elapsed-time non-release; automatic payout membership; currency and identity mismatches; incomplete pagination; in-transit, failed and replacement payouts; stale webhook/list snapshots; retries; December/January boundaries; refunds; historical migration preservation; membership clearing; existing bank, fee, authorization and Wise safeguards.
- Frontend: production build and all seven wallet directory tests passed. Desktop (1593×1230) and mobile (390×844) browser checks passed for platform and provider roles.
- Before/after hashes matched for all seven existing preview wallet ledgers: 317 entries. IDs, event keys, types, amounts and linked records were unchanged. Provider access remained scoped to its own business.
- No real payments, refunds, messages or Stripe/Wise transfers are initiated by this change or its validation.

## Stripe references

- [Balance transaction status and availability](https://docs.stripe.com/api/balance_transactions/object)
- [Automatic payout reconciliation and transaction membership](https://docs.stripe.com/payouts/reconciliation)
- [Payout status and delayed failures](https://docs.stripe.com/api/payouts/object)

## Deployment

Railway admin preview deployed commit 7b9d3975 successfully. The first reconciliation refreshed 67 linked charges with zero errors. The next maintenance pass completed without errors.

Wallet 2 retained its AUD 1,374.48 net accounting balance. It now shows AUD 1,433.10 under process, AUD 607.84 forecast for Wednesday 9 December, and AUD 0.00 in December payout; AUD 58.62 of existing posted deductions explains the difference between processing receipts and the net balance. These figures are provider allocations, not pooled Stripe amounts.

The preview Stripe account returned no automatic bank payouts. Consequently no receipts were falsely marked as transferred to Wise. Successful, failed, replacement and delayed automatic payout transitions were verified with controlled API responses in the automated suite, not an actual bank transfer.

Production is not changed; its signed release evidence now requires Stripe clearing, successful payout membership, failed-payout recovery and month-boundary checks.
