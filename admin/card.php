<?php
/**
 * A loyalty customer's card, bank card size (85.6 × 54 mm): name, card number and a barcode a scanner reads on
 * Reception. Prints on ordinary paper to cut out, or (?size=card) on a plastic card printer.
 */
require __DIR__ . '/_layout.php';
require_admin();
$p = get_patient((int)($_GET['id'] ?? 0));
if (!$p) { flash('error', 'Patient not found.'); redirect('reception.php'); }
$no = loyalty_no($p);
if ($no === null) { flash('error', 'This patient is not a loyalty customer. Tick Loyalty customer on their details first.'); redirect('patient.php?id=' . (int)$p['id']); }
$cardPrinter = ($_GET['size'] ?? '') === 'card';
$back = 'patient.php?id=' . (int)$p['id'];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Loyalty card <?= e(loyalty_no_text($no)) ?> | <?= e(setting('hospital_name')) ?></title>
<style>
  @page { <?= $cardPrinter ? 'size: 85.6mm 54mm; margin: 0;' : 'margin: 12mm;' ?> }
  * { box-sizing: border-box; }
  body { margin: 0; background: #E9EEF6; color: #0F2557; font: 14px/1.45 "Atkinson Hyperlegible Next", Arial, "Noto Sans Sinhala", sans-serif; }
  .bar { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; padding: 12px; }
  .bar a, .bar button { display: inline-flex; align-items: center; min-height: 44px; padding: 0 18px; border: 2px solid #0F2557; border-radius: 999px; background: #fff; color: #0F2557; font: 700 14px/1 inherit; text-decoration: none; cursor: pointer; }
  .bar button { background: #0F2557; color: #fff; }
  .bar a:focus-visible, .bar button:focus-visible { outline: 3px solid #1557B0; outline-offset: 3px; }
  .lc { display: flex; flex-direction: column; width: 85.6mm; height: 54mm; margin: 24px auto; padding: 4.5mm 5mm 4mm; border-radius: 3.2mm; overflow: hidden; background: #0F2557; color: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .lc__top { display: flex; align-items: center; gap: 2.5mm; }
  .lc__top img { width: 7mm; height: auto; padding: .6mm; border-radius: 1mm; background: #fff; }
  .lc__top strong { display: block; font-size: 3.7mm; line-height: 1.15; }
  .lc__top span { font-size: 2.6mm; }
  .lc__kind { margin-left: auto; padding: .7mm 2.2mm; border-radius: 99mm; background: #C8101A; font-size: 2.7mm; font-weight: 700; white-space: nowrap; }
  .lc__name { margin: auto 0 0; font-size: 4.4mm; font-weight: 700; line-height: 1.2; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; }
  .lc__row { display: flex; justify-content: space-between; gap: 3mm; margin: .8mm 0 2mm; font-size: 2.8mm; }
  .lc__code { padding: 1.4mm 1.5mm .6mm; border-radius: 1.4mm; background: #fff; color: #000; text-align: center; }
  .lc__code .barcode { display: block; width: 100%; height: 10.5mm; }
  .lc__code span { font: 700 3.1mm/1.4 ui-monospace, Consolas, monospace; letter-spacing: .08em; }
  .note { max-width: 32rem; margin: 0 auto 24px; padding: 0 16px; text-align: center; }
  @media print {
    body { background: #fff; }
    .bar, .note { display: none; }
    .lc { margin: 0;<?= $cardPrinter ? ' border-radius: 0;' : '' ?> }
  }
</style>
</head>
<body>
<div class="bar">
  <button type="button" onclick="window.print()"><?= $cardPrinter ? 'Print on a card printer' : 'Print on paper' ?></button>
  <a href="card.php?id=<?= (int)$p['id'] ?><?= $cardPrinter ? '' : '&amp;size=card' ?>"><?= $cardPrinter ? 'Paper size instead' : 'Card printer size' ?></a>
  <a href="<?= e($back) ?>">Back</a>
</div>
<main>
<h1 style="position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)">Loyalty card</h1>
<article class="lc" aria-label="Loyalty card">
  <div class="lc__top">
    <img src="../assets/img/logo.png" alt="" width="70" height="89">
    <div><strong><?= e(setting('hospital_name')) ?></strong><span><?= e(setting('hospital_town')) ?></span></div>
    <span class="lc__kind">Loyalty card</span>
  </div>
  <p class="lc__name"><?= e($p['name']) ?></p>
  <div class="lc__row"><span>Patient no. <?= e($p['patient_no']) ?></span><span>Since <?= e(date('M Y', strtotime($p['created_at']))) ?></span></div>
  <div class="lc__code"><?= code128_svg($no, 'Barcode of the card number') ?><span><?= e(loyalty_no_text($no)) ?></span></div>
</article>
<p class="note">At Reception, scan the barcode or type the card number in <strong>Find a patient</strong>.</p>
</main>
</body>
</html>
