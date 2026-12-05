# Bookboll balance wallet revamp plan

Bookboll Balance will use the provider wallet's layout and transaction clearing method. Bookboll calculates each wallet's ownership from its recorded payment and fee agreement. Stripe supplies transaction identity, clearing status and automatic payout membership. A pooled Stripe payout never becomes the balance of either wallet.

Implementation is in progress on the Railway preview branch. The wallet now shares the provider overview, table, drawer and clearing rules. Production transfers remain disabled; preview manual payouts use the existing Wise sandbox gateway. Validation results are recorded separately.

## Income and charges

| Payment source | Provider wallet | Bookboll balance |
| --- | --- | --- |
| External provider booking or membership | Recorded provider share less costs assigned to the provider | Recorded Bookboll fee less costs assigned to Bookboll |
| Bookboll owned venue online payment | No entry or provider share | Full online receipt less Bookboll costs |
| Bookboll owned membership | No provider share | Full receipt less Bookboll costs |
| Own spot event service fee | No provider share | Full service fee less Bookboll costs |
| Provider system fee | One provider deduction | Collected fee only when backed by funds; unpaid fees remain receivables |
| Refund or dispute | Reverse the affected provider entitlement | Reverse the affected Bookboll entitlement |
| Processing fees, dispute fees and FX differences | Assigned here when the payment's saved fee payer is the provider | Assigned here when the saved fee payer is Bookboll |

Historical retained cancellation fees retain their recorded policy and reversal history. Fees assessed on offline payments are not cash receipts. Cash collected at a Bookboll venue does not enter this online wallet unless a separate, verified funding transaction exists.

No second venue share is created for Bookboll owned venues. Reporting can show the venue as the source of income without creating another beneficiary.

## Matching the provider wallet

Reuse its page structure, typography, cards, transaction table, filters, detail drawer, status badges and bank transfer history. Use shared components to prevent the two interfaces drifting.

| Card | Amount and supporting information |
| --- | --- |
| Available for payout | Cleared Bookboll funds, less refunds, charges, reserves and transfers already reserved. No month end restriction. |
| Under process | Bookboll's own net shares still awaiting clearing or a successful Stripe payout. Show “Expected Wednesday [date]” only when supported by availability dates; show unknown amounts separately. |
| Bank transfers | In progress amount and completed amount, clearly separated within one card, with a link to transfer history. |

The main action is **Pay out**. Only a platform superadmin can initiate it. There is no automatic month end payout request for Bookboll. Other permitted platform staff can view the wallet without acquiring transfer permission.

Use **Transactions** and **Payout history** tabs. The transaction drawer shows source payment, booking or membership, recorded gross amount, Bookboll entitlement, deductions, refunds, FX adjustments, net amount, clearing status and linked bank transfer. Local system fee deductions do not display misleading Stripe clearing warnings.

## Clearing and Wednesday payouts

1. Record the receipt and calculate its owner allocations using Bookboll's saved agreement. Keep original currency and settlement currency distinct.
2. Link each receipt to its Stripe charge and balance transaction ID. Do not infer an allocation from the pooled payout amount.
3. Track the transaction through under process, available in Stripe, and included in an automatic payout.
4. Use Stripe's complete payout itemization to identify the transactions included. Release the Bookboll-calculated net entitlement only after the linked payout reports success. The same evidence can release the provider-calculated entitlement in its separate wallet.
5. Leave delayed, failed, incomplete or unmatched transactions under process. Wednesday is the configured schedule and forecast, not a timer that makes funds available.
6. Reconcile pooled amounts against bank statements as an accounting control. This check verifies the pool; it must never replace ownership calculations or credit the full deposit to Bookboll.

Replace the current Bookboll-only manual Wise deposit requirement for ordinary release with the same verified Stripe transaction/payout status path used by provider wallets. Keep Wise statement matching as a separate reconciliation check and review flag.

A payout containing several providers, Bookboll fees, Bookboll owned receipts and refunds remains one processor transfer. Each linked receipt releases its own net ledger allocation, exactly once.

