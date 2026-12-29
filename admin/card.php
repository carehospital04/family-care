<?php
/**
 * A loyalty customer's card, made ready to print: the hospital's design with their card number on the front and their
 * name on the back (assets/js/loyalty-card.js). Each side prints from here as a page of the card's own
 * size, for the PVC card printer (Epson L8050).
 */
require __DIR__ . '/_layout.php';
require_admin();
$p = get_patient((int)($_GET['id'] ?? 0));
if (!$p) { flash('error', 'Patient not found.'); redirect('reception.php'); }
$no = loyalty_no($p);
if ($no === null) { flash('error', 'This patient is not a loyalty customer. Tick Loyalty customer on their details first.'); redirect('patient.php?id=' . (int)$p['id']); }
$text = loyalty_no_text($no);
admin_header('Loyalty card ' . $text, 'reception');
?>
<style>
  @font-face { font-family: "Open Sans Card"; font-weight: 700; src: url(../assets/fonts/open-sans-700.woff2) format("woff2"); }
  .lc-sides { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 19rem), 1fr)); gap: 24px; }
  .lc-sides figure { margin: 0; }
  .lc-sides canvas { display: block; width: 100%; height: auto; border-radius: 3.7% / 5.9%; background: #0F2557; }
  .lc-sides figcaption { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-top: 12px; }
  /* loyalty-card.js puts the sides to print here and sets the page size: the card itself, or plain paper for a test */
  #lc-print { display: none; }
  @media print {
    html, body { margin: 0; padding: 0; min-height: 0; background: none; }
    body > :not(#lc-print) { display: none !important; }
    #lc-print { display: block; }
    #lc-print img { display: block; width: 85.6mm; height: 54mm; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    #lc-print.is-card img + img { break-before: page; }
    #lc-print:not(.is-card) img + img { margin-top: 8mm; }
  }
</style>
<section class="panel" id="loyalty-card" data-no="<?= e($text) ?>" data-name="<?= e($p['name']) ?>">
  <p><strong><?= e($p['name']) ?></strong> · <?= e($text) ?></p>
  <div class="lc-sides">
    <figure>
      <canvas width="1712" height="1080" data-side="front" data-src="../assets/img/loyalty/front.jpg?v=1" role="img" aria-label="Front of the card, number <?= e($text) ?>"></canvas>
      <figcaption>Front <button class="btn btn--red" type="button" data-print="front" data-needs-card disabled>Print front</button></figcaption>
    </figure>
    <figure>
      <canvas width="1712" height="1080" data-side="back" data-src="../assets/img/loyalty/back.jpg?v=1" role="img" aria-label="Back of the card, name <?= e($p['name']) ?>"></canvas>
      <figcaption>Back <button class="btn btn--red" type="button" data-print="back" data-needs-card disabled>Print back</button></figcaption>
    </figure>
  </div>
  <p role="status"></p>
  <p class="row-gap"><button class="btn btn--red" type="button" data-print="front back" data-needs-card disabled>Print both sides</button> <button class="btn btn--ghost" type="button" data-print="front back" data-paper data-needs-card disabled>Print a test on paper</button> <a class="btn btn--ghost" href="patient.php?id=<?= (int)$p['id'] ?>">Back to the patient</a></p>
  <p class="muted">Every side is a page of its own at the real card size, 85.6 × 54 mm. <em>Print both sides</em> sends two pages: the front, then the back.</p>
</section>
<section class="panel">
  <h2>Print on the Epson L8050</h2>
  <ol>
    <li>Press <em>Print front</em> and choose the <strong>Epson L8050</strong>. Set Margins to <em>None</em> and Scale to <em>100%</em>.</li>
    <li>Open the printer's own settings from the print window. Set <strong>Paper Source</strong> to <em>Disc/ID Card Tray</em>, <strong>Paper Type</strong> to <em>PVC ID Card (Borderless)</em> and the paper size to the ID card.</li>
    <li>Send the print, then put the card in the tray, printable side up, when the printer asks for it.</li>
    <li>Let the ink dry. Turn the card over and press <em>Print back</em>, with the same settings.</li>
  </ol>
  <p class="muted">Try one card first. If the ink smears, set the print quality to <em>Economy</em>. Use blank PVC cards made for inkjet printers, printable on both sides.</p>
</section>
<script src="../assets/js/loyalty-card.js?v=4" defer></script>
<?php admin_footer(); ?>
