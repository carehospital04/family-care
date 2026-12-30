<?php
/**
 * A patient's profile for staff: details (editable), every visit with the doctor and what it was about, channelling
 * invoices, lab invoices, payments and what is still due, and their lab reports. After the doctor writes the lab tests
 * on the slip, reception ticks them here: that makes a separate lab invoice to print and pay.
 */
require __DIR__ . '/_layout.php';
require __DIR__ . '/_book_form.php';
$me = require_admin();
$pdo = db();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$p = get_patient($id);
if (!$p) { flash('error', 'Patient not found.'); redirect('reception.php'); }

if (is_post()) {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 120));
        $age = trim((string)($_POST['age'] ?? ''));
        $gender = in_array($_POST['gender'] ?? '', ['male', 'female', 'other'], true) ? $_POST['gender'] : null;
        $nic = strtoupper(trim((string)($_POST['nic'] ?? '')));
        $no = clean_patient_no((string)($_POST['patient_no'] ?? $p['patient_no']));
        $birthIn = input_str($_POST, 'birthday');
        $birthday = $birthIn !== '' ? clean_birthday($birthIn) : ($nic !== (string)$p['nic'] ? nic_birthday($nic) : null);
        $noChanged = $no !== $p['patient_no'];
        $phone = normalize_phone(input_str($_POST, 'phone') ?: $p['phone']);
        if (mb_strlen($name) < 2) flash('error', 'Enter the patient\'s name.');
        elseif ($age !== '' && (!ctype_digit($age) || (int)$age > 120)) flash('error', 'Age must be a number up to 120.');
        elseif (!valid_nic($nic)) flash('error', 'That NIC number doesn\'t look right.');
        elseif ($birthIn !== '' && !$birthday) flash('error', 'That date of birth can\'t be right.');
        elseif ($noChanged && ($noErr = set_patient_no($id, $no))) flash('error', $noErr);
        elseif ($phone !== $p['phone'] && ($phoneErr = set_patient_phone($id, $phone))) flash('error', $phoneErr);
        else {
            $pdo->prepare('UPDATE patients SET name = ?, age = ?, gender = ?, nic = ?, birthday = ?, greet = ?, loyalty = ? WHERE id = ?')
                ->execute([$name, $age !== '' ? (int)$age : null, $gender, $nic ?: null, $birthday, empty($_POST['greet']) ? 0 : 1, empty($_POST['loyalty']) ? 0 : 1, $id]);
            // A corrected name goes on this person's bookings too; others in the family booked under the number keep theirs
            if ($name !== $p['name']) $pdo->prepare('UPDATE appointments SET patient_name = ? WHERE patient_id = ? AND patient_name = ?')->execute([$name, $id, $p['name']]);
            $now = get_patient($id);
            $changed = [];
            foreach (['patient_no' => 'No.', 'name' => 'Name', 'phone' => 'Mobile', 'age' => 'Age', 'gender' => 'Gender', 'nic' => 'NIC', 'birthday' => 'Date of birth', 'greet' => 'Greetings', 'loyalty' => 'Loyalty'] as $k => $l) {
                if ((string)$p[$k] === (string)$now[$k]) continue;
                $changed[] = in_array($k, ['nic', 'birthday'], true) ? "$l changed" : "$l: " . ((string)$p[$k] !== '' ? $p[$k] : '–') . ' → ' . ((string)$now[$k] !== '' ? $now[$k] : '–');
            }
            if ($changed) audit('Patient details', $now['patient_no'], implode('; ', $changed));
            flash('success', $noChanged ? 'Patient details saved. Patient no. is now ' . $no . ' on all of their invoices, slips and lab bills.' : 'Patient details saved.');
        }
    } elseif ($action === 'lab') {
        $res = create_lab_invoice($id, (array)($_POST['tests'] ?? []), (int)($_POST['doctor_id'] ?? 0) ?: null, (int)$me['id'], input_str($_POST, 'for_name'), trim(input_str($_POST, 'for_age')));
        if (is_string($res)) flash('error', $res);
        else {
            if (loyalty_unticked($_POST)) set_invoice_loyalty($res, false);
            flash('success', 'Lab invoice made, separate from the channelling invoice. Print it with "Print lab invoice" and take the payment before the slip goes to the lab.');
            redirect('invoice.php?id=' . $res);
        }
    }
    redirect('patient.php?id=' . $id);
}

