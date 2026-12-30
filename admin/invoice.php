<?php
/**
 * One invoice (channelling or lab). Reception ticks the loyalty discount, records payments (cash or online, part or
 * full), takes a mistaken payment back, and prints it on A5 (?print=1). The print shows the invoice number, the date
 * and time of the appointment booking, the token number, the patient (name, age, phone), the doctor, the amounts,
 * the time it was printed and who issued it ("Issued by", see admin/_a5.php). A lab invoice is its own invoice
 * (L-…, only the lab tests on it), so it always prints on its own A5 sheet, apart from the channelling invoice.
 */
require __DIR__ . '/_layout.php';
require __DIR__ . '/_a5.php';
$me = require_admin();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$inv = get_invoice($id);
if (!$inv) { flash('error', 'Invoice not found.'); redirect('reception.php'); }
// The "Issued by" box (here and on the print): save the name, then open the print with &by=
a5_handle_issuer($me, 'invoice.php?id=' . $id . '&print=1');

if (is_post()) {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'loyalty') {
        if ($inv['status'] === 'void') flash('error', 'That invoice is cancelled.');
        elseif (!empty($_POST['loyalty']) && !(int)$inv['loyalty']) flash('error', 'Only a loyalty customer gets the discount. Tick Loyalty customer on the patient\'s profile first.');
        elseif (!empty($_POST['loyalty']) && (float)$inv['paid'] > round((float)$inv['subtotal'] * (100 - (int)setting('loyalty_pct', '10')) / 100, 2) + 0.001) {
            flash('error', 'This invoice is already paid more than the discounted total. Take the payment back first, add the discount, then record the payment again.');
        } else {
            set_invoice_loyalty($id, !empty($_POST['loyalty']));
            audit('Loyalty discount', $inv['invoice_no'], (int)$inv['discount_pct'] . '% → ' . (!empty($_POST['loyalty']) ? loyalty_pct() : 0) . '%');
            flash('success', !empty($_POST['loyalty']) ? 'Loyalty discount (' . (int)setting('loyalty_pct', '10') . '%) added. The invoice is updated.' : 'Loyalty discount removed.');
        }
    } elseif ($action === 'prices') {
        $was = array_column(invoice_items($id), 'price', 'id');
        $err = set_invoice_prices($id, array_map('strval', array_filter((array)($_POST['price'] ?? []), 'is_scalar')));
        $changed = [];
        if (!$err) foreach (invoice_items($id) as $it) if ((float)$it['price'] !== (float)$was[$it['id']]) $changed[] = $it['description'] . ': ' . money($was[$it['id']]) . ' → ' . money($it['price']);
        if ($changed) audit('Invoice price', $inv['invoice_no'], implode('; ', $changed));
        flash($err ? 'error' : 'success', $err ?? 'Prices changed. The invoice total is updated.');
    } elseif ($action === 'pay') {
        $amount = parse_price(input_str($_POST, 'amount'));
        $err = $amount === null ? 'Enter the amount paid in rupees, like 1500.' : add_payment($id, $amount, input_str($_POST, 'method'), (int)$me['id']);
        flash($err ? 'error' : 'success', $err ?? 'Payment of ' . money($amount) . ' recorded.');
    } elseif ($action === 'unpay') {
        $pid = (int)($_POST['payment_id'] ?? 0);
        $own = array_filter(invoice_payments($id), fn($p) => (int)$p['id'] === $pid);
        if ($own) { delete_payment($pid); flash('success', 'Payment taken back. The amount due is updated.'); }
    } elseif ($action === 'patient_no' && $inv['patient_id']) {
        $err = set_patient_no((int)$inv['patient_id'], (string)($_POST['patient_no'] ?? ''));
        flash($err ? 'error' : 'success', $err ?? 'Patient no. changed to ' . clean_patient_no((string)$_POST['patient_no']) . ' on this invoice and all of the patient\'s other invoices, slips and reports.');
    } elseif ($action === 'void' && is_main_admin()) {
        $err = void_invoice($id);
        if (!$err) audit('Invoice cancelled', $inv['invoice_no'], ($inv['patient_name'] ?? '') . ', ' . money($inv['total']));
        flash($err ? 'error' : 'success', $err ?? 'Invoice cancelled.');
    }
    redirect('invoice.php?id=' . $id);
}

