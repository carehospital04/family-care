# Booking-platform layout (gap-only) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the parts of the owner's UI prompt the site still lacks, in Care Hospital's own colours and words.

**Architecture:** Restyle existing PHP templates and the three public CSS files; small additions to `assets/js/site.js`. No new endpoints, no build step, no DB migration.

**Tech Stack:** PHP 8, SQLite, vanilla CSS/JS, Playwright sweeps.

**Spec:** `docs/superpowers/specs/2026-12-09-booking-platform-layout-design.md`

## Global Constraints

- Colours only from the `:root` tokens in `assets/css/fc-base.css`; no new hex values outside that block. Add only `--shadow-card: 0 2px 8px rgb(15 37 87 / .08)` and `--shadow-hover: 0 6px 20px rgb(15 37 87 / .14)` there.
- At most one red (`btn--red`/`btn`) button per card; secondary buttons `btn--line`.
- Every new user-facing string goes in both `includes/lang/en.php` and `includes/lang/si.php`.
- No invented numbers, ratings, badges, prices, video consultation, branches, corporate links.
- Works with JS off; `prefers-reduced-motion` removes lifts and slides; tap targets ≥ 44px; WCAG AA contrast.
- `assets/js/site.js` stays < 25 KB gzip.
- After each task: `php tests/run.php` all pass and `php tools/check-pages.php` clean. `tests/` PHP files keep the CLI guard on line 2.
- Commit trailers per repo convention; never commit `.superpowers`, `.claude`, `tools/out`, `uploads/*`.

## Review Focus

1. A fresh install with no doctors, specialties, posts or packages: every new section hides, no empty headings.
2. Sinhala strings are longer: tiles, circles and footer columns must wrap, not overflow, at 360px.
3. Search suggestions with JS off, and with a query that matches nothing: form still submits to doctors.php.
4. Doctor profile for a walk-in OPD doctor and a doctor with no open dates: the booking panel shows the same fallback actions it shows today.
5. Keyboard: suggestion list (arrows/Enter/Esc), profile tabs, carousel arrows all reachable and visible-focused.

---

### Task 1: Section head, nav bar, home service tiles and specialty circles

**Files:** Modify `assets/css/fc-base.css` (2 shadow tokens), `assets/css/fc-components.css`, `assets/css/fc-pages.css`, `index.php`, `includes/header.php` (only if the active link needs a hook), lang files. Test: `tests/layout_test.php` (add tests).

**Produces:** CSS class `.section-head` (`.section-head__text` with `h2` + `p.section-head__sub`; `.section-head__all` = outline link button on the right, wraps under the text below 40rem). Also `.spec-circles` / `.spec-circle`. Later tasks use both.

- [ ] Tests in `tests/layout_test.php`, rendering `index.php` with sample data:
  - home has `class="svc-tiles"` with `svc-tile` links to `doctors.php` (Channel a doctor), `doctors.php` (Online channelling, only when `online_channel_price` > 0), `reports.php`, `health-checks.php`: 4 tiles, or 3 when the price is 0;
  - home has `class="spec-circles"` and no `spec-grid`;
  - `class="home-actions"` is gone, and `check.php` (My booking) is still linked from the home page (board, header or bottom bar).
- [ ] Run, see them fail.
- [ ] Replace `.home-actions` with `.svc-tiles` (white card, icon in a 48px soft-tint circle, title, one grey line; hover `translateY(-4px)` + `--shadow-hover`, none under reduced motion). 2×2 on phones, 4 across ≥ 64rem, placed directly under the hero, before the board. The board keeps its own row. Emergency stays reachable (header, bottom bar).
- [ ] Replace the specialty grid with `.spec-circles`: 96px circle (`--mist` fill, `--ink` icon from `specialty_icon()`), name (2-line clamp), small uppercase `t('home.channel_now')`; flex row that wraps on desktop, horizontal scroll-snap row on phones.
- [ ] Nav: the active main link (`aria-current="page"`) gets a 3px `--ink` bar under it (pseudo-element), no text underline.
- [ ] Use `.section-head` for every home section head (convert `.home-head`; remove `.home-head` CSS if nothing else uses it). Add a one-line grey sub only where it is true (specialties: `home.by_specialty_sub`; doctors: `home.our_doctors_sub`).
- [ ] Tests pass, `php tools/check-pages.php` clean, commit `feat(home): service tiles, specialty circles, section heads, nav active bar`.

