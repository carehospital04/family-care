<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Front desk: roles, patients, channelling and lab invoices, loyalty discount, payments, the lab report payment gate, day totals.
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

$seed = seed_sample_data(db());
$base = start_server();

foreach (['reception' => 'reception', 'nurse' => 'lab', 'devteam' => 'dev'] as $user => $role) {
    db()->prepare('INSERT INTO admins (username, name, password_hash, created_at, role) VALUES (?,?,?,?,?)')
        ->execute([$user, ucfirst($user), password_hash('preview-only', PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $role]);
}

/** A fresh-connection read: the web server writes the same SQLite file */
function one(string $sql, array $params = []): mixed
{
    $pdo = db_connect([PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_NUM)[0][0] ?? null;
}

function signed_in(string $base, string $user): Client
{
    $c = new Client($base);
    $r = $c->post('admin/login.php', ['csrf' => $c->get('admin/login.php')->csrf(), 'username' => $user, 'password' => 'preview-only']);
    assert_same(302, $r->code, "sign in as $user");
    return $c;
}

/* ---------- roles ---------- */

test('the lab login opens only the lab pages; everything else sends it to lab orders', function () use ($base) {
    $lab = signed_in($base, 'nurse');
    foreach (['lab_orders.php', 'lab_reports.php', 'lab_tests.php', 'account.php'] as $p) assert_same(200, $lab->get("admin/$p")->code, $p);
    foreach (['index.php', 'reception.php', 'appointments.php', 'doctors.php', 'settings.php', 'day.php'] as $p) {
        $r = $lab->get("admin/$p");
        assert_same(302, $r->code, $p);
        assert_same('lab_orders.php', $r->location, $p);
    }
});

test('the reception login opens the front desk pages but not settings, doctors or lab tests', function () use ($base) {
    $desk = signed_in($base, 'reception');
    foreach (['reception.php', 'day.php', 'appointments.php', 'lab_orders.php'] as $p) assert_same(200, $desk->get("admin/$p")->code, $p);
    foreach (['settings.php', 'doctors.php', 'lab_tests.php', 'lab_reports.php'] as $p) assert_same(302, $desk->get("admin/$p")->code, $p);
});

test('the development team login has full access, like the main admin', function () use ($base) {
    $dev = signed_in($base, 'devteam');
    foreach (['index.php', 'settings.php', 'doctor_accounts.php', 'reception.php', 'lab_tests.php', 'day.php'] as $p) assert_same(200, $dev->get("admin/$p")->code, $p);
    assert_true(admin_can('settings.php', 'dev') && admin_can('reception.php', 'main'));
    assert_true(!admin_can('settings.php', 'lab') && !admin_can('reception.php', 'lab'));
});

/* ---------- patients and invoices ---------- */

test('a patient is found or created by phone, once, and keeps one number from 027941 up', function () {
    $before = sprintf('%06d', (int)one("SELECT value FROM counters WHERE name = 'patient_no'") + 1);
    assert_true((int)$before >= 27941, $before);
    $a = find_or_create_patient(['name' => 'Nimal Perera', 'phone' => '0771112223', 'age' => 40]);
    $b = find_or_create_patient(['name' => 'Nimal P', 'phone' => '077 111 2223']);
    assert_same((int)$a['id'], (int)$b['id']);
    assert_same($before, $a['patient_no']);
    assert_same($a['patient_no'], $b['patient_no']);
    $c = find_or_create_patient(['name' => 'Next One', 'phone' => '0771112224']);
    assert_same(sprintf('%06d', (int)$a['patient_no'] + 1), $c['patient_no']);
    assert_same((int)$a['id'], (int)patient_by_phone('0771112223')['id']);
});

test('the loyalty tick takes 10% off and updates the total; payments set part paid, then paid', function () {
    $p = find_or_create_patient(['name' => 'Loyal Patient', 'phone' => '0712223334']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Doctor fee', 'price' => 2000], ['description' => 'Hospital charge', 'price' => 500]]);
    $inv = get_invoice($id);
    assert_same(2500.0, (float)$inv['total']);
    assert_same('unpaid', $inv['status']);
    assert_true((bool)preg_match('/^C-\d{6}-\d{3}$/', $inv['invoice_no']), $inv['invoice_no']);
    make_loyalty_customer((int)$p['id']);
    assert_same(2500.0, (float)get_invoice($id)['total'], 'an invoice made before is left as it was');
    set_invoice_loyalty($id, true);
    $inv = get_invoice($id);
    assert_same(250.0, (float)$inv['discount']);
    assert_same(2250.0, (float)$inv['total']);
    assert_same('That is more than the amount due (Rs. 2,250).', add_payment($id, 3000, 'cash', null));
    assert_same(null, add_payment($id, 1000, 'cash', null));
    assert_same('part', get_invoice($id)['status']);
    assert_same(1250.0, patient_due((int)$p['id']));
    assert_same(null, add_payment($id, 1250, 'online', null));
    assert_same('paid', get_invoice($id)['status']);
    assert_same(0.0, patient_due((int)$p['id']));
    set_invoice_loyalty($id, false); // untick after paying: Rs. 250 is due again
    assert_same('part', get_invoice($id)['status']);
});

test('taking a payment back reopens the amount due', function () {
    $p = find_or_create_patient(['name' => 'Refund Patient', 'phone' => '0713334445']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 1000]]);
    add_payment($id, 1000, 'cash', null);
    $pid = (int)invoice_payments($id)[0]['id'];
    assert_same($id, delete_payment($pid));
    assert_same('unpaid', get_invoice($id)['status']);
});

test('an online booking registers the patient and makes a Rs. 5,000 channelling invoice in the same transaction', function () use ($seed) {
    $demo = (int)$seed["demo_doctor_id"];
    $s = null;
    for ($i = 9; $i < 16 && !$s; $i++) { // a day well ahead, clear of the other tests' bookings
        $date = date('Y-m-d', strtotime("today +$i days"));
        $st = db()->prepare('SELECT * FROM schedules WHERE doctor_id = ? AND weekday = ? AND active = 1');
        $st->execute([$demo, (int)date('w', strtotime($date))]);
        $s = $st->fetch() ?: null;
    }
    assert_true((bool)$s, 'a schedule');
    $_SERVER["REMOTE_ADDR"] = "203.0.113.77"; // a fresh address: the per-device booking limit counts the sample bookings
    $res = book_appointment((int)$s['id'], $date, ['name' => 'Online Patient', 'phone' => '0754445556', 'age' => 33, 'gender' => '', 'nic' => '', 'notes' => 'Chest pain'], 'online');
    assert_true($res['ok'], $res['error'] ?? '');
    $appt = $res['appointment'];
    $inv = appointment_invoice((int)$appt['id']);
    assert_true((bool)$inv, 'invoice made');
    assert_same(5000.0, (float)$inv['total']);
    assert_contains((string)invoice_items((int)$inv['id'])[0]['description'], 'consultation and medicine');
    $p = patient_by_phone('0754445556');
    assert_same((int)$p['id'], (int)db()->query('SELECT patient_id FROM appointments WHERE id = ' . (int)$appt['id'])->fetchColumn());
});

test('a lab invoice holds the ticked tests; its report stays locked until the bill is fully paid', function () use ($base) {
    $p = find_or_create_patient(['name' => 'Lab Gate', 'phone' => '0765556667']);
    $tid = (int)db()->query("SELECT id FROM lab_tests WHERE active = 1 ORDER BY id LIMIT 1")->fetchColumn()
        ?: (db()->exec("INSERT INTO lab_tests (name, price, active, sort_order) VALUES ('Full blood count', 800, 1, 0)") ? (int)db()->lastInsertId() : 0);
    assert_same('Tick at least one lab test.', create_lab_invoice((int)$p['id'], [], null, null));
    $inv = create_lab_invoice((int)$p['id'], [$tid, $tid], null, null);
    assert_true(is_int($inv), (string)$inv);
    assert_same(1, count(invoice_items($inv)));
    assert_true(str_starts_with(get_invoice($inv)['invoice_no'], 'L-'));
    $report = ['invoice_id' => $inv];
    assert_true(!lab_report_unlocked($report), 'unpaid: locked');
    add_payment($inv, (float)get_invoice($inv)['total'] / 2, 'cash', null);
    assert_true(!lab_report_unlocked($report), 'part paid: locked');
    add_payment($inv, (float)get_invoice($inv)['total'] - (float)get_invoice($inv)['paid'], 'online', null);
    assert_true(lab_report_unlocked($report), 'paid: open');
    assert_true(lab_report_unlocked(['invoice_id' => null]), 'old reports without an invoice stay open');
});

test('day totals count patients and split cash and online', function () {
    $s = day_summary(date('Y-m-d'));
    foreach (['patients', 'collected', 'billed'] as $k) assert_true(array_key_exists($k, $s), $k);
    assert_true((float)$s['collected'] > 0, 'payments today');
});

/* ---------- pages ---------- */

test('reception finds a registered patient by phone and shows their due amount and invoices', function () use ($base) {
    $desk = signed_in($base, 'reception');
    $r = $desk->get('admin/reception.php?q=' . urlencode('0712223334'));
    assert_same(200, $r->code);
    assert_contains($r->body, 'Loyal Patient');
    $pid = (int)one("SELECT id FROM patients WHERE phone = '0712223334'");
    $page = $desk->get("admin/patient.php?id=$pid");
    assert_same(200, $page->code);
    assert_contains($page->body, 'C-');
});

test('the invoice page ticks loyalty and takes a payment; the A5 print shows the invoice number and print time', function () use ($base) {
    $p = find_or_create_patient(['name' => 'Desk Pay', 'phone' => '0726667778']);
    make_loyalty_customer((int)$p['id']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 3000]]);
    $desk = signed_in($base, 'reception');
    $page = $desk->get("admin/invoice.php?id=$id");
    assert_same(200, $page->code);
    $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'loyalty', 'loyalty' => '1']);
    assert_same(2700.0, (float)one('SELECT total FROM invoices WHERE id = ?', [$id]));
    $desk->post('admin/invoice.php', ['csrf' => $desk->get("admin/invoice.php?id=$id")->csrf(), 'id' => $id, 'action' => 'pay', 'amount' => '2700', 'method' => 'cash']);
    assert_same('paid', one('SELECT status FROM invoices WHERE id = ?', [$id]));
    $print = $desk->get("admin/invoice.php?id=$id&print=1");
    assert_contains($print->body, (string)one('SELECT invoice_no FROM invoices WHERE id = ?', [$id]));
    assert_contains($print->body, 'A5');
    assert_true(one('SELECT printed_at FROM invoices WHERE id = ?', [$id]) !== null, 'print time saved');
});

