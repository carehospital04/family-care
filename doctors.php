<?php
/**
 * Doctors directory (spec §6): a search box, specialty chips and "Available today", then a row for every doctor.
 * The filters are plain links and a GET form, so finding a doctor works without JavaScript; assets/js/site.js
 * filters the cards as you type with the same rules as filter_doctors() and updates the live count.
 * Every doctor's card is on the page; the ones that do not match the filters are hidden.
 * Parameters (kept for shared links): specialty (id), q, today=1 (same as when=today), when (today | tomorrow | week), exp (5 | 10 | 15 minimum years), sort (soon | fee | name).
 */
require __DIR__ . '/includes/functions.php';

$specId = (int)($_GET['specialty'] ?? 0) ?: null;
$q = trim(input_str($_GET, 'q'));
$when = in_array($_GET['when'] ?? '', ['today', 'tomorrow', 'week'], true) ? $_GET['when'] : (($_GET['today'] ?? '') === '1' ? 'today' : '');
$exp = in_array((int)($_GET['exp'] ?? 0), [5, 10, 15], true) ? (int)$_GET['exp'] : null;
$now = time();

$specs = specialties_in_use();
$specsById = array_column(specialties(), null, 'id');
$availableToday = doctors_available_today($now);
$sort = in_array($_GET['sort'] ?? '', ['fee', 'name'], true) ? $_GET['sort'] : 'soon';
$all = doctors();
$nexts = [];
foreach ($all as $d) $nexts[(int)$d['id']] = $d['booking_mode'] !== 'channel' ? null : next_open_session((int)$d['id']);
$soon = fn(array $d): string => ($n = $nexts[(int)$d['id']]) ? $n['date'] . $n['schedule']['start_time'] : '9'; // none sorts last
usort($all, match ($sort) {
    'fee' => fn($a, $b) => [(float)$a['fee'] <= 0, (float)$a['fee'], $a['name']] <=> [(float)$b['fee'] <= 0, (float)$b['fee'], $b['name']],
    'name' => fn($a, $b) => strcasecmp($a['name'], $b['name']),
    default => fn($a, $b) => [$soon($a), $a['name']] <=> [$soon($b), $b['name']],
});
$hasExp = (bool)array_filter($all, fn($d) => (int)$d['experience_years'] > 0);
if (!$hasExp) $exp = null; // a stale ?exp= link with no experience chips must not hide everyone
$list = filter_doctors($all, $q, $specId, $when, $exp, $now);
$openDays = doctors_open_days($now);
$fees = array_values(array_filter(array_map(fn($d) => (float)$d['fee'], $all), fn($f) => $f > 0));
$shown = array_column($list, null, 'id'); // every doctor is on the page; the ones that do not match are hidden, so the JavaScript filter can show them again

/** doctors.php with the given filters (empty ones left out); today is written today=1, as in shared links */
$dirUrl = function (?int $specialty, string $w, ?int $e) use ($q, $sort): string {
    $query = array_filter(['specialty' => $specialty ?: null, 'q' => $q !== '' ? $q : null, 'today' => $w === 'today' ? '1' : null,
        'when' => in_array($w, ['tomorrow', 'week'], true) ? $w : null, 'exp' => $e ?: null, 'sort' => $sort !== 'soon' ? $sort : null], fn($v) => $v !== null);
    return base_url('doctors.php') . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
};

$pageTitle = t('nav.doctors');
$pageDesc = t_phone('doctors.lead', setting('phone'));
$active = 'doctors';
require __DIR__ . '/includes/header.php';
?>
<section class="section section--night dir-hero" aria-labelledby="dir-title">
  <svg class="dir-hero__art" viewBox="0 0 240 120" fill="none" stroke="var(--paper)" stroke-opacity=".4" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 116h232M8 116V84h22v32M30 94h14v22M196 116V76h20v40M216 88h16v28M60 116V40h96v76M60 40l48-24h0l48 24M108 116V92h12v24M108 28v18M99 37h18M74 56h10M74 72h10M132 56h10M132 72h10"/><circle cx="108" cy="37" r="14"/></svg>
  <div class="wrap">
    <h1 id="dir-title"><?= e(t('doctors.title')) ?></h1>
    <p class="lead"><?= e(t_phone('doctors.lead', setting('phone'))) ?></p>

<?php $fcSearchIndex = true; /* footer.php embeds the suggestion data */ ?>
    <form class="home-search dir-search" id="doctors-form" action="<?= e(base_url('doctors.php')) ?>" method="get" role="search">
      <label class="sr-only" for="dir-q"><?= e(t('doctors.search_label')) ?></label>
      <?= icon('search') ?>
      <input id="dir-q" type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(t('doctors.search_hint')) ?>" autocomplete="off" enterkeyhint="search">
      <?php if ($specId): ?><input type="hidden" name="specialty" value="<?= $specId ?>"><?php endif; ?>
      <?php if ($when === 'today'): ?><input type="hidden" name="today" value="1"><?php elseif ($when !== ''): ?><input type="hidden" name="when" value="<?= e($when) ?>"><?php endif; ?>
      <?php if ($exp): ?><input type="hidden" name="exp" value="<?= $exp ?>"><?php endif; ?>
      <button class="btn" type="submit"><?= e(t('doctors.search')) ?></button>
    </form>
  </div>
</section>

