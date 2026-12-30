<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Sign-in limits, payments under a lock, the activity log, one phone for a family, numbers that are never given twice,
// night sessions after midnight, Change date keeping the bill, and forms that say what is wrong and keep what was typed.
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

$seed = seed_sample_data(db());
$base = start_server();

/** The first row, read on a connection of its own (the server writes in another process) */
function hd_row(string $sql, array $args = []): array
{
    $st = db_connect([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC])->prepare($sql);
    $st->execute($args);
    return $st->fetchAll()[0] ?? [];
}

function hd_login(string $base, array $cred): Client
{
    $c = new Client($base);
    $r = $c->post('admin/login.php', ['csrf' => $c->get('admin/login.php')->csrf(), 'username' => $cred[0], 'password' => $cred[1]]);
    assert_same(302, $r->code, "sign in as $cred[0]");
    return $c;
}

function hd_patient(string $name, string $phone, string $age = ''): array
{
    return ['name' => $name, 'phone' => $phone, 'nic' => '', 'age' => $age, 'gender' => '', 'notes' => ''];
}

/** A one-day session of its own, $days from today */
function hd_session(int $doctorId, string $start, int $days = 3): array
{
    $date = date('Y-m-d', strtotime("+$days days"));
    return [extra_session($doctorId, $date, $start)[0], $date];
}

function hd_book(array $session, array $patient): array
{
    $res = book_appointment($session[0], $session[1], $patient, 'admin');
    assert_true($res['ok'], $res['error'] ?? '');
    return $res['appointment'];
}

$docA = (int)$seed['demo_doctor_id'];
$docB = (int)array_values(array_filter(doctors(null, '', true), fn($d) => $d['booking_mode'] === 'channel' && (int)$d['id'] !== $docA))[0]['id'];
db()->prepare("INSERT INTO schedules (doctor_id, weekday, start_time, end_time, max_patients, minutes_per_patient, room, active) VALUES (?, 3, '15:00', '17:00', 20, 10, NULL, 1)")->execute([$docB]);
$main = hd_login($base, $seed['admin']);

/* ---------- sign-in ---------- */

test('signing in to one account does not clear the wrong tries made on another', function () use ($base) {
    db()->exec('DELETE FROM login_attempts');
    $hash = password_hash('right-pass-1', PASSWORD_BCRYPT, ['cost' => 4]);
    for ($i = 0; $i < 5; $i++) assert_same('Wrong username or password.', check_login('admin', 'victim', "guess$i", $hash));
    assert_same(null, @check_login('admin', 'attacker', 'right-pass-1', $hash));
    assert_contains((string)check_login('admin', 'victim', 'right-pass-1', $hash), 'Too many failed attempts');
});

test('one username is held after 30 wrong tries from many addresses, and its blocked tries do not count', function () {
    db()->exec('DELETE FROM login_attempts');
    $key = 'u:' . substr(sha1('admin|boss'), 0, 40);
    $ins = db()->prepare('INSERT INTO login_attempts (ip, attempted_at) VALUES (?, ?)');
    for ($i = 0; $i < 30; $i++) $ins->execute([$key, time()]);
    $hash = password_hash('right-pass-1', PASSWORD_BCRYPT, ['cost' => 4]);
    assert_contains((string)check_login('admin', 'boss', 'right-pass-1', $hash), 'Too many');
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $n->execute([$key]);
    assert_same(30, (int)$n->fetchColumn());
    db()->exec('UPDATE login_attempts SET attempted_at = attempted_at - 901');
    assert_same(null, @check_login('admin', 'boss', 'right-pass-1', $hash), 'open again after 15 minutes');
});

test('an unknown username is checked against a hash that costs as much as a real one', function () {
    assert_same(password_get_info(password_hash('x', PASSWORD_DEFAULT))['options'], password_get_info(LOGIN_DUMMY_HASH)['options']);
    db()->exec('DELETE FROM login_attempts');
    assert_same('Wrong username or password.', check_login('admin', 'nobody', 'x', null));
    db()->exec('DELETE FROM login_attempts');
});