test('the invoice shows the loyalty discount only for a loyalty customer; one already given can still be taken off', function () use ($base) {
    $p = find_or_create_patient(['name' => 'Desk Not Loyal', 'phone' => '0726667701']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 3000]]);
    $loyal = fn(int $v) => db()->prepare('UPDATE patients SET loyalty = ? WHERE id = ?')->execute([$v, $p['id']]);
    $desk = signed_in($base, 'reception');
    $loyal(0);
    $body = $desk->get("admin/invoice.php?id=$id")->body;
    assert_not_contains($body, 'name="loyalty"');
    assert_not_contains($body, 'Loyalty discount');
    $loyal(1);
    assert_contains($desk->get("admin/invoice.php?id=$id")->body, 'Give the loyalty discount (10%)');
    $desk->post('admin/invoice.php', ['csrf' => $desk->get("admin/invoice.php?id=$id")->csrf(), 'id' => $id, 'action' => 'loyalty', 'loyalty' => '1']);
    assert_same(2700.0, (float)one('SELECT total FROM invoices WHERE id = ?', [$id]));
    $loyal(0);
    $page = $desk->get("admin/invoice.php?id=$id");
    assert_contains($page->body, 'no longer a loyalty customer');
    $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'loyalty']);
    assert_same(3000.0, (float)one('SELECT total FROM invoices WHERE id = ?', [$id]));
    assert_not_contains($desk->get("admin/invoice.php?id=$id")->body, 'name="loyalty"');
});

