<?php
/**
 * Page chrome, part 2 of 2 (spec §5): closes <main>, then the footer (the phone numbers in a band across
 * the top, address, hours and social links, page links, the IHT line, sign-in links) and the phone-only bottom bar. Uses $fcHospital and $fcAsset
 * from includes/header.php, which every page requires first.
 *
 * A page may set $bottomBar (HTML for one element with the class .bottom-bar) before requiring this file:
 * it takes the place of the usual "Channel a doctor" / "Emergency call" bar, so two bars never stack
 * (the booking flow shows its summary bar there).
 */
/** @var ?string $bottomBar */
$fcEmergency = setting('emergency_phone');
$fcWhatsapp = sms_number(setting('whatsapp'));
// Nothing is shown for contact details the hospital has not entered yet
$fcHasPhone = setting('phone') !== '' || $fcEmergency !== '' || setting('lab_phone') !== '' || $fcWhatsapp !== null;
$fcHasCall = $fcHasPhone || setting('email') !== '';
$fcSocial = []; // name => link, only the pages the hospital has entered (http(s) only)
foreach (SOCIAL_LINKS as $k => $name) if (($u = web_url(setting($k))) !== '') $fcSocial[$name] = $u;
$fcPatients = [
    ['doctors.php', t('nav.doctors')],
    ['opd.php', t('nav.opd')],
    ['timetable.php', t('nav.timetable')],
    ['check.php', t('nav.check')],
    ['account.php', t('nav.patient')],
];
$fcMore = [];
foreach (pages() as $pg) {
    if ($pg['slug'] !== 'careers') $fcMore[] = ['page.php?slug=' . urlencode($pg['slug']), ct($pg['title'])];
}
$fcMore[] = ['academy.php', t('nav.academy', ['short' => setting('academy_short')])];
$fcMore[] = ['gallery.php', t('media.title')];
$fcMore[] = ['news.php', t('nav.health_tips')];
$fcHospital6 = [['services.php', t('nav.services')], ['contact.php', t('nav.contact')]];
$fcDoctors = [['portal/login.php', t('footer.doctor_sign_in')], ['careers.php', t('nav.careers')]];
// Specialties in use, the OPD left out (it has its own link); the first 8
$fcOpd = opd_specialty_id();
$fcSpecs = array_values(array_filter(specialties_in_use(), fn($sp) => (int)$sp['id'] !== $fcOpd));
?>
</main>
<?php if (!empty($fcSearchIndex)):
    $fcSi = search_index(); ?>
<script type="application/json" id="search-index" data-doctors="<?= e(t('search.doctors')) ?>" data-specialties="<?= e(t('search.specialties')) ?>" data-tests="<?= e(t('search.tests')) ?>"><?= json_encode($fcSi, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>

<?php
$fcUri = (string)($_SERVER['REQUEST_URI'] ?? '');
$fcBack = basename((string)parse_url($fcUri, PHP_URL_PATH)) . (($fcQ = (string)parse_url($fcUri, PHP_URL_QUERY)) !== '' ? '?' . $fcQ : '');
?>
<?php if (!in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['book.php', 'booking.php', 'check.php'], true)): // these pages have their own phone field ?>
<section class="callback-strip" id="callback" aria-labelledby="callback-title">
  <?php if (!empty($_SESSION['flash'])): ?><div class="wrap"><?= render_flash(true) ?></div><?php endif; ?>
  <form class="wrap callback-strip__inner" method="post" action="<?= e(base_url('callback.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($fcBack) ?>">
    <p class="callback-strip__text" id="callback-title"><?= e(t_phone('callback.text', setting('phone'))) ?></p>
    <div class="callback-strip__fields">
      <label class="callback-strip__field"><span class="sr-only"><?= e(t('callback.phone')) ?></span><input type="tel" name="phone" inputmode="tel" autocomplete="tel" maxlength="20" required placeholder="<?= e(t('callback.phone')) ?>"></label>
      <button class="btn" type="submit" data-busy="<?= e(t('form.busy_send')) ?>"><?= icon('phone') ?><?= e(t('callback.send')) ?></button>
    </div>
  </form>
</section>
<?php endif; ?>

