# Online wallet security review — 2 December 2026

## Scope

Adversarial review of the business wallet, Bookboll balance, payout approval, bank details, payment collection, refund and settlement paths. Exploit attempts ran against the disposable local MySQL test database with mocked Stripe/Wise gateways. Railway checks are read-only apart from authentication. Real transfers remain disabled.

## Findings and fixes

1. **Unscoped legacy wallet administration (high).** Provider and view-only permissions could reach older wallet administration routes, exposing other wallets and permitting legacy balance/payout mutations. The whole legacy route group now requires an active, unscoped Bookboll administrator and rejects business support sessions. Provider-granted custom permissions cannot satisfy this check.
2. **Revoked access surviving authentication (high).** Inactive users and revoked business staff with old owner links could still reach financial records. Wallet, company-balance and payment routes now reject these accounts before reading or mutating data. A legitimately reassigned platform administrator with only historical business membership remains supported.
3. **Unsafe older payment collection paths (high).** The legacy mark-received, mark-booking-paid and confirm-payment paths could bypass tenant scoping or label manually supplied payments as online. They now use a shared adapter into the current scoped offline collection flow. Stripe identifiers and manual online classification are rejected; cancelled, refunded, already collected and processor-backed receipts cannot be collected. The recorded amount must match the outstanding receipt. Collection records identify the staff member. Old multi-booking collection is refused; bookings are collected separately.
4. **Bank-detail authorization race (high).** Ownership was checked before waiting for the business lock. An owner removed while waiting could still save replacement bank details. Ownership and active-account status are now re-read and locked after obtaining that lock, before any bank fields are written. Existing payout bank snapshots are unchanged.
5. **Financial deadlines changing on metadata updates (high).** MariaDB can implicitly add `ON UPDATE CURRENT_TIMESTAMP` to the first non-null timestamp column. This affected wallet release dates and could affect treasury quote expiry. A migration converts those two deadlines to DATETIME while preserving their stored values. Tests verify that notes/metadata changes cannot change maturity or expiry. The review does not rewrite historical ledger values.
6. **Valid Australian BSB rejected later (low).** The bank form accepted `062-000`, while the transfer path expected six digits. Valid BSBs are now normalized before storage.

## Verification

Release regression: **538 tests passed, 3,662 assertions** across 18 feature suites.

- Reproduced unauthorized legacy wallet access, inactive/revoked access, bank-revocation races, unsafe legacy collection and the BSB mismatch before applying their fixes.
- Checked provider/administrator separation, custom permission escalation, cross-business records and receipts, malformed filters, fabricated online receipts, duplicate collections, amount tampering, cancellation restrictions and normal offline collection.
- Re-ran wallet, settlement, provider Wise, treasury, refund, Stripe gateway, multi-booking settlement, support-session, business-owner and payment-report suites. These also cover repeated/out-of-order events, forged signatures, ambiguous transfer outcomes, payout cancellation/returns and balance reconciliation.
- Compared Railway wallet balances before and after deployment and checked provider scope, unauthorized reads, working financial pages and disabled real transfers.

This is a targeted application review, not a claim that every possible vulnerability has been eliminated. Bank-revocation timing tests use deterministic interleaving; no load or denial-of-service test was run against Railway.
