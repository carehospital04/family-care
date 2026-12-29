<?php
/**
 * The private staff address (Admin → Staff address). While it is on, everything under admin/ answers "not found" to a
 * browser that has not been let in, so typing /admin shows nothing, not even the sign-in page. A browser is let in by
 * opening the private address once (staff.php?k=…), or by having signed in as staff before; it remembers that in a
 * cookie. The username and password are still needed: this only hides the door, it does not replace the lock.
 *
 * Off until the main admin turns it on, because only they can see and save the address. If the address is lost, set
 * the environment variable FC_STAFF_DOOR=off (or settings.admin_door to 0) and /admin/ opens again.
 */

const STAFF_DOOR_COOKIE = 'fcdoor';

function staff_door_on(): bool
{
    return setting('admin_door', '0') === '1' && setting('admin_door_key') !== '' && getenv('FC_STAFF_DOOR') !== 'off';
}

/** A new private key: 24 characters nobody can guess */
function staff_door_new_key(): string
{
    return bin2hex(random_bytes(12));
}

/** What the cookie holds: worked out from the key, so a new key shuts out every browser let in with the old one */
function staff_door_token(string $key): string
{
    return hash_hmac('sha256', 'staff-door', $key);
}

function staff_door_cookie_ok(): bool
{
    $key = setting('admin_door_key');
    return $key !== '' && hash_equals(staff_door_token($key), input_str($_COOKIE, STAFF_DOOR_COOKIE));
}

/** Remember this browser for 400 days (the longest browsers allow) */
function staff_door_remember(string $key): void
{
    if ($key === '' || headers_sent()) return;
    setcookie(STAFF_DOOR_COOKIE, staff_door_token($key), [
        'expires' => time() + 400 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

/** The full private address, to open or save as a bookmark */
function staff_door_url(): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $root = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/x.php'))), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $root . '/staff.php?k=' . setting('admin_door_key');
}

/** Runs on every page (end of functions.php): keeps strangers out of admin/ and remembers the browsers of signed-in staff */
function staff_door_guard(): void
{
    if (PHP_SAPI === 'cli' || basename(dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))) !== 'admin') return;
    if (current_admin()) {
        // also while the address is off, so nobody who already works here is locked out on the day it is turned on
        if (empty($_SESSION['door_kept']) || !staff_door_cookie_ok()) {
            staff_door_remember(setting('admin_door_key'));
            $_SESSION['door_kept'] = 1;
        }
        return;
    }
    if (!staff_door_on() || staff_door_cookie_ok()) return;
    http_response_code(404); // the same answer as any address that does not exist
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Not found.');
}