test('reception changes the patient no. on the invoice; bad or taken numbers are refused', function () use ($base) {
    $p = find_or_create_patient(['name' => 'Renumber Me', 'phone' => '0727778889']);
    $other = find_or_create_patient(['name' => 'Has Number', 'phone' => '0727778890']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 1000]]);
    $desk = signed_in($base, 'reception');
    $save = fn(string $no) => $desk->post('admin/invoice.php', ['csrf' => $desk->get("admin/invoice.php?id=$id")->csrf(), 'id' => $id, 'action' => 'patient_no', 'patient_no' => $no]);
    assert_contains($desk->get("admin/invoice.php?id=$id")->body, 'name="patient_no"');
    $save(' kh-0042 ');
    assert_same('KH-0042', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]));
    assert_contains($desk->get("admin/invoice.php?id=$id&print=1")->body, 'KH-0042');
    $r = $save(strtolower((string)$other['patient_no']));
    assert_contains($desk->get('admin/' . $r->location)->body, 'already Has Number');
    $r = $save('<b>x</b>');
    assert_contains($desk->get('admin/' . $r->location)->body, 'up to 12 letters');
    assert_same('KH-0042', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]));
    // Typed without the leading zero it is still 6 wide. A number typed by hand does not move the count (a typo like
    // 99001 must not push every later patient to 099002), and the count skips a number someone already has.
    $next = (int)one("SELECT value FROM counters WHERE name = 'patient_no'") + 1;
    $save('99001');
    assert_same('099001', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]));
    assert_same(sprintf('%06d', $next), find_or_create_patient(['name' => 'After Edit', 'phone' => '0727778891'])['patient_no']);
    $save((string)($next + 1));
    assert_same(sprintf('%06d', $next + 2), find_or_create_patient(['name' => 'Skips Taken', 'phone' => '0727778892'])['patient_no']);
    $save('27');
    assert_same('000027', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]));
    assert_contains($desk->get('admin/reception.php?q=27')->body, 'Renumber Me');
    // Every invoice for the patient shows the one number
    $id2 = create_invoice('lab', (int)$p['id'], [['description' => 'FBC', 'price' => 900]]);
    assert_contains($desk->get("admin/invoice.php?id=$id2&print=1")->body, '000027');
    assert_contains($desk->get("admin/invoice.php?id=$id&print=1")->body, '000027');
});

test('the lab login cannot open invoices or patients', function () use ($base) {
    $lab = signed_in($base, 'nurse');
    assert_same(302, $lab->get('admin/invoice.php?id=1')->code);
    assert_same(302, $lab->get('admin/patient.php?id=1')->code);
});

/* ---------- walk-in: details, doctor and payment in one step ---------- */

/** The first open channelling session from today on: [schedule id, date] */
function open_session(): array
{
    for ($i = 0; $i < 14; $i++) {
        $d = date('Y-m-d', strtotime("+$i day"));
        foreach (sessions_on($d) as $r) if (!in_array($r['state'], ['leave', 'walkin', 'full'], true) && ($i > 0 || strtotime("$d {$r['schedule']['end_time']}") > time())) return [(int)$r['schedule']['id'], $d];
    }
    throw new RuntimeException('no open session in the sample data');
}

