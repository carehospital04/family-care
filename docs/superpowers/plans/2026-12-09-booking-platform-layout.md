# Booking-platform layout Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restyle the whole Care Hospital site to the owner's booking-platform layout (white nav, joined search, service tiles, specialty circles, photo carousels, doctor cards, sticky booking panel, test cards, OPD band, six-column footer) using only Care Hospital tokens and true content.

**Architecture:** Template + CSS + small vanilla JS changes on the existing PHP site. New shape/type tokens in `assets/css/fc-base.css`; shared components in `assets/css/fc-components.css` and PHP helpers in `includes/ui.php`; page layouts in each page file and `assets/css/fc-pages.css`. No schema change, no build step.

**Tech Stack:** PHP 8, SQLite/MySQL, vanilla CSS custom properties, vanilla JS (`assets/js/site.js`), `php tests/run.php`, `php tools/check-pages.php`, `node tools/ui-check.js`, `node tools/interaction-audit.js --fresh --axe`.

**Spec:** `docs/superpowers/specs/2026-12-09-booking-platform-layout-design.md`

## Global Constraints

- Colours: only the existing tokens (`--night #0A1A44`, `--ink #0F2557`, `--red #D3121B`, `--paper #FFFFFF`, `--mist #F3F6FB`, `--muted #4F5D7A`, `--line #D8E0EE`, `--green #0E7A4D`, `--amber #FFC94A`, IHT gradient `#262F8F → #1A7FD4` on the IHT page/band only). No hex values outside the `:root` token block of `fc-base.css`.
- Shape tokens (Task 1 adds): 4px buttons/inputs, 8px cards, 12px image cards/modals, `--shadow-card: 0 2px 8px rgb(15 37 87 / .08)`, `--shadow-hover: 0 6px 20px rgb(15 37 87 / .14)`; container max-width 1140px, 24px padding (16px phones); section padding 80px desktop / 48px phones.
- Type: H1 44/30px 700, H2 28/22px 600, card title 18/16px 600, body 16px/1.6, meta 14px `--muted` only for secondary info (times, fees, statuses and form text stay ≥16px), uppercase 12px .06em 700 only for category labels; Sinhala line-height 1.8.
- Red only on Channel/Book buttons and emergency; at most one red button per card. Secondary buttons white with 1px `--ink` border.
- Truthful content only: no video consult, surgeries, corporates, patient login, branch picker, ratings, reviews, verified ticks, testimonials, trust badges, app/store badges, "guaranteed", "patients served", or invented prices.
- No other brand's name, logo, illustrations, wording or colours anywhere (code, comments, copy, tests).
- Every new string through `t()` with en + si entries, no duplicate keys. Works without JS; reduced motion respected; tap targets ≥44px; WCAG AA; `gzip -c assets/js/site.js | wc -c` < 25600.
- Booking, My booking, OPD, lab reports, health checks, forms, admin and portal keep working. Change an existing test only where it pins markup this plan deliberately changes, and list each such test in the report.
- `tests/*.php` keep the CLI guard on line 2. Never commit `.superpowers`, `.claude`, `tools/out`, `node_modules`, `uploads/*`. Commit trailers: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01V2tLVqFB7nKNGXsjdPE7kh`.

## Review Focus

1. Sinhala at 320px, 390px, 1024px and 1440px: no horizontal overflow in the new nav, search, tiles, circles, carousels and footer (`scrollWidth <= innerWidth`).
2. No photos uploaded (fresh install): tiles, carousels and cards fall back to icon-on-tint, never a broken image.
3. No JavaScript: search submits to doctors.php, carousels scroll natively, tabs show all panels, dropdown absent.
4. Empty data: no posts, no packages, no specialties with doctors → their sections are left out, no empty headings.
5. Keyboard: the search dropdown (arrows/Enter/Esc), carousel arrows, tabs, and menu sheet are all operable with visible 2px `--ink` focus rings.

---

### Task 1: Tokens, nav, footer, bottom bar, buttons

**Files:** Modify `assets/css/fc-base.css`, `assets/css/fc-components.css`, `includes/header.php`, `includes/footer.php`, `includes/lang/en.php`, `includes/lang/si.php`. Test: `tests/layout_test.php`, `tests/ui_test.php`.

**Interfaces:**
- Produces tokens `--r-btn: 4px`, `--r-card: 8px`, `--r-img: 12px`, `--shadow-card`, `--shadow-hover`, `--wrap: 71.25rem` (1140px), `--section-y` (48px → 80px at ≥64rem); existing `--r-*` names that other CSS uses are re-pointed to these values rather than deleted.
- Produces button classes used by every later task: `.btn` (primary night/ink), `.btn--red` (Channel/Book/emergency), `.btn--line` (white, 1px `--ink` border), `.btn--sm`; `.chip--status` (green dot chip).
- Produces `.section-head` markup: `<div class="section-head"><div><h2>…</h2><p class="section-head__sub">…</p></div><a class="btn btn--line" href="…">View all…</a></div>`.

- [ ] **Step 1: Failing tests** (layout_test.php): `the nav is one white row: logo, Find doctors, OPD, Lab tests, Lab reports, Services, then emergency tel:, the language toggle and "Doctor sign in"`; `the active page's nav link has aria-current="page"`; `the footer has six column headings (Care Hospital, For patients, Specialties, For doctors, More, Follow us when social links are set), the amber emergency number and the address`; `the phone bottom bar has Emergency (red, tel:) then Channel (outline)`. Update the existing header/footer tests that pin the old markup (`site-header__emergency`, `site-footer__hotlines`, bottom-bar order) and list them in the report.
- [ ] **Step 2: Run** `php tests/run.php 2>&1 | grep -E "FAIL|passed"` — new tests fail.
- [ ] **Step 3: Implement** per spec "Nav", "Footer", "Bottom bar" and the type/shape tokens. Keep the menu sheet (phones) with all pages. Emergency number visible in the bar at every width (icon + number; below 400px the number may be visually hidden with the icon labelled "Emergency call <number>").
- [ ] **Step 4: Run** `php tests/run.php`, `php tools/check-pages.php | tail -1`, `node tools/ui-check.js 2>&1 | grep -E "FAIL|failures" | tail -5` — all clean.
- [ ] **Step 5: Commit** `feat: booking-platform tokens, white nav, six-column footer, bottom bar`.