For example, before processing costs, a 100 payment with a saved 90 provider / 10 Bookboll split and a 100 Bookboll-owned payment give the provider 90 and Bookboll 110. Their inclusion in the same Stripe payout changes their clearing state; it does not change those allocations or credit 200 to Bookboll. Costs are then attributed once to the recorded payer.

Both marketplace and provider-site payments use this rule. Staff-created online bookings and membership renewals use the same receipt allocation and clearing path; a different checkout origin must not create a second accounting policy.

## Manual bank transfers

A superadmin chooses the amount and receiving bank account, reviews the transfer and confirms. Immediately reserve the requested amount so two requests cannot spend it twice. Refresh relevant clearing and reversal evidence before accepting the request; reject amounts above the currently available balance.

Use the existing Wise transfer workflow and idempotency keys. Track awaiting action, processing, sent, failed and returned states. Record a transfer as sent only from confirmed transfer evidence. A failed request releases its reservation once; a returned transfer credits only the confirmed returned amount. Transfer fees remain Bookboll expenses.

Provider monthly payout scheduling remains unchanged.

## Refunds and disputes

Keep original receipts immutable and append linked reversals. Update wallet amounts, customer financial status and member dues from the same recorded evidence.

Deduct a refund or unresolved dispute before allowing another payout, including when its original revenue was transferred previously. A negative balance carries forward and is offset by later receipts. Never hide a debt by clamping the ledger balance to zero.

Processing and dispute fees follow the payment's original fee payer. FX gains and losses use that same payer. Restoring a won dispute restores only the principal and fees actually returned; it does not assume Stripe returned its dispute fee.

When the payment funding a collected system fee is refunded, reclassify unsupported company cash back to a receivable without charging the provider twice. Later funded receipts can settle that receivable.

## Delivery sequence

1. Finish and verify the current refund, dispute, system fee, FX and pooled payout fixes.
2. Extract shared clearing projections and wallet presentation components from the provider wallet.
3. Build Bookboll ownership projections for fees and wholly owned receipts; prevent provider allocations for Bookboll owned venues.
4. Backfill charge and balance transaction links from verifiable records. Quarantine unknown or simulated references; preserve historic ledger entries.
5. Add Bookboll status based availability, the three cards, transaction drawer and manual payout action.
6. Reconcile old and new projections in read only comparison before enabling withdrawals. Carry forward existing company transfers, reservations and historical adjustments once.
7. Test in Railway preview, then review the concrete changes before any production rollout.

## Provider wallet parity and rollout

Build a shared wallet overview, transaction list, detail drawer and transfer history around one presentation contract. Supply separate provider and Bookboll ownership projections; do not duplicate the payment-to-payout matching logic. Keep the provider's monthly request scheduler outside the shared components so it cannot create Bookboll payout requests.

The Bookboll detail drawer must reconcile its headline amount to visible income, fee, refund, dispute and FX lines. Link each item to the original payment and booking, membership or event. Display the original currency alongside the recorded settlement currency without adding different currencies together.

Before switching the Bookboll page, compare both projections against existing receipts, original fee agreements, posted transfers, reservations, returns and migration adjustments. Investigate every difference; do not overwrite historical ledger entries to make totals match. Enable read-only preview first, then manual payout initiation after parity and permission checks pass. Retain a rollback switch for the interface while keeping an immutable ledger history.

## Acceptance checks

- One pooled payout releases the correct separate amounts for multiple providers and Bookboll, with no duplicate income.
- Bookboll owned full payments and deposits credit only Bookboll.
- Pending, delayed, failed and replacement payouts produce correct eligibility without calendar based release.
- Duplicate and out of order events do not change totals twice; incomplete pagination never releases money.
- Full and partial refunds work before and after clearing and after a manual bank transfer.
- Membership reversals update received balances and affected access periods.
- Disputes, fee returns and FX gains or losses conserve processor net money across both ownership ledgers.
- Offline system fees remain receivables until collected; refunded funding reverses collection once.
- Currency rounding, shared charges, concurrent withdrawals and negative balances are covered.
- Only superadmins can transfer Bookboll funds; transfer retries cannot send twice.
- Preview evidence distinguishes rollback fixtures, actual Stripe sandbox checks and any untested live bank transfer behavior.

