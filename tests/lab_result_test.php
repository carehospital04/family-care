<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Lab results: result lines per test, typed values, H/L flags, and the A4 report for the letterhead paper or as a PDF.
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/tools/lib/sample_data.php';

seed_sample_data(db());
$base = start_server();
foreach (['labby' => 'lab', 'frontie' => 'reception'] as $user => $role) {
    db()->prepare('INSERT INTO admins (username, name, password_hash, created_at, role) VALUES (?,?,?,?,?)')
        ->execute([$user, ucfirst($user), password_hash('preview-only', PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $role]);
}

function lab_client(string $base, string $user): Client
{
    $c = new Client($base);
    $r = $c->post('admin/login.php', ['csrf' => $c->get('admin/login.php')->csrf(), 'username' => $user, 'password' => 'preview-only']);
    assert_same(302, $r->code, "sign in as $user");
    return $c;
}

/** A PPBS test with one result line (as on the hospital's report) and a lab invoice for it */
function ppbs_order(string $phone, ?int $age = 66): array
{
    $pdo = db();
    $pdo->prepare('INSERT INTO lab_tests (name, price, active, sort_order) VALUES (?,?,1,9)')->execute(['PPBS ' . $phone, 400]);
    $testId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO lab_test_params (lab_test_id, name, detail, unit, ref_range, sort_order) VALUES (?,?,?,?,?,0)')
        ->execute([$testId, 'PPBS', 'Postprandial plasma glucose', 'mg/dL', '70 - 140']);
    $paramId = (int)$pdo->lastInsertId();
    $p = find_or_create_patient(['name' => 'Mrs. E.D. Damayanthi', 'phone' => $phone, 'age' => $age]);
    $inv = create_lab_invoice((int)$p['id'], [$testId], null, null);
    assert_true(is_int($inv), (string)$inv);
    return ['test' => $testId, 'param' => $paramId, 'invoice' => $inv, 'patient' => $p];
}

test('normal ranges are read and results outside them are flagged H or L', function () {
    $cases = [
        ['271', '70 - 140', 'H'], ['50', '70 - 140', 'L'], ['140', '70 - 140', ''], ['70', '(70 - 140)', ''], ['141', '70–140', 'H'],
        ['210', '< 200', 'H'], ['199.5', '< 200', ''], ['35', '> 40', 'L'], ['1,250', 'up to 1000', 'H'], ['5.6', '4.0 - 5.5', 'H'],
        ['Positive', 'Negative', ''], ['Nil', '70 - 140', ''], ['271', '', ''], ['271', 'see note', ''],
    ];
    foreach ($cases as [$v, $r, $want]) assert_same($want, lab_flag($v, $r), "$v in $r");
    assert_same([70.0, 140.0], lab_range_limits('70 - 140'));
    assert_same([null, null], lab_range_limits('Negative'));
});

test('results need a value for every line, are copied with their line, and a later change to the line leaves the report alone', function () {
    $o = ppbs_order('0761110001');
    assert_contains((string)save_lab_results($o['invoice'], []), 'Enter the result for PPBS');
    assert_same(null, save_lab_results($o['invoice'], [$o['param'] => ' 271 ']));
    $r = lab_results($o['invoice']);
    assert_same(1, count($r));
    assert_same(['PPBS', '271', 'mg/dL', '70 - 140'], [$r[0]['name'], $r[0]['value'], $r[0]['unit'], $r[0]['ref_range']]);
    assert_true(get_invoice($o['invoice'])['results_at'] !== null, 'report date saved');
    db()->prepare('UPDATE lab_test_params SET ref_range = ? WHERE id = ?')->execute(['80 - 120', $o['param']]);
    assert_same('70 - 140', lab_results($o['invoice'])[0]['ref_range']);
    // Saving again replaces, never doubles
    assert_same(null, save_lab_results($o['invoice'], [$o['param'] => '180']));
    assert_same(['180'], array_column(lab_results($o['invoice']), 'value'));
});

test('a test without result lines, a cancelled invoice and a channelling invoice are refused', function () {
    $p = find_or_create_patient(['name' => 'No Lines', 'phone' => '0761110002']);
    db()->prepare('INSERT INTO lab_tests (name, price, active, sort_order) VALUES (?,?,1,9)')->execute(['Bare test', 100]);
    $inv = create_lab_invoice((int)$p['id'], [(int)db()->lastInsertId()], null, null);
    assert_contains((string)save_lab_results($inv, []), 'has no result lines yet');
    $o = ppbs_order('0761110003');
    db()->prepare("UPDATE invoices SET status = 'void' WHERE id = ?")->execute([$o['invoice']]);
    assert_contains((string)save_lab_results($o['invoice'], [$o['param'] => '100']), 'cancelled');
    $ch = create_invoice('channel', (int)$p['id'], [['description' => 'Fee', 'price' => 1000]]);
    assert_contains((string)save_lab_results($ch, []), 'not found');
});

test('the lab types results and prints the report for the letterhead paper and as a PDF with the letterhead', function () use ($base) {
    $o = ppbs_order('0761110004');
    $lab = lab_client($base, 'labby');
    $page = $lab->get('admin/lab_result.php?invoice=' . $o['invoice']);
    assert_same(200, $page->code);
    assert_contains($page->body, 'name="value[' . $o['param'] . ']"');
    assert_same(302, $lab->get('admin/lab_result.php?invoice=' . $o['invoice'] . '&print=1')->code, 'no print before results');
    $lab->post('admin/lab_result.php', ['csrf' => $page->csrf(), 'invoice' => $o['invoice'], 'value' => [$o['param'] => '271']]);
    $inv = get_invoice($o['invoice']);
    // The main print button is the one with the letterhead, so plain paper never comes out without a head
    $after = $lab->get('admin/lab_result.php?invoice=' . $o['invoice'])->body;
    assert_true((bool)preg_match('~class="btn btn--navy" href="lab_result\.php\?invoice=\d+&amp;print=1&amp;head=1"~', $after), 'the blue print button has the letterhead');

    $paper = $lab->get('admin/lab_result.php?invoice=' . $o['invoice'] . '&print=1')->body;
    foreach (['Mrs. E.D. Damayanthi', $inv['patient_no'], '66 Y', 'Self', $inv['invoice_no'], date('d.m.Y'), 'Postprandial plasma glucose',
              '271 mg/dL', '>H</span>', 'Mrs. E.D. Damayanthi  ·  ' . $inv['patient_no'] . '  ·  Ref ' . $inv['invoice_no'], '(70 - 140) mg/dL', 'Medical Laboratory Technologist', 'height: 62mm', '@page { size: A4 portrait; margin: 0; }'] as $want) {
        assert_contains($paper, $want);
    }
    assert_true(!str_contains($paper, 'F.C.H LABORATORY') && !str_contains($paper, 'lh-top'), 'the paper already has the letterhead');
    assert_contains($paper, 'No letterhead on this print.');

    $pdf = $lab->get('admin/lab_result.php?invoice=' . $o['invoice'] . '&print=1&head=1')->body;
    foreach (['F.C.H LABORATORY', 'Accuracy &amp; Reliability', 'CONFIDENTIAL LABORATORY REPORT', 'No. 667, Kandy Road, Kelaniya', 'Tel 011 2 99 1777', 'Mobile 070 2 99 1777', 'familycaremedics@gmail.com', 'www.familycare.lk', 'Mr. A.R.M. Jayaweera', 'S.L.M.C Reg No: 0225',
              'Consultation, O.P.D, Dispensary, Pharmacy, Dental, Laboratory, X-Ray, E.C.G, Home Visits', '271 mg/dL', '(70 - 140) mg/dL'] as $want) {
        assert_contains($pdf, $want);
    }
    foreach (['Acuracy', 'CONFIDENTAL', 'Pharamacy', 'PARANDIAL'] as $typo) assert_true(!str_contains($pdf, $typo), $typo);
});

test('typed values are printed as text, the blank space follows the settings, and an unknown age shows a dash', function () use ($base) {
    $o = ppbs_order('0761110005', null);
    assert_same(null, save_lab_results($o['invoice'], [$o['param'] => '<b>9</b>']));
    db()->prepare("UPDATE settings SET svalue = '75' WHERE skey = 'lh_top_mm'")->execute();
    $body = lab_client($base, 'labby')->get('admin/lab_result.php?invoice=' . $o['invoice'] . '&print=1')->body;
    assert_contains($body, '&lt;b&gt;9&lt;/b&gt;');
    assert_true(!str_contains($body, '<b>9</b>'), 'escaped');
    assert_contains($body, 'height: 75mm');
    assert_contains($body, '<th>Age</th><td class="c">:</td><td>–</td>');
});

test('reception cannot open lab results; the lab sees Type results on lab orders', function () use ($base) {
    $o = ppbs_order('0761110006');
    assert_same(302, lab_client($base, 'frontie')->get('admin/lab_result.php?invoice=' . $o['invoice'])->code);
    assert_contains(lab_client($base, 'labby')->get('admin/lab_orders.php')->body, 'lab_result.php?invoice=' . $o['invoice']);
});

test('the lab adds, changes and removes result lines of a test', function () use ($base) {
    db()->prepare('INSERT INTO lab_tests (name, price, active, sort_order) VALUES (?,?,1,9)')->execute(['Serum creatinine', 500]);
    $tid = (int)db()->lastInsertId();
    $lab = lab_client($base, 'labby');
    $page = $lab->get("admin/lab_tests.php?edit=$tid");
    assert_contains($page->body, 'No result lines yet');
    $lab->post('admin/lab_tests.php', ['csrf' => $page->csrf(), 'action' => 'param_save', 'test_id' => $tid, 'param_id' => 0,
        'name' => 'Creatinine', 'detail' => '', 'unit' => 'mg/dL', 'ref_range' => '0.6 - 1.2', 'sort_order' => 1]);
    $lines = lab_test_params($tid);
    assert_same([['Creatinine', 'mg/dL', '0.6 - 1.2', null]], array_map(fn($l) => [$l['name'], $l['unit'], $l['ref_range'], $l['detail']], $lines));
    $lab->post('admin/lab_tests.php', ['csrf' => $page->csrf(), 'action' => 'param_save', 'test_id' => $tid, 'param_id' => $lines[0]['id'],
        'name' => 'Creatinine', 'detail' => 'Serum', 'unit' => 'mg/dL', 'ref_range' => '0.7 - 1.3', 'sort_order' => 1]);
    assert_same('0.7 - 1.3', lab_test_params($tid)[0]['ref_range']);
    $lab->post('admin/lab_tests.php', ['csrf' => $page->csrf(), 'action' => 'param_delete', 'test_id' => $tid, 'param_id' => $lines[0]['id']]);
    assert_same([], lab_test_params($tid));
});
