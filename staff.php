<?php
/** The private staff address (includes/door.php): the right key lets this browser into admin/; anything else is "page not found" */
require __DIR__ . '/includes/functions.php';

$key = setting('admin_door_key');
if (staff_door_on() && hash_equals($key, input_str($_GET, 'k'))) {
    header('Cache-Control: no-store');
    staff_door_remember($key);
    redirect(base_url('admin/login.php'));
}
[$nfTitle, $nfText, $nfLink, $nfLinkText] = [t('page.not_found'), t('page.not_found_text'), base_url('index.php'), t('nf.home')];
require __DIR__ . '/includes/not_found.php';
