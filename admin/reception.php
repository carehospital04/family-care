<?php
/**
 * Reception. Type a mobile number (or a name or patient number): a registered patient's details, visits, invoices
 * and what they still owe come up at once. From here reception registers a new patient, books a walk-in or phone
 * appointment (the channelling invoice is made with it), and sees today's patients with their token, doctor and
 * whether they have paid.
 */
require __DIR__ . '/_layout.php';
require __DIR__ . '/_book_form.php';
$me = require_admin();
$pdo = db();

if (is_post()) {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'register') {
        [$p, $errors] = validate_patient($_POST);
        unset($errors['notes']);
        if ($errors) { flash('error', implode(' ', $errors)); redirect('reception.php?q=' . urlencode((string)($_POST['phone'] ?? ''))); }
        $pt = find_or_create_patient($p);
        if (!empty($_POST['make_loyalty'])) make_loyalty_customer((int)$pt['id']);
        if (same_name((string)$pt['name'], $p['name'])) flash('success', $pt['name'] . ' is registered (' . $pt['patient_no'] . ').');
        else flash('info', $pt['phone'] . ' is already ' . $pt['name'] . '\'s number (' . $pt['patient_no'] . '), so ' . $p['name'] . ' was not registered apart. A family can share one number: book ' . $p['name'] . ' under it, and the invoice and slip carry the name you type.');
        redirect('patient.php?id=' . (int)$pt['id']);
    }
    if ($action === 'book') {
        $res = desk_book($_POST, (int)$me['id']);
        if (!$res['ok']) {
            desk_keep_typed($_POST);
            flash('error', $res['error']);
            $date = input_str($_POST, 'date');
            redirect('reception.php?q=' . urlencode(input_str($_POST, 'phone')) . (valid_ymd($date) ? '&date=' . $date : '') . '#book');
        }
        flash('success', $res['message']);
        redirect($res['invoice'] ? 'invoice.php?id=' . (int)$res['invoice']['id'] : 'reception.php');
    }
    redirect('reception.php');
}

$today = date('Y-m-d');
$q = trim((string)($_GET['q'] ?? ''));
$matches = [];
$patient = null;
if ($q !== '') {
    $phone = normalize_phone($q);
    if (valid_phone($phone)) $patient = patient_by_phone($phone);
    if (!$patient) $patient = patient_by_loyalty_no($q); // a loyalty card number
    if (!$patient) {
        $digits = preg_replace('/\D+/', '', $q);
        $digits = strlen($digits) >= 3 ? "%$digits%" : '-'; // part of a mobile number; a name has none, so it matches no phone
        $st = $pdo->prepare('SELECT * FROM patients WHERE name ' . db_like() . ' ? OR patient_no = ? OR phone ' . db_like() . ' ? ORDER BY name LIMIT 20');
        $st->execute(['%' . $q . '%', ctype_digit($q) ? str_pad($q, 6, '0', STR_PAD_LEFT) : strtoupper($q), $digits]);
        $matches = preg_replace('/\D+/', '', $q) === '' && mb_strlen($q) < 2 ? [] : $st->fetchAll();
        if (count($matches) === 1) { $patient = $matches[0]; $matches = []; }
    }
}

// Booking date (today unless picked): the form lists that day's sessions, or books an extra session
$bookDate = valid_ymd((string)($_GET['date'] ?? '')) && $_GET['date'] >= (sessions_since_yesterday() ? date('Y-m-d', strtotime('yesterday')) : $today) ? (string)$_GET['date'] : $today;