test('an unregistered patient is booked in one step, registered with it, and paid in full or left unpaid', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $page = $desk->get('admin/reception.php?q=0764440001&date=' . $date);
    assert_contains($page->body, 'they are registered with the booking');
    assert_contains($page->body, 'name="payment" value="cash"');
    foreach (['0764440001' => 'cash', '0764440002' => 'online', '0764440003' => ''] as $phone => $pay) {
        $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
            'patient_name' => "Walk in $phone", 'phone' => $phone, 'age' => '40', 'gender' => 'female', 'payment' => $pay]);
        assert_same(302, $r->code);
        assert_true((bool)preg_match('/^invoice\.php\?id=(\d+)$/', (string)$r->location, $m), 'the booking opens its invoice: ' . $r->location);
        $inv = get_invoice((int)$m[1]);
        assert_same("Walk in $phone", (string)one('SELECT name FROM patients WHERE phone = ?', [$phone]), 'registered with the booking');
        assert_same((int)one('SELECT id FROM patients WHERE phone = ?', [$phone]), (int)$inv['patient_id']);
        if ($pay === '') {
            assert_same('unpaid', $inv['status']);
            assert_same(0, (int)one('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$inv['id']]));
        } else {
            assert_same('paid', $inv['status']);
            assert_same([$pay, (float)$inv['total']], [(string)one('SELECT method FROM payments WHERE invoice_id = ?', [$inv['id']]), (float)one('SELECT amount FROM payments WHERE invoice_id = ?', [$inv['id']])]);
        }
        $body = $desk->get('admin/' . $r->location)->body;
        assert_contains($body, 'Print the invoice and the doctor slip here.');
        assert_contains($body, 'slip.php?appointment=' . (int)$inv['appointment_id'] . '&amp;print=1');
    }
});

test('only the reception tick makes a loyalty customer: at booking, at registering or on the profile; then the card opens', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $loyalty = fn(string $phone) => (int)patient_by_phone($phone)['loyalty'];
    $page = $desk->get('admin/walkin.php?date=' . $date);
    assert_contains($page->body, '<input type="checkbox" name="make_loyalty" value="1">');
    $book = function (string $phone, array $extra = []) use ($desk, $page, $sch, $date): array {
        $r = $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
            'patient_name' => 'Tick Test', 'phone' => $phone, 'payment' => 'cash'] + $extra);
        assert_true((bool)preg_match('/^invoice\.php\?id=(\d+)$/', (string)$r->location, $m), (string)$r->location);
        return get_invoice((int)$m[1]);
    };
    // not ticked: no discount and no card
    $inv = $book('0764441001');
    assert_same([0, 0], [$loyalty('0764441001'), (int)$inv['discount_pct']]);
    assert_not_contains($desk->get('admin/invoice.php?id=' . $inv['id'])->body, 'card.php');
    // ticked: 10% off this bill, and the card is one press away on the invoice and on Reception
    $inv = $book('0764441002', ['make_loyalty' => '1']);
    assert_same([1, 10, 'paid'], [$loyalty('0764441002'), (int)$inv['discount_pct'], (string)one('SELECT status FROM invoices WHERE id = ?', [$inv['id']])]);
    $card = 'card.php?id=' . (int)$inv['patient_id'];
    assert_contains($desk->get('admin/invoice.php?id=' . $inv['id'])->body, $card);
    assert_contains($desk->get('admin/reception.php?q=0764441002')->body, $card);
    $body = $desk->get('admin/' . $card)->body;
    foreach (['data-print="front" ', 'data-print="back" ', 'Print both sides'] as $want) assert_contains($body, $want);
    // a patient already registered is offered the tick too
    assert_contains($desk->get('admin/reception.php?q=0764441001')->body, 'name="make_loyalty"');
    // a mistake keeps the tick
    $r = $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => '', 'date' => $date, 'patient_name' => 'Tick Test', 'phone' => '0764441005', 'make_loyalty' => '1']);
    assert_contains($desk->get('admin/' . $r->location)->body, '<input type="checkbox" name="make_loyalty" value="1" checked>');
    // registering without a booking
    foreach (['0764441003' => 0, '0764441004' => 1] as $phone => $want) {
        $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'register', 'patient_name' => 'Tick Test', 'phone' => $phone] + ($want ? ['make_loyalty' => '1'] : []));
        assert_same($want, $loyalty($phone));
    }
    // an online booking cannot ask for it
    $res = book_appointment($sch, date('Y-m-d', strtotime("$date +7 days")), ['name' => 'Online Tick', 'phone' => '0764441006', 'age' => '', 'gender' => '', 'nic' => '', 'notes' => '', 'loyalty' => '1', 'make_loyalty' => '1']);
    assert_true($res['ok'], $res['error'] ?? '');
    assert_same(0, $loyalty('0764441006'));
});