### Task 2: Search bar with popular searches and grouped suggestions

**Files:** Modify `includes/ui.php`, `assets/js/site.js`, `assets/css/fc-components.css`, lang files. Test: `tests/ui_test.php`, `tests/interaction_test.php`.

**Interfaces:**
- Produces `function search_bar(string $id, string $value = ''): string` → `<form class="search-bar" action="doctors.php" method="get" role="search">` with label, icon, `<input name="q">`, submit, a `<script type="application/json" class="search-bar__data">` holding `{"doctors":[{"label","sub","href"}],"specialties":[…],"tests":[…]}` built from `doctors()`, `specialties_in_use()` (minus OPD) and `health_packages()`, and the "Popular searches:" chip list (first 6 specialties in use, linking `doctors.php?spec=ID` or the existing specialty filter param — read doctors.php for the real param name).
- JS: `[data-search-bar]` init: filters the three groups by case-insensitive substring (≥1 char), shows up to 5 per group in a `role="listbox"` with `aria-activedescendant`, arrows move, Enter opens the active item, Esc closes, blur closes.

- [ ] **Step 1: Failing tests:** `search_bar() renders a GET form to doctors.php with name=q, a label, popular-search chips for specialties in use, and JSON data with doctors, specialties and tests groups`; `the JSON escapes < and & so it cannot close the script tag` (a doctor named `</script><b>x` round-trips through `json_decode`, and the raw HTML contains no `</script><b>`).
- [ ] **Step 2: Run** — fail.
- [ ] **Step 3: Implement** (`json_encode` with `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`).
- [ ] **Step 4: Run** tests, check-pages, ui-check; JS size check.
- [ ] **Step 5: Commit** `feat: joined search bar with popular searches and grouped suggestions`.

### Task 3: Home page

**Files:** Modify `index.php`, `opd.php` (receives the dial and today board), `assets/css/fc-pages.css`, lang files. Test: `tests/home_sections_test.php`, `tests/opd_test.php`, `tests/dial_test.php`, `tests/board_test.php` (only where they pin the home page as the dial's/board's location).

**Interfaces:** Consumes `search_bar()` (Task 2), `.section-head`, buttons, tokens (Task 1). Produces CSS components `.service-tile`, `.spec-circle`, `.photo-carousel` (+ `.photo-card`), `.opd-band`, `.callback-band`, `.post-card--compact`, reused by Tasks 4–6.

