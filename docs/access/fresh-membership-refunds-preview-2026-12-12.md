# Fresh membership refunds on preview — 12 December 2026

## Result

Both new membership purchases were paid through Stripe's test Checkout and then refunded through the normal preview API. **51 accounting assertions passed**, including customer credit, provider deductions, owed balances, Bookboll funding, membership ledger reconciliation and replay safety. No application changes were needed.

This is fresh refund execution, not a replay of the older membership fixtures. Payments **29284** and **29285** each collected **QAR 100.00**. Stripe's verified settlement was **AUD 42.04** per payment, including **AUD 2.61** of gateway/conversion/tax costs. No synthetic settlement or bank-arrival evidence was injected.

## Provider membership

Program 2415, member 2126, payment 29284. The provider owner initiated the refund, so the platform fee was retained.

| Check | Before refund | After refund |
| --- | ---: | ---: |
| Customer available credit (QAR) | 800.00 | 900.00 |
| Provider wallet total (AUD) | 1,660.91 | 1,618.87 |
| Provider processing funds (AUD) | 1,817.40 | 1,782.17 |
| Provider owed (AUD) | 156.49 | 163.30 |
| Bookboll available funds (AUD) | 268.87 | 262.06 |

The provider deduction was **AUD 42.04**. It removed the sale's **AUD 35.23** net processing proceeds and increased owed by **AUD 6.81**: the retained **AUD 4.20 platform fee** plus **AUD 2.61 gateway cost**. The provider already had no cleared funds, so Bookboll advanced the AUD 6.81 shortfall and recorded the matching provider repayment obligation. The advance and repayment postings net to zero in the provider ledger; they do not erase the refund liability. Bookboll retained its original AUD 4.20 commission allocation.

Customer credit **169**, refund **470**, became immediately usable for **QAR 100.00**, backed by AUD 42.04. There was exactly one new credit record.

## Bookboll membership

Program 2416, member 2127, payment 29285. A platform admin initiated the refund for Bookboll's own membership.

| Check | Before refund | After refund |
| --- | ---: | ---: |
| Customer available credit (QAR) | 900.00 | 1,000.00 |
| Bookboll available funds (AUD) | 262.06 | 259.45 |
| Bookboll processing funds (AUD) | 1,135.23 | 1,095.80 |
| Bookboll owed (AUD) | 0.00 | 0.00 |
| Provider owed (AUD) | 163.30 | 163.30 |

The full **AUD 42.04 principal** was reversed from Bookboll's sale allocation. This removed **AUD 39.43** from processing earnings and charged **AUD 2.61** against available funds, leaving the original gateway cost with Bookboll. Its resulting receipt allocation is **-AUD 2.61**. The provider wallet was unchanged.

Customer credit **170**, refund **471**, became immediately usable for **QAR 100.00**, backed by AUD 42.04. Bookboll had enough available funds, so its owed balance correctly remained zero. This run does not simulate an underfunded Bookboll wallet or an already-paid-out membership sale.

## Shared checks and cleanup

For both memberships, received amounts changed from QAR 100 to zero, the invoice balance returned to QAR 100, and effective access became paused. Repeating each refund changed neither credit IDs/balances nor provider entries or Bookboll balances. No bank-conversion records were created.

All three mobile screens passed at 390 × 844: provider membership details, Bookboll membership details and the customer credit wallet. No horizontal overflow or JavaScript errors were detected. The customer wallet displayed QAR 1,000.00 available.

Both temporary programs are inactive and ineligible. Provider member 2126 is cancelled; Bookboll member 2127 retains its enrolment record with access paused after refund. Manual prepaid-pass cancellation is restricted by the enrolment policy, so the audit record was preserved. A final API reconciliation confirmed that cleanup changed none of the customer credit, provider wallet or Bookboll balances. Financial records and credits remain available for audit.

These are preview sandbox purchases and credit refunds. No real customer messages, bank payouts or Stripe bank refunds were sent. No application deployment was necessary.

Evidence: [verification results](evidence/fresh-membership-refunds-2026-12-12/verification.json).

Additional evidence: [mobile checks](evidence/fresh-membership-refunds-2026-12-12/mobile.json), [cleanup reconciliation](evidence/fresh-membership-refunds-2026-12-12/cleanup.json), [customer wallet](evidence/fresh-membership-refunds-2026-12-12/customer-credit-mobile.png), [provider membership](evidence/fresh-membership-refunds-2026-12-12/provider-refunded-mobile.png), [Bookboll membership](evidence/fresh-membership-refunds-2026-12-12/bookboll-refunded-mobile.png).