test('odd values in a form or address never break a page', function () use ($main, $base) {
    $in = clean_input(['q' => ['x'], 'id' => '99999999999', 'name' => "Ka\0mal\xff", 'sort_order' => '-99999999999', 'price' => ['3' => '100', '4' => ['x']], 'note' => "a\nb"]);
    assert_same(['id' => '0', 'name' => 'Kamal?', 'sort_order' => '0', 'price' => [3 => '100'], 'note' => "a\nb"], $in);
    foreach (['admin/lab_orders.php?status[]=1', 'admin/appointments.php?q[]=1&date[]=1', 'admin/reception.php?q=%FF%00', 'admin/day.php?date[]=1'] as $p) assert_same(200, $main->get($p)->code, $p);
    $c = new Client($base);
    foreach (['doctors.php?q=%FF%00', 'doctors.php?q[]=x', 'timetable.php?specialty[]=1', 'check.php?ref=%00'] as $p) assert_same(200, $c->get($p)->code, $p);
});

test('two people signing in at the same moment both get in', function () use ($base, $seed) {
    $run = [];
    for ($i = 0; $i < 6; $i++) $run[] = popen(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__) . '/includes/functions.php', true) . ';'
        . ' usleep((int)((ceil(microtime(true)) + 1 - microtime(true)) * 1e6)); for ($i = 0; $i < 5; $i++) echo check_login("admin", "same' . $i . '", "x", ' . var_export(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), true) . ') ?? "ok ";') . ' 2>/dev/null', 'r');
    $ok = 0;
    foreach ($run as $p) { $ok += substr_count((string)stream_get_contents($p), 'ok'); pclose($p); }
    assert_same(30, $ok);
    foreach (['admin/login.php', 'portal/login.php'] as $f) assert_contains((string)file_get_contents(dirname(__DIR__) . "/$f"), '$st->closeCursor()');
});

/* ---------- money ---------- */

