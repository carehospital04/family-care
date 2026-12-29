<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Doctor sessions end with their password, cancelled bookings owe nothing, a reopened booking needs room, payments
// taken back leave a record, the Staff role stays out of the front desk and lab, and the calendar file's price.
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

$seed = seed_sample_data(db());
$base = start_server();

function fx_row(string $sql, array $args = []): array
{
    $st = db_connect([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC])->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
    return $rows[0] ?? [];
}

function fx_login(string $base, string $dir, array $cred): Client
{
    $c = new Client($base);
    $r = $c->post("$dir/login.php", ['csrf' => $c->get("$dir/login.php")->csrf(), 'username' => $cred[0], 'password' => $cred[1]]);
    assert_same(302, $r->code, "sign in as $cred[0]");
    return $c;
}

/** A desk booking on a fresh one-day session with $max places */
function fx_session(int $doctorId, string $start, int $max): array
{
    $date = date('Y-m-d', strtotime('+3 days'));
    [$sid] = extra_session($doctorId, $date, $start);
    db()->prepare('UPDATE schedules SET max_patients = ? WHERE id = ?')->execute([$max, $sid]);
    return [$sid, $date];
}

function fx_book(array $session, string $phone): array
{
    $res = book_appointment($session[0], $session[1], ['name' => 'Fix Patient', 'phone' => $phone, 'nic' => '', 'age' => '', 'gender' => '', 'notes' => ''], 'admin');
    assert_true($res['ok'], $res['error'] ?? 'booked');
    return $res['appointment'];
}

function fx_status(Client $c, int $id, string $status): string
{
    $c->post('admin/appointments.php', ['csrf' => $c->get('admin/appointments.php')->csrf(), 'action' => 'status', 'id' => (string)$id, 'status' => $status]);
    return $c->get('admin/appointments.php')->body;
}

$doctor = (int)$seed['demo_doctor_id'];
db()->prepare('UPDATE doctors SET fee = 1500 WHERE id = ?')->execute([$doctor]);

test('a new doctor password signs out every other session, and keeps the browser that changed it', function () use ($base, $seed, $doctor) {
    $old = fx_login($base, 'portal', $seed['doctor']);
    $mine = fx_login($base, 'portal', $seed['doctor']);
    assert_same(200, $old->get('portal/index.php')->code);
    $r = $mine->post('portal/password.php', ['csrf' => $mine->get('portal/password.php')->csrf(), 'current' => $seed['doctor'][1], 'new' => 'brandnew99', 'new2' => 'brandnew99']);
    assert_same(302, $r->code);
    assert_same(200, $mine->get('portal/index.php')->code, 'this browser stays signed in');
    assert_same('login.php', $old->get('portal/index.php')->location, 'the other one is signed out');
    save_doctor_login($doctor, $seed['doctor'][0], 'resetpass99', true);
    assert_same('login.php', $mine->get('portal/index.php')->location, 'a reset by the main admin signs out too');
});

test('cancelling a booking closes its unpaid invoice; reopening opens it again', function () use ($base, $seed, $doctor) {
    $main = fx_login($base, 'admin', $seed['admin']);
    $a = fx_book(fx_session($doctor, '08:00', 5), '0770000101');
    $inv = appointment_invoice((int)$a['id']);
    assert_true(patient_due((int)$inv['patient_id']) > 0);
    fx_status($main, (int)$a['id'], 'cancelled');
    assert_same('void', fx_row('SELECT status FROM invoices WHERE id = ?', [$inv['id']])['status']);
    assert_same(0.0, patient_due((int)$inv['patient_id']));
    fx_status($main, (int)$a['id'], 'booked');
    assert_same('unpaid', fx_row('SELECT status FROM invoices WHERE id = ?', [$inv['id']])['status']);
    // one the main admin cancelled by hand is not opened by reopening the booking
    db()->prepare("UPDATE invoices SET status = 'void' WHERE id = ?")->execute([$inv['id']]);
    fx_status($main, (int)$a['id'], 'cancelled');
    fx_status($main, (int)$a['id'], 'booked');
    assert_same('void', fx_row('SELECT status FROM invoices WHERE id = ?', [$inv['id']])['status']);
});