## Implementation and verification — 6 December 2026

Implemented on Railway preview with shared wallet overview, table and transaction drawer components. Bookboll now has Available for payout, Under process, and Bank transfers cards. Provider monthly scheduling remains separate; company withdrawals require a superadmin's manual request.

The company projection includes saved fee allocations for external providers and full online receipts for Bookboll-owned services, less the costs assigned to Bookboll. Stripe charge and balance-transaction identity plus successful automatic-payout membership control clearing. Neither the pooled payout amount nor the calendar manufactures company income. Verified historical Wise deposits can supply equivalent clearing evidence without posting income twice.

Original receipts and legacy audit entries remain intact. Principal reversals, original processing costs, dispute fees, collected system fees, transfer debits and returns have separate accounting treatment. Positive FX adjustments await their own clearing proof; negative adjustments reduce spendable funds immediately. Negative balances remain visible and offset future receipts.

Manual payout review refreshes payment evidence and checks entitlement before requesting a quote. Confirmation locks the shared pool, rechecks the balance and reserves the amount. Company and provider requests cannot independently reserve the same Wise cash. Persisted transfer and funding keys prevent duplicate sends. A selected bank does not create an opening credit in the recorded wallet.

### Verified

- Broad local accounting regression: 1,025 tests and 46,267 assertions passed.
- Final company payout suite after the bank-selection audit fix: 105 tests and 666 assertions passed.
- Admin production build passed.
- Railway deployment ran 38 existing accounting assertions and 44 new company-wallet assertions. All fixtures rolled back; these checks made no external API calls.
- The company verifier covers 15 combinations of module, origin and ownership, pooled clearing, incomplete/failed clearing, partial/full reversals, restored principal, dispute expense, manual reservation, single debit, replay and confirmed return with retained transfer fee.
- All 92 preview statement rows reconciled: 85 confirmed receipts, six unverified receipts and one separate dispute-fee entry. No duplicate statement keys or unexplained allocation differences.
- Recorded net AUD 210.89 equals AUD 245.68 under process minus AUD 34.79 of recoverable costs. Available for payout remains AUD 0.00. The costs comprise AUD 25.00 dispute expense and AUD 9.79 processing costs; they are not an unexplained missing amount.
- Existing Stripe sandbox refund records 24165 and 24179 were refreshed through the deployed API and remain succeeded. Membership received balances, cancelled booking financial flags, Bookboll-owned classification and historical cancellation-fee presentation still pass.
- Desktop/mobile company layout and the provider overview, statement and historical-fee drawer were inspected in the actual preview browser.
- The company bank-selection endpoint exposed an audit-ID error during deployed testing. It was fixed, and repeated bank selection now has regression coverage without creating company funds.
- Final deployed commit f1872402 (Railway deployment 939a896f-76a7-4e39-82a5-7ac23d1dbf75) is healthy. Both rollback verification suites passed again.
- The deployed recorded-wallet quote rejected AUD 10.00 with HTTP 422 because its available balance was zero. Bank selection succeeded first, and the temporary QA bank was removed afterward.
- Repeated confirmation of the actual Wise sandbox transfer reused external ID 2150134406 and retained exactly one AUD 10.00 reservation.

### External test boundary

Wise sandbox transfer 22 / 2150134406 was created for AUD 10.00. Wise requires account-holder authorization to fund it; its external state is incoming_payment_waiting, with no completed funding payment. The application keeps the amount reserved, creates no sent debit, and rejects the sandbox status-advance request until funding is proven.

The sent/returned lifecycle passed automated gateway tests and Railway rollback accounting checks. An actual Wise sandbox sent/returned lifecycle remains pending funding authorization. The recorded company wallet has no cleared funds, so a successful recorded-wallet bank transfer cannot honestly be demonstrated with its current receipts. No fake Stripe clearing or company opening balance was added to enable one.

Production money movement remains disabled. Preview permissions do not constitute production rollout approval.
