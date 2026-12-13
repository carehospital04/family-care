<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Pins the page chrome every public page shares (spec §5): the one-row header, the menu sheet,
// the footer and the phone bottom bar, in English and Sinhala; plus the alert icons from render_flash().
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

seed_sample_data(db());
// Distinct numbers, so each one is checked on its own
db()->prepare("UPDATE settings SET svalue = ? WHERE skey = ?")->execute(['+94 11 222 3333', 'emergency_phone']);
db()->prepare("UPDATE settings SET svalue = ? WHERE skey = ?")->execute(['+94 11 444 5555', 'phone']);
db()->prepare("UPDATE settings SET svalue = ? WHERE skey = ?")->execute(['https://www.facebook.com/example', 'facebook_url']);
db()->prepare("UPDATE settings SET svalue = ? WHERE skey = ?")->execute(['javascript:alert(1)', 'instagram_url']); // not http(s): never linked

$base = start_server();
$en = (new Client($base))->get('index.php');
$si = (new Client($base))->get('index.php?lang=si');

/** XPath over a page (HTML5 elements are fine; libxml's warnings about them are ignored) */
function page_xpath(string $html): DOMXPath
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
}

/** Text of the first node matching $query, whitespace collapsed ('' if none) */
function xtext(DOMXPath $x, string $query): string
{
    $n = $x->query($query)->item(0);
    return $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : '';
}

function assert_xpath(DOMXPath $x, string $query, string $msg = ''): void
{
    assert_true($x->query($query)->length > 0, ($msg !== '' ? "$msg: " : '') . "nothing matches $query");
}

test('English home page: <html lang="en">, a Sinhala hreflang alternate and the language link', function () use ($en) {
    assert_same(200, $en->code);
    $x = page_xpath($en->body);
    assert_xpath($x, '/html[@lang="en"]');
    assert_xpath($x, '//head/link[@rel="alternate"][@hreflang="si"][contains(@href, "lang=si")]');
    assert_xpath($x, '//head/link[@rel="alternate"][@hreflang="en"][contains(@href, "lang=en")]');
    assert_same('සිංහල', xtext($x, '//header//a[contains(@href, "lang=si")]'), 'language link');
    assert_xpath($x, '//header//a[contains(@href, "lang=si")][@lang="si"][@hreflang="si"]', 'the link is marked as Sinhala');
});

test('the header and footer have no health-checks link', function () use ($en) {
    $x = page_xpath($en->body);
    assert_same(0, $x->query('//header//a[contains(@href, "health-checks")] | //footer//a[contains(@href, "health-checks")]')->length);
});

test('the header nav links to the five main pages, in the spec order', function () use ($en) {
    $x = page_xpath($en->body);
    $hrefs = [];
    foreach ($x->query('//header//nav[contains(@class, "site-nav")]//a') as $a) $hrefs[] = $a->getAttribute('href');
    assert_same(['doctors.php', 'opd.php', 'services.php', 'academy.php', 'contact.php'], $hrefs);
    assert_same('IHT Training', xtext($x, '//header//nav//a[@href="academy.php"]'));
});

test('the header has a red "Channel a doctor" link to doctors.php', function () use ($en) {
    $x = page_xpath($en->body);
    assert_same('Channel a doctor', xtext($x, '//header//a[@href="doctors.php"][contains(concat(" ", @class, " "), " btn--red ")]'));
});

test('the sticky header is followed by its compact-state sentinel', function () use ($en) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//header[contains(@class, "site-header")]/following-sibling::*[1][contains(concat(" ", @class, " "), " header-sentinel ")][@aria-hidden="true"]');
});

test('the menu button is a link to #menu and the sheet with id="menu" exists', function () use ($en) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//header//a[@href="#menu"]');
    assert_xpath($x, '//*[@id="menu"][contains(concat(" ", @class, " "), " sheet ")]');
});

