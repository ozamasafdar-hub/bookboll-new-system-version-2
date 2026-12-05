# Listing and schedule refinements — December 5, 2026

One shared deposit editor now mirrors the setting across storefronts and persists a shared policy. The fee floor uses the higher channel rate so fixed deposits and default percentages collect the same amount on marketplace and website. Channel commissions and cash permissions remain independent. Existing records retain their historical policy until edited.

The pricing sheet displays 24 hourly rows and keeps precise legacy rules until their hour is edited. Lower prices lower the base and preserve all other cell prices. Undo/redo includes the base. Overflow pastes clip at the sheet edge; cut only clears source cells actually pasted. Clicking a cell selects its price pill without enabling paint mode. Dynamic pricing is always visible; saved prices determine recommendations.

The calendar supports cumulative date selection and Shift-click ranges, including across months. Add change inherits the selected dates. Agenda actions use primary buttons.

Validation:
- 13 pricing/deposit JavaScript tests pass.
- Shared checkout policy feature tests pass (2 tests, 63 assertions) and cover percentage, fixed, inherited defaults, differing channel fees, several booking prices, storefront projections, normalization, round-trip persistence and invalid inputs.
- Existing deposit override and surface/commission regression suites pass (19 tests).
- Admin and marketplace production builds pass.
- Browser checks cover admin and provider, hourly rows, selected pill, lower base and undo/redo, edge paste/cut, shared deposit controls, invalid/red-field feedback, mobile layout and multiple-date transfer into the modal.
- Railway admin and marketplace deployed successfully at 325579c4.
- Actual admin and provider browser saves passed on Railway, including persisted lower base and equal deposit values on reload.
- Public marketplace and website responses matched for 30%, fixed QAR 35 and inherited 20% deposits, despite respective 20%/10% channel fees. Start-time prices remained QAR 100 before 18:30 and QAR 300 afterward.
- Verified the simplified capacity switch, no recommendation modal during editing, and a dynamic-pricing recommendation after save that reopens the relevant section.
- The temporary QA listing (103) was deleted. No customer booking or payment was created. Schedule selection checks did not change existing schedules.
