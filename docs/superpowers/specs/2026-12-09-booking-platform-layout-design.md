# Care Hospital: booking-platform layout (owner's UI prompt): design

**Date:** 2026-12-09, revised 2026-12-13 · **Branch:** `claude/adoring-newton-cvee8p`
**Source:** the owner's uploaded prompt "Care Hospital website (layout modelled on the reference screenshots)".
Replaces the same-day "large-hospital layout" spec (nothing of it shipped).

## Intent

The owner wants the whole site laid out like a large healthcare booking platform, with Care Hospital's
own colours, fonts, logo and words: layout, spacing, information structure and interaction patterns
only; no other brand's logo, name, illustrations, wording or colours.

## What is already done (by other sessions, 2026-12-09 to 12-12)

Lighter hero, popular-search chips under the home search, "What our patients say" slider fed only by
real reviews from Admin → Patient reviews, the sign-in band with a +94 field (patient accounts exist),
verified tick only with an SLMC number, lab test price list with a WhatsApp booking button, phone
bottom bar (Emergency red, Channel outline), "My account" in the header, a 404 page with a search box,
online channelling (book online, pay at reception, Rs. 5,000 incl. medicine). This plan does not redo
any of it.

## Binding rules

- Colours: only the existing tokens in `assets/css/fc-base.css` (`--night #0A1A44`, `--ink #0F2557`,
  `--red #D3121B`, `--paper`, `--mist #F3F6FB`, `--muted #4F5D7A`, `--line #D8E0EE`, `--green #0E7A4D`,
  `--amber #FFC94A`, IHT gradient only on IHT). No new hex values outside the token block.
- New shape tokens may be added (`--shadow-card: 0 2px 8px rgb(15 37 87 / .08)`,
  `--shadow-hover: 0 6px 20px rgb(15 37 87 / .14)`); keep the existing radius tokens.
- Red only on Channel/Book buttons and emergency; at most one red button per card. Secondary buttons
  white with an `--ink` border.
- Section header pattern: H2 + one grey subtitle line on the left, an outline "View all" button on the
  right of the same row.
- Truthful content only. Still left out because untrue today: video consultation, Surgeries,
  For Corporates, branch picker (one hospital), ratings, trust badges, app store badges, "Guaranteed",
  "patients served", invented prices or counts.
- Booking, My booking, OPD, lab, reception, patient accounts, admin and portal keep working. Works without
  JS, reduced motion respected, tap targets ≥44px, WCAG AA, `site.js` < 25 KB gzip, all tests and sweeps
  green. Every new string in en.php and si.php.

## The gaps to build

1. **Home**
   - 4 service tiles under the hero (Channel a doctor · Online channelling · Lab tests and reports ·
     Health checks): white card, icon on a soft tint, title, one grey line; hover lift 4px +
     `--shadow-hover` (no lift under reduced motion). They replace the stacked action list beside the
     board; My booking and Emergency stay reachable (bottom bar, header, board).
   - Specialty circles instead of specialty cards: 96px circle, line icon on a light tint, label (2
     lines max), small uppercase "Channel now" link; row on desktop, swipe row on phones.
   - "Book an appointment for an in-hospital consultation": a photo-card carousel of the specialties
     in use (4:3 image: department photo if set, else icon on tint; title; 2 grey lines: doctor count
     and next clinic); scroll-snap, round arrow button on the right edge on desktop.
   - Health tips: text + "See all" on the left, the 2 latest post cards on the right.
   - Our services list and the IHT block keep their content but use the section-header pattern.
2. **Footer:** six columns: Care Hospital · For patients · Specialties · For doctors · More ·
   Follow us (when social links are set); then centred logo, address, amber 24-hour emergency number,
   copyright. The phone band stays above the columns.
3. **Nav:** active link gets a 3px `--ink` bar under it (instead of the underline).
4. **Search suggestions:** with JS, typing in any site search box shows a dropdown grouped Doctors /
   Specialties / Tests, from data embedded in the page (no new endpoint); arrows, Enter, Esc;
   `role="listbox"`. Without JS the form submits as now.
5. **Find doctors:** a night hero with our own simple flat line illustration (inline SVG, a hospital
   and low skyline), H1, search, chips; a quick-access strip (Channel a doctor · Lab reports ·
   My booking · Health checks · Health tips · My account); a count H1 "N doctors available at Care
   Hospital"; doctor cards as rows on desktop: 64px avatar, name, specialty, experience, qualifications
   in grey; right: fee, "● On duty today" when true, next slot; actions red Channel now (or Call to
   book) + outline View profile. Grid of the same cards on phones.
6. **Doctor profile:** header card; tabs Info · Timings (only tabs with content; no-JS shows both);
   a right sticky booking panel on desktop (date strip, session pills, fee, red Channel now), stacked
   after the header on phones.
7. **Lab tests (health-checks.php):** "How it works" 3 steps joined by a dotted line; "Find tests by
   health concern" circles from the package tags (when packages exist); package cards with tests line,
   price and red Book.
8. **404:** mist area with a simple flat inline-SVG illustration on the left, "Sorry! This page is no
   longer available." and an outline button to the home page, the search box above.

## Approach

Restyle the existing PHP templates and CSS (chosen); no Tailwind, no build step. Reuse the data
helpers and `UI_ICONS`.

## Left to the builder

Icons per tile and circle, illustration drawing, Sinhala wording of new strings (marked for native review).