test('once a loyalty customer, every later bill has 10% off by itself: desk, New patient tab, online and lab', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $next = date('Y-m-d', strtotime("$date +7 days"));
    $page = $desk->get('admin/walkin.php?date=' . $next);
    $phone = '0764442001';
    $check = function (int $id, string $what): void {
        $i = get_invoice($id);
        assert_same([10, round((float)$i['subtotal'] * 0.9, 2)], [(int)$i['discount_pct'], (float)$i['total']], $what);
        assert_true((float)$i['subtotal'] > 0, $what);
    };
    $first = ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $next, 'patient_name' => 'Comes Again', 'phone' => $phone, 'doctor_fee' => '1500'];
    foreach (['first visit' => ['make_loyalty' => '1'], 'second visit, nothing ticked' => []] as $what => $extra) {
        $r = $desk->post('admin/walkin.php', $first + $extra);
        preg_match('/id=(\d+)/', (string)$r->location, $m);
        $check((int)$m[1], $what);
        assert_contains($desk->get('admin/' . $r->location)->body, 'Loyalty discount (10%) taken off.');
    }
    $p = patient_by_phone($phone);
    $res = book_appointment($sch, $next, ['name' => 'Comes Again', 'phone' => $phone, 'age' => '', 'gender' => '', 'nic' => '', 'notes' => ''], 'online');
    assert_true($res['ok'], $res['error'] ?? '');
    $check((int)appointment_invoice((int)$res['appointment']['id'])['id'], 'online');
    $test = (int)one('SELECT id FROM lab_tests WHERE active = 1 AND price > 0 ORDER BY id LIMIT 1');
    $check((int)create_lab_invoice((int)$p['id'], [$test], null, null), 'lab');
    assert_same(1, (int)patient_by_phone($phone)['loyalty'], 'still a loyalty customer');
});

test('Reception shows one job at a time: today\'s list first, the booking form after a search, and Arrived in one press', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $home = $desk->get('admin/reception.php');
    assert_contains($home->body, 'id="today"');
    assert_not_contains($home->body, 'id="book"');
    $page = $desk->get('admin/reception.php?q=0764443002&date=' . $date);
    assert_contains($page->body, 'id="book"');
    assert_not_contains($page->body, 'id="today"');
    // a refused booking keeps what was typed, and the date
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => '999999', 'date' => $date, 'patient_name' => 'Kept Name', 'phone' => '0764443002', 'notes' => 'kept note']);
    assert_contains((string)$r->location, 'date=' . $date);
    $page = $desk->get('admin/reception.php?q=0764443002&date=' . $date);
    foreach (['Kept Name', 'kept note', 'name="date" value="' . $date . '"'] as $kept) assert_contains($page->body, $kept);
    // Arrived: only changes the status and comes back to Reception; a cancelled booking is not reopened by it
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date, 'patient_name' => 'Kept Name', 'phone' => '0764443002']);
    $id = (int)one("SELECT id FROM appointments WHERE phone = '0764443002' ORDER BY id DESC LIMIT 1");
    $press = fn() => $desk->post('admin/appointments.php', ['csrf' => $page->csrf(), 'action' => 'status', 'id' => $id, 'status' => 'arrived', 'back' => 'reception.php']);
    assert_contains((string)$press()->location, 'reception.php');
    assert_same('arrived', one("SELECT status FROM appointments WHERE id = $id"));
    db()->exec("UPDATE appointments SET status = 'cancelled' WHERE id = $id");
    $press();
    assert_same('cancelled', one("SELECT status FROM appointments WHERE id = $id"));
});

test('the long menu groups are folded, open on their own pages; every setting is still on the settings page', function () use ($base) {
    $main = signed_in($base, 'devteam');
    $home = $main->get('admin/index.php')->body;
    assert_same(2, substr_count($home, '<details class="side__fold">'));
    $set = $main->get('admin/settings.php')->body;
    assert_same(1, substr_count($set, '<details class="side__fold" open>'));
    foreach (['hospital_name', 'tiktok_url', 'loyalty_pct', 'experience_years_hospital', 'wa_token', 'firebase_enabled', 'lh_name', 'lh_bottom_mm'] as $k) assert_contains($set, 'name="' . $k . '"');
    assert_not_contains(signed_in($base, 'reception')->get('admin/reception.php')->body, 'side__fold');
});

test('reception can untick the discount on one bill; paid in full is then the whole price, and the next bill has it again', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $p = find_or_create_patient(['name' => 'One Bill', 'phone' => '0764443001']);
    make_loyalty_customer((int)$p['id']);
    $csrf = $desk->get('admin/reception.php?q=0764443001&date=' . $date)->csrf();
    $book = function (array $extra) use ($desk, $csrf, $sch, $date): array {
        $r = $desk->post('admin/reception.php', ['csrf' => $csrf, 'action' => 'book', 'schedule' => $sch, 'date' => $date, 'patient_name' => 'One Bill',
            'phone' => '0764443001', 'doctor_fee' => '2000', 'payment' => 'cash', 'loyalty_shown' => '1'] + $extra);
        preg_match('/id=(\d+)/', (string)$r->location, $m);
        return get_invoice((int)$m[1]);
    };
    $inv = $book([]);
    assert_same([0, 'paid'], [(int)$inv['discount_pct'], $inv['status']]);
    assert_same((float)$inv['subtotal'], (float)$inv['paid']);
    $inv = $book(['loyalty' => '1']);
    assert_same([10, 'paid'], [(int)$inv['discount_pct'], $inv['status']]);
    $test = (int)one('SELECT id FROM lab_tests WHERE active = 1 AND price > 0 ORDER BY id LIMIT 1');
    foreach ([0 => [], 10 => ['loyalty' => '1']] as $pct => $extra) {
        $r = $desk->post('admin/patient.php', ['csrf' => $csrf, 'id' => $p['id'], 'action' => 'lab', 'tests' => [$test], 'loyalty_shown' => '1'] + $extra);
        preg_match('/id=(\d+)/', (string)$r->location, $m);
        assert_same($pct, (int)get_invoice((int)$m[1])['discount_pct'], 'lab');
    }
    assert_same(1, (int)patient_by_phone('0764443001')['loyalty'], 'still a loyalty customer');
});

