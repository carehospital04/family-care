<?php
/**
 * Lab results of one lab order (a lab invoice): the lab types in each result line, then prints the report on A4.
 * ?print=1: the report for the hospital's pre-printed letterhead paper (the top and bottom stay blank for the printed
 * head and footer). ?print=1&head=1: the same report with the letterhead drawn in, to save as a PDF and send.
 * Both use the same blank area (Hospital settings: lh_top_mm, lh_bottom_mm), so they match line for line.
 */
require __DIR__ . '/_layout.php';
require_admin();
$id = (int)($_GET['invoice'] ?? $_POST['invoice'] ?? 0);
$inv = get_invoice($id);
if (!$inv || $inv['kind'] !== 'lab') { flash('error', 'Lab order not found.'); redirect('lab_orders.php'); }
$items = invoice_items($id);

if (is_post()) {
    verify_csrf();
    $was = array_column(lab_results($id), 'value', 'name');
    $err = save_lab_results($id, array_filter((array)($_POST['value'] ?? []), 'is_scalar'));
    if (!$err && $was) { // typing results the first time is not a change
        $changed = [];
        foreach (lab_results($id) as $r) if (($was[$r['name']] ?? '') !== $r['value']) $changed[] = $r['name'] . ': ' . ($was[$r['name']] ?? '–') . ' → ' . $r['value'];
        if ($changed) audit('Lab result', $inv['invoice_no'], implode('; ', $changed));
    }
    flash($err ? 'error' : 'success', $err ?? 'Results saved. Print the report below.');
    redirect('lab_result.php?invoice=' . $id);
}

$results = lab_results($id);

