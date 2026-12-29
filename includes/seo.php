<?php
/** What search engines and shared links read: full addresses, the share picture, the hospital's details and the list of pages. */

/** "https://carehospitalkelaniya.com": the site's own address, from the request (only a well-formed host name is used) */
function site_origin(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** The full address of a page or file in the site's root folder, for a page that is itself in the root folder */
function full_url(string $path): string
{
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    return site_origin() . $dir . '/' . $path;
}

/** The hospital for search engines (schema.org Hospital, JSON-LD): only facts the site itself shows, empty settings left out */
function hospital_json_ld(): string
{
    $address = trim((string)preg_replace('/\s+/u', ' ', setting('address')));
    $data = array_filter([
        '@context'  => 'https://schema.org',
        '@type'     => 'Hospital',
        'name'      => setting('hospital_name') . ', ' . setting('hospital_town'),
        'url'       => full_url(''),
        'logo'      => full_url('assets/img/logo.png'),
        'image'     => full_url('assets/img/hospital-share.jpg'),
        'telephone' => trim(setting('phone')) ?: trim(setting('emergency_phone')),
        'address'   => array_filter(['@type' => 'PostalAddress', 'streetAddress' => $address, 'addressLocality' => setting('hospital_town'), 'addressCountry' => 'LK']),
        'hasMap'    => web_url(setting('map_url')),
    ]);
    // the HEX flags keep an admin's text from closing the script element
    return '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
}

/** Every public page a search engine should know, as paths; no staff, account or booking-result pages */
function sitemap_paths(): array
{
    $out = ['', 'doctors.php', 'timetable.php', 'opd.php', 'services.php', 'academy.php', 'health-checks.php', 'contact.php', 'news.php', 'gallery.php', 'careers.php'];
    $opd = opd_specialty_id();
    foreach (specialties_in_use() as $s) if ((int)$s['id'] !== $opd) $out[] = 'specialty.php?id=' . (int)$s['id'];
    foreach (doctors() as $d) $out[] = 'doctor.php?id=' . (int)$d['id'];
    foreach (pages() as $p) if ($p['slug'] !== 'careers') $out[] = 'page.php?slug=' . urlencode($p['slug']);
    foreach (posts() as $p) $out[] = 'post.php?id=' . (int)$p['id'];
    return $out;
}