test('the menu sheet lists the main pages, then the secondary pages, then the emergency number', function () use ($en) {
    $x = page_xpath($en->body);
    $hrefs = [];
    foreach ($x->query('//*[@id="menu"]//a') as $a) $hrefs[] = $a->getAttribute('href');
    $main = ['index.php', 'doctors.php', 'opd.php', 'services.php', 'academy.php', 'contact.php'];
    $secondary = ['page.php?slug=about', 'page.php?slug=laboratory', 'page.php?slug=cosmetics', 'page.php?slug=facilities',
        'timetable.php', 'news.php', 'careers.php', 'check.php'];
    $links = array_values(array_filter($hrefs, fn($h) => in_array($h, [...$main, ...$secondary, 'tel:+94112223333'], true)));
    assert_same([...$main, ...$secondary, 'tel:+94112223333'], $links);
    assert_same('About us', xtext($x, '//*[@id="menu"]//a[@href="page.php?slug=about"]'), 'admin page titles feed the list');
    assert_same('Health tips', xtext($x, '//*[@id="menu"]//a[@href="news.php"]'));
    assert_same('My booking', xtext($x, '//*[@id="menu"]//a[@href="check.php"]'));
    assert_contains(xtext($x, '//*[@id="menu"]//a[@href="tel:+94112223333"]'), '+94 11 222 3333');
});

test('the sheet close link points at a real element, never "#", so closing does not jump to the top', function () use ($en) {
    $x = page_xpath($en->body);
    $href = $x->query('//*[@id="menu"]//a[contains(@class, "sheet__close")]')->item(0)?->getAttribute('href');
    assert_true($href !== null && str_starts_with($href, '#') && strlen($href) > 1 && $href !== '#menu', "close link href: $href");
    assert_xpath($x, '//*[@id="' . substr($href, 1) . '"]', 'close target');
});

test('the emergency number from settings is on the page as a tel: link', function () use ($en) {
    assert_contains($en->body, '+94 11 222 3333');
    assert_contains($en->body, 'href="tel:+94112223333"');
});

test('the phone bottom bar has "Channel a doctor" and "Emergency call", and the body makes room for it', function () use ($en) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//body[contains(concat(" ", @class, " "), " has-bottom-bar ")]');
    // the brief: Emergency is the red-filled button, first; Channel a doctor is outlined and never red
    assert_same('Emergency call', xtext($x, '//*[contains(concat(" ", @class, " "), " bottom-bar ")]/a[1][@href="tel:+94112223333"][contains(concat(" ", @class, " "), " btn--red ")][not(contains(concat(" ", @class, " "), " btn--line "))]'));
    assert_same('Channel a doctor', xtext($x, '//*[contains(concat(" ", @class, " "), " bottom-bar ")]/a[2][@href="doctors.php"][contains(concat(" ", @class, " "), " btn--line ")][not(contains(concat(" ", @class, " "), " btn--red "))]'));
});

test('the footer has the phones, address, hours, page links, the IHT line and both sign-in links', function () use ($en) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//footer//a[@href="admin/login.php"]');
    assert_xpath($x, '//footer//a[@href="portal/login.php"]');
    assert_xpath($x, '//footer//a[@href="tel:+94114445555"]');
    assert_xpath($x, '//footer//a[@href="tel:+94112223333"]');
    $footer = xtext($x, '//footer');
    assert_contains($footer, setting('address'));
    assert_contains($footer, 'Laboratory: 24 hours');
    assert_contains($footer, setting('academy_name'));
    foreach (['doctors.php', 'opd.php', 'timetable.php', 'check.php', 'academy.php', 'contact.php', 'page.php?slug=about'] as $href) {
        assert_xpath($x, '//footer//a[@href="' . $href . '"]');
    }
});