test('a loyalty customer is booked with the discount taken off, then paid; a discount after full payment is refused', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $pt = find_or_create_patient(['name' => 'Loyal Walk In', 'phone' => '0764440009', 'age' => '50', 'gender' => 'male', 'nic' => '']);
    db()->prepare('UPDATE patients SET loyalty = 1 WHERE id = ?')->execute([$pt['id']]);
    $page = $desk->get('admin/reception.php?q=0764440009&date=' . $date);
    assert_contains($page->body, '<input type="checkbox" name="loyalty" value="1" checked>');
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Loyal Walk In', 'phone' => '0764440009', 'payment' => 'online']);
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $inv = get_invoice((int)$m[1]);
    assert_same([10, 'paid'], [(int)$inv['discount_pct'], $inv['status']]);
    assert_same(round((float)$inv['subtotal'] * 0.9, 2), (float)$inv['paid'], 'paid the discounted total');
    // one invoice without the discount, fully paid: ticking loyalty afterwards would overpay it
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Loyal Walk In', 'phone' => '0764440009']);
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $id = (int)$m[1];
    $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'loyalty']);
    add_payment($id, (float)get_invoice($id)['total'], 'cash', null);
    $r = $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'loyalty', 'loyalty' => '1']);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Take the payment back first');
    assert_same([0, 'paid'], [(int)get_invoice($id)['discount_pct'], get_invoice($id)['status']]);
});

test('New patient tab: no search, a patient is registered and booked in an extra session when the doctor has none', function () use ($base) {
    $desk = signed_in($base, 'reception');
    $date = date('Y-m-d', strtotime('+20 days'));
    $doc = (int)one("SELECT id FROM doctors WHERE active = 1 AND booking_mode = 'channel' ORDER BY id LIMIT 1");
    $opd = (int)one("SELECT id FROM doctors WHERE active = 1 AND booking_mode = 'walkin' ORDER BY id LIMIT 1");
    $page = $desk->get('admin/walkin.php?date=' . $date);
    assert_same(200, $page->code);
    assert_contains($page->body, 'href="reception.php">Find a patient</a>');
    assert_contains($page->body, 'aria-current="page">New patient</a>');
    assert_contains($page->body, 'value="new:' . $doc . '"');
    assert_contains($page->body, 'name="extra_time"');
    assert_contains($desk->get('admin/reception.php')->body, 'href="walkin.php">New patient</a>');

    $book = fn(string $phone, int $doctor, string $pay) => $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book',
        'schedule' => 'new:' . $doctor, 'extra_time' => '18:30', 'date' => $date, 'patient_name' => "Extra $phone", 'phone' => $phone,
        'age' => '33', 'gender' => 'male', 'payment' => $pay]);
    $r = $book('0765550001', $doc, 'cash');
    assert_same(302, $r->code);
    assert_true((bool)preg_match('/^invoice\.php\?id=(\d+)$/', (string)$r->location, $m), 'opens the invoice: ' . $r->location);
    $inv = get_invoice((int)$m[1]);
    assert_same('paid', $inv['status']);
    $appt = db()->query('SELECT * FROM appointments WHERE id = ' . (int)$inv['appointment_id'])->fetch();
    $sch = get_schedule((int)$appt['schedule_id']);
    assert_same([$date, '18:30', 1, $doc], [$sch['on_date'], $sch['start_time'], (int)$appt['number'], (int)$appt['doctor_id']]);
    assert_same('Extra 0765550001', (string)one('SELECT name FROM patients WHERE phone = ?', ['0765550001']), 'registered with the booking');
    $body = $desk->get('admin/' . $r->location)->body;
    assert_contains($body, 'Print the invoice and the doctor slip here.');
    assert_contains($desk->get('admin/slip.php?appointment=' . (int)$appt['id'] . '&print=1')->body, 'Extra 0765550001');

    // the same doctor and time again: the same extra session, token 2, unpaid
    $r = $book('0765550002', $doc, '');
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $appt2 = db()->query('SELECT a.* FROM appointments a JOIN invoices i ON i.appointment_id = a.id WHERE i.id = ' . (int)$m[1])->fetch();
    assert_same([(int)$sch['id'], 2, 'unpaid'], [(int)$appt2['schedule_id'], (int)$appt2['number'], get_invoice((int)$m[1])['status']]);

    // an OPD (walk-in) doctor can be booked this way too
    $r = $book('0765550003', $opd, 'online');
    assert_true((bool)preg_match('/^invoice\.php\?id=\d+$/', (string)$r->location), 'OPD doctor booked: ' . $r->location);

    // admin pages list the extra session for that day; the weekly timetable, doctor pages and online booking do not
    $ids = fn(array $rows) => array_map(fn($x) => (int)$x['schedule']['id'], $rows);
    assert_true(in_array((int)$sch['id'], $ids(sessions_on($date, true)), true));
    assert_true(!in_array((int)$sch['id'], $ids(sessions_on($date)), true));
    assert_true(!in_array((int)$sch['id'], array_map(fn($x) => (int)$x['id'], doctor_schedules($doc, false)), true));
    assert_true(!str_contains((string)(new Client($base))->get('timetable.php')->body, '6.30 pm'), 'not on the public timetable');
    $online = book_appointment((int)$sch['id'], $date, ['name' => 'Web', 'phone' => '0765550009', 'nic' => '', 'age' => '', 'gender' => '', 'notes' => ''], 'online');
    assert_true(!$online['ok'], 'online booking can not use an extra session');
    assert_contains($desk->get('admin/walkin.php?date=' . $date)->body, 'extra session)</option>');
    $other = date('Y-m-d', strtotime("$date +7 days"));
    assert_same('invalid', session_state($sch, $other)['state'], 'an extra session runs on its own date only');
});

