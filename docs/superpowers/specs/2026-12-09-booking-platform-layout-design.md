# Care Hospital: booking-platform layout (owner's UI prompt): design

**Date:** 2026-12-09 · **Branch:** `claude/adoring-newton-cvee8p`
**Source:** the owner's uploaded prompt "Care Hospital website (layout modelled on the reference screenshots)".
It replaces the "large-hospital layout" spec of the same day (that plan was stopped before any of it shipped).

## Intent

The owner wants the whole site laid out like a large healthcare booking platform: a white sticky nav,
a joined search bar with popular searches, service tiles, specialty circles, photo-card carousels,
doctor cards with fee and next slot, a sticky booking panel on the profile, test cards, a night
24-hour OPD band and a six-column night footer. Brand stays Care Hospital: the existing colour tokens,
fonts, logo and our own words. Layout, spacing, information structure and interaction patterns only;
no other brand's logo, name, illustrations, wording or colours.

## Binding rules

- **Tokens:** colours exactly as today (`--night #0A1A44`, `--ink #0F2557`, `--red #D3121B`, `--paper #FFFFFF`,
  `--mist #F3F6FB`, `--muted #4F5D7A`, `--line #D8E0EE`, `--green #0E7A4D`, `--amber #FFC94A`, IHT gradient
  `#262F8F → #1A7FD4`). New shape tokens: buttons and inputs 4px, cards 8px, image cards and modals 12px;
  `--shadow-card: 0 2px 8px rgb(15 37 87 / .08)`, `--shadow-hover: 0 6px 20px rgb(15 37 87 / .14)`.
  No hex values outside the token block.
- **Red is only for** "Channel a doctor" / "Channel now" / "Book" buttons and emergency elements; at most
  one red button per card. Secondary buttons: white, 1px `--ink` border, `--ink` text. Links `--ink`,
  underline on hover. Status chips: green text on a 10% green tint with a dot.
- **Type:** headings Bricolage Grotesque (H1 44/30px 700, H2 28/22px 600, card title 18/16px 600); body
  Atkinson Hyperlegible Next 16px / 1.6; meta 14px `--muted` only for secondary information (never for
  times, fees or anything a patient must read: those stay ≥16px); small uppercase labels 12px .06em 700
  only for category labels. Sinhala uses Noto Sans Sinhala with line-height 1.8.
- **Grid:** content max-width 1140px, 24px side padding (16px on phones); sections 80px / 48px vertical
  padding; section header = H2 + one grey subtitle line on the left, outline "View all" button on the
  right of the same row; sections alternate white / mist.
- **Truthful content only.** The site shows only services Care Hospital really offers and numbers it can
  count. These parts of the prompt are left out because they would be untrue today; each comes back when
  the hospital offers it: video / online consultation page and "doctors online" counts; Surgeries;
  For Corporates; Login / Sign up for patients; branch / location picker (one hospital); ratings,
  reviews, "verified" ticks, testimonials and trust badges; the mobile app band and store badges;
  "Guaranteed" claims and "patients served" numbers; prices we do not have.
  Their slots are filled with real things: the app band becomes the existing call-back form
  (phone input with "+94"), testimonials are left out, the location field is left out of the search.
- **Unchanged behaviour:** booking flow, My booking, OPD roster, lab reports, health checks, forms,
  admin and portal keep working. Phone-first, works without JavaScript, reduced motion respected,
  tap targets ≥44px, WCAG AA contrast, `assets/js/site.js` < 25 KB gzip, every test and sweep green.
  One language file per language for every string (en.php / si.php).

## Components

- **Nav:** white, 64px, 1px `--line` bottom border, sticky. Left: logo, then links Find doctors · OPD ·
  Lab tests (health-checks.php) · Lab reports · Services. Active link: 3px `--ink` bar under it. Right:
  emergency (red phone icon + number, `tel:`), EN | සිං toggle, a small outline "Doctor sign in" link
  (portal). Phones: the emergency number stays in the bar (icon + number, or icon with the number as its
  label when narrow); a hamburger opens the existing full-height menu sheet.
- **Search bar:** one row, one 1px `--line` outline, search icon, "Search doctors, specialties, tests…",
  a joined submit button; under it "Popular searches:" + text chips built from the specialties in use.
  With JavaScript, typing shows a dropdown grouped Doctors / Specialties / Tests from data embedded in the
  page (no new endpoint), keyboard reachable (arrows, Enter, Esc). Without JavaScript it submits to
  doctors.php?q=.