test('the footer has six columns after the phone band, and every link it had before', function () use ($en, $si) {
    foreach ([[$en, ['Care Hospital', 'For patients', 'Specialties', 'For doctors', 'More', 'Follow us']], [$si, null]] as [$page, $heads]) {
        $x = page_xpath($page->body);
        $cols = $x->query('//footer//*[contains(@class, "site-footer__grid")]/*/h2[1]');
        assert_same(6, $cols->length, 'six columns');
        if ($heads) { $got = []; foreach ($cols as $h) $got[] = trim($h->textContent); assert_same($heads, $got); }
        assert_xpath($x, '//footer//*[contains(@class, "site-footer__hotlines")][not(preceding::*[contains(@class, "site-footer__grid")])]');
        // every link the footer had before this change
        foreach (['index.php', 'doctors.php', 'opd.php', 'timetable.php', 'check.php', 'account.php', 'news.php', 'page.php?slug=about', 'services.php',
                  'gallery.php', 'careers.php', 'academy.php', 'contact.php', 'portal/login.php', 'admin/login.php'] as $href) {
            assert_xpath($x, '//footer//a[@href="' . $href . '"]', $href);
        }
        assert_xpath($x, '//footer//a[@hreflang]');
        assert_xpath($x, '//footer//a[contains(@class, "site-footer__directions")]');
        assert_xpath($x, '//footer//a[@href="https://www.facebook.com/example"]');
        assert_contains(xtext($x, '//footer'), setting('academy_name'));
        if (trim(setting('address')) !== '') assert_xpath($x, '//footer//*[contains(@class, "site-footer__base")]//address');
        assert_xpath($x, '//footer//*[contains(@class, "site-footer__base")]//a[contains(@class, "site-footer__emergency")][@href="tel:+94112223333"]');
        assert_xpath($x, '//footer//*[contains(@class, "site-footer__base")]//img[contains(@class, "brand__logo")]');
    }
    // the doctors column: portal sign-in and careers
    $x = page_xpath($en->body);
    assert_xpath($x, '//footer//*[contains(@class, "site-footer__grid")]/*[h2[normalize-space()="For doctors"]]//a[@href="portal/login.php"]');
    assert_xpath($x, '//footer//*[contains(@class, "site-footer__grid")]/*[h2[normalize-space()="For doctors"]]//a[@href="careers.php"]');
});

test('the footer Specialties column lists at most 8 specialties in use, OPD excluded, each linked', function () use ($en) {
    $opd = opd_specialty_id();
    $want = [];
    foreach (specialties_in_use() as $s) if ((int)$s['id'] !== $opd) $want[] = 'specialty.php?id=' . (int)$s['id'];
    $x = page_xpath($en->body);
    $got = [];
    foreach ($x->query('//footer//*[contains(@class, "site-footer__grid")]/*[h2[normalize-space()="Specialties"]]//li/a[starts-with(@href, "specialty.php")]') as $a) $got[] = $a->getAttribute('href');
    assert_same(array_slice($want, 0, 8), $got);
    assert_same(count($want) > 8, $x->query('//footer//*[contains(@class, "site-footer__grid")]/*[h2[normalize-space()="Specialties"]]//a[@href="doctors.php"]')->length > 0, 'view all only past 8');
});