test('New patient tab: a mistake keeps what was typed; a failed extra-session booking leaves no session behind', function () use ($base) {
    $desk = signed_in($base, 'reception');
    $date = date('Y-m-d', strtotime('+21 days'));
    $doc = (int)one("SELECT id FROM doctors WHERE active = 1 AND booking_mode = 'channel' ORDER BY id DESC LIMIT 1");
    $page = $desk->get('admin/walkin.php?date=' . $date);
    $r = $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => 'new:' . $doc, 'extra_time' => '10:00',
        'date' => $date, 'patient_name' => 'Typed Name Kept', 'phone' => '12', 'age' => '41']);
    assert_same('walkin.php?date=' . $date, $r->location);
    $again = $desk->get('admin/' . $r->location)->body;
    assert_contains($again, 'value="Typed Name Kept"');
    assert_contains($again, 'value="41"');
    // no time for the extra session
    $r = $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => 'new:' . $doc, 'extra_time' => '',
        'date' => $date, 'patient_name' => 'No Time', 'phone' => '0765550011']);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Give the time the doctor will see the patient.');
    // doctor on leave that day: refused, and the extra session made for it is gone
    db()->prepare('INSERT INTO leaves (doctor_id, leave_date, reason, created_at) VALUES (?,?,?,?)')->execute([$doc, $date, 'Away', date('Y-m-d H:i:s')]);
    $before = (int)one('SELECT COUNT(*) FROM schedules');
    $r = $desk->post('admin/walkin.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => 'new:' . $doc, 'extra_time' => '11:00',
        'date' => $date, 'patient_name' => 'On Leave', 'phone' => '0765550012']);
    assert_same('walkin.php?date=' . $date, $r->location);
    assert_same($before, (int)one('SELECT COUNT(*) FROM schedules'));
    assert_same(0, (int)one('SELECT COUNT(*) FROM patients WHERE phone = ?', ['0765550012']));
});

test('a found patient shows Book a doctor with no booking, then big print buttons for the booking', function () use ($base) {
    $desk = signed_in($base, 'reception');
    $pt = find_or_create_patient(['name' => 'Lab Only Patient', 'phone' => '0766660001', 'age' => '16', 'gender' => 'male', 'nic' => '']);
    $page = $desk->get('admin/reception.php?q=0766660001');
    assert_contains($page->body, 'No doctor booked yet, so there is no channelling invoice or doctor slip to print.');
    assert_contains($page->body, 'href="#book">Book a doctor</a>');
    assert_contains($desk->get('admin/patient.php?id=' . (int)$pt['id'])->body, 'href="reception.php?q=0766660001#book">Book a doctor</a>');
    [$sch, $date] = open_session();
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Lab Only Patient', 'phone' => '0766660001', 'payment' => 'cash']);
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $appt = (int)get_invoice((int)$m[1])['appointment_id'];
    foreach (['admin/reception.php?q=0766660001', 'admin/patient.php?id=' . (int)$pt['id']] as $url) {
        $body = $desk->get($url)->body;
        assert_contains($body, 'href="invoice.php?id=' . (int)$m[1] . '&amp;print=1">Print channelling invoice</a>');
        assert_contains($body, 'href="slip.php?appointment=' . $appt . '&amp;print=1">Print doctor slip</a>');
    }
});