### Task 2: Home consultation carousel and health-tips layout

**Files:** `index.php`, `assets/css/fc-pages.css`, `assets/js/site.js` (reuse the existing `[data-carousel]` code), lang files, `tests/layout_test.php`.

**Consumes:** `.section-head` (Task 1), `specialties_in_use()`, `photo_img()`, `specialty_icon()`, existing `data-carousel` markup (`.carousel__track`, `.carousel__prev/.carousel__next`).

- [ ] Tests: home has a section titled `t('home.consult_title')` ("Book an appointment for an in-hospital consultation") with one `consult-card` per specialty in use (OPD excluded), each linking `specialty.php?id=N`; with no specialties the section is absent. Tips section has class `tips-split` and at most 2 `post-card`s.
- [ ] Run, see them fail.
- [ ] Consultation carousel: card = 4:3 media (the department's photo if the data has one, else large icon on `--mist`), title, grey line `tn('home.tile_doctors', n)`. Round outline arrow buttons, right edge on desktop. Reuse the carousel JS; generalise its selector only if needed.
- [ ] Tips: `tips-split` grid: left column h2 + sub + outline "See all"; right column the 2 latest post cards. Stacks on phones.
- [ ] Services list and IHT use `.section-head`.
- [ ] Tests pass, check-pages clean, commit `feat(home): consultation carousel and split health tips`.

### Task 3: Six-column footer

**Files:** `includes/footer.php`, `assets/css/fc-components.css`, lang files, `tests/layout_test.php`.

- [ ] Tests: footer has column headings Care Hospital (`footer.hospital`), For patients (`footer.patients`), Specialties (`footer.specialties`), For doctors (`footer.doctors_col`: portal login and `careers.php`), More (`footer.more`: pages, academy, gallery, news), and Follow us (`footer.follow`) only when a social URL is set (6 columns, else 5). Specialties lists at most 8 specialties in use, linking `specialty.php?id=N`. Base row: logo, address, emergency number styled `--amber`, copyright. The phone band (`site-footer__hotlines`) still comes first. Every link the footer has today is still present.
- [ ] Run, see them fail.
- [ ] Implement: grid 6 → 3 (< 64rem) → 2 (< 40rem).
- [ ] Tests pass, check-pages clean, commit `feat(footer): six columns`.

### Task 4: Search suggestions

**Files:** `includes/ui.php`, `includes/footer.php` (embed data once), `assets/js/site.js`, `assets/css/fc-components.css`, lang files, `tests/layout_test.php`.

**Produces:** `function search_index(): array` returning `['doctors' => [['name'=>, 'url'=>, 'sub'=>]], 'specialties' => [['name'=>, 'url'=>]], 'tests' => [['name'=>, 'url'=>]]]` (tests = active health packages → `health-checks.php?q=`). Embedded as `<script type="application/json" id="search-index">` with `JSON_HEX_TAG|JSON_UNESCAPED_UNICODE` on pages whose output contains `role="search"` (set a flag where the forms are printed, or embed on home, doctors, health-checks, 404).

- [ ] Tests: `search_index()` on sample data returns every active doctor and every specialty in use with `base_url` URLs; home contains `id="search-index"`; a page without a search form (e.g. contact.php) does not; JSON decodes and contains no raw `</`.
- [ ] Run, see them fail.
- [ ] JS: on `input` in `form[role=search] input[type=search]`, from 2 chars, show a `role="listbox"` dropdown with up to 5 matches per group (case-insensitive substring), group headings Doctors / Specialties / Tests; input gets `role="combobox"`, `aria-expanded`, `aria-controls`, `aria-activedescendant`. ↑/↓ move, Enter opens the active option (else submits), Esc closes, click outside closes. No match: no dropdown. Keep the addition under ~1.5 KB gzip.
- [ ] Tests pass; `node tools/interaction-audit.js --only=en-mobile --skip=crawl,admin` shows no new failures; commit `feat(search): grouped suggestions`.

### Task 5: Find-doctors page

**Files:** `doctors.php`, `includes/doctor_card.php`, `assets/css/fc-pages.css`, lang files, `tests/doctors_test.php`.

- [ ] Tests: doctors.php has a `dir-hero` band containing an inline `<svg` with `aria-hidden="true"`, the H1 and the search form; a `quick-strip` nav linking `doctors.php`, `reports.php`, `check.php`, `health-checks.php`, `news.php`, `account.php`; a count H2 `tn('doctors.available', n)` ("N doctors available at Care Hospital"); each card has at most one red button; a walk-in doctor has no Channel button.
- [ ] Run, see them fail.
- [ ] Hero: `--night` background, white text, our own flat line illustration (hospital with a cross + low skyline, `--paper` strokes at 40% opacity, ≤ 2 KB inline). Quick strip: horizontal scroll row of icon + label tiles under the hero.
- [ ] Doctor card row layout ≥ 64rem on doctors.php only (grid on phones and in the home carousel as now): 64px avatar | name, specialty, experience, qualifications grey | fee, "● On duty today" in `--green` when true, next slot | red Channel now (or Call to book) + `btn--line` View profile. Keep the FLIP filter working (same `data-*` attributes and ids).
- [ ] Tests pass, check-pages clean, commit `feat(doctors): night hero, quick strip, row cards`.

### Task 6: Doctor profile tabs and sticky booking panel

**Files:** `doctor.php`, `assets/css/fc-pages.css`, `assets/js/site.js`, lang files, `tests/doctors_test.php`.

- [ ] Tests: a channelling doctor's page has `class="doc-layout"` with `doc-main` and `<aside class="doc-book-panel"` containing the date chips and the red Book link; a walk-in doctor's panel shows the OPD link; `role="tablist"` exists with only tabs that have content; server HTML has no `hidden` on tab panels (works without JS).
- [ ] Run, see them fail.
- [ ] ≥ 64rem: two columns, panel `position: sticky; top: calc(var(--header-h, 4.5rem) + 1rem)`. Phones: panel follows the header card. Move the existing `doctor-book` content into the panel unchanged (every fallback branch kept).
- [ ] JS: turns the tablist into tabs (arrow keys, `aria-selected`, hides other panels); does nothing with one tab.
- [ ] Tests pass, commit `feat(doctor): tabs and sticky booking panel`.

### Task 7: Lab tests page and 404

**Files:** `health-checks.php`, `includes/not_found.php`, `assets/css/fc-pages.css`, lang files, `tests/layout_test.php`.

- [ ] Tests: health-checks `hc-steps` has class `hc-steps--dotted`; when packages exist, `concern-circles` lists one circle per tag in use linking `health-checks.php?tag=X`; each package card has one red action at most. 404 has an inline `<svg` with `aria-hidden="true"`, `t('nf.gone')` ("Sorry! This page is no longer available."), the search box, and a `btn--line` link home.
- [ ] Run, see them fail.
- [ ] Steps: numbered circles joined by a 2px dotted `--line` connector (horizontal ≥ 40rem, vertical below). Concern circles reuse `.spec-circles`. 404: mist band, our own simple illustration left (signpost or empty clipboard), text right; stacks on phones; keep the "more" links and emergency line.
- [ ] Tests pass, check-pages clean, commit `feat(lab, 404): dotted steps, concern circles, illustration`.

### Finish

- [ ] Sweeps one at a time: `php tests/run.php`, `php tools/check-pages.php`, `node tools/ui-check.js`, `node tools/interaction-audit.js --fresh --axe > out.txt`.
- [ ] Screenshots en/si, phone/desktop: home, doctors, doctor, health-checks, 404.
- [ ] Whole-branch review, fetch + merge remote, push, draft PR.