$visits = patient_appointments($id);
$channel = patient_invoices($id, 'channel');
$lab = patient_invoices($id, 'lab');
$visitInvoice = []; // appointment id => its channelling invoice, for the Print invoice button on each visit
foreach ($channel as $i) if ($i['appointment_id'] && $i['status'] !== 'void') $visitInvoice[(int)$i['appointment_id']] ??= (int)$i['id'];
$reports = patient_reports($id);
$due = patient_due($id);
$tests = lab_tests();
$doctors = doctors();
$lastDoctor = $visits[0]['doctor_id'] ?? 0;
// Who the lab tests are for: the person seen today (a family shares one number), else the patient on file
$seen = null;
foreach ($visits as $v) if ($v['status'] !== 'cancelled' && $v['appt_date'] <= date('Y-m-d') && $v['appt_date'] >= date('Y-m-d', strtotime('yesterday'))) { $seen = $v; break; }
$other = $seen && !same_name((string)$seen['patient_name'], (string)$p['name']);
$forName = $other ? $seen['patient_name'] : $p['name'];
$forAge = $other ? $seen['age'] : $p['age'];
$inv = fn(array $i) => '<a href="invoice.php?id=' . (int)$i['id'] . '">' . e($i['invoice_no']) . '</a>';

admin_header($p['name'], 'reception');
?>
<section class="panel">
  <div class="panel__head">
    <h2><?= e($p['patient_no']) ?> · <?= e($p['phone']) ?></h2>
    <div class="row-gap">
      <?php if ($p['loyalty']): ?><span class="badge badge--completed">Loyalty customer</span> <a class="btn btn--navy btn--small" href="card.php?id=<?= $id ?>">Loyalty card</a><?php endif; ?>
      <span>To pay: <strong class="<?= $due > 0 ? 'due' : '' ?>"><?= e(money($due)) ?></strong></span>
      <a class="btn btn--red btn--small" href="reception.php?q=<?= e(urlencode($p['phone'])) ?>#book">New appointment</a>
      <?= delete_button('patient', $id, 'Delete patient') ?>
    </div>
  </div>
  <?php desk_visit_actions($visits, $visitInvoice, 'reception.php?q=' . urlencode($p['phone']) . '#book'); ?>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="save">
    <label>Patient no. <span class="help" id="no-help">(changes it on all of their invoices and slips)</span> <input name="patient_no" required maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" pattern="[A-Za-z0-9][A-Za-z0-9/\-]{0,11}" title="Up to 12 letters and numbers (a dash or / is fine)" value="<?= e($p['patient_no']) ?>" aria-describedby="no-help"></label>
    <label>Name <input name="name" required value="<?= e($p['name']) ?>"></label>
    <label>Mobile <input name="phone" type="tel" required autocomplete="off" value="<?= e($p['phone']) ?>"></label>
    <label>Age <input name="age" type="number" min="0" max="120" value="<?= e((string)$p['age']) ?>"></label>
    <label>Gender <select name="gender"><option value="">–</option><?php foreach (['female' => 'Female', 'male' => 'Male', 'other' => 'Other'] as $k => $l): ?><option value="<?= $k ?>"<?= $p['gender'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <label>NIC <input name="nic" value="<?= e((string)$p['nic']) ?>"></label>
    <label>Date of birth <input name="birthday" type="date" min="1900-01-01" max="<?= e(date('Y-m-d')) ?>" value="<?= e((string)$p['birthday']) ?>"><small class="muted">Filled in from a new NIC when left empty</small></label>
    <label class="check span-2"><input type="checkbox" name="greet" value="1"<?= $p['greet'] ? ' checked' : '' ?>> Send greeting messages (birthday, New Year)</label>
    <label class="check span-2"><input type="checkbox" name="loyalty" value="1"<?= $p['loyalty'] ? ' checked' : '' ?>> Loyalty customer (<?= loyalty_pct() ?>% off every new bill)</label>
    <div><button class="btn btn--navy" type="submit">Save details</button></div>
  </form>
  <p class="muted">Registered <?= e(date('d M Y', strtotime($p['created_at']))) ?><?= $p['last_login_at'] ? ' · last signed in online ' . e(time_ago($p['last_login_at'])) : '' ?>.<?php if ($p['loyalty']): $ls = loyalty_stats($id); ?> <?= $ls['visits'] ?> <?= $ls['visits'] === 1 ? 'visit' : 'visits' ?>, <?= e(money($ls['saved'])) ?> saved with the loyalty discount.<?php endif; ?></p>
</section>

<section class="panel" id="lab">
  <h2>Add lab tests (from the doctor's slip)</h2>
  <?php if (!$tests): ?>
    <p class="muted">No lab tests yet. The lab or the main admin adds them with their prices in <a href="lab_tests.php">Lab tests</a>.</p>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="lab">
    <fieldset class="test-picks">
      <legend class="sr-only">Lab tests</legend>
      <?php foreach ($tests as $t): ?><label class="check"><input type="checkbox" name="tests[]" value="<?= (int)$t['id'] ?>"> <?= e($t['name']) ?> <small class="muted"><?= e(money($t['price'])) ?></small></label><?php endforeach; ?>
    </fieldset>
    <div class="grid-form">
      <p class="muted span-4">The lab invoice and the report carry the name below. Change it when the tests are for someone else in the family.</p>
      <label class="span-2">Who the tests are for <input name="for_name" required maxlength="120" autocomplete="off" value="<?= e($forName) ?>"></label>
      <label>Their age <input name="for_age" type="number" min="0" max="120" value="<?= e((string)$forAge) ?>"></label>
      <label class="span-2">Doctor who asked for them
        <select name="doctor_id"><option value="">–</option><?php foreach ($doctors as $d): ?><option value="<?= (int)$d['id'] ?>"<?= (int)$lastDoctor === (int)$d['id'] ? ' selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select>
      </label>
      <?php if ($p['loyalty']): ?><input type="hidden" name="loyalty_shown" value="1"><label class="check"><input type="checkbox" name="loyalty" value="1" checked> Loyalty discount: <?= loyalty_pct() ?>% off this bill</label><?php endif; ?>
      <div><button class="btn btn--red" type="submit">Make lab invoice</button></div>
    </div>
  </form>
  <?php endif; ?>
</section>

<section class="panel">
  <h2>Visits</h2>
  <?php if (!$visits): ?><p class="muted">No appointments yet.</p><?php else: ?>
  <div class="table-scroll"><table class="table table--stack">
    <thead><tr><th>Date</th><th>Token</th><th>Doctor</th><th>About</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($visits as $v): ?>
      <tr><td data-label="Date"><?= e(date('d M Y', strtotime($v['appt_date']))) ?></td><td data-label="Token" class="num"><?= (int)$v['number'] ?></td>
        <td data-label="Doctor"><?= e($v['doctor_name']) ?><br><small class="muted"><?= e($v['specialty'] ?? '') ?></small></td>
        <td data-label="About"><?= e((string)$v['notes']) ?: '–' ?></td><td data-label="Status"><?= status_badge($v['status']) ?></td>
        <td data-label=""><span class="row-gap"><?php if (isset($visitInvoice[(int)$v['id']])): ?><a class="btn btn--ghost btn--small" href="invoice.php?id=<?= $visitInvoice[(int)$v['id']] ?>&amp;print=1">Print invoice</a><?php endif; ?>
          <a class="btn btn--ghost btn--small" href="slip.php?appointment=<?= (int)$v['id'] ?>&amp;print=1">Doctor slip</a></span></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php foreach (['Channelling invoices' => $channel, 'Lab invoices' => $lab] as $title => $rows): ?>
<section class="panel">
  <h2><?= e($title) ?></h2>
  <?php if (!$rows): ?><p class="muted"><?= $title === 'Lab invoices' ? 'None yet. Tick the lab tests above and press Make lab invoice.' : 'None yet. Press New appointment to book one: its invoice is made with it.' ?></p><?php else: ?>
  <div class="table-scroll"><table class="table table--stack">
    <thead><tr><th>Invoice</th><th>Date</th><th>Doctor</th><th>Total</th><th>Paid</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($rows as $i): ?>
      <tr><td data-label="Invoice"><?= $inv($i) ?></td><td data-label="Date"><?= e(date('d M Y', strtotime($i['created_at']))) ?></td>
        <td data-label="Doctor"><?= e((string)$i['doctor_name']) ?><?= $i['token'] ? ' · token ' . (int)$i['token'] : '' ?></td>
        <td data-label="Total"><?= e(money($i['total'])) ?><?= (float)$i['discount'] > 0 ? ' <small class="muted">(−' . (int)$i['discount_pct'] . '%)</small>' : '' ?></td>
        <td data-label="Paid"><?= e(money($i['paid'])) ?></td>
        <td data-label="Status"><span class="badge badge--<?= e($i['status']) ?>"><?= e(INVOICE_STATUSES[$i['status']] ?? '') ?></span></td>
        <td data-label=""><a class="btn btn--ghost btn--small" href="invoice.php?id=<?= (int)$i['id'] ?>&amp;print=1"><?= $i['kind'] === 'lab' ? 'Print lab invoice' : 'Print invoice' ?></a></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="panel">
  <h2>Lab reports</h2>
  <?php if (!$reports): ?><p class="muted">No reports yet.</p><?php else: ?>
  <ul class="plain-list">
    <?php foreach ($reports as $r): $open = lab_report_unlocked($r); ?>
      <li><strong><?= e($r['test_name']) ?></strong> · <?= e(date('d M Y', (int)$r['created_at'])) ?> · report no. <code><?= e($r['ref']) ?></code><?= $r['doctor_name'] ? ' · ' . e($r['doctor_name']) : '' ?>
        · <?= $open ? '<span class="badge badge--paid">Open to the patient</span>' : '<span class="badge badge--unpaid">Locked until the lab invoice is paid</span>' ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