test('the footer has 5 columns without social links, and no Specialties column or empty heading with no specialties in use', function () use ($base) {
    $pdo = db();
    $pdo->exec("UPDATE settings SET svalue = '' WHERE skey IN ('facebook_url', 'instagram_url')");
    $ids = $pdo->query('SELECT id FROM doctors WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
    try {
        $x = page_xpath((new Client($base))->get('index.php')->body);
        assert_same(5, $x->query('//footer//*[contains(@class, "site-footer__grid")]/*/h2[1]')->length, 'five columns');
        $pdo->exec('UPDATE doctors SET active = 0');
        $x = page_xpath((new Client($base))->get('index.php')->body);
        assert_same(0, $x->query('//footer//*[@id="footer-specialties"]')->length, 'no Specialties column');
        assert_same(4, $x->query('//footer//*[contains(@class, "site-footer__grid")]/*/h2[1]')->length, 'four columns');
    } finally {
        $pdo->exec("UPDATE settings SET svalue = 'https://www.facebook.com/example' WHERE skey = 'facebook_url'");
        if ($ids) $pdo->exec('UPDATE doctors SET active = 1 WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    }
});

test('the footer emergency number (amber) has 4.5:1 contrast on the night background', function () {
    $css = file_get_contents(__DIR__ . '/../assets/css/fc-base.css');
    preg_match('/--night:\s*(#\w{6})/', $css, $n); preg_match('/--amber:\s*(#\w{6})/', $css, $a);
    $lum = function (string $hex): float {
        $c = array_map(fn($v) => ($v /= 255) <= .03928 ? $v / 12.92 : (($v + .055) / 1.055) ** 2.4, sscanf($hex, '#%02x%02x%02x'));
        return .2126 * $c[0] + .7152 * $c[1] + .0722 * $c[2];
    };
    [$hi, $lo] = [max($lum($a[1]), $lum($n[1])), min($lum($a[1]), $lum($n[1]))];
    assert_true(($hi + .05) / ($lo + .05) >= 4.5, 'contrast');
    assert_contains(file_get_contents(__DIR__ . '/../assets/css/fc-components.css'), '.site-footer__emergency');
});

test('the header has the emergency number as a tel: link with a spoken label', function () use ($en, $si) {
    assert_same('Emergency call +94 11 222 3333', xtext(page_xpath($en->body), '//header//a[contains(@class, "site-header__emergency")][@href="tel:+94112223333"]'));
    assert_same('හදිසි ඇමතුම +94 11 222 3333', xtext(page_xpath($si->body), '//header//a[contains(@class, "site-header__emergency")][@href="tel:+94112223333"]'));
});

test('the footer phone band lists the emergency number first, before the channelling number', function () use ($en) {
    $x = page_xpath($en->body);
    $hrefs = [];
    foreach ($x->query('//footer//*[contains(@class, "site-footer__hotlines")]//a') as $a) $hrefs[] = $a->getAttribute('href');
    assert_same(['tel:+94112223333', 'tel:+94114445555'], array_slice($hrefs, 0, 2));
});

test('the footer links only the social pages entered as http(s) addresses', function () use ($en, $si) {
    foreach ([[$en, 'Follow us'], [$si, 'අපව අනුගමනය කරන්න']] as [$page, $heading]) {
        $x = page_xpath($page->body);
        assert_same($heading, xtext($x, '//footer//h2[@id="footer-follow"]'));
        assert_same('Facebook', xtext($x, '//footer//ul[contains(@class, "site-footer__social")]'));
        assert_xpath($x, '//footer//a[@href="https://www.facebook.com/example"][@rel="noopener"]');
    }
    assert_same(0, page_xpath($en->body)->query('//a[contains(@href, "javascript:")]')->length);
});

test('with no social pages entered, the footer has no "Follow us" heading', function () use ($base) {
    $pdo = db();
    $pdo->exec("UPDATE settings SET svalue = '' WHERE skey IN ('facebook_url', 'instagram_url')");
    try {
        $body = (new Client($base))->get('index.php')->body;
    } finally {
        $pdo->exec("UPDATE settings SET svalue = 'https://www.facebook.com/example' WHERE skey = 'facebook_url'");
    }
    assert_same(0, page_xpath($body)->query('//*[@id="footer-follow"]')->length);
});

test('the page links the three new stylesheets and the web fonts, and no longer links style.css', function () use ($en) {
    $x = page_xpath($en->body);
    $sheets = [];
    foreach ($x->query('//head/link[@rel="stylesheet"]') as $l) $sheets[] = preg_replace('/\?.*$/', '', $l->getAttribute('href'));
    $fonts = 'https://fonts.googleapis.com/css2';
    assert_same([$fonts, 'assets/css/fc-base.css', 'assets/css/fc-components.css', 'assets/css/fc-pages.css'], $sheets);
    $font = $x->query('//head/link[@rel="stylesheet"]')->item(0)->getAttribute('href');
    assert_contains($font, 'family=Atkinson+Hyperlegible+Next:wght@400;700;800');
    assert_contains($font, 'family=Noto+Sans+Sinhala:wght@400;600;700');
    assert_contains($font, 'display=swap');
    assert_xpath($x, '//head/link[@rel="preconnect"][@href="https://fonts.googleapis.com"]');
    assert_xpath($x, '//head/link[@rel="preconnect"][@href="https://fonts.gstatic.com"][@crossorigin]');
    assert_not_contains($en->body, 'style.css');
});

test('Sinhala home page: <html lang="si">, the language link reads English, and no key is missing', function () use ($en, $si) {
    assert_same(200, $si->code);
    $x = page_xpath($si->body);
    assert_xpath($x, '/html[@lang="si"]');
    assert_same('English', xtext($x, '//header//a[contains(@href, "lang=en")]'));
    assert_xpath($x, '//header//a[contains(@href, "lang=en")][@lang="en"][@hreflang="en"]');
    assert_same(t('nav.doctors'), xtext(page_xpath($en->body), '//header//nav//a[@href="doctors.php"]'));
    assert_same(in_lang('si', fn() => t('nav.doctors')), xtext($x, '//header//nav//a[@href="doctors.php"]'));
    assert_not_contains($en->body, 'i18n-missing');
    assert_not_contains($si->body, 'i18n-missing');
});

test('the current section is marked with aria-current in the header nav', function () use ($base) {
    $x = page_xpath((new Client($base))->get('doctors.php')->body);
    assert_xpath($x, '//header//nav//a[@href="doctors.php"][@aria-current="page"]');
    assert_same(0, $x->query('//header//nav//a[@href="opd.php"][@aria-current]')->length);
    $x = page_xpath((new Client($base))->get('timetable.php')->body);
    assert_xpath($x, '//*[@id="menu"]//a[@href="timetable.php"][@aria-current="page"]', 'secondary pages are marked in the sheet');
});

test('every public page renders the new chrome with no missing key', function () use ($base) {
    $c = new Client($base);
    foreach (['index.php', 'doctors.php', 'opd.php', 'services.php', 'academy.php', 'contact.php',
        'timetable.php', 'news.php', 'careers.php', 'check.php', 'page.php?slug=about', 'doctor.php?id=999999'] as $p) {
        foreach (['', 'lang=si'] as $q) {
            $url = $p . ($q === '' ? '' : (str_contains($p, '?') ? '&' : '?') . $q);
            $r = $c->get($url);
            assert_true(in_array($r->code, [200, 404], true), "$url returned {$r->code}");
            assert_contains($r->body, 'id="menu"');
            assert_contains($r->body, 'class="site-footer');
            assert_not_contains($r->body, 'i18n-missing');
        }
    }
});

test('render_flash marks each kind of message with its own icon, not colour alone', function () {
    $_SESSION['flash'] = [['success', 'Saved.'], ['error', 'Enter your name.'], ['info', 'Heads up.']];
    $html = render_flash();
    assert_true((bool)preg_match('~class="alert alert--success"[^>]*>\s*<svg class="icon icon--check"~', $html), 'success has a tick');
    assert_true((bool)preg_match('~class="alert alert--error"[^>]*>\s*<svg class="icon icon--alert"~', $html), 'error has the alert icon');
    assert_true((bool)preg_match('~class="alert alert--info"[^>]*>\s*<svg class="icon icon--info"~', $html), 'info has the info icon');
    assert_contains($html, 'Enter your name.');
    assert_same([], $_SESSION['flash'] ?? []);
});

test('home: service tiles replace the action list; specialty circles replace the grid; My booking stays linked', function () use ($en) {
    $x = page_xpath($en->body);
    $tiles = $x->query('//*[contains(concat(" ", normalize-space(@class), " "), " svc-tiles ")]//a[contains(concat(" ", normalize-space(@class), " "), " svc-tile ")]');
    $hrefs = [];
    foreach ($tiles as $a) $hrefs[] = $a->getAttribute('href');
    $online = (float)setting('online_channel_price', '5000') > 0;
    assert_same($online ? ['doctors.php', 'doctors.php', 'reports.php', 'health-checks.php'] : ['doctors.php', 'reports.php', 'health-checks.php'], $hrefs, 'tiles');
    assert_xpath($x, '//*[contains(@class, "svc-tile")]//*[contains(@class, "price-chip")]', 'online price chip');
    assert_xpath($x, '//*[contains(concat(" ", normalize-space(@class), " "), " spec-circles ")]');
    assert_not_contains($en->body, 'spec-grid');
    assert_not_contains($en->body, 'home-actions');
    assert_xpath($x, '//main//a[@href="check.php"] | //header//a[@href="check.php"] | //nav//a[@href="check.php"]', 'My booking is linked');
});

test('home: section heads use .section-head with a View all outline button', function () use ($en) {
    $x = page_xpath($en->body);
    assert_not_contains($en->body, 'home-head');
    assert_xpath($x, '//*[contains(@class, "section-head")]//*[contains(@class, "section-head__sub")]', 'sub line');
    assert_xpath($x, '//*[contains(@class, "section-head")]//a[contains(@class, "section-head__all")][contains(@class, "btn--line")]');
});

test('home: consultation carousel has one card per specialty in use, linked; absent with none', function () use ($en, $base) {
    $x = page_xpath($en->body);
    assert_same('Book an appointment for an in-hospital consultation', xtext($x, '//section[@aria-labelledby="consult-title"]//h2'));
    $opd = opd_specialty_id();
    $want = [];
    foreach (specialties_in_use() as $s) if ((int)$s['id'] !== $opd) $want[] = 'specialty.php?id=' . (int)$s['id'];
    $got = [];
    foreach ($x->query('//*[@id="consult-track"]//*[contains(@class, "consult-card")]//a') as $a) $got[] = $a->getAttribute('href');
    assert_same($want, $got, 'one card per specialty, OPD excluded');
    assert_xpath($x, '//*[@id="consult-track"]/ancestor::*[@data-carousel]//button[@aria-controls="consult-track"]', 'arrows');
    db()->exec('UPDATE doctors SET active = 0');
    try {
        $none = page_xpath((new Client($base))->get('index.php')->body);
        assert_same(0, $none->query('//section[@aria-labelledby="consult-title"]')->length, 'no specialties, no section');
        // every doctor walk-in: no channelling doctors, yet the departments besides the busiest (the OPD) still show
        $modes = db()->query('SELECT id, booking_mode FROM doctors')->fetchAll(PDO::FETCH_KEY_PAIR);
        db()->exec("UPDATE doctors SET active = 1, booking_mode = 'walkin'");
        $walk = page_xpath((new Client($base))->get('index.php')->body);
        assert_xpath($walk, '//section[@aria-labelledby="consult-title"]', 'walk-in-only doctors still show the department carousel');
    } finally {
        db()->exec('UPDATE doctors SET active = 1');
        foreach ($modes ?? [] as $id => $m) db()->prepare('UPDATE doctors SET booking_mode = ? WHERE id = ?')->execute([$m, $id]);
    }
});

test('home: health tips split shows at most two post cards', function () use ($en) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//*[contains(concat(" ", normalize-space(@class), " "), " tips-split ")]');
    $n = $x->query('//*[contains(@class, "tips-split")]//*[contains(concat(" ", normalize-space(@class), " "), " post-card ")]')->length;
    assert_true($n >= 1 && $n <= 2, "post cards: $n");
});

test('search_index(): every active doctor and specialty in use, health checks, base_url links', function () {
    db()->exec("INSERT INTO packages (name, price, tests, active) VALUES ('Index Check & Co', 1, 'X', 1)");
    $ix = search_index();
    assert_same(count(doctors()), count($ix['doctors']));
    assert_same(count(specialties_in_use()), count($ix['specialties']));
    assert_same(count(health_packages()), count($ix['tests']));
    $d = doctors()[0];
    assert_true(in_array(['name' => $d['name'], 'url' => base_url('doctor.php?id=' . $d['id']), 'sub' => $d['specialty']], $ix['doctors'], true), 'doctor entry');
    assert_same(base_url('specialty.php?id=' . specialties_in_use()[0]['id']), $ix['specialties'][0]['url']);
    assert_true(str_starts_with($ix['tests'][0]['url'], base_url('health-checks.php?q=')), 'tests url');
    assert_same(base_url('health-checks.php?q=Index%20Check%20%26%20Co'), end($ix['tests'])['url']);
});

test('the search index is embedded where a search form is, not elsewhere; its JSON decodes without a raw </', function () use ($en, $base) {
    $x = page_xpath($en->body);
    assert_xpath($x, '//script[@type="application/json"][@id="search-index"][@data-doctors="Doctors"][@data-specialties="Specialties"][@data-tests="Tests"]');
    assert_true(is_array(json_decode($x->query('//*[@id="search-index"]')->item(0)->textContent, true)['doctors']), 'JSON decodes');
    assert_true(substr_count($en->body, '</') === substr_count(preg_replace('#<script type="application/json" id="search-index".*?</script>#s', '', $en->body), '</') + 1, 'no raw </ inside the JSON');
    foreach (['doctors.php', 'health-checks.php', 'doctor.php?id=999999'] as $p) assert_true(str_contains((new Client($base))->get($p)->body, 'id="search-index"'), "$p");
    assert_true(!str_contains((new Client($base))->get('contact.php')->body, 'id="search-index"'), 'contact.php has none');
});

test('search_index() and the page JSON leave out inactive doctors and inactive health checks', function () use ($base) {
    $d = doctors()[0];
    try {
        db()->prepare('UPDATE doctors SET active = 0 WHERE id = ?')->execute([$d['id']]);
        db()->exec("INSERT INTO packages (name, price, tests, active) VALUES ('Zzhidden Check', 1, 'X', 0)");
        $names = array_column(search_index()['doctors'], 'name');
        assert_true(!in_array($d['name'], $names, true), 'inactive doctor in search_index()');
        assert_same([], array_filter(search_index()['tests'], fn($t) => $t['name'] === 'Zzhidden Check'));
        $body = (new Client($base))->get('index.php')->body;
        assert_true(!str_contains($body, 'doctor.php?id=' . $d['id'] . '"'), 'inactive doctor in the page JSON');
        assert_true(!str_contains($body, 'Zzhidden'), 'inactive check in the page JSON');
    } finally {
        db()->prepare('UPDATE doctors SET active = 1 WHERE id = ?')->execute([$d['id']]);
        db()->exec("DELETE FROM packages WHERE name = 'Zzhidden Check'");
    }
});

test('lab tests page: dotted steps, one concern circle per tag in use, at most one red action per card', function () use ($base) {
    db()->exec("INSERT INTO packages (name, price, tests, active, tag) VALUES ('Circle A', 1, 'X', 1, 'diabetes'), ('Circle B', 1, 'X', 1, 'heart'), ('Circle C', 1, 'X', 1, 'heart')");
    try {
        $x = page_xpath((new Client($base))->get('health-checks.php')->body);
        assert_xpath($x, '//ol[contains(@class,"hc-steps--dotted")]');
        assert_same(2, $x->query('//ul[contains(@class,"concern-circles")]/li')->length);
        assert_xpath($x, '//ul[contains(@class,"concern-circles")]//a[contains(@href,"health-checks.php?tag=heart")]');
        $x = page_xpath((new Client($base))->get('health-checks.php?tag=heart')->body);
        assert_xpath($x, '//ul[contains(@class,"concern-circles")]//a[@aria-current="true"]');
        foreach ($x->query('//li[contains(@class,"hc-card")]') as $card) {
            assert_true($x->query('.//a[contains(@class,"btn--red")]', $card)->length <= 1, 'one red action');
        }
    } finally {
        db()->exec("DELETE FROM packages WHERE name LIKE 'Circle _'");
    }
});

test('404: illustration, nf.gone, search box, btn--line home link, still HTTP 404', function () use ($base) {
    $r = (new Client($base))->get('page.php?slug=no-such-page-zz');
    assert_same(404, $r->code);
    $x = page_xpath($r->body);
    assert_xpath($x, '//section[contains(@class,"not-found")]//svg[@aria-hidden="true"][@focusable="false"]');
    assert_contains($r->body, 'Sorry! This page is no longer available.');
    assert_xpath($x, '//input[@id="nf-q"]');
    assert_xpath($x, '//a[contains(@class,"btn--line")][contains(@class,"btn--lg")]');
});