<footer class="site-footer">
  <div class="wrap">
    <?php if ($fcHasCall): ?>
    <section class="site-footer__hotlines" aria-labelledby="footer-call">
      <h2 class="site-footer__heading" id="footer-call"><?= e(t($fcHasPhone ? 'footer.call_us' : 'footer.contact')) ?></h2>
      <?php if ($fcHasPhone): ?>
      <ul class="phone-list">
        <?php if ($fcEmergency !== ''): ?>
        <li><a class="phone-link phone-link--emergency" href="<?= e(tel($fcEmergency)) ?>"><span class="phone-link__label"><?= e(t('chrome.emergency')) ?></span> <span class="phone-link__number"><?= e($fcEmergency) ?></span></a></li>
        <?php endif; ?>
        <?php if (setting('phone') !== ''): ?>
        <li><a class="phone-link" href="<?= e(tel(setting('phone'))) ?>"><span class="phone-link__label"><?= e(t('footer.phone_main')) ?></span> <span class="phone-link__number"><?= e(setting('phone')) ?></span></a></li>
        <?php endif; ?>
        <?php if (setting('lab_phone') !== ''): ?>
        <li><a class="phone-link" href="<?= e(tel(setting('lab_phone'))) ?>"><span class="phone-link__label"><?= e(t('footer.phone_lab')) ?></span> <span class="phone-link__number"><?= e(setting('lab_phone')) ?></span></a></li>
        <?php endif; ?>
        <?php if ($fcWhatsapp !== null): ?>
        <li><a class="phone-link" href="https://wa.me/<?= e($fcWhatsapp) ?>" rel="noopener"><span class="phone-link__label"><?= e(t('footer.whatsapp')) ?></span> <span class="phone-link__number"><?= e(setting('whatsapp')) ?></span></a></li>
        <?php endif; ?>
      </ul>
      <?php endif; ?>
      <?php if (setting('email') !== ''): ?>
        <p class="site-footer__email"><?= e(t('footer.email')) ?>: <a href="mailto:<?= e(setting('email')) ?>"><?= e(setting('email')) ?></a></p>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <div class="site-footer__grid">
      <nav class="site-footer__col" aria-labelledby="footer-hospital">
        <h2 class="site-footer__heading" id="footer-hospital"><?= e(setting('hospital_name')) ?></h2>
        <ul class="site-footer__links">
          <?php foreach ($fcHospital6 as [$href, $label]): ?><li><a href="<?= e(base_url($href)) ?>"><?= e($label) ?></a></li><?php endforeach; ?>
        </ul>
        <?php if (trim(setting('opening_hours')) !== ''): ?>
        <h3 class="site-footer__subheading"><?= e(t('footer.hours')) ?></h3>
        <p class="site-footer__hours"><?= nl2br(e(opening_hours())) ?></p>
        <?php endif; ?>
        <?php if (web_url(setting('map_url')) !== ''): ?>
          <p><a class="site-footer__directions" href="<?= e(web_url(setting('map_url'))) ?>" rel="noopener"><?= icon('pin') ?><?= e(t('footer.directions')) ?></a></p>
        <?php endif; ?>
      </nav>

      <nav class="site-footer__col" aria-labelledby="footer-patients">
        <h2 class="site-footer__heading" id="footer-patients"><?= e(t('footer.patients')) ?></h2>
        <ul class="site-footer__links">
          <?php foreach ($fcPatients as [$href, $label]): ?><li><a href="<?= e(base_url($href)) ?>"><?= e($label) ?></a></li><?php endforeach; ?>
        </ul>
      </nav>

      <?php if ($fcSpecs): ?>
      <nav class="site-footer__col" aria-labelledby="footer-specialties">
        <h2 class="site-footer__heading" id="footer-specialties"><?= e(t('footer.specialties')) ?></h2>
        <ul class="site-footer__links">
          <?php foreach (array_slice($fcSpecs, 0, 8) as $sp): ?><li><a href="<?= e(base_url('specialty.php?id=' . (int)$sp['id'])) ?>"><?= e(spec_name($sp)) ?></a></li><?php endforeach; ?>
          <?php if (count($fcSpecs) > 8): ?><li><a class="site-footer__directions" href="<?= e(base_url('doctors.php')) ?>"><?= e(t('footer.view_all')) ?></a></li><?php endif; ?>
        </ul>
      </nav>
      <?php endif; ?>

      <nav class="site-footer__col" aria-labelledby="footer-doctors">
        <h2 class="site-footer__heading" id="footer-doctors"><?= e(t('footer.doctors_col')) ?></h2>
        <ul class="site-footer__links">
          <?php foreach ($fcDoctors as [$href, $label]): ?><li><a href="<?= e(base_url($href)) ?>"><?= e($label) ?></a></li><?php endforeach; ?>
        </ul>
      </nav>

      <nav class="site-footer__col" aria-labelledby="footer-more">
        <h2 class="site-footer__heading" id="footer-more"><?= e(t('footer.more')) ?></h2>
        <ul class="site-footer__links">
          <?php foreach ($fcMore as [$href, $label]): ?><li><a href="<?= e(base_url($href)) ?>"><?= e($label) ?></a></li><?php endforeach; ?>
        </ul>
      </nav>

      <?php if ($fcSocial): ?>
      <section class="site-footer__col" aria-labelledby="footer-follow">
        <h2 class="site-footer__heading" id="footer-follow"><?= e(t('footer.follow')) ?></h2>
        <ul class="site-footer__links site-footer__social">
          <?php foreach ($fcSocial as $name => $url): ?><li><a href="<?= e($url) ?>" rel="noopener"><?= e($name) ?></a></li><?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
    </div>

    <div class="site-footer__iht">
      <img src="<?= e(base_url('assets/img/iht-logo.jpg')) ?>" alt="" width="132" height="65" loading="lazy" decoding="async">
      <p><?= e(t('footer.iht', ['academy' => setting('academy_name'), 'hospital' => setting('hospital_name')])) ?>
        <a href="<?= e(base_url('academy.php')) ?>"><?= e(t('footer.iht_link', ['short' => setting('academy_short')])) ?></a></p>
    </div>

    <div class="site-footer__base">
      <a class="brand" href="<?= e(base_url('index.php')) ?>">
        <img class="brand__logo" src="<?= e(base_url('assets/img/logo.png')) ?>" alt="" width="40" height="51">
        <span class="brand__text"><span class="brand__name"><?= e(setting('hospital_name')) ?></span> <span class="brand__town"><?= e(setting('hospital_town')) ?></span></span>
      </a>
      <?php if (trim(setting('address')) !== ''): ?><address class="site-footer__address"><?= nl2br(e(setting('address'))) ?></address><?php endif; ?>
      <?php if ($fcEmergency !== ''): ?><a class="site-footer__emergency" href="<?= e(tel($fcEmergency)) ?>"><?= e(t('chrome.emergency')) ?> <?= e($fcEmergency) ?></a><?php endif; ?>
      <p>&copy; <?= date('Y') ?> <?= e($fcHospital) ?></p>
      <?= powered_by() ?>
      <ul class="site-footer__signin">
        <li><a data-keep-scroll href="<?= e(lang_url($fcOther)) ?>" hreflang="<?= $fcOther ?>" lang="<?= $fcOther ?>"><?= e(t('lang.' . $fcOther)) ?></a></li>
        <?php if (!staff_door_on()): // the staff address is private while it is on ?><li><a href="<?= e(base_url('admin/login.php')) ?>"><?= e(t('footer.staff_sign_in')) ?></a></li><?php endif; ?>
      </ul>
    </div>
  </div>
