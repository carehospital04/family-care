<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The 3-step delete with a backup (admin/delete.php, admin/trash.php, includes/trash.php, schema v26).
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

$seed = seed_sample_data(db());
$base = start_server();
$login = function (string $user, string $role) use ($base): Client {
    db()->prepare('INSERT INTO admins (username, name, password_hash, created_at, role) VALUES (?,?,?,?,?)')
        ->execute([$user, ucfirst($user), password_hash('trash-test-1', PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $role]);
    $c = new Client($base);
    $c->post('admin/login.php', ['csrf' => $c->get('admin/login.php')->csrf(), 'username' => $user, 'password' => 'trash-test-1']);
    return $c;
};
$main = new Client($base);
$main->post('admin/login.php', ['csrf' => $main->get('admin/login.php')->csrf(), 'username' => $seed['admin'][0], 'password' => $seed['admin'][1]]);
$desk = $login('desk1', 'reception');
$lab = $login('lab1', 'lab');
$count = fn(string $sql) => (int)db()->query($sql)->fetchColumn();
// A patient with an appointment, its invoice, a payment and a lab invoice with results
$p = db()->query("SELECT p.* FROM patients p WHERE EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.id) ORDER BY p.id LIMIT 1")->fetch();
$pid = (int)$p['id'];
$labInv = (int)create_lab_invoice($pid, [(int)db()->query("SELECT id FROM lab_tests ORDER BY id LIMIT 1")->fetchColumn()], null, null);
db()->prepare("INSERT INTO lab_results (invoice_id, test_name, name, value, sort_order) VALUES (?, 'FBS', 'FBS', '99', 1)")->execute([$labInv]);
$snapshot = fn() => [
    $count("SELECT COUNT(*) FROM patients WHERE id = $pid"), $count("SELECT COUNT(*) FROM appointments WHERE patient_id = $pid"),
    $count("SELECT COUNT(*) FROM invoices WHERE patient_id = $pid"), $count("SELECT COUNT(*) FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE patient_id = $pid)"),
    $count("SELECT COUNT(*) FROM lab_results WHERE invoice_id = $labInv"),
];

test('lab staff get no Delete for patients; reception sees it, and step 2 lists everything that goes', function () use ($desk, $lab, $pid, $p) {
    assert_not_contains($lab->get("admin/delete.php?kind=patient&id=$pid")->body, 'Delete for good');
    $page = $desk->get("admin/patient.php?id=$pid");
    assert_contains($page->body, "delete.php?kind=patient&amp;id=$pid");
    $step2 = $desk->get("admin/delete.php?kind=patient&id=$pid");
    assert_contains($step2->body, e($p['patient_no']));
    foreach (['1 patient', 'appointment', 'invoice', 'lab result'] as $part) assert_contains($step2->body, $part);
});

test('a wrong word deletes nothing; the patient no. deletes the patient and everything of theirs, with a backup', function () use ($desk, $pid, $p, $snapshot, $count) {
    $before = $snapshot();
    assert_true($before[1] > 0 && $before[2] > 1 && $before[4] === 1, 'fixture has appointments, 2+ invoices and a result');
    admin_delete($desk, 'patient', $pid, 'DELETE');
    assert_same($before, $snapshot(), 'wrong word: nothing deleted');
    $r = admin_delete($desk, 'patient', $pid, strtolower($p['patient_no']));
    assert_same(302, $r->code);
    assert_same([0, 0, 0, 0, 0], $snapshot());
    assert_same(1, $count("SELECT COUNT(*) FROM trash WHERE kind = 'patient'"));
});

test('reception cannot open Deleted items; the main admin puts the patient back with the same ids', function () use ($desk, $main, $pid, $snapshot, $p) {
    assert_not_contains($desk->get('admin/trash.php')->body, 'Put back');
    $list = $main->get('admin/trash.php');
    assert_contains($list->body, e($p['name']));
    assert_contains($list->body, 'by Desk1');
    $tid = (int)db()->query("SELECT id FROM trash WHERE kind = 'patient'")->fetchColumn();
    $main->post('admin/trash.php', ['csrf' => $list->csrf(), 'action' => 'restore', 'id' => (string)$tid]);
    assert_same(1, $snapshot()[0]);
    assert_true($snapshot()[1] > 0 && $snapshot()[2] > 1 && $snapshot()[4] === 1, 'appointments, invoices and results are back');
    assert_same($p['patient_no'], db()->query("SELECT patient_no FROM patients WHERE id = $pid")->fetchColumn());
    assert_same(0, (int)db()->query('SELECT COUNT(*) FROM trash')->fetchColumn());
});

test('a restore that would clash with a newer patient no. is refused and keeps the backup', function () use ($desk, $main, $pid, $p, $count) {
    admin_delete($desk, 'patient', $pid, $p['patient_no']);
    find_or_create_patient(['name' => 'Took The Number', 'phone' => '0779990001']);
    db()->prepare("UPDATE patients SET patient_no = ? WHERE name = 'Took The Number'")->execute([$p['patient_no']]);
    $tid = (int)db()->query("SELECT id FROM trash WHERE kind = 'patient'")->fetchColumn();
    assert_contains((string)trash_restore($tid), 'same number or name');
    assert_same(1, $count("SELECT COUNT(*) FROM patients WHERE patient_no = " . db()->quote($p['patient_no'])), 'nothing half put back');
    assert_same(1, $count("SELECT COUNT(*) FROM trash WHERE id = $tid"), 'backup kept');
});

test('a department: doctors stay without it, and a restore puts them back in it', function () use ($main, $count) {
    $sid = (int)db()->query('SELECT specialty_id FROM doctors WHERE specialty_id IS NOT NULL GROUP BY specialty_id ORDER BY COUNT(*) DESC LIMIT 1')->fetchColumn();
    $docs = $count("SELECT COUNT(*) FROM doctors WHERE specialty_id = $sid");
    admin_delete($main, 'specialty', $sid);
    assert_same(0, $count("SELECT COUNT(*) FROM specialties WHERE id = $sid"));
    assert_same(0, $count("SELECT COUNT(*) FROM doctors WHERE specialty_id = $sid"));
    assert_same(null, trash_restore((int)db()->query("SELECT MAX(id) FROM trash WHERE kind = 'specialty'")->fetchColumn()));
    assert_same($docs, $count("SELECT COUNT(*) FROM doctors WHERE specialty_id = $sid"));
});

test('backups older than 90 days are removed for good; "Remove for good" needs DELETE typed', function () use ($main, $count) {
    $old = (int)db()->query("SELECT MAX(id) FROM trash")->fetchColumn();
    db()->prepare('UPDATE trash SET deleted_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 91 * 86400), $old]);
    $main->get('admin/trash.php');
    assert_same(0, $count("SELECT COUNT(*) FROM trash WHERE id = $old"));
    $pkg = (int)db()->query('SELECT MIN(id) FROM services')->fetchColumn();
    admin_delete($main, 'service', $pkg);
    $tid = (int)db()->query('SELECT MAX(id) FROM trash')->fetchColumn();
    $list = $main->get('admin/trash.php');
    $main->post('admin/trash.php', ['csrf' => $list->csrf(), 'action' => 'forget', 'id' => (string)$tid, 'confirm' => 'no']);
    assert_same(1, $count("SELECT COUNT(*) FROM trash WHERE id = $tid"), 'kept without DELETE');
    $main->post('admin/trash.php', ['csrf' => $list->csrf(), 'action' => 'forget', 'id' => (string)$tid, 'confirm' => 'delete']);
    assert_same(0, $count("SELECT COUNT(*) FROM trash WHERE id = $tid"));
});
