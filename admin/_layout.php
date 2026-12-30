<?php
require_once __DIR__ . '/../includes/functions.php';

/**
 * A value the database cannot hold (a text too long for its box, a number too large) saves nothing: say so on the page
 * the form was on, instead of a blank error page. Any other error is logged and shown as one plain sentence.
 */
set_exception_handler(function (Throwable $e): void {
    error_log('Admin: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if ($e instanceof PDOException && in_array((string)$e->getCode(), ['22001', '22003'], true) && is_post() && !headers_sent()) {
        flash('error', 'Nothing was saved: one of the boxes has too much text or too large a number. Make it shorter and save again.');
        $from = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
        $page = basename((string)($from['path'] ?? ''));
        redirect(preg_match('/^[a-z_]+\.php$/D', $page) ? $page . (isset($from['query']) ? '?' . $from['query'] : '') : 'index.php');
    }
    if (!headers_sent()) http_response_code(500);
    echo '<p role="alert"><strong>Something went wrong, and it was not finished.</strong> Go back and try again. If it happens again, tell the development team what you pressed and the time.</p>';
});

function admin_header(string $title, string $active = ''): void
{
    $admin = current_admin();
    $inbox = $admin ? new_enquiry_count() : 0;
    $groups = [
        '' => [
            'dashboard'    => ['index.php', 'Dashboard'],
            'inbox'        => ['inbox.php', 'Inbox' . ($inbox ? " ($inbox new)" : '')],
        ],
        'Front desk' => [
            'reception'    => ['reception.php', 'Reception'],
            'walkin'       => ['walkin.php', 'New patient'],
            'appointments' => ['appointments.php', 'Appointments'],
            'day'          => ['day.php', 'Day summary'],
        ],
        'Laboratory' => [
            'lab_orders'   => ['lab_orders.php', 'Lab orders & bills'],
            'lab_tests'    => ['lab_tests.php', 'Lab tests'],
            'lab_reports'  => ['lab_reports.php', 'Lab reports'],
        ],
        'Doctors' => [
            'doctors'      => ['doctors.php', 'Doctors & sessions'],
            'leaves'       => ['leaves.php', 'Doctor leave'],
            'doctor_logins' => ['doctor_accounts.php', 'Doctor logins', 'main'],
        ],
        'Website' => [
            'editor'       => ['editor.php', 'Visual editor', 'main'],
            'content'      => ['content.php', 'Home page'],
            'specialties'  => ['specialties.php', 'Departments'],
            'services'     => ['services.php', 'General services'],
            'pages'        => ['pages.php', 'Pages'],
            'posts'        => ['posts.php', 'Health tips & news'],
            'media'        => ['media.php', 'Photos & videos'],
            'packages'     => ['packages.php', 'Health checks'],
            'testimonials' => ['testimonials.php', 'Patient reviews'],
            'vacancies'    => ['vacancies.php', 'Careers'],
            'courses'      => ['courses.php', setting('academy_short') . ' Training'],
        ],
        'Settings' => [
            'settings'     => ['settings.php', 'Hospital settings', 'main'],
            'sms'          => ['sms.php', 'SMS messages', 'main'],
            'greetings'    => ['greetings.php', 'Greeting messages', 'main'],
            'translations' => ['translations.php', 'Translations', 'main'],
            'trash'        => ['trash.php', 'Deleted items', 'main'],
            'activity'     => ['activity.php', 'Activity log', 'main'],
            'account'      => ['account.php', in_array($admin['role'] ?? '', ['main', 'dev'], true) ? 'Staff accounts' : 'My account'],
            'door'         => ['door.php', 'Staff address', 'main'],
            'manual'       => ['manual.php', 'User manual'],
        ],
    ];
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> | Admin | <?= e(setting('hospital_name')) ?></title>
<link rel="icon" href="../assets/img/favicon.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Atkinson+Hyperlegible+Next:wght@400;700;800&amp;family=Noto+Sans+Sinhala:wght@400;600;700&amp;display=swap">
<link rel="stylesheet" href="../assets/css/fc-base.css?v=13">
<link rel="stylesheet" href="../assets/css/admin.css?v=25">
<script src="../assets/js/admin.js?v=17" defer></script>
</head>
<body class="admin">
<?php if ($admin): ?>
<a class="skip-link" href="#main">Skip to content</a>
<header class="topbar">
  <a href="#admin-menu" class="menu-btn" aria-controls="admin-menu" aria-expanded="false"><span aria-hidden="true" class="menu-btn__icon"></span>Menu</a>
  <a class="topbar__brand" href="index.php">
    <img src="../assets/img/logo.png" alt="" width="28" height="36">
    <span><strong><?= e(setting('hospital_name')) ?></strong> <small>Admin panel</small></span>
  </a>
  <div class="topbar__user">
    <span class="topbar__who"><strong><?= e($admin['name']) ?></strong> <small><?= e(ADMIN_ROLES[$admin['role']] ?? '') ?></small></span>
    <a href="../index.php" target="_blank" rel="noopener">View website</a>
    <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit" class="linkish">Sign out</button></form>
  </div>
</header>
<nav id="admin-menu" class="side" aria-label="Admin">
  <?php foreach ($groups as $group => $nav): ?>
    <?php $shown = array_filter($nav, fn($item) => admin_can($item[0], $admin['role'] ?? '') && (($item[2] ?? '') !== 'main' || is_main_admin()));
    if (!$shown) continue; ?>
    <?php // A long group (Website, Settings) is folded, so the pages used all day are together; it is open on its own pages
    $fold = count($shown) > 5; ?>
    <?php if ($fold): ?><details class="side__fold"<?= isset($shown[$active]) ? ' open' : '' ?>><summary><?= e($group) ?></summary>
    <?php elseif ($group): ?><span class="side__group"><?= e($group) ?></span><?php endif; ?>
    <?php foreach ($shown as $key => $item): [$href, $label] = $item; ?>
      <a href="<?= e($href) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?><?= $key === 'inbox' && $inbox ? ' class="has-new"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    <?php if ($fold): ?></details><?php endif; ?>
  <?php endforeach; ?>
  <a href="#main" class="menu-close">Close menu</a>
</nav>
<?php
    // Phones (the admin app): the pages used all day stay one tap away at the bottom of the screen; Menu has the rest
    $tabs = array_filter([
        'dashboard' => ['index.php', 'Home'], 'reception' => ['reception.php', 'Find patient'], 'walkin' => ['walkin.php', 'New patient'],
        'day' => ['day.php', 'Today'], 'lab_orders' => ['lab_orders.php', 'Lab orders'], 'lab_reports' => ['lab_reports.php', 'Lab reports'],
        'lab_tests' => ['lab_tests.php', 'Lab prices'],
    ], fn($t) => admin_can($t[0], $admin['role'] ?? ''));
    ?>
<nav class="tabbar" aria-label="Quick links">
  <?php foreach (array_slice($tabs, 0, 4, true) as $key => [$href, $label]): ?>
    <a href="<?= e($href) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
  <a href="#admin-menu" class="tabbar__menu" aria-controls="admin-menu">Menu</a>
</nav>
<?php endif; ?>
<main id="main" class="main<?= $admin ? '' : ' main--solo' ?>">
  <?php if ($admin): ?><h1 class="main__title"><?= e($title) ?></h1><?php endif; ?>
  <?= render_flash() ?>
<?php
}

function admin_footer(): void
{
    echo powered_by() . "\n</main>\n</body>\n</html>\n";
}

function status_badge(string $status): string
{
    return '<span class="badge badge--' . e($status) . '">' . e(STATUSES[$status] ?? $status) . '</span>';
}