</footer>

<?php if (isset($bottomBar)): ?>
<?= $bottomBar ?>
<?php else: ?>
<nav class="bottom-bar" aria-label="<?= e(t('chrome.bottom_bar')) ?>">
  <?php // As the brief: Emergency is the red one, Channel a doctor the outlined one (with no emergency number, Channel stands alone) ?>
  <?php if ($fcEmergency !== ''): ?><a class="btn btn--red bottom-bar__emergency" href="<?= e(tel($fcEmergency)) ?>" aria-label="<?= e(t('chrome.emergency_call') . ' ' . $fcEmergency) ?>"><?= icon('phone') ?><?= e(t('chrome.emergency_call')) ?></a><?php endif; ?>
  <a class="btn btn--line bottom-bar__channel" href="<?= e(base_url('doctors.php')) ?>"><?= icon('calendar') ?><?= e(t('nav.channel')) ?></a>
</nav>
<?php endif; ?>
<?php if ($fcWhatsapp !== null): ?>
<a class="wa-float<?= in_array($active ?? '', ['check', 'account', 'reports'], true) || basename($_SERVER['SCRIPT_NAME'] ?? '') === 'book.php' ? ' wa-float--wide' : '' ?>" href="https://wa.me/<?= e($fcWhatsapp) ?>" rel="noopener"><?= icon('chat') ?><span class="sr-only"><?= e(t('chrome.whatsapp')) ?> <?= e(setting('whatsapp')) ?></span></a>
<?php endif; ?>
<script src="<?= $fcAsset('assets/js/site.js') ?>" defer></script>
<?= fc_edit_footer() ?>
</body>
</html>
