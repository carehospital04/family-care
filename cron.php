<?php
/**
 * The morning job: sends the day's greeting messages (includes/greetings.php). Vercel calls it (vercel.json, "crons");
 * on other hosting, call it once each morning from the server's cron. With CRON_SECRET set, only a request carrying
 * it runs. Without one it is still safe to be called by anyone: each greeting goes once, and the answer says nothing.
 */
require __DIR__ . '/includes/functions.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
$secret = (string)getenv('CRON_SECRET');
if ($secret !== '' && !hash_equals("Bearer $secret", (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
    http_response_code(401);
    exit('No.');
}
session_write_close();
greetings_run(20);
echo 'OK';