if (($_GET['print'] ?? '') === '1') {
    if (!$results) { flash('error', 'Type in and save the results first.'); redirect('lab_result.php?invoice=' . $id); }
    $head = ($_GET['head'] ?? '') === '1';
    $top = min(120, max(20, (int)setting('lh_top_mm', '62')));
    $bottom = min(120, max(20, (int)setting('lh_bottom_mm', '62')));
    $tests = [];
    foreach ($results as $r) $tests[$r['test_name']][] = $r;
    $range = fn(array $r) => trim((string)$r['ref_range']) === '' ? '' : '(' . trim((string)$r['ref_range'], " ()") . ')' . ($r['unit'] ? ' ' . $r['unit'] : '');
    $info = [
        'Name of the patient' => (string)$inv['patient_name'],
        'Patient no' => (string)$inv['patient_no'],
        'Age' => $inv['age'] !== null ? (int)$inv['age'] . ' Y' : '–',
        'Referring Dr' => $inv['doctor_name'] ? (string)$inv['doctor_name'] : 'Self',
        'Test' => implode(', ', array_keys($tests)),
        'Date' => date('d.m.Y', strtotime((string)$inv['results_at'])),
        'Ref no' => (string)$inv['invoice_no'],
    ];
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Lab report ' . $inv['invoice_no'] . ' ' . $inv['patient_name']) ?></title>
<style>
  @page { size: A4 portrait; margin: 0; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #E9EEF6; color: #000; font: 10.5pt/1.5 Arial, Helvetica, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .bar { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; align-items: center; padding: 12px; font: 14px/1.4 Arial, sans-serif; color: #0F2557; }
  .bar a, .bar button { display: inline-flex; align-items: center; min-height: 44px; padding: 0 18px; border: 2px solid #0F2557; border-radius: 999px; background: #fff; color: #0F2557; font: 700 14px/1 Arial, sans-serif; text-decoration: none; cursor: pointer; }
  .bar button { background: #0F2557; color: #fff; }
  .bar a:focus-visible, .bar button:focus-visible { outline: 3px solid #1557B0; outline-offset: 3px; }
  .bar p { flex-basis: 100%; margin: 0; text-align: center; }
  .page { position: relative; width: 210mm; min-height: 297mm; margin: 0 auto 24px; background: #fff; box-shadow: 0 2px 12px rgb(15 37 87 / .15); }
  .sheet { width: 100%; border-collapse: collapse; }
  .sheet > thead td { height: <?= $top ?>mm; padding: 0; }
  .sheet > tfoot td { height: <?= $bottom ?>mm; padding: 3mm 20mm 0; vertical-align: top; text-align: right; font-size: 8pt; }
  .sheet > tbody > tr > td { padding: 0 20mm; vertical-align: top; }
  .info { border-collapse: collapse; margin: 0 0 10mm; font-weight: 700; text-transform: uppercase; }
  .info th { width: 72mm; padding: 1.2mm 0; text-align: left; }
  .info td { padding: 1.2mm 0; }
  .info td.c { width: 5mm; }
  .test { margin: 0 0 6mm; font-size: 10.5pt; text-decoration: underline; text-transform: uppercase; break-after: avoid; }
  .res { width: 100%; border-collapse: collapse; margin: 0 0 8mm; }
  .res tr { break-inside: avoid; }
  .res th { width: 72mm; padding: 1.5mm 0; text-align: left; vertical-align: top; }
  .res th small { display: block; font-size: 7.5pt; text-transform: uppercase; }
  .res td { padding: 1.5mm 0; vertical-align: top; font-weight: 700; }
  .res td.c { width: 5mm; font-weight: 400; }
  .res td.v { width: 38mm; padding-right: 3mm; overflow-wrap: anywhere; } /* a long text result wraps in its column, never into the range */
  .res .flag { display: inline-block; margin-left: 1.5mm; padding: 0 1.2mm; border: 1px solid #000; }
  .sign { width: 85mm; margin: 14mm 0 0 auto; break-inside: avoid; text-align: left; }
  .sign span { display: block; border-top: 1.5px dotted #000; padding-top: 1.5mm; font-size: 9.5pt; font-weight: 700; font-style: italic; text-transform: uppercase; }
<?php if ($head): ?>
  .lh-top, .lh-bottom, .lh-mark { position: absolute; left: 0; right: 0; }
  .lh-top { top: 0; height: <?= $top ?>mm; padding: 14mm 14mm 0; }
  .lh-row { display: flex; justify-content: space-between; align-items: center; gap: 6mm; padding-bottom: 3mm; border-bottom: 1.2mm solid #0F2557; }
  .lh-red { height: .9mm; background: #D3121B; }
  .lh-brand { display: flex; align-items: center; gap: 3mm; }
  .lh-brand img { width: 15mm; height: auto; }
  .lh-brand strong { display: block; color: #D3121B; font: 800 19pt/1.1 Georgia, "Times New Roman", serif; letter-spacing: .02em; }
  .lh-brand strong b { color: #0F2557; }
  .lh-brand em { display: block; margin-top: 1mm; color: #0F2557; font-size: 8pt; font-style: normal; font-weight: 700; }
  .lh-contact { display: grid; grid-template-columns: auto auto; gap: .6mm 5mm; color: #0F2557; font-size: 8pt; }
  .lh-conf { margin: 4mm 0 0; text-align: right; font-size: 8.5pt; font-weight: 700; }
  .lh-bottom { bottom: 0; height: <?= $bottom ?>mm; padding: 0 14mm 10mm; display: flex; flex-direction: column; justify-content: flex-end; }
  .lh-mlt { margin: 0 0 3mm; font: 700 8.5pt/1.35 Georgia, "Times New Roman", serif; }
  .lh-services { margin: 0; padding-top: 2mm; border-top: .5mm solid #0F2557; text-align: center; font-size: 8.5pt; font-style: italic; }
  .lh-mark { top: 0; bottom: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; }
  .lh-mark img { width: 95mm; height: auto; opacity: .07; }
  @media print { .lh-top, .lh-bottom, .lh-mark { position: fixed; } } /* fixed: repeats on every printed page */
<?php endif; ?>
  @media print {
    body { background: #fff; }
    .bar { display: none; }
    .page { width: auto; min-height: 0; margin: 0; box-shadow: none; }
  }
</style>
</head>
<body>
<div class="bar">
  <button type="button" onclick="window.print()"><?= $head ? 'Print or save as PDF' : 'Print on pre-printed paper' ?></button>
  <a href="lab_result.php?invoice=<?= $id ?>&amp;print=1<?= $head ? '' : '&amp;head=1' ?>"><?= $head ? 'On pre-printed letterhead paper instead' : 'Print with letterhead instead' ?></a>
  <a href="lab_result.php?invoice=<?= $id ?>">Back</a>
  <p><?= $head ? 'Plain A4 paper: the letterhead prints on every page. To make a PDF, choose "Save as PDF" as the printer.' : '<strong>No letterhead on this print.</strong> Put the hospital\'s pre-printed letterhead paper in the printer. On plain paper, use Print with letterhead.' ?> In the print box: paper A4, scale 100% (Default), margins Default, and turn off "Headers and footers".</p>
</div>
<div class="page">
<?php if ($head): ?>
  <div class="lh-mark" aria-hidden="true"><img src="../assets/img/logo.png" alt=""></div>
  <header class="lh-top">
    <div class="lh-row">
      <div class="lh-brand"><img src="../assets/img/logo.png" alt="" width="60" height="76"><div><strong><?= e(setting('lh_name')) ?></strong><em><?= e(setting('lh_tagline')) ?></em></div></div>
      <div class="lh-contact">
        <?php foreach ([setting('lh_address'), setting('lh_phone') !== '' ? 'Tel ' . setting('lh_phone') : '', setting('lh_email'),
            setting('lh_mobile') !== '' ? 'Mobile ' . setting('lh_mobile') : '', setting('lh_web')] as $line): ?><span><?= e($line) ?></span><?php endforeach; ?>
      </div>
    </div>
    <div class="lh-red"></div>
    <p class="lh-conf">CONFIDENTIAL LABORATORY REPORT</p>
  </header>
  <footer class="lh-bottom">
    <p class="lh-mlt"><?= e(setting('lh_mlt_name')) ?><br><?= e(setting('lh_mlt_title')) ?><br><?= e(setting('lh_mlt_reg')) ?></p>
    <p class="lh-services"><?= e(setting('lh_services')) ?></p>
  </footer>
<?php endif; ?>
  <table class="sheet">
    <thead><tr><td></td></tr></thead>
    <tfoot><tr><td><?= e(implode('  ·  ', array_filter([(string)$inv['patient_name'], (string)$inv['patient_no'], 'Ref ' . $inv['invoice_no']], 'strlen'))) ?></td></tr></tfoot><?php /* repeats on every page, so a loose page still names its patient */ ?>
    <tbody><tr><td>
      <table class="info">
        <?php foreach ($info as $label => $value): ?><tr><th><?= e($label) ?></th><td class="c">:</td><td><?= e($value) ?></td></tr><?php endforeach; ?>
      </table>
      <?php foreach ($tests as $name => $rows): ?>
        <h2 class="test"><?= e($name) ?></h2>
        <table class="res">
          <?php foreach ($rows as $r): $flag = lab_flag((string)$r['value'], (string)$r['ref_range']); ?>
          <tr><th><?= e($r['name']) ?><?php if ($r['detail']): ?><small>(<?= e($r['detail']) ?>)</small><?php endif; ?></th><td class="c">:</td>
            <td class="v"><?= e($r['value']) ?><?= $r['unit'] ? ' ' . e($r['unit']) : '' ?><?php if ($flag): ?><span class="flag" title="<?= $flag === 'H' ? 'High' : 'Low' ?>"><?= $flag ?></span><?php endif; ?></td>
            <td><?= e($range($r)) ?></td></tr>
          <?php endforeach; ?>
        </table>
      <?php endforeach; ?>
      <div class="sign"><span>Medical Laboratory Technologist</span></div>
    </td></tr></tbody>
  </table>
</div>
<script>addEventListener('load', () => window.print());</script>
</body>
</html>
<?php
    exit;
}

// Saved values fill the form again (matched by test and line name)
$saved = [];
foreach ($results as $r) $saved[$r['test_name'] . "\0" . $r['name']] = $r['value'];
admin_header('Lab results ' . $inv['invoice_no'], 'lab_orders');
?>
<section class="panel">
  <div class="panel__head">
    <h2><?= e((string)$inv['patient_name']) ?> <small class="muted"><?= e((string)$inv['patient_no']) ?></small></h2>
    <span class="badge badge--<?= e($inv['status']) ?>"><?= e(INVOICE_STATUSES[$inv['status']] ?? '') ?></span>
  </div>
  <dl class="facts-grid">
    <div><dt>Lab invoice</dt><dd><?= e($inv['invoice_no']) ?></dd></div>
    <div><dt>Age</dt><dd><?= $inv['age'] !== null ? (int)$inv['age'] : '–' ?></dd></div>
    <div><dt>Referring doctor</dt><dd><?= e($inv['doctor_name'] ? (string)$inv['doctor_name'] : 'Self') ?></dd></div>
    <?php if ($inv['results_at']): ?><div><dt>Results saved</dt><dd><?= e(date('d M Y, g.i a', strtotime((string)$inv['results_at']))) ?></dd></div><?php endif; ?>
  </dl>
  <?php if ($inv['age'] === null): ?><p class="muted">The patient's age is not saved, so the report shows –. Add it on the <a href="patient.php?id=<?= (int)$inv['patient_id'] ?>">patient profile</a>.</p><?php endif; ?>
  <?php if ($inv['status'] !== 'paid' && $inv['status'] !== 'void'): ?><p><strong>This lab invoice is not fully paid yet.</strong></p><?php endif; ?>
  <?php if ($results): ?>
  <p class="muted"><strong>Print with letterhead</strong> prints the hospital's head and footer on plain A4 paper, or saves a PDF. Use <strong>On pre-printed letterhead paper</strong> only when that paper is in the printer: it leaves the top and bottom blank.</p>
  <div class="row-gap">
    <a class="btn btn--navy" href="lab_result.php?invoice=<?= $id ?>&amp;print=1&amp;head=1" target="_blank">Print with letterhead</a>
    <a class="btn btn--ghost" href="lab_result.php?invoice=<?= $id ?>&amp;print=1" target="_blank">On pre-printed letterhead paper</a>
    <?php if (admin_can('lab_reports.php', current_admin()['role'])): ?><a class="btn btn--ghost" href="lab_reports.php?invoice=<?= $id ?>">Put the PDF online for the patient</a><?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<?php if ($inv['status'] === 'void'): ?>
<section class="panel"><p>This lab invoice is cancelled.</p></section>
<?php else: ?>
<form method="post" class="panel">
  <?= csrf_field() ?><input type="hidden" name="invoice" value="<?= $id ?>">
  <h2><?= $results ? 'Change the results' : 'Type in the results' ?></h2>
  <?php $missing = false; foreach ($items as $it): $params = $it['lab_test_id'] ? lab_test_params((int)$it['lab_test_id']) : []; ?>
    <h3><?= e($it['description']) ?></h3>
    <?php if (!$params): $missing = true; ?>
      <p><strong>This test has no result lines yet.</strong> <?php if ($it['lab_test_id'] && admin_can('lab_tests.php', current_admin()['role'])): ?><a href="lab_tests.php?edit=<?= (int)$it['lab_test_id'] ?>#lines">Add them in Lab tests</a>, then come back.<?php else: ?>Ask the main admin to add them in Lab tests.<?php endif; ?></p>
    <?php else: ?>
    <div class="grid-form">
      <?php foreach ($params as $p): ?>
        <label><?= e($p['name']) ?><?= $p['detail'] ? ' <small class="muted">(' . e($p['detail']) . ')</small>' : '' ?>
          <input name="value[<?= (int)$p['id'] ?>]" required maxlength="60" autocomplete="off" value="<?= e($saved[$it['description'] . "\0" . $p['name']] ?? '') ?>">
          <small class="muted"><?= e(trim(($p['unit'] ?? '') . ($p['ref_range'] ? '  Normal: ' . $p['ref_range'] : ''))) ?></small></label>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if (!$missing): ?><div><button class="btn btn--red" type="submit">Save results</button></div><?php endif; ?>
</form>
<?php endif; ?>
<?php admin_footer(); ?>