$items = invoice_items($id);
$payments = invoice_payments($id);
$due = round((float)$inv['total'] - (float)$inv['paid'], 2);
$isLab = $inv['kind'] === 'lab';
$kindLabel = $isLab ? 'Lab invoice' : 'Channelling invoice';

if (($_GET['print'] ?? '') === '1') {
    db()->prepare('UPDATE invoices SET printed_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
    $issuer = a5_issuer($me);
    a5_start($kindLabel . ' ' . $inv['invoice_no'], $issuer, 'invoice.php?id=' . $id);
    ?>
<article class="a5">
  <?php a5_head(); ?>
  <div class="title"><h2><?= e($kindLabel) ?></h2><strong><?= e($inv['invoice_no']) ?></strong></div>
  <dl class="meta">
    <dt>Date</dt><dd><?= e(date('d M Y', strtotime($inv['created_at']))) ?></dd>
    <?php if ($inv['token']): ?><dt>Token</dt><dd><span class="token"><?= (int)$inv['token'] ?></span></dd><?php else: ?><dt></dt><dd></dd><?php endif; ?>
    <dt>Patient</dt><dd><?= e($inv['patient_name'] ?? '') ?></dd>
    <dt>Patient no.</dt><dd><?= e($inv['patient_no'] ?? '') ?></dd>
    <dt>Age</dt><dd><?= $inv['age'] !== null ? (int)$inv['age'] . ' years' : '–' ?></dd>
    <dt>Phone</dt><dd><?= e($inv['phone'] ?? '') ?></dd>
    <?php if ($inv['doctor_name']): ?><dt><?= $isLab ? 'Requested by' : 'Doctor' ?></dt><dd><?= e($inv['doctor_name']) ?></dd><?php endif; ?>
    <?php if ($inv['appt_date']): ?><dt>Appointment</dt><dd><?= e(date('d M Y', strtotime($inv['appt_date']))) ?>, <?= e(estimated_when($inv, $inv['appt_date'], (int)$inv['token'])) ?></dd><?php endif; ?>
    <?php if ($inv['booked_at']): ?><dt>Booked at</dt><dd><?= e(date('d M Y, g.i a', strtotime($inv['booked_at']))) ?><?= $inv['source'] === 'online' ? ' (online)' : ' (desk)' ?></dd><?php endif; ?>
    <?php if ($inv['appt_ref']): ?><dt>Booking ref</dt><dd><?= e($inv['appt_ref']) ?></dd><?php endif; ?>
  </dl>
  <table>
    <thead><tr><th><?= $isLab ? 'Lab test' : 'Item' ?></th><th class="amt">Amount</th></tr></thead>
    <tbody>
      <?php foreach ($items as $it): ?><tr><td><?= e($it['description']) ?><?= (int)$it['qty'] > 1 ? ' × ' . (int)$it['qty'] : '' ?></td><td class="amt"><?= e(money($it['qty'] * $it['price'])) ?></td></tr><?php endforeach; ?>
      <?php if ((float)$inv['discount'] > 0): ?><tr><td>Loyalty discount (<?= (int)$inv['discount_pct'] ?>%)</td><td class="amt">− <?= e(money($inv['discount'])) ?></td></tr><?php endif; ?>
      <tr class="total"><td>Total</td><td class="amt"><?= e(money($inv['total'])) ?></td></tr>
      <tr><td>Paid</td><td class="amt"><?= e(money($inv['paid'])) ?></td></tr>
      <?php if ($due > 0 && $inv['status'] !== 'void'): ?><tr><td><strong>Balance due</strong></td><td class="amt"><strong><?= e(money($due)) ?></strong></td></tr><?php endif; ?>
    </tbody>
  </table>
  <p><span class="stamp stamp--<?= e($inv['status']) ?>"><?= e(INVOICE_STATUSES[$inv['status']] ?? $inv['status']) ?></span>
    <?php foreach ($payments as $p): ?> · <?= e(PAY_METHODS[$p['method']] ?? $p['method']) ?> <?= e(money($p['amount'])) ?><?php endforeach; ?></p>
  <?php if ($inv['kind'] === 'channel' && $inv['source'] === 'online' && (float)setting('online_channel_price') > 0): ?><p>Online channelling: the amount covers the consultation and the medicine.</p><?php endif; ?>
  <?php if ($inv['kind'] === 'lab'): ?><p>Your report opens online (and at the counter) once this invoice is fully paid.</p><?php endif; ?>
  <footer class="foot"><span>Printed <?= e(date('d M Y, g.i a')) ?><?= $issuer !== '' ? ' · Issued by ' . e($issuer) : '' ?></span><span>Thank you. Get well soon.</span></footer>
</article>
<?php
    a5_end(true);
    exit;
}

admin_header($kindLabel . ' ' . $inv['invoice_no'], $inv['kind'] === 'lab' ? 'lab_orders' : 'reception');
?>
<section class="panel">
  <div class="panel__head">
    <h2><?= e($inv['patient_name'] ?? 'Patient') ?> <small class="muted"><?= e($inv['patient_no'] ?? '') ?></small></h2>
    <div class="row-gap">
      <span class="badge badge--<?= e($inv['status']) ?>"><?= e(INVOICE_STATUSES[$inv['status']] ?? '') ?></span>
      <?= a5_issuer_form(admin_print_name($me), $isLab ? 'Print lab invoice (A5)' : 'Print invoice (A5)', ['action' => 'invoice.php', 'hidden' => ['id' => $id], 'class' => 'row-gap print-as', 'button_class' => 'btn btn--navy btn--small']) ?>
      <?php if ($inv['appointment_id']): ?><a class="btn btn--ghost btn--small" href="slip.php?appointment=<?= (int)$inv['appointment_id'] ?>&amp;print=1">Doctor slip</a><?php endif; ?>
      <?php if ($inv['patient_id']): ?><a class="btn btn--ghost btn--small" href="patient.php?id=<?= (int)$inv['patient_id'] ?>">Patient profile</a><?php endif; ?>
      <?php if ($inv['patient_id'] && $inv['loyalty']): ?><a class="btn btn--ghost btn--small" href="card.php?id=<?= (int)$inv['patient_id'] ?>">Loyalty card</a><?php endif; ?>
      <?= delete_button('invoice', $id, 'Delete invoice') ?>
    </div>
  </div>
  <dl class="facts-grid">
    <div><dt>Invoice</dt><dd><?= e($inv['invoice_no']) ?>, <?= e(date('d M Y, g.i a', strtotime($inv['created_at']))) ?></dd></div>
    <?php if ($inv['token']): ?><div><dt>Token</dt><dd><strong><?= (int)$inv['token'] ?></strong> · <?= e(date('d M Y', strtotime($inv['appt_date']))) ?></dd></div><?php endif; ?>
    <?php if ($inv['doctor_name']): ?><div><dt>Doctor</dt><dd><?= e($inv['doctor_name']) ?></dd></div><?php endif; ?>
    <?php if ($inv['patient_id']): ?><div><dt><label for="patient-no">Patient no.</label></dt><dd>
      <form method="post" class="inline-edit">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="patient_no">
        <input id="patient-no" name="patient_no" required maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" pattern="[A-Za-z0-9][A-Za-z0-9/\-]{0,11}" title="Up to 12 letters and numbers (a dash or / is fine)" value="<?= e((string)$inv['patient_no']) ?>">
        <button class="btn btn--ghost btn--small" type="submit">Change</button>
      </form>
      <small class="hint">Changes it on all of this patient's invoices, slips and reports.</small>
    </dd></div><?php endif; ?>
    <div><dt>Phone</dt><dd><?= e($inv['phone'] ?? '') ?></dd></div>
    <div><dt>Age</dt><dd><?= $inv['age'] !== null ? (int)$inv['age'] : '–' ?></dd></div>
    <?php if ($inv['printed_at']): ?><div><dt>Last printed</dt><dd><?= e(date('d M Y, g.i a', strtotime($inv['printed_at']))) ?></dd></div><?php endif; ?>
  </dl>
  <div class="table-scroll">
  <table class="table table--money">
    <thead><tr><th>Item</th><th>Amount</th></tr></thead>
    <tbody>
      <?php foreach ($items as $it): ?><tr><td><?= e($it['description']) ?></td><td><?= e(money($it['qty'] * $it['price'])) ?></td></tr><?php endforeach; ?>
      <tr><td>Subtotal</td><td><?= e(money($inv['subtotal'])) ?></td></tr>
      <?php if ((float)$inv['discount'] > 0): ?><tr><td>Loyalty discount (<?= (int)$inv['discount_pct'] ?>%)</td><td>− <?= e(money($inv['discount'])) ?></td></tr><?php endif; ?>
      <tr><td><strong>Total</strong></td><td><strong><?= e(money($inv['total'])) ?></strong></td></tr>
      <tr><td>Paid</td><td><?= e(money($inv['paid'])) ?></td></tr>
      <tr><td><strong>Balance due</strong></td><td><strong><?= e(money(max(0, $due))) ?></strong></td></tr>
    </tbody>
  </table>
  </div>
</section>

<?php if ($inv['status'] !== 'void'): ?>
<section class="panel" id="pay">
  <h2>Payments</h2>
  <?php if ($payments): ?>
  <ul class="plain-list">
    <?php foreach ($payments as $p): ?>
      <li><?= e(date('d M, g.i a', strtotime($p['created_at']))) ?> · <?= e(PAY_METHODS[$p['method']] ?? $p['method']) ?> · <strong><?= e(money($p['amount'])) ?></strong><?= $p['by_name'] ? ' · ' . e($p['by_name']) : '' ?>
        <form method="post" class="inline" onsubmit="return confirm(this.dataset.ask)" data-ask="<?= e('Take back this payment of ' . money($p['amount']) . '? The invoice will show it as not paid.') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="unpay"><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>"><button class="linkish" type="submit">Take back</button></form></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($due > 0): ?>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="pay">
    <label>Amount (Rs.) <input name="amount" inputmode="decimal" required value="<?= e(number_format($due, 2, '.', '')) ?>"></label>
    <label>Paid by
      <select name="method"><?php foreach (PAY_METHODS as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select>
    </label>
    <div><button class="btn btn--red" type="submit">Record payment</button></div>
  </form>
  <?php else: ?>
    <p class="muted">Fully paid.</p>
  <?php endif; ?>
  <?php if (is_main_admin()): ?>
    <form method="post" class="inline" onsubmit="return confirm('Cancel this invoice?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="void"><button class="linkish" type="submit">Cancel this invoice</button></form>
  <?php endif; ?>
</section>

<section class="panel">
  <h2>Change prices</h2>
  <p class="muted">Change the doctor fee or any other price on this invoice, then press Save prices. The total and the amount due are worked out again.</p>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="prices">
    <?php foreach ($items as $it): ?>
      <label class="span-2"><?= e($it['description']) ?><?= (int)$it['qty'] > 1 ? ' × ' . (int)$it['qty'] : '' ?> (Rs.)
        <input name="price[<?= (int)$it['id'] ?>]" inputmode="decimal" required value="<?= e(number_format((float)$it['price'], 2, '.', '')) ?>"></label>
    <?php endforeach; ?>
    <div><button class="btn btn--navy" type="submit">Save prices</button></div>
  </form>
</section>

<?php // Only a loyalty customer sees the discount; one given before they were unticked can still be taken off ?>
<?php if ($inv['loyalty'] || (int)$inv['discount_pct'] > 0): ?>
<section class="panel">
  <h2>Loyalty discount</h2>
  <form method="post" class="row-gap">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="loyalty">
    <label class="check"><input type="checkbox" name="loyalty" value="1"<?= (int)$inv['discount_pct'] > 0 ? ' checked' : '' ?>> Give the loyalty discount (<?= (int)setting('loyalty_pct', '10') ?>%)<?= $inv['loyalty'] ? '' : ' (no longer a loyalty customer)' ?></label>
    <button class="btn btn--navy btn--small" type="submit">Update invoice</button>
  </form>
</section>
<?php endif; ?>
<?php endif; ?>
<?php admin_footer(); ?>