// Today's patients: every booking today with its invoice, after midnight also those of a night session still running
$night = array_map(fn($r) => (int)$r['schedule']['id'], sessions_since_yesterday());
$st = $pdo->prepare("SELECT a.id, a.number, a.patient_name, a.phone, a.age, a.status, a.patient_id, a.source, a.appt_date, d.name AS doctor_name, sc.start_time,
        i.id AS invoice_id, i.invoice_no, i.total, i.paid, i.status AS pay_status
    FROM appointments a JOIN doctors d ON d.id = a.doctor_id JOIN schedules sc ON sc.id = a.schedule_id
    LEFT JOIN invoices i ON i.appointment_id = a.id AND i.kind = 'channel'
    WHERE (a.appt_date = ?" . ($night ? ' OR (a.appt_date = ? AND a.schedule_id IN (' . implode(',', $night) . '))' : '') . ") AND a.status <> 'cancelled' ORDER BY a.appt_date, sc.start_time, d.name, a.number");
$st->execute($night ? [$today, date('Y-m-d', strtotime('yesterday'))] : [$today]);
$todayRows = $st->fetchAll();
$sum = day_summary($today);

admin_header('Reception', 'reception');
?>
<nav class="desk-tabs" aria-label="Reception">
  <a href="reception.php" aria-current="page">Find a patient</a>
  <a href="walkin.php">New patient</a>
</nav>

<section class="panel">
  <div class="panel__head"><h2>Find a patient</h2><?php if ($q !== ''): ?><a class="btn btn--ghost btn--small" href="reception.php">Back to today's patients</a><?php endif; ?></div>
  <form method="get" class="lookup" role="search">
    <label>Mobile number, name, patient number or loyalty card <input type="search" name="q" value="<?= e($q) ?>" placeholder="07X XXX XXXX"<?= $q === '' ? ' autofocus' : '' ?> autocomplete="off"></label>
    <button class="btn btn--navy" type="submit">Find</button>
  </form>
</section>

<?php if ($matches): ?>
<section class="panel">
  <h2><?= count($matches) ?> patients found</h2>
  <ul class="plain-list">
    <?php foreach ($matches as $m): ?><li><a href="reception.php?q=<?= e(urlencode($m['phone'])) ?>"><strong><?= e($m['name']) ?></strong></a> · <?= e($m['phone']) ?> · <?= e($m['patient_no']) ?></li><?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($patient):
    $due = patient_due((int)$patient['id']);
    $visits = patient_appointments((int)$patient['id']);
    $invoices = patient_invoices((int)$patient['id']); ?>
<section class="panel">
  <div class="panel__head">
    <h2><?= e($patient['name']) ?> <small class="muted"><?= e($patient['patient_no']) ?></small></h2>
    <div class="row-gap">
      <?php if ($patient['loyalty']): ?><span class="badge badge--completed">Loyalty customer</span> <a class="btn btn--ghost btn--small" href="card.php?id=<?= (int)$patient['id'] ?>">Loyalty card</a><?php endif; ?>
      <a class="btn btn--navy btn--small" href="patient.php?id=<?= (int)$patient['id'] ?>">Open profile</a>
    </div>
  </div>
  <dl class="facts-grid">
    <div><dt>Mobile</dt><dd><?= e($patient['phone']) ?></dd></div>
    <div><dt>Age</dt><dd><?= $patient['age'] !== null ? (int)$patient['age'] : '–' ?></dd></div>
    <div><dt>Gender</dt><dd><?= e(ucfirst((string)$patient['gender']) ?: '–') ?></dd></div>
    <div><dt>NIC</dt><dd><?= e($patient['nic'] ?: '–') ?></dd></div>
    <div><dt>Registered</dt><dd><?= e(date('d M Y', strtotime($patient['created_at']))) ?></dd></div>
    <div><dt>Visits</dt><dd><?= count($visits) ?></dd></div>
    <div><dt>To pay</dt><dd class="<?= $due > 0 ? 'due' : '' ?>"><?= e(money($due)) ?></dd></div>
  </dl>
  <?php $visitInvoice = []; foreach ($invoices as $i) if ($i['appointment_id'] && $i['status'] !== 'void') $visitInvoice[(int)$i['appointment_id']] ??= (int)$i['id']; ?>
  <?php desk_visit_actions($visits, $visitInvoice, '#book'); ?>
  <?php if ($visits): ?>
  <h3>Last visits</h3>
  <ul class="plain-list print-list">
    <?php foreach (array_slice($visits, 0, 5) as $v): ?><li><span><?= e(date('d M Y', strtotime($v['appt_date']))) ?> · <?= e($v['doctor_name']) ?> · token <?= (int)$v['number'] ?> · <?= status_badge($v['status']) ?></span>
      <span class="row-gap"><?php if (isset($visitInvoice[(int)$v['id']])): ?><a class="btn btn--ghost btn--small" href="invoice.php?id=<?= $visitInvoice[(int)$v['id']] ?>&amp;print=1">Print invoice</a><?php endif; ?>
      <a class="btn btn--ghost btn--small" href="slip.php?appointment=<?= (int)$v['id'] ?>&amp;print=1">Doctor slip</a></span></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($invoices): ?>
  <h3>Invoices</h3>
  <ul class="plain-list print-list">
    <?php foreach (array_slice($invoices, 0, 6) as $i): ?><li><span><a href="invoice.php?id=<?= (int)$i['id'] ?>"><?= e($i['invoice_no']) ?></a> · <?= $i['kind'] === 'lab' ? 'Lab' : 'Channelling' ?> · <?= e(money($i['total'])) ?> · <span class="badge badge--<?= e($i['status']) ?>"><?= e(INVOICE_STATUSES[$i['status']] ?? '') ?></span></span>
      <a class="btn btn--ghost btn--small" href="invoice.php?id=<?= (int)$i['id'] ?>&amp;print=1"><?= $i['kind'] === 'lab' ? 'Print lab invoice' : 'Print invoice' ?></a></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (!$invoices): ?><p class="muted">No invoices yet. Book an appointment below to make a channelling invoice, or open the profile and add lab tests to make a lab invoice. Each invoice then has its Print button here.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($q !== '' && !$patient && !$matches): ?>
<section class="panel">
  <h2>Not registered yet</h2>
  <p>No patient with “<?= e($q) ?>”. To channel them now, fill in <a href="#book"><strong>Book an appointment</strong></a> below (or use the <a href="walkin.php">New patient</a> tab): they are registered with the booking, and the invoice and doctor slip are ready to print.</p>
  <details class="register-only"><summary>Only register them (no booking)</summary>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="register">
    <label>Name <input name="patient_name" required></label>
    <label>Mobile <input name="phone" type="tel" required value="<?= e(valid_phone(normalize_phone($q)) ? normalize_phone($q) : '') ?>"></label>
    <label>Age <input name="age" type="number" min="0" max="120"></label>
    <label>Gender <select name="gender"><option value="">–</option><option value="female">Female</option><option value="male">Male</option><option value="other">Other</option></select></label>
    <label>NIC <input name="nic"></label>
    <label class="check span-2"><input type="checkbox" name="make_loyalty" value="1"> Make them a loyalty customer (loyalty card, and <?= loyalty_pct() ?>% off every bill)</label>
    <div><button class="btn btn--navy" type="submit">Register patient</button></div>
  </form>
  </details>
</section>
<?php endif; ?>

<?php // One job at a time: a search shows that patient and the booking form; without one, today's list ?>
<?php if (($q !== '' && !$matches) || isset($_GET['date'])): $typed = desk_typed(); ?>
<section class="panel" id="book">
  <h2>Book an appointment<?= $patient ? ' for ' . e($patient['name']) : '' ?></h2>
  <?php if (!$patient): ?><p class="muted">A new patient is registered with the booking, from these details.</p><?php endif; ?>
  <?php desk_book_form('reception.php', $bookDate, $patient, valid_phone(normalize_phone($q)) ? normalize_phone($q) : '', $q !== '' ? ['q' => $q] : [], $typed); ?>
</section>
<?php endif; ?>

<?php if ($q === ''): ?>
<section class="panel" id="today">
  <div class="panel__head">
    <h2>Today's patients</h2>
    <a class="btn btn--ghost btn--small" href="day.php">Day summary</a>
  </div>
  <?php if (!$todayRows): ?>
    <p class="muted">No appointments today yet.</p>
  <?php else: ?>
  <div class="table-scroll">
  <table class="table table--stack">
    <thead><tr><th>Token</th><th>Patient</th><th>Doctor</th><th>Invoice</th><th>Paid</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($todayRows as $r): ?>
      <tr>
        <td data-label="Token" class="num"><?= (int)$r['number'] ?></td>
        <td data-label="Patient"><strong><?= $r['patient_id'] ? '<a href="patient.php?id=' . (int)$r['patient_id'] . '">' . e($r['patient_name']) . '</a>' : e($r['patient_name']) ?></strong><?= $r['age'] !== null ? ', ' . (int)$r['age'] . 'y' : '' ?><br><small class="muted"><?= e($r['phone']) ?> · <?= $r['source'] === 'online' ? 'Online' : 'Desk' ?></small></td>
        <td data-label="Doctor"><?= e($r['doctor_name']) ?><br><small class="muted"><?= $r['appt_date'] !== $today ? 'Last night, ' : '' ?><?= e(fmt_time($r['start_time'])) ?> · <?= status_badge($r['status']) ?></small></td>
        <td data-label="Invoice"><?= $r['invoice_id'] ? '<a href="invoice.php?id=' . (int)$r['invoice_id'] . '">' . e($r['invoice_no']) . '</a><br><small>' . e(money($r['total'])) . '</small>' : '–' ?></td>
        <td data-label="Paid"><?php if ($r['invoice_id']): ?><span class="badge badge--<?= e($r['pay_status']) ?>"><?= e(INVOICE_STATUSES[$r['pay_status']] ?? '') ?></span><?php endif; ?></td>
        <td data-label=""><div class="row-gap">
          <?php if ($r['status'] === 'booked'): ?><form method="post" action="appointments.php#today"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="reception.php"><button class="btn btn--line btn--small" type="submit" name="status" value="arrived" aria-label="Arrived: <?= e($r['patient_name']) ?>">Arrived</button></form><?php endif; ?>
          <?php if ($r['invoice_id'] && in_array($r['pay_status'], ['unpaid', 'part'], true)): ?><a class="btn btn--navy btn--small" href="invoice.php?id=<?= (int)$r['invoice_id'] ?>#pay" aria-label="Take payment: <?= e($r['patient_name']) ?>">Take payment</a><?php endif; ?>
          <?php if ($r['invoice_id']): ?><a class="btn btn--ghost btn--small" href="invoice.php?id=<?= (int)$r['invoice_id'] ?>&amp;print=1">Print invoice</a><?php endif; ?>
          <a class="btn btn--ghost btn--small" href="slip.php?appointment=<?= (int)$r['id'] ?>&amp;print=1">Doctor slip</a>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</section>

<div class="stat-row">
  <div class="stat-card"><strong><?= count($todayRows) ?></strong><span>Appointments today</span></div>
  <div class="stat-card"><strong><?= (int)$sum['new_patients'] ?></strong><span>New patients today</span></div>
  <div class="stat-card"><strong><?= e(money($sum['collected'])) ?></strong><span>Collected today</span></div>
  <div class="stat-card"><strong><?= e(money($sum['paid']['cash'])) ?></strong><span>Cash</span></div>
  <div class="stat-card"><strong><?= e(money($sum['paid']['online'])) ?></strong><span>Online</span></div>
</div>
<?php endif; ?>
<?php admin_footer(); ?>