<nav class="quick-strip" aria-label="<?= e(t('doctors.quick')) ?>">
  <ul class="wrap">
    <?php foreach ([['doctors.php', 'stethoscope', 'nav.doctors'], ['reports.php', 'report', 'nav.reports'], ['check.php', 'calendar', 'nav.my_booking'], ['health-checks.php', 'heart', 'nav.health'], ['news.php', 'info', 'nav.news'], ['account.php', 'user', 'nav.patient']] as [$href, $ic, $key]): ?>
      <li><a href="<?= e(base_url($href)) ?>"><?= icon($ic) ?><span><?= e(t($key)) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
</nav>

<section class="section section--mist dir" aria-labelledby="doctors-count">
  <div class="wrap">

    <nav class="dir-filters" aria-label="<?= e(t('doctors.filters')) ?>">
      <ul class="chips dir-filters__today">
        <?php foreach (['' => 'doctors.when_any', 'today' => 'doctors.today', 'tomorrow' => 'doctors.tomorrow', 'week' => 'doctors.week'] as $w => $key): ?>
          <li><a class="chip" href="<?= e($dirUrl($specId, $when === $w ? '' : $w, $exp)) ?>" data-chip="<?= $w === 'today' ? 'today' : 'when' ?>" data-when="<?= $w ?>"<?= $when === $w ? ' aria-current="true"' : '' ?>><?= e(t($key)) ?></a></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($hasExp): ?>
      <ul class="chips">
        <?php foreach ([0 => t('doctors.exp_any'), 5 => t('doctors.exp_5'), 10 => t('doctors.exp_10'), 15 => t('doctors.exp_15')] as $n => $label): ?>
          <li><a class="chip" href="<?= e($dirUrl($specId, $when, $n ?: null)) ?>" data-chip="exp" data-exp="<?= $n ?>"<?= (int)$exp === $n ? ' aria-current="true"' : '' ?>><?= e($label) ?></a></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <ul class="chips">
        <li><a class="chip" href="<?= e($dirUrl(null, $when, $exp)) ?>" data-chip="all"<?= $specId ? '' : ' aria-current="true"' ?>><?= e(t('doctors.all')) ?></a></li>
        <?php foreach ($specs as $s): ?>
          <li><a class="chip" href="<?= e($dirUrl((int)$s['id'], $when, $exp)) ?>" data-chip="specialty" data-id="<?= (int)$s['id'] ?>"<?= $specId === (int)$s['id'] ? ' aria-current="true"' : '' ?>><?= e(spec_name($s)) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>

    <div class="field dir-sort">
      <label for="dir-sort"><?= e(t('doctors.sort')) ?></label>
      <select id="dir-sort" name="sort" form="doctors-form">
        <?php foreach (['soon', 'fee', 'name'] as $o): ?><option value="<?= $o ?>"<?= $sort === $o ? ' selected' : '' ?>><?= e(t('doctors.sort_' . $o)) ?></option><?php endforeach; ?>
      </select>
    </div>

    <h2 class="dir-count" id="doctors-count" aria-live="polite" aria-atomic="true"
       data-one="<?= e(t('doctors.available_one', ['hospital' => setting('hospital_name')])) ?>" data-other="<?= e(t('doctors.available_other', ['hospital' => setting('hospital_name')])) ?>"><?= e(tn('doctors.available', count($list), ['hospital' => setting('hospital_name')])) ?></h2>

    <div class="dir-empty" id="doctors-empty"<?= $list ? ' hidden' : '' ?>>
      <p class="dir-empty__title"><?= e(t('doctors.empty')) ?></p>
      <p><?= e(t('doctors.empty_hint')) ?></p>
      <a class="btn btn--line" href="<?= e(base_url('doctors.php')) ?>"><?= e(t('doctors.show_all')) ?></a>
    </div>

    <ul class="dir-grid" id="doctors-list">
      <?php foreach ($all as $d) { $dcSpecs = $specsById; $dcToday = $availableToday; $dcHidden = !isset($shown[$d['id']]); $dcNow = $now; $dcNextSession = $nexts[(int)$d['id']]; $dcDays = $openDays[(int)$d['id']] ?? []; include __DIR__ . '/includes/doctor_card.php'; } ?>
    </ul>

    <section class="dir-faq" aria-labelledby="dir-faq-title">
      <h2 id="dir-faq-title"><?= e(t('doctors.faq_title')) ?></h2>
      <div class="jobs">
        <?php
        $faq = [[t('doctors.faq_q1'), e(t('doctors.faq_a1'))]];
        if ($fees) {
            $lo = min($fees); $hi = max($fees);
            $faq[] = [t('doctors.faq_q2'), e($lo === $hi ? t('doctors.faq_a2_one', ['fee' => fmt_price($lo)]) : t('doctors.faq_a2_range', ['min' => fmt_price($lo), 'max' => fmt_price($hi)]))];
        }
        $faq[] = [t('doctors.faq_q3'), e(t('doctors.faq_a3')) . ' <a href="' . e(base_url('opd.php')) . '">' . e(t('doctor.walk_in_link')) . '</a>'];
        $faq[] = [t('doctors.faq_q4'), e(t('doctors.faq_a4')) . ' <a href="' . e(base_url('check.php')) . '">' . e(t('nav.my_booking')) . '</a>'];
        foreach ($faq as [$qq, $aa]): ?>
          <details class="job acc">
            <summary><span class="job__title"><?= e($qq) ?></span><?= icon('chevron') ?></summary>
            <div class="job__body"><p><?= $aa ?></p></div>
          </details>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
