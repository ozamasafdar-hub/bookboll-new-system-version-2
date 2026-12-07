# Game creation preview verification — 7 December 2026

## Delivered flow

1. Venue and slots: select a listing and its available times.
2. Players: total capacity, confirmed free participants and remaining public places.
3. Price and payments: 20% full-online fee or 30% deposit-mode fee, adjustable deposit, per-seat breakdown and booking-cost coverage warning.
4. Game details: title, description, photos and host contact.
5. Review: venue payment and joiner payment terms shown separately.

The deposit must cover the platform fee and cannot exceed the full spot price. For a QAR 100 seat with a QAR 50 deposit: QAR 30 platform fee, QAR 20 host booking credit, QAR 50 payable directly to the host on arrival. Host credit remains subject to event completion and cleared funding. The coverage suggestion assumes every open spot sells; it is not a profit guarantee.

## Verification

- Local backend: 43 tests, 265 assertions passed across event joins, accounting credit, financial summaries, community hosting and payment summaries.
- Frontend: six marketplace payment/suggestion tests and four admin summary tests passed.
- Marketplace and admin production builds passed; Railway deployed backend and marketplace successfully.
- Railway browser: selected listing 8, 18 December 2026, 18:00–19:00; the server quoted QAR 50. Set ten players and one free guest; confirmed nine public places. Verified deposit split and rejection of a QAR 29 deposit against the QAR 30 fee. Uploaded a photo and reached review successfully.
- Mobile: checked payment cards, earnings breakdown and final review at narrow viewport settings (390 and 320 requested; browser zoom produced 434 and 356 CSS-pixel viewports). No horizontal document overflow. Restored the viewport afterward.
- Railway backend transaction, rolled back after checking: custom-deposit arithmetic, no-payment manual seat reservation, hidden invitation token, suppressed preview delivery, idempotent invitation claim, server venue quote.
- A fully manual game cannot expose free public places if a participant leaves.

The browser test stopped before paying/publishing; it did not create a new Stripe charge. The QA draft was cleared. Preview messages remained suppressed; no real WhatsApp or email delivery is claimed.

## WhatsApp activation

The proposed `bookboll_game_invitation` template is in `game-invitation-template.json`. It is prepared, not submitted or approved by Meta. After approval, configure `WHATSAPP_GAME_INVITATION_TEMPLATE` and `WHATSAPP_GAME_INVITATION_LANGUAGE`. Delivery failures are marked for review rather than blindly retried.