- **Service tile** (4 on home): white card, 12px radius, photo area on a soft tint (our sample photos or
  an icon on the tint), title 18px, one grey subline; hover lifts 4px with `--shadow-hover`.
- **Specialty circle:** 96px circle with the specialty's line icon on a light tint, label (2 lines max),
  small uppercase "CHANNEL NOW" link to the specialty page. Row of 6 on desktop, swipe row on phones.
- **Photo card carousel:** 4:3 image, 8px radius, title, two grey lines; 4 visible on desktop;
  scroll-snap; round white arrow button on the right edge (desktop), swipe on phones.
- **Doctor card:** round photo or cartoon avatar 64px, name, specialty, experience (only when set),
  qualifications in grey; right: fee (or "Ask at the counter"), green "● On duty today" when true, next
  slot; actions red "Channel now" + outline "View profile".
- **Test card:** icon + package name, included tests in grey ("A, B +3 tests"), price, a red "Book"
  button bottom-right that calls the hospital (`tel:`) when no online booking exists.
- **24-hour OPD band (night):** "24-hour OPD · Walk in any time", amber hotline number (emergency
  phone), green "● Open now" chip, white outline "Get directions" button (map link when set).
- **Quick-access strip (night, doctors page):** icon + label items with thin dividers: Channel a doctor ·
  Lab reports · My booking · Health checks · Health tips · Doctor sign in.
- **Call-back band (mist):** heading, one line, phone input with "+94" prefix and "Call me back"
  (the existing callback form, posting to callback.php).
- **Footer (night):** 6 columns: Care Hospital · For patients · Specialties · For doctors · More ·
  Follow us (social links when set); then centred logo, address, the 24-hour emergency number in amber,
  copyright. The phone band added on 2026-12-08 is folded into this.
- **Bottom bar (phones):** Emergency (red) | Channel (outline).

## Pages

1. **Home:** nav; search bar; 4 service tiles (Channel a doctor · 24-hour OPD · Lab tests and reports ·
   Health checks); "Channel top doctors for any health concern" + View all specialties: specialty circles;
   "Book an appointment for an in-hospital consultation": photo-card carousel of specialties/departments;
   OPD band; "Read health tips from our doctors" (text + See all on the left, 2 post cards on the right:
   image, uppercase category label, title, author when known); call-back band; footer. The 24-hour dial
   and today board move to the OPD page (they stay in the product, out of the home page).
2. **Find doctors (doctors.php):** night hero with our own simple flat line illustration (hospital and
   Kelaniya skyline drawn as inline SVG), H1, subline, search bar, chips; quick-access strip; then the
   results: filter row (specialty, availability today/week, experience, sort) and a count H1
   ("N doctors available at Care Hospital"), vertical list of doctor cards. Two short alternating
   feature sections below the list, only with true statements: how channelling works, with real counts
   (doctors, specialties).
3. **Doctor profile (doctor.php):** header card (photo, name, qualifications, specialty, experience,
   SLMC number when set); tabs Info · Timings (only tabs with content); right sticky booking panel on
   desktop: date strip, session pills, fee, red "Channel now" (the existing booking links); on phones the
   panel follows the header card.
4. **Lab tests (health-checks.php):** "How it works" 3 icons joined by a dotted line (Book → Sample →
   Report online); "Find tests by health concern" circles from the package tags; package test cards.
5. **IHT Academy:** the only page with the IHT gradient (already so); restyle to the new components.
6. **404 (includes/not_found.php):** search bar, mist area with a simple flat illustration on the left,
   "Sorry! This page is no longer available." and an outline button to the home page.
7. **All other pages** (OPD, services, specialty, contact, careers, news, post, gallery, page, check,
   book, booking, reports): inherit the nav, footer, tokens, buttons and cards; no layout rewrite.

## Approaches

- **Tailwind rebuild:** the prompt allows it, but it adds a build step and rewrites working pages; no.
- **Restyle the existing PHP templates with the new tokens and components (chosen):** plain CSS custom
  properties as the prompt allows, reuse data helpers, change templates page by page.

## Left to the builder

Icon per service tile and circle (from `UI_ICONS`), sample photo choice in the preview, exact
illustration drawing, Sinhala wording of new strings (marked for native review).