- [ ] **Step 1: Failing tests:** the home sections in order (search, `tiles-title` tiles ×4 with hrefs doctors.php, opd.php, reports.php, health-checks.php; `circles-title` with one `.spec-circle` per specialty in use except OPD, each linking specialty.php?id=N; `carousel-title` photo cards; `.opd-band` with amber emergency number and "Open now" chip; `tips-title` with at most 2 posts; `.callback-band` posting to callback.php with a "+94" prefix); the dial and today board render on opd.php and not on index.php; no posts → no tips section.
- [ ] **Step 2: Run** — fail.
- [ ] **Step 3: Implement** per spec Pages §1 and components. The page-wide callback strip in the footer is replaced on the home page by the call-back band (no double form on the same page).
- [ ] **Step 4: Run** tests, check-pages, ui-check.
- [ ] **Step 5: Commit** `feat: home page in the booking-platform layout; dial and board move to the OPD page`.

### Task 4: Find doctors page and doctor cards

**Files:** Modify `doctors.php`, `includes/doctor_card.php`, `assets/css/fc-pages.css`, lang files. Test: `tests/doctors_test.php`.

**Interfaces:** Consumes Tasks 1–3 components. Doctor card keeps its existing data (`$dcNow`, `$dcNextSession`, today state) and booking hrefs.

- [ ] **Step 1: Failing tests:** night hero with an inline `<svg>` illustration (`aria-hidden="true"`), H1, search bar, chips; quick-access strip with 6 links (doctors.php, reports.php, check.php, health-checks.php, news.php, portal/login.php); count H1 "N doctors available at Care Hospital" (Sinhala equivalent) matching the filtered count; each card has a 64px avatar/photo, name, specialty, fee or "Ask at the counter", red "Channel now" link to the booking href and outline "View profile" to doctor.php?id=N; "● On duty today" only for doctors with a session today.
- [ ] **Step 2: Run** — fail. Update existing doctors_test assertions that pin the old card markup; list them.
- [ ] **Step 3: Implement.** Filters keep their current GET params and no-JS behaviour.
- [ ] **Step 4: Run** tests, check-pages, ui-check.
- [ ] **Step 5: Commit** `feat: find-doctors page with hero, quick-access strip and new doctor cards`.

### Task 5: Doctor profile with sticky booking panel

**Files:** Modify `doctor.php`, `assets/css/fc-pages.css`, `assets/js/site.js` (tabs, if not already present), lang files. Test: `tests/doctor_page_test.php`.

- [ ] **Step 1: Failing tests:** header card (photo/avatar, name, qualifications, specialty, experience and SLMC only when set); tabs Info / Timings only when each has content, `role="tablist"` hidden without JS with all panels showing; booking panel with date strip, session pills and red "Channel now" using the existing booking hrefs; `position: sticky` panel class present (CSS check in ui-check is enough).
- [ ] **Step 2–5:** run, implement, run tests + check-pages + ui-check, commit `feat: doctor profile header card, tabs and sticky booking panel`.

### Task 6: Lab tests page, IHT, 404, other pages, sweeps, README

**Files:** Modify `health-checks.php`, `academy.php`, `includes/not_found.php`, `assets/css/fc-pages.css`, `README.md`, lang files; light touch on other public pages only where the new tokens break their layout. Test: `tests/health_checks_test.php`, `tests/pages_test.php`.

- [ ] **Step 1: Failing tests:** health-checks "How it works" 3 steps joined by a dotted line, concern circles from `PACKAGE_TAGS` linking `?tag=`, test cards with name, "A, B +N tests" line, price and a red "Book" `tel:` link when the phone is set; 404 page has the search bar, an inline SVG illustration and an outline link to index.php with status 404.
- [ ] **Step 2–3:** run, implement.
- [ ] **Step 4: Run** all four sweeps one at a time; interaction audit output to a file (`> <report-dir>/audit.txt 2>&1`), `grep FAIL` it. A `[si desktop no-js]` timeout that passes alone (`--only=si-desktop-no-js --skip=crawl,admin`) is a known flake; anything else must be fixed. README: describe the new layout and the left-out items list from the spec.
- [ ] **Step 5: Commit** `feat: lab tests page, IHT and 404 in the new layout; README`.
