# Large-hospital layout for Care Hospital: design

> **Superseded** on 2026-12-09 by `2026-12-09-booking-platform-layout-design.md` (the owner sent a fuller UI prompt). Nothing from this plan shipped.

**Date:** 2026-12-09 · **Branch:** `claude/adoring-newton-cvee8p`

## Intent

The owner wants the Care Hospital site laid out the way large Sri Lankan private hospital sites are
(their reference is lankahospitals.com): the same kind of header, page banners, section order and
blocks, "completely". They do **not** want that site's text, photos or logo, and the site keeps the
Care Hospital colours, fonts, logo and wording.

## Boundary (binding)

- Layout and section patterns only. No text, images, icons, logos, code, CSS, colour values or names
  from the reference site. Every line of code, CSS and copy is ours.
- Nothing may suggest a link to the reference hospital. Care Hospital's own brand stays everywhere.
- Booking, doctor channelling, My booking, OPD, lab reports and all forms keep working exactly as now.
  This is a layout change, not a feature change.
- Keep: phone-first, bottom bar, reduced motion, no-JS working, Sinhala and English, JS < 25 KB gzip,
  every existing test and sweep green.

## The patterns to build

1. **Two-row header on wide screens (≥64rem).** A slim night-blue utility row above the existing
   header row, with secondary links (About us, Health tips, Facilities, Careers, Lab reports,
   Contact) on the left and the emergency number on the right (the number moves there from the main
   row). Phones keep today's one-row header, menu sheet and bottom bar.
2. **Photo page banners.** Every inner page that now shows the plain banner (`dept-banner--plain`)
   shows the photo banner (`dept-banner--photo`): a hospital photo under the night-blue shade, with
   the breadcrumbs, the H1 and the lead in white. The photo is the hospital's own home photo
   (`hero_image`) when set, otherwise the about photo, otherwise the night-blue band alone.
3. **Home page in the large-hospital order:**
   1. Hero: a full-width photo (same source as 2) under the night-blue shade, the existing headline,
      lead and doctor search on the left. The 24-hour dial moves out of the hero into the "Today" block.
   2. A tab panel with two tabs, "Channel a specialist" and "Our services". Each tab is an A–Z index on
      a night-blue panel: entries grouped under a round letter badge, each entry a link (specialty
      page; service page or services list). Without JavaScript both lists show, one under the other.
      Tabs are real `role="tablist"` buttons with arrow-key support when JS runs.
   3. A stats strip: the counted numbers already on the page (doctors, specialties, OPD hours,
      laboratory hours), each with a line icon in a circle.
   4. Today: the dial beside the Today board, then the quick-action tiles.
   5. Our doctors (the existing carousel).
   6. About: photo on the left; on the right the logo on a white tile, the heading, the text and
      "Read more about us".
   7. A laboratory band: a wide photo with a light wash, heading, one paragraph, buttons
      "Get your lab report" and "Health checks".
   8. Two promo cards side by side: IHT Academy and Health checks. Each is a photo card with the
      title near the bottom and a pill button.
   9. A media block with two tabs, "Photos & videos" and "Health tips", same tab behaviour as 3.2.
   10. Find us, then the callback strip and the footer as now (the footer already has the phone band).
   The OPD band and the separate services list leave the home page (their content is in the tab
   panel and the stats/Today blocks).
4. **Card grids on Services.** The services page shows departments and general services as photo
   cards (photo, title near the bottom, pill "See more"); entries without a photo use a night-blue
   card with the department icon.

## Approaches considered

- **Re-skin with CSS only:** cheapest, but cannot change section order or add tabs and the A–Z panel.
- **New templates per page, reusing helpers (chosen):** change index.php, services.php, the header
  and the banner markup; reuse existing data helpers, icons, photo helpers and translations.
- **Clone tool (Craft Anything):** would copy the reference site's code and look wholesale, which the
  boundary forbids.

## Left to the builder

Exact spacing, icon choice per stat, which sample photos fill which card in the preview, Sinhala
wording for the new strings (marked for native review, as before).