test('two payments at the same moment never take more than is due', function () use ($docA) {
    $a = hd_book(hd_session($docA, '09:00'), hd_patient('Pay Twice', '0721110001'));
    $inv = appointment_invoice((int)$a['id']);
    $code = 'require ' . var_export(dirname(__DIR__) . '/includes/functions.php', true) . '; usleep((int)((ceil(microtime(true)) + 1 - microtime(true)) * 1e6)); echo add_payment(' . (int)$inv['id'] . ', ' . (float)$inv['total'] . ', "cash", null) ?? "ok";';
    $run = [];
    for ($i = 0; $i < 4; $i++) $run[] = popen(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null', 'r');
    $ok = 0;
    foreach ($run as $p) { $ok += trim((string)stream_get_contents($p)) === 'ok' ? 1 : 0; pclose($p); }
    assert_same(1, $ok);
    assert_same((float)$inv['total'], (float)hd_row('SELECT paid FROM invoices WHERE id = ?', [$inv['id']])['paid']);
});

test('an amount with a space is read whole, and an invoice with money on it cannot be cancelled', function () use ($main, $docA) {
    $a = hd_book(hd_session($docA, '09:30'), hd_patient('Space Amount', '0721110002'));
    $inv = appointment_invoice((int)$a['id']);
    assert_same(null, set_invoice_prices((int)$inv['id'], [(int)invoice_items((int)$inv['id'])[0]['id'] => '9000']));
    $page = 'admin/invoice.php?id=' . $inv['id'];
    $main->post('admin/invoice.php', ['csrf' => $main->get($page)->csrf(), 'id' => (string)$inv['id'], 'action' => 'pay', 'amount' => '5 000', 'method' => 'cash']);
    assert_same(5000.0, (float)hd_row('SELECT paid FROM invoices WHERE id = ?', [$inv['id']])['paid']);
    $main->post('admin/invoice.php', ['csrf' => $main->get($page)->csrf(), 'id' => (string)$inv['id'], 'action' => 'pay', 'amount' => 'abc', 'method' => 'cash']);
    assert_contains($main->get($page)->body, 'Enter the amount paid in rupees');
    $main->post('admin/invoice.php', ['csrf' => $main->get($page)->csrf(), 'id' => (string)$inv['id'], 'action' => 'void']);
    assert_contains($main->get($page)->body, 'Take back on the payment');
    assert_same('part', hd_row('SELECT status FROM invoices WHERE id = ?', [$inv['id']])['status']);
});

test('a deleted invoice number and a deleted token are not given to the next patient', function () use ($docA) {
    $s = hd_session($docA, '10:00');
    hd_book($s, hd_patient('First In', '0721110003'));
    $last = hd_book($s, hd_patient('Second In', '0721110004'));
    $no = appointment_invoice((int)$last['id'])['invoice_no'];
    assert_true(is_int($t = trash_delete('appointment', (int)$last['id'], null)) || $t === null, 'deleted');
    $next = hd_book($s, hd_patient('Third In', '0721110005'));
    assert_same((int)$last['number'] + 1, (int)$next['number']);
    assert_true(appointment_invoice((int)$next['id'])['invoice_no'] > $no, 'a new invoice number');
});

/* ---------- one phone, one family ---------- */

test('the invoice, day summary and lab report carry the person seen, not the owner of the number', function () use ($main, $docA) {
    $mother = find_or_create_patient(hd_patient('Mother Perera', '0721110006', '41'));
    $a = hd_book(hd_session($docA, '10:30'), hd_patient('Child Perera', '0721110006', '7'));
    $inv = appointment_invoice((int)$a['id']);
    assert_same('Child Perera', $inv['patient_name']);
    assert_same(7, (int)$inv['age']);
    assert_contains($main->get('admin/day.php')->body, 'Child Perera');
    $test = (int)hd_row('SELECT id FROM lab_tests ORDER BY id LIMIT 1')['id'];
    $lab = create_lab_invoice((int)$mother['id'], [$test], $docA, null, 'Child Perera', '7');
    assert_true(is_int($lab));
    assert_same(['Child Perera', 7], [get_invoice($lab)['patient_name'], (int)get_invoice($lab)['age']]);
    assert_contains($main->get('admin/lab_orders.php')->body, 'Child Perera');
    $own = create_lab_invoice((int)$mother['id'], [$test], $docA, null, 'mother  perera', '41');
    assert_same(null, get_invoice($own)['for_name'], 'the patient on file needs no second name');
    // correcting the mother's name leaves the child's bookings alone
    $id = (int)$mother['id'];
    $form = ['csrf' => $main->get("admin/patient.php?id=$id")->csrf(), 'id' => (string)$id, 'action' => 'save', 'patient_no' => $mother['patient_no'], 'name' => 'Nimali Perera', 'phone' => '0721110006', 'age' => '41', 'gender' => '', 'nic' => '', 'birthday' => ''];
    $main->post('admin/patient.php', $form);
    assert_same('Nimali Perera', hd_row('SELECT name FROM patients WHERE id = ?', [$id])['name']);
    assert_same('Child Perera', hd_row('SELECT patient_name FROM appointments WHERE id = ?', [$a['id']])['patient_name']);
    assert_contains(hd_row("SELECT detail FROM audit_log WHERE action = 'Patient details' ORDER BY id DESC")['detail'], 'Mother Perera → Nimali Perera');
});

test('a patient gets a new mobile number, with the coming bookings; one that is taken is refused', function () use ($docA) {
    $a = hd_book(hd_session($docA, '11:00'), hd_patient('New Sim', '0721110007'));
    $other = find_or_create_patient(hd_patient('Has Number', '0721110008'));
    assert_contains((string)set_patient_phone((int)$a['patient_id'], '0721110008'), 'already Has Number');
    assert_same(null, set_patient_phone((int)$a['patient_id'], '072 111 0009'));
    assert_same('0721110009', hd_row('SELECT phone FROM appointments WHERE id = ?', [$a['id']])['phone']);
    assert_same('0721110008', get_patient((int)$other['id'])['phone']);
});

test('a name search finds that name, not every patient', function () use ($main) {
    find_or_create_patient(hd_patient('Zebulon Quick', '0721110010'));
    $r = $main->get('admin/reception.php?q=Zebulon');
    assert_contains($r->body, 'Zebulon Quick');
    assert_not_contains($r->body, 'patients found');
    assert_contains($main->get('admin/appointments.php?q=Nobodyhere')->body, 'No appointments match');
    assert_contains($main->get('admin/reception.php?q=1110010')->body, 'Zebulon Quick');
});

test('deleting a patient takes a lab report that has no invoice with it, and puts it back', function () {
    $p = find_or_create_patient(hd_patient('Report Only', '0721110011'));
    db()->prepare("INSERT INTO lab_reports (ref, phone, patient_name, test_name, file, created_at, patient_id) VALUES ('LRHARD01', ?, 'Report Only', 'FBC', 'none.pdf', ?, ?)")
        ->execute([$p['phone'], time(), $p['id']]);
    trash_delete('patient', (int)$p['id'], null);
    assert_same([], hd_row("SELECT id FROM lab_reports WHERE ref = 'LRHARD01'"));
    assert_same(null, trash_restore((int)hd_row('SELECT id FROM trash ORDER BY id DESC LIMIT 1')['id']));
    assert_same((int)$p['id'], (int)hd_row("SELECT patient_id FROM lab_reports WHERE ref = 'LRHARD01'")['patient_id']);
});

/* ---------- Change date ---------- */

test('Change date with the same doctor keeps the invoice, its price and its payment', function () use ($docA, $docB) {
    $a = hd_book(hd_session($docA, '11:30', 4), hd_patient('Moving Patient', '0721110012'));
    $inv = appointment_invoice((int)$a['id']);
    assert_same(null, add_payment((int)$inv['id'], (float)$inv['total'], 'cash', null));
    $weekly = function (int $doc): array {
        for ($i = 5; $i < 25; $i++) foreach (sessions_on($d = date('Y-m-d', strtotime("+$i days"))) as $r) if ((int)$r['schedule']['doctor_id'] === $doc && $r['state'] === 'open') return [(int)$r['schedule']['id'], $d];
        throw new RuntimeException('no open session');
    };
    [$sid, $date] = $weekly($docB);
    $res = book_appointment($sid, $date, hd_patient('Moving Patient', '0721110012'), 'online', $a['ref']);
    assert_same(false, $res['ok'], 'paid: another doctor is for the desk');
    assert_contains($res['error'], $a['ref']);
    [$sid, $date] = $weekly($docA);
    $res = book_appointment($sid, $date, hd_patient('Moving Patient', '0721110012'), 'online', $a['ref']);
    assert_true($res['ok'], $res['error'] ?? '');
    $new = appointment_invoice((int)$res['appointment']['id']);
    assert_same([(int)$inv['id'], $inv['total'], 'paid'], [(int)$new['id'], $new['total'], $new['status']]);
    assert_same('admin', $res['appointment']['source']);
    // the old booking, reopened by the desk, gets an invoice of its own again
    assert_same(null, reopen_appointment(get_appointment_by_ref($a['ref']), 'booked'));
    assert_true((int)appointment_invoice((int)$a['id'])['id'] !== (int)$inv['id']);
});

/* ---------- nights ---------- */

test('a token after midnight shows its real day, and last night\'s session stays open to the desk', function () use ($docB) {
    assert_same('12.30 am (Fri 1 Jan)', estimated_when(['start_time' => '22:00', 'minutes_per_patient' => 10], '2026-12-31', 16));
    assert_same('10.00 pm', estimated_when(['start_time' => '22:00', 'minutes_per_patient' => 10], '2026-12-31', 1));
    $y = date('Y-m-d', strtotime('yesterday'));
    db()->prepare('INSERT INTO schedules (doctor_id, weekday, start_time, end_time, max_patients, minutes_per_patient, room, active) VALUES (?,?,?,?,20,10,NULL,1)')
        ->execute([$docB, weekday_of($y), '23:59', '23:58']);
    $sid = (int)db()->lastInsertId();
    $ids = fn(int $now) => array_map(fn($r) => (int)$r['schedule']['id'], sessions_since_yesterday($now));
    assert_true(in_array($sid, $ids(strtotime('today 01:00')), true), 'still running');
    assert_true(!in_array($sid, $ids(strtotime('today 23:59')), true), 'over');
    if (time() < strtotime('today 23:55')) assert_true(book_appointment($sid, $y, hd_patient('Night Patient', '0721110013'), 'admin')['ok'], 'desk booking after midnight');
    db()->prepare('UPDATE schedules SET active = 0 WHERE id = ?')->execute([$sid]);
    assert_true(in_array($sid, array_map(fn($r) => (int)$r['schedule']['id'], sessions_to_print($y)), true) || time() >= strtotime('today 23:55'), 'a session switched off still prints its patients');
});

/* ---------- lab, leave, files ---------- */

test('a comma typed as a decimal point is refused, never read as a bigger number', function () {
    assert_same('', lab_flag('90,5', '70 - 140'));
    assert_true(lab_comma_decimal('90,5'));
    assert_true(!lab_comma_decimal('150,000'));
    assert_same('H', lab_flag('450,000', '150000 - 410000'));
});

test('leave saved twice is one leave, its patients are listed, and a cancelled booking is not reopened that day', function () use ($main, $docA) {
    $s = hd_session($docA, '12:00', 6);
    $a = hd_book($s, hd_patient('Leave Patient', '0721110014'));
    $post = fn(array $f) => $main->post('admin/leaves.php', ['csrf' => $main->get('admin/leaves.php')->csrf()] + $f);
    $r = $post(['action' => 'add', 'doctor_id' => (string)$docA, 'schedule_id' => '', 'from' => $s[1], 'to' => '', 'reason' => 'Away']);
    assert_contains((string)$r->location, 'appointments.php?from=' . $s[1]);
    assert_contains($main->get('admin/' . $r->location)->body, 'Leave Patient');
    $post(['action' => 'add', 'doctor_id' => (string)$docA, 'schedule_id' => '', 'from' => $s[1], 'to' => '', 'reason' => 'Away']);
    assert_same(1, (int)hd_row('SELECT COUNT(*) AS n FROM leaves WHERE doctor_id = ? AND leave_date = ?', [$docA, $s[1]])['n']);
    cancel_appointment($a, 'hospital');
    assert_contains((string)reopen_appointment(get_appointment_by_ref($a['ref']), 'booked'), 'on leave');
    $post(['action' => 'add', 'doctor_id' => (string)$docA, 'schedule_id' => '', 'from' => $s[1], 'to' => date('Y-m-d'), 'reason' => 'Conference trip']);
    assert_contains($main->get('admin/leaves.php')->body, 'value="Conference trip"');
});

test('a refused desk booking keeps the doctor, the fee and the payment that were chosen', function () use ($main, $docB) {
    $main->post('admin/walkin.php', ['csrf' => $main->get('admin/walkin.php')->csrf(), 'action' => 'book', 'date' => date('Y-m-d'), 'patient_name' => 'Kept Form', 'phone' => '07',
        'schedule' => "new:$docB", 'extra_time' => '21:15', 'doctor_fee' => '1200', 'payment' => 'cash', 'age' => '', 'gender' => '', 'nic' => '', 'notes' => '']);
    $b = $main->get('admin/walkin.php')->body;
    assert_true((bool)preg_match('/value="new:' . $docB . '"[^>]* selected/', $b), 'doctor');
    assert_contains($b, 'value="21:15"');
    assert_contains($b, 'value="1200"');
    assert_true((bool)preg_match('/name="payment" value="cash" checked/', $b), 'payment');
});

test('a value too big for its box is explained, not a blank error, and a huge id is simply not found', function () use ($main) {
    $main->post('admin/courses.php', ['csrf' => $main->get('admin/courses.php?new=1')->csrf(), 'title' => 'Long Intake', 'level' => '', 'duration' => '', 'intake' => str_repeat('x', 90), 'fee' => '', 'requirements' => '', 'description' => '', 'sort_order' => '99999999999', 'active' => '1']);
    assert_same(60, strlen(hd_row("SELECT intake FROM courses WHERE title = 'Long Intake'")['intake']));
    assert_same(302, $main->get('admin/invoice.php?id=99999999999')->code);
    assert_same(true, in_array($main->get('doctor.php?id=99999999999')->code, [302, 404], true));
});

test('spreadsheet cells starting with a formula sign are made plain text', function () {
    assert_same("'=HYPERLINK(1)", csv_safe('=HYPERLINK(1)'));
    assert_same("'\t=1", csv_safe("\t=1"));
    assert_same('-250.00', csv_safe('-250.00'));
    assert_same('Kamal', csv_safe('Kamal'));
});

test('photos without the image library lose their location data', function () {
    $chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    $sig = "\x89PNG\r\n\x1a\n";
    $keep = $chunk('IHDR', str_repeat("\0", 13)) . $chunk('IDAT', 'data') . $chunk('IEND', '');
    $png = $sig . $chunk('IHDR', str_repeat("\0", 13)) . $chunk('eXIf', 'GPS here') . $chunk('tEXt', 'a') . $chunk('IDAT', 'data') . $chunk('IEND', '');
    assert_same($sig . $keep, photo_png_strip_metadata($png));
    $w = fn(string $t, string $d) => $t . pack('V', strlen($d)) . $d . (strlen($d) % 2 ? "\0" : '');
    $riff = fn(string $b) => 'RIFF' . pack('V', 4 + strlen($b)) . 'WEBP' . $b;
    assert_same($riff($w('VP8X', "\x10" . str_repeat("\0", 9)) . $w('VP8 ', 'pix')), photo_webp_strip_metadata($riff($w('VP8X', "\x1C" . str_repeat("\0", 9)) . $w('VP8 ', 'pix') . $w('EXIF', 'GPS here'))));
    assert_same('not a photo', photo_webp_strip_metadata('not a photo'));
});

/* ---------- activity log, roles ---------- */

test('the activity log shows price and booking changes to the main admin only', function () use ($main, $base, $docA) {
    $a = hd_book(hd_session($docA, '13:00'), hd_patient('Log Patient', '0721110015'));
    $inv = appointment_invoice((int)$a['id']);
    $item = (int)invoice_items((int)$inv['id'])[0]['id'];
    $main->post('admin/invoice.php', ['csrf' => $main->get('admin/invoice.php?id=' . $inv['id'])->csrf(), 'id' => (string)$inv['id'], 'action' => 'prices', "price[$item]" => '77']);
    $log = $main->get('admin/activity.php?q=' . $inv['invoice_no']);
    assert_same(200, $log->code);
    assert_contains($log->body, '→ Rs. 77');
    db()->prepare("INSERT INTO admins (username, name, password_hash, created_at, role) VALUES ('deskhard', 'Desk', ?, ?, 'reception')")->execute([password_hash('desk-pass-1', PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
    assert_same(302, hd_login($base, ['deskhard', 'desk-pass-1'])->get('admin/activity.php')->code);
});

test('opening hours show in Sinhala on the Sinhala site', function () {
    assert_contains(in_lang('si', fn() => opening_hours()), 'පැය 24');
    assert_same(setting('opening_hours'), in_lang('en', fn() => opening_hours()));
});

test('visitors never read the notes to staff, and the texts the site came with are in Sinhala on the Sinhala site', function () use ($base) {
    $c = new Client($base);
    $paths = ['index.php', 'services.php', 'careers.php', 'academy.php', 'opd.php', 'news.php', 'page.php?slug=facilities', 'page.php?slug=laboratory', 'page.php?slug=cosmetics', 'post.php?id=1', 'post.php?id=2', 'post.php?id=3'];
    foreach ($paths as $p) foreach (['en', 'si'] as $lang) {
        $r = $c->get($p . (str_contains($p, '?') ? '&' : '?') . "lang=$lang");
        assert_same(200, $r->code, $p);
        assert_true(!str_contains($r->body, '(Sample'), "$p in $lang shows: " . substr($r->body, max(0, (int)strpos($r->body, '(Sample') - 200), 300));
    }
    $si = $c->get('page.php?slug=laboratory&lang=si')->body;
    assert_contains($si, '<h1>රසායනාගාරය</h1>');
    assert_not_contains($si, 'Most reports are ready');
    assert_contains($c->get('page.php?slug=laboratory&lang=en')->body, 'Most reports are ready');
    assert_same('Our own words', in_lang('si', fn() => ct('Our own words')), 'text the hospital wrote stays as written');
    assert_same("Tests (Sample size 5)", ct('Tests (Sample size 5)'));
    assert_same('Laboratory', in_lang('en', fn() => ct("Laboratory\n\n(Sample text. Edit this page in Admin → Website pages.)")));
});

test('a list written in Sinhala is split at its line ends only, not inside a letter', function () use ($base) {
    $list = "අපගේ සේවාව\r\nක්‍රියාත්මක රෝහලක් තුළ පුහුණුව\n\nපිළිගන්නා සහතික";
    assert_same(['අපගේ සේවාව', 'ක්‍රියාත්මක රෝහලක් තුළ පුහුණුව', 'පිළිගන්නා සහතික'], lines($list));
    assert_same(['අග්නිය', 'රුධිරය'], package_tests(['tests' => "අග්නිය\nරුධිරය"]));
    assert_contains((new Client($base))->get('academy.php?lang=si')->body, 'ක්‍රියාත්මක රෝහලක් තුළ ප්‍රායෝගික පුහුණුව');
});
