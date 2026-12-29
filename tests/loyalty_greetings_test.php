<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Loyalty cards, greeting messages, the private staff address, birthdays from the NIC, and adding several photos.
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

// A stand-in SMS gateway: it writes down every text, and fails when a file says so. No real message can go out.
$mockDir = sys_get_temp_dir() . '/fc-gw-' . bin2hex(random_bytes(5));
mkdir($mockDir);
file_put_contents("$mockDir/gw.php", '<?php file_put_contents(__DIR__ . "/log", json_encode($_POST) . "\n", FILE_APPEND); echo is_file(__DIR__ . "/down") ? "{}" : \'{"status":"success"}\';');
$port = 20000 + random_int(0, 9999);
$gw = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $mockDir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
on_test_exit(function () use ($gw, $mockDir) { proc_terminate($gw); proc_close($gw); array_map('unlink', glob("$mockDir/*")); rmdir($mockDir); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
putenv("FC_SMS_MOCK_URL=http://127.0.0.1:$port/gw.php");

db()->exec("UPDATE settings SET svalue = 'notify_lk' WHERE skey = 'sms_provider'");
db()->exec("UPDATE settings SET svalue = '1' WHERE skey = 'greetings_on'");
db()->exec("UPDATE settings SET svalue = '0770000000' WHERE skey = 'official_number'");
// (the settings above come first: setting() keeps what it reads the first time)
$seed = seed_sample_data(db());
db()->exec("UPDATE patients SET created_at = '2020-01-01 10:00:00'"); // the sample patients are old ones here
$base = start_server();

function lg_texts(): array
{
    global $mockDir;
    $log = is_file("$mockDir/log") ? file("$mockDir/log", FILE_IGNORE_NEW_LINES) : [];
    @unlink("$mockDir/log");
    return array_map(fn($l) => json_decode($l, true), $log);
}

function lg_login(string $base, array $cred): Client
{
    $c = new Client($base);
    assert_same(302, $c->post('admin/login.php', ['csrf' => $c->get('admin/login.php')->csrf(), 'username' => $cred[0], 'password' => $cred[1]])->code);
    return $c;
}

function lg_patient(string $phone, string $name = 'Greeting Patient', string $nic = ''): array
{
    $p = find_or_create_patient(['name' => $name, 'phone' => $phone, 'nic' => $nic]);
    make_loyalty_customer((int)$p['id']);
    db()->prepare("UPDATE patients SET created_at = '2020-01-01 10:00:00' WHERE id = ?")->execute([$p['id']]);
    return get_patient((int)$p['id']);
}

function lg_only(string $kind, ?string $sendOn = null): void
{
    db()->exec('UPDATE greetings SET active = 0');
    db()->prepare("UPDATE greetings SET active = 1 WHERE kind = ?" . ($sendOn ? ' AND send_on = ?' : ''))->execute($sendOn ? [$kind, $sendOn] : [$kind]);
}

test('the date of birth comes out of old and new NIC numbers, women included, and nonsense gives none', function () {
    assert_same('1985-02-01', nic_birthday('850321234V'));
    assert_same('1985-02-01', nic_birthday('855321234v'));
    assert_same('1985-03-01', nic_birthday('850611234V'), 'day 61 is 1 March in every year');
    assert_same('2000-12-31', nic_birthday('200036612345'));
    assert_same(null, nic_birthday('850601234V'), '29 February 1985 does not exist');
    foreach (['', '854001234V', '123', null, '850001234V'] as $bad) assert_same(null, nic_birthday($bad));
    assert_same('1985-02-01', lg_patient('0771110001', 'Nic Patient', '850321234V')['birthday']);
});

test('a loyalty card number is given once, survives a new patient number, and only loyalty customers have one', function () {
    $p = lg_patient('0771110002');
    $no = loyalty_no($p);
    assert_true((bool)preg_match('/^FCH\d{5}$/', (string)$no));
    assert_same($no, loyalty_no($p), 'asking again with the old row gives the same number');
    set_patient_no((int)$p['id'], 'OPD77');
    assert_same((int)$p['id'], (int)patient_by_loyalty_no(strtolower(loyalty_no_text($no)))['id']);
    db()->prepare('UPDATE patients SET loyalty = 0 WHERE id = ?')->execute([$p['id']]);
    assert_same(null, loyalty_no(get_patient((int)$p['id'])));
    $inv = create_invoice('lab', (int)$p['id'], [['description' => 'Test', 'price' => 1000]]);
    assert_same(false, set_invoice_loyalty($inv, true));
    assert_same(1000.0, (float)get_invoice($inv)['total'], 'no discount without being a loyalty customer');
});

test('card numbers run FCH 00001, 00002 …, are found however they are typed, and are never given twice', function () {
    db()->exec('UPDATE patients SET loyalty_no = NULL');
    db()->exec("DELETE FROM settings WHERE skey = 'loyalty_last_no'");
    $a = lg_patient('0771110011');
    $b = lg_patient('0771110012');
    $c = lg_patient('0771110013');
    assert_same(['FCH00001', 'FCH00002'], [loyalty_no($a), loyalty_no($b)]);
    assert_same('FCH 00001', loyalty_no_text('FCH00001'));
    foreach (['FCH 00002', 'fch2', 'fch-00002', ' FCH  2 '] as $typed) assert_same((int)$b['id'], (int)patient_by_loyalty_no($typed)['id'], $typed);
    foreach (['FCH', 'FCH 0', '00002', 'FC 2', 'C-261229-001'] as $other) assert_same(null, clean_loyalty_no($other), $other);
    db()->prepare('DELETE FROM patients WHERE id = ?')->execute([$b['id']]);
    assert_same('FCH00003', loyalty_no($c), 'the number on a deleted patient\'s printed card is not used again');
    db()->prepare("UPDATE patients SET loyalty_no = 'FCH99999' WHERE id = ?")->execute([$c['id']]);
    assert_same('FCH100000', loyalty_no(lg_patient('0771110014')));
    assert_same('FCH100001', loyalty_no(lg_patient('0771110015')));
});

test('reception opens the card, finds the patient by its number, and a Staff account cannot open it', function () use ($base, $seed) {
    $p = lg_patient('0771110003', 'Card Holder');
    $main = lg_login($base, $seed['admin']);
    $card = $main->get('admin/card.php?id=' . $p['id']);
    assert_same(200, $card->code);
    $no = get_patient((int)$p['id'])['loyalty_no'];
    assert_contains($card->body, loyalty_no_text($no));
    assert_contains($card->body, 'data-name="Card Holder"');
    assert_contains($main->get("admin/reception.php?q=$no")->body, 'patient.php?id=' . $p['id']);
    assert_same(false, admin_can('card.php', 'staff'));
    assert_same(true, admin_can('card.php', 'reception'));
});

test('a birthday greeting goes once, only on the day, only to people who want it, and says their name', function () {
    lg_only('birthday');
    $a = lg_patient('0772220001', 'Nimali Perera');
    $b = lg_patient('0772220002', 'No Thanks');
    db()->prepare("UPDATE patients SET birthday = '1990-07-15' WHERE id IN (?, ?)")->execute([$a['id'], $b['id']]);
    db()->prepare('UPDATE patients SET greet = 0 WHERE id = ?')->execute([$b['id']]);
    lg_texts();
    greetings_run(20, strtotime('2026-07-14 09:00'));
    assert_same(0, count(lg_texts()), 'not the day before');
    $r = greetings_run(20, strtotime('2026-07-15 09:00'));
    assert_same([1, 0, 0], [$r['sent'], $r['failed'], $r['waiting']]);
    $t = lg_texts();
    assert_same(1, count($t));
    assert_same('94772220001', $t[0]['to']);
    assert_contains($t[0]['message'], 'Nimali Perera');
    assert_not_contains($t[0]['message'], '{');
    assert_same(0, greetings_run(20, strtotime('2026-07-15 10:00'))['sent'], 'a second run sends nothing');
    assert_same(1, greetings_run(20, strtotime('2027-07-15 09:00'))['sent'], 'next year it goes again');
});

test('someone born on 29 February is greeted on the 28th when there is no 29th', function () {
    lg_only('birthday');
    $p = lg_patient('0772220009', 'Leap Day');
    db()->prepare("UPDATE patients SET birthday = '1992-02-29' WHERE id = ?")->execute([$p['id']]);
    assert_same(1, greetings_run(20, strtotime('2027-02-28 09:00'))['sent']);
    assert_same(0, greetings_run(20, strtotime('2028-02-28 09:00'))['sent']);
    assert_same(1, greetings_run(20, strtotime('2028-02-29 09:00'))['sent']);
});

test('the welcome goes to new patients only, and a New Year greeting to everyone', function () {
    lg_only('welcome');
    $p = lg_patient('0772220003', 'Brand New');
    db()->prepare("UPDATE patients SET created_at = '2026-05-04 16:00:00' WHERE id = ?")->execute([$p['id']]);
    lg_texts();
    assert_same(1, greetings_run(20, strtotime('2026-05-05 09:00'))['sent']);
    assert_same('94772220003', lg_texts()[0]['to']);
    assert_same(0, greetings_run(20, strtotime('2026-05-06 09:00'))['sent']);
    lg_only('date', '01-01');
    $all = (int)db()->query('SELECT COUNT(*) FROM patients WHERE greet = 1')->fetchColumn();
    assert_same($all, greetings_run(20, strtotime('2027-01-01 09:00'))['sent']);
    lg_only('date', '01-01');
    assert_same(0, greetings_run(20, strtotime('2027-01-02 09:00'))['sent']);
});

test('nothing goes at night, and three failures in a row stop the run with the rest still waiting', function () {
    global $mockDir;
    lg_only('date', '01-01');
    lg_texts();
    assert_true(greetings_run(20, strtotime('2028-01-01 21:00'))['blocked'] !== null);
    assert_same(0, count(lg_texts()));
    touch("$mockDir/down");
    $all = (int)db()->query('SELECT COUNT(*) FROM patients WHERE greet = 1')->fetchColumn();
    $r = greetings_run(20, strtotime('2028-01-01 09:00'));
    unlink("$mockDir/down");
    assert_same([0, 3, $all - 3], [$r['sent'], $r['failed'], $r['waiting']]);
    assert_same($all - 3, greetings_run(20, strtotime('2028-01-01 10:00'))['sent'], 'failed ones are not sent again on their own');
    assert_same(3, greetings_retry_failed(date('Y-m-d')));
    assert_same(3, greetings_run(20, strtotime('2028-01-01 11:00'))['sent']);
});

test('Sinhala texts are sent as Unicode and count fewer letters', function () {
    lg_texts();
    send_sms('0771234567', 'සුබ උපන්දිනයක්', 'test');
    assert_same('unicode', lg_texts()[0]['type'] ?? null);
    send_sms('0771234567', 'Hello', 'test');
    assert_same(null, lg_texts()[0]['type'] ?? null);
    assert_same([1, 2, 1, 2], [sms_parts(str_repeat('a', 160)), sms_parts(str_repeat('a', 161)), sms_parts(str_repeat('ස', 70)), sms_parts(str_repeat('ස', 71))]);
});

test('the main admin edits, adds and removes greetings; the morning job answers OK and nothing else', function () use ($base, $seed) {
    db()->exec('UPDATE greetings SET active = 0');
    $main = lg_login($base, $seed['admin']);
    $csrf = $main->get('admin/greetings.php')->csrf();
    $main->post('admin/greetings.php', ['csrf' => $csrf, 'action' => 'save', 'id' => '0', 'name' => 'Vesak', 'send_on' => '2027-05-20', 'message' => 'Happy Vesak {name}']);
    $row = db()->query("SELECT * FROM greetings WHERE name = 'Vesak'")->fetch();
    assert_same(['date', '2027-05-20', 0], [$row['kind'], $row['send_on'], (int)$row['active']]);
    $main->post('admin/greetings.php', ['csrf' => $csrf, 'action' => 'save', 'id' => (string)$row['id'], 'name' => 'Vesak', 'send_on' => '2027-05-20', 'yearly' => '1', 'message' => 'Happy Vesak {name}']);
    assert_same('05-20', db()->query("SELECT send_on FROM greetings WHERE name = 'Vesak'")->fetchColumn());
    $main->post('admin/greetings.php', ['csrf' => $csrf, 'action' => 'remove', 'id' => (string)$row['id']]);
    assert_same(0, (int)db()->query("SELECT COUNT(*) FROM greetings WHERE name = 'Vesak'")->fetchColumn());
    $r = (new Client($base))->get('cron.php');
    assert_same([200, 'OK'], [$r->code, $r->body]);
    $locked = start_server([], ['CRON_SECRET' => 'testing-secret-1234']);
    assert_same(401, (new Client($locked))->get('cron.php')->code);
});

test('with the staff address on, /admin is not found for strangers and open to staff', function () use ($base, $seed) {
    $staffPhone = lg_login($base, $seed['admin']); // signed in before it is turned on: let in
    $main = lg_login($base, $seed['admin']);
    $page = $main->get('admin/door.php');
    assert_same(1, preg_match('/staff\.php\?k=([a-f0-9]{24})/', $page->body, $m));
    $main->post('admin/door.php', ['csrf' => $page->csrf(), 'action' => 'on']);
    assert_same(302, (new Client($base))->get('admin/index.php')->code, 'not on until the address is saved');
    $main->post('admin/door.php', ['csrf' => $page->csrf(), 'action' => 'on', 'saved' => '1']);

    $stranger = new Client($base);
    foreach (glob(dirname(__DIR__) . '/admin/[a-z]*.php') as $f) {
        $r = $stranger->get('admin/' . basename($f));
        assert_same([404, 'Not found.'], [$r->code, $r->body], basename($f));
    }
    assert_same(404, $stranger->post('admin/login.php', ['username' => $seed['admin'][0], 'password' => $seed['admin'][1]])->code);
    assert_same(404, $stranger->get('staff.php')->code);
    assert_same(404, $stranger->get('staff.php?k=' . str_repeat('0', 24))->code);
    assert_same(404, $stranger->get('admin/login.php')->code, 'a wrong key lets nobody in');
    assert_not_contains($stranger->get('index.php')->body, 'admin/login.php');
    assert_same(200, $stranger->get('portal/login.php')->code, 'doctors are not affected');

    $staffPhone->post('admin/logout.php', ['csrf' => $staffPhone->get('admin/index.php')->csrf()]);
    assert_same(200, $staffPhone->get('admin/login.php')->code, 'a phone staff used before is still let in');
    $new = new Client($base);
    assert_same('admin/login.php', $new->get('staff.php?k=' . $m[1])->location);
    assert_same(200, $new->get('admin/login.php')->code);

    $main->post('admin/door.php', ['csrf' => $page->csrf(), 'action' => 'new']);
    assert_same(404, $new->get('admin/login.php')->code, 'a new address shuts out the old one');
    assert_same(404, $new->get('staff.php?k=' . $m[1])->code);
    assert_same(200, $main->get('admin/door.php')->code);
    $rescue = start_server([], ['FC_STAFF_DOOR' => 'off']);
    assert_same(200, (new Client($rescue))->get('admin/login.php')->code, 'the way back in when the address is lost');
    $main->post('admin/door.php', ['csrf' => $page->csrf(), 'action' => 'off']);
    assert_same(200, $stranger->get('admin/login.php')->code);
});

test('several photos are added one request at a time; a file that is not a photo is refused', function () use ($base, $seed) {
    $main = lg_login($base, $seed['admin']);
    $csrf = $main->get('admin/media.php')->csrf();
    $img = tempnam(sys_get_temp_dir(), 'fc-ph-');
    $im = imagecreatetruecolor(60, 40);
    imagejpeg($im, $img);
    $r = json_decode($main->post('admin/media.php', ['csrf' => $csrf, 'action' => 'bulk', 'title' => 'Our wards 1', 'on_home' => '1'], ['photo' => $img])->body, true);
    assert_same(true, $r['ok']);
    assert_contains((new Client($base))->get('gallery.php')->body, 'Our wards 1');
    file_put_contents($img, 'not a photo');
    $r = json_decode($main->post('admin/media.php', ['csrf' => $csrf, 'action' => 'bulk', 'title' => 'Bad'], ['photo' => $img])->body, true);
    assert_same(false, $r['ok']);
    unlink($img);
    media_delete_files(db()->query("SELECT * FROM media WHERE title = 'Our wards 1'")->fetch());
});

test('no Sinhala text shows an escape code such as \u200d', function () {
    assert_same([], array_keys(array_filter(require dirname(__DIR__) . '/includes/lang/si.php', fn($v) => is_string($v) && preg_match('/\\\\u[0-9a-f]{4}/i', $v) === 1)));
});