test('reception types the doctor fee at booking; an amount that is not a price is refused before booking', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $page = $desk->get('admin/reception.php?date=' . $date);
    assert_contains($page->body, 'name="doctor_fee"');
    assert_contains($page->body, 'data-fee="');
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Fee Patient', 'phone' => '0767770001', 'doctor_fee' => '2,500', 'payment' => 'cash']);
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $inv = get_invoice((int)$m[1]);
    $fee = array_values(array_filter(invoice_items((int)$inv['id']), fn($it) => str_starts_with($it['description'], 'Doctor fee:')));
    assert_same(2500.0, (float)$fee[0]['price']);
    assert_same(round(2500 + (float)setting('hospital_fee'), 2), (float)$inv['total']);
    assert_same(['paid', (float)$inv['total']], [$inv['status'], (float)$inv['paid']], 'paid the changed total');
    $before = (int)one('SELECT COUNT(*) FROM appointments');
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Fee Patient', 'phone' => '0767770002', 'doctor_fee' => 'abc']);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Enter the doctor fee as an amount');
    assert_same($before, (int)one('SELECT COUNT(*) FROM appointments'), 'nothing booked');
});

test('Change prices on the invoice updates the total; a total below what is paid is refused', function () use ($base) {
    $desk = signed_in($base, 'reception');
    [$sch, $date] = open_session();
    $page = $desk->get('admin/reception.php?date=' . $date);
    $r = $desk->post('admin/reception.php', ['csrf' => $page->csrf(), 'action' => 'book', 'schedule' => $sch, 'date' => $date,
        'patient_name' => 'Price Change', 'phone' => '0767770003']);
    preg_match('/id=(\d+)/', (string)$r->location, $m);
    $id = (int)$m[1];
    $items = invoice_items($id);
    $body = $desk->get('admin/invoice.php?id=' . $id)->body;
    assert_contains($body, 'Change prices');
    assert_contains($body, 'name="price[' . (int)$items[0]['id'] . ']"');
    $prices = [];
    foreach ($items as $i => $it) $prices[(int)$it['id']] = $i === 0 ? '3000' : '200';
    $post = fn(array $p) => $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'prices', 'price' => $p]);
    $post($prices);
    $want = 3000 + 200 * (count($items) - 1);
    assert_same([(float)$want, 'unpaid'], [(float)get_invoice($id)['total'], get_invoice($id)['status']]);
    // paid in full, then a lower price would leave it overpaid: refused
    add_payment($id, (float)$want, 'cash', null);
    $prices[(int)$items[0]['id']] = '1000';
    $r = $post($prices);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Take the payment back first');
    assert_same((float)$want, (float)get_invoice($id)['total']);
    // a higher price is fine: the rest is due
    $prices[(int)$items[0]['id']] = '3500';
    $post($prices);
    assert_same(['part', (float)$want + 500], [get_invoice($id)['status'], (float)get_invoice($id)['total']]);
    $prices[(int)$items[0]['id']] = '-5';
    $r = $post($prices);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Enter each price as an amount');
});

test('Patient no. is changed on the invoice or the profile, and every invoice and slip of the patient shows the new one', function () use ($base) {
    $p = find_or_create_patient(['name' => 'Number Change', 'phone' => '0715550001']);
    $other = find_or_create_patient(['name' => 'Number Owner', 'phone' => '0715550002']);
    $id = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 2000]]);
    $id2 = create_invoice('lab', (int)$p['id'], [['description' => 'FBC', 'price' => 800]]);
    $desk = signed_in($base, 'reception');
    $page = $desk->get("admin/invoice.php?id=$id");
    assert_contains($page->body, 'name="patient_no"');

    // On the invoice: typed in small letters with a space, saved in capitals
    $r = $desk->post('admin/invoice.php', ['csrf' => $page->csrf(), 'id' => $id, 'action' => 'patient_no', 'patient_no' => 'opd 2041']);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Patient no. changed to OPD2041');
    assert_same('OPD2041', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]));
    foreach (["admin/invoice.php?id=$id", "admin/invoice.php?id=$id&print=1", "admin/invoice.php?id=$id2&print=1"] as $u) assert_contains($desk->get($u)->body, 'OPD2041');

    // Someone else's number, or one with odd characters, is refused and nothing changes
    foreach ([$other['patient_no'] => 'already Number Owner', 'A B<C>' => 'up to 12 letters', 'ABCDEFGHIJKLM' => 'up to 12 letters'] as $bad => $why) {
        $r = $desk->post('admin/invoice.php', ['csrf' => $desk->get("admin/invoice.php?id=$id")->csrf(), 'id' => $id, 'action' => 'patient_no', 'patient_no' => $bad]);
        assert_contains($desk->get('admin/' . $r->location)->body, $why);
        assert_same('OPD2041', one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]), $bad);
    }

    // On the profile, with the other details
    $prof = $desk->get('admin/patient.php?id=' . $p['id']);
    assert_contains($prof->body, 'value="OPD2041"');
    $r = $desk->post('admin/patient.php', ['csrf' => $prof->csrf(), 'id' => $p['id'], 'action' => 'save', 'patient_no' => 'CH-77', 'name' => 'Number Change', 'age' => '33', 'gender' => '', 'nic' => '']);
    assert_contains($desk->get('admin/' . $r->location)->body, 'Patient no. is now CH-77');
    assert_same(['CH-77', 33], [one('SELECT patient_no FROM patients WHERE id = ?', [$p['id']]), (int)one('SELECT age FROM patients WHERE id = ?', [$p['id']])]);
    assert_contains($desk->get("admin/invoice.php?id=$id2&print=1")->body, 'CH-77');
});
