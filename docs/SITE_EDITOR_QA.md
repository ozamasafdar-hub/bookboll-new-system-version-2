# Site Editor verification — 5 December 2026

## Implemented
- Site Editor navigation and page title; editing panel and real desktop/mobile iframe preview.
- Provider themes: Clubhouse, Spotlight, Studio and Compact. Existing banners, photos and booking data remain available.
- Six palettes and editable Background/Primary hex colours; computed foreground, surface, link, tint and button colours.
- Appearance, Images, Content and Settings controls. Section visibility and order use the existing business site-pages JSON.
- Images and page content remain local edits until Save changes. Saving an unpublished site does not publish it.
- Provider desktop and mobile theme switches removed; marketplace visitor preference remains available.
- Draft preview messages require the configured admin origin, parent frame and matching business. No credentials are transmitted.

## Automated checks
- Admin and marketplace production builds pass.
- Colour tests check all 484 combinations from 22 palette/extreme/mid-tone colours. Body, muted text, links and solid buttons meet at least 4.5:1 contrast; editor/storefront tokens match.
- PHP projection tests: 8 passed, 39 assertions, including default/invalid designs and complete deduplicated section order.
- Existing button-colour test passes.

## Railway browser checks
Used the existing QA provider account and restored its original primary, accent and site-pages settings after testing.
- All four themes preview immediately and save/reload through the public brand response and a separate storefront browser context.
- Backgrounds checked: #151c25, #fff5f8, #f3f6ef and #f4fafb. Body contrast measured above 17:1.
- Invalid hex values disable saving.
- Draft changes do not alter stored settings. Preview rejects messages addressed to another business.
- Saving keeps the existing publication state.
- About content, visibility and section order save together; moving About above the welcome section changes actual storefront order.
- A dark background with a yellow primary retains readable logo initials, email sign-in, Google sign-in and mobile sign-in buttons.
- Provider theme controls are absent from desktop and mobile menus.
- Provider and platform editor views, desktop/mobile preview sizes and a 390px editor viewport checked. No horizontal page overflow.
- Internal admin-dashboard branding controls remain accessible in Settings.
- No browser runtime errors observed in these checks.

## Scope
Provider themes apply to business storefronts. The platform marketplace uses the same editor workspace and colour controls while retaining its catalogue layout.
