<?php
/**
 * The 404 page: says what is missing, offers one main way forward and the pages people usually want.
 * @var string $nfTitle @var string $nfText @var string $nfLink (already through base_url()) @var string $nfLinkText
 */
http_response_code(404);
$pageTitle = $nfTitle;
$active = '';
require __DIR__ . '/header.php';
$nfMore = [
    ['doctors.php', t('nf.find_doctor')],
    ['opd.php', t('nav.opd')],
    ['timetable.php', t('nav.timetable')],
    ['services.php', t('nav.services')],
    ['check.php', t('nav.check')],
    ['contact.php', t('nav.contact')],
];
?>
<section class="section section--mist not-found">
  <div class="wrap not-found__inner">
    <svg class="not-found__art" viewBox="0 0 160 160" aria-hidden="true" focusable="false"><rect x="74" y="20" width="12" height="130" rx="3" fill="#C9D4E6"/><rect x="40" y="152" width="80" height="8" rx="4" fill="#C9D4E6"/><path d="M80 30h50l14 14-14 14H80z" fill="#0F2A52"/><path d="M80 66H30L16 80l14 14h50z" fill="#fff" stroke="#0F2A52" stroke-width="4"/><path d="M80 102h42l12 12-12 12H80z" fill="#C8102E"/></svg>
    <div class="not-found__body">
    <h1><?= e($nfTitle) ?></h1>
    <p class="lead"><?= e(t('nf.gone')) ?></p>
    <p><?= e($nfText) ?></p>
<?php $fcSearchIndex = true; /* footer.php embeds the suggestion data */ ?>
    <form class="home-search not-found__search" action="<?= e(base_url('doctors.php')) ?>" method="get" role="search">
      <label class="sr-only" for="nf-q"><?= e(t('home.search_label')) ?></label>
      <?= icon('search') ?>
      <input id="nf-q" type="search" name="q" placeholder="<?= e(t('home.search_hint')) ?>" autocomplete="off" enterkeyhint="search">
      <button class="btn" type="submit"><?= e(t('home.search')) ?></button>
    </form>
    <p><a class="btn btn--line btn--lg" href="<?= e($nfLink) ?>"><?= e($nfLinkText) ?></a></p>
    <h2 class="not-found__more"><?= e(t('nf.more')) ?></h2>
    <ul class="home-links not-found__links">
      <?php foreach ($nfMore as [$href, $label]): ?>
        <li><a href="<?= e(base_url($href)) ?>"><?= e($label) ?><?= icon('chevron') ?></a></li>
      <?php endforeach; ?>
    </ul>
    <?php if (setting('emergency_phone') !== ''): ?><p class="not-found__emergency"><?= e(t('nf.emergency')) ?> <a href="<?= e(tel(setting('emergency_phone'))) ?>"><?= e(setting('emergency_phone')) ?></a></p><?php endif; ?>
    </div>
  </div>
</section>
<?php require __DIR__ . '/footer.php'; exit; ?>
