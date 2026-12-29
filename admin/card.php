<?php
/**
 * A loyalty customer's card, made ready to print: the hospital's design with their card number on the front and their
 * name on the back (assets/js/loyalty-card.js). Each side is saved as a photo for the PVC card printer (Epson L8050).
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
    #lc-print img + img { margin-top: 8mm; }
  }
</style>
<section class="panel" id="loyalty-card" data-no="<?= e($text) ?>" data-name="<?= e($p['name']) ?>">
  <p><strong><?= e($p['name']) ?></strong> · <?= e($text) ?></p>
  <div class="lc-sides">
    <figure>
      <canvas width="1712" height="1080" data-side="front" data-src="../assets/img/loyalty/front.jpg?v=1" role="img" aria-label="Front of the card, number <?= e($text) ?>"></canvas>
      <figcaption>Front <span class="row-gap"><button class="btn btn--red" type="button" data-print="front" data-needs-card disabled>Print front</button> <button class="btn btn--ghost" type="button" data-save="front" data-needs-card disabled>Save front photo</button></span></figcaption>
    </figure>
    <figure>
      <canvas width="1712" height="1080" data-side="back" data-src="../assets/img/loyalty/back.jpg?v=1" role="img" aria-label="Back of the card, name <?= e($p['name']) ?>"></canvas>
      <figcaption>Back <span class="row-gap"><button class="btn btn--red" type="button" data-print="back" data-needs-card disabled>Print back</button> <button class="btn btn--ghost" type="button" data-save="back" data-needs-card disabled>Save back photo</button></span></figcaption>
    </figure>
  </div>
  <p role="status"></p>
  <p class="muted">Each side prints by itself at the real card size, 85.6 × 54 mm. In the print window choose the card as the paper size, set Margins to <em>None</em> and Scale to <em>100%</em>.</p>
</section>
<section class="panel">
  <h2>Print on the Epson L8050</h2>
  <ol>
    <li>The surest way for PVC cards is Epson's own app. Press <em>Save front photo</em> and <em>Save back photo</em>.</li>
    <li>Open <strong>Epson Photo+</strong>, choose the PVC ID card layout and add the front photo so it fills the card.</li>
    <li>Set <strong>Paper Source</strong> to <em>Disc/ID Card Tray</em> and <strong>Paper Type</strong> to <em>PVC ID Card (Borderless)</em>. Send the print, then put the card in the tray, printable side up, when the printer asks for it.</li>
    <li>Let the ink dry. Turn the card over and print the back photo the same way.</li>
  </ol>
  <p class="muted">Try one card first. If the ink smears, set the print quality to <em>Economy</em>. Use blank PVC cards made for inkjet printers, printable on both sides.</p>
  <p class="row-gap"><button class="btn btn--ghost" type="button" data-print="front back" data-needs-card disabled>Print a test on paper</button> <a class="btn btn--ghost" href="patient.php?id=<?= (int)$p['id'] ?>">Back to the patient</a></p>
</section>
<script src="../assets/js/loyalty-card.js?v=2" defer></script>
<?php admin_footer(); ?>