test('a cancelled booking with money on it stays open until the payment is taken back, which leaves a record', function () use ($base, $seed, $doctor) {
    $main = fx_login($base, 'admin', $seed['admin']);
    $a = fx_book(fx_session($doctor, '08:30', 5), '0770000102');
    $id = (int)appointment_invoice((int)$a['id'])['id'];
    assert_same(null, add_payment($id, 500, 'cash', 1));
    assert_contains(fx_status($main, (int)$a['id'], 'cancelled'), 'so it stays open');
    assert_same('part', fx_row('SELECT status FROM invoices WHERE id = ?', [$id])['status']);
    $pid = fx_row('SELECT id FROM payments WHERE invoice_id = ?', [$id])['id'];
    $main->post('admin/invoice.php', ['csrf' => $main->get("admin/invoice.php?id=$id")->csrf(), 'id' => (string)$id, 'action' => 'unpay', 'payment_id' => (string)$pid]);
    assert_same([], fx_row('SELECT id FROM payments WHERE invoice_id = ?', [$id]));
    assert_same('void', fx_row('SELECT status FROM invoices WHERE id = ?', [$id])['status']);
    $t = fx_row("SELECT * FROM trash WHERE kind = 'payment' ORDER BY id DESC");
    assert_contains($t['deleted_by'], '(admin)');
    assert_contains($main->get('admin/trash.php')->body, 'Rs. 500');
    assert_contains((string)trash_restore((int)$t['id']), 'deleted or cancelled');
});

test('a payment put back from Deleted items counts again, but never more than is due', function () use ($doctor) {
    $id = (int)appointment_invoice((int)fx_book(fx_session($doctor, '09:00', 5), '0770000103')['id'])['id'];
    $total = (float)get_invoice($id)['total'];
    add_payment($id, $total, 'cash', 1);
    assert_same($id, delete_payment((int)invoice_payments($id)[0]['id']));
    assert_same('unpaid', get_invoice($id)['status']);
    $tid = (int)fx_row('SELECT MAX(id) AS id FROM trash')['id'];
    add_payment($id, 1, 'cash', 1);
    assert_contains((string)trash_restore($tid), 'more than the amount still due');
    delete_payment((int)invoice_payments($id)[0]['id']);
    assert_same(null, trash_restore($tid));
    assert_same('paid', get_invoice($id)['status']);
});

test('a cancelled booking is not reopened into a full session', function () use ($base, $seed, $doctor) {
    $main = fx_login($base, 'admin', $seed['admin']);
    $s = fx_session($doctor, '09:30', 1);
    $a = fx_book($s, '0770000104');
    fx_status($main, (int)$a['id'], 'cancelled');
    fx_book($s, '0770000105');
    assert_contains(fx_status($main, (int)$a['id'], 'booked'), 'That session is full');
    assert_same('cancelled', fx_row('SELECT status FROM appointments WHERE id = ?', [$a['id']])['status']);
    assert_same(1, booked_count(...$s));
});

test('the Staff role opens appointments and website pages, not the front desk or lab', function () use ($base, $seed) {
    $staff = fx_login($base, 'admin', $seed['staff']);
    foreach (STAFF_BLOCKED_PAGES as $p) assert_same('index.php', $staff->get("admin/$p")->location, $p);
    foreach (['index.php', 'appointments.php', 'inbox.php', 'doctors.php', 'leaves.php', 'content.php', 'media.php', 'account.php'] as $p) {
        $r = $staff->get("admin/$p");
        assert_same(200, $r->code, $p);
        foreach (['reception.php', 'invoice.php', 'slip.php', 'lab_orders.php'] as $no) assert_true(!str_contains($r->body, "href=\"$no"), "$p links to $no");
    }
});

test('doctor_slips.php opened by its own address goes to Doctor logins instead of failing', function () use ($base) {
    $r = (new Client($base))->get('admin/doctor_slips.php');
    assert_same([302, 'doctor_accounts.php'], [$r->code, $r->location]);
});

test('the calendar file shows the invoice total, not the doctor fee', function () use ($doctor) {
    $a = fx_book(fx_session($doctor, '10:00', 5), '0770000106');
    set_invoice_prices((int)appointment_invoice((int)$a['id'])['id'], [invoice_items((int)appointment_invoice((int)$a['id'])['id'])[0]['id'] => '4321']);
    $total = (float)appointment_invoice((int)$a['id'])['total'];
    $code = 'session_id("fxics"); session_name("fcsess"); session_start(); $_SESSION["my_refs"] = [' . var_export($a['ref'], true) . ']; $_GET["ref"] = ' . var_export($a['ref'], true) . '; require "ics.php";';
    $out = (string)shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d session.save_path=' . escapeshellarg(sys_get_temp_dir()) . ' -r ' . escapeshellarg($code));
    assert_contains(str_replace(["\r\n ", '\\,'], ['', ','], $out), fmt_price($total));
});
