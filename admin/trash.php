<?php
/** Deleted items: the backups admin/delete.php keeps for TRASH_DAYS days. The main admin puts one back or removes it for good. */
require __DIR__ . '/_layout.php';
require_main();
trash_purge();

if (is_post()) {
    verify_csrf();
    $tid = (int)($_POST['id'] ?? 0);
    $t = trash_get($tid);
    if (!$t) {
        flash('error', 'That backup is gone.');
    } elseif (($_POST['action'] ?? '') === 'restore') {
        $err = trash_restore($tid);
        flash($err ? 'error' : 'success', $err ?? 'Put back: ' . $t['label'] . '.');
    } elseif (($_POST['action'] ?? '') === 'forget' && strcasecmp(trim((string)($_POST['confirm'] ?? '')), 'DELETE') === 0) {
        trash_forget($tid);
        flash('success', 'Removed for good: ' . $t['label'] . '.');
    } else {
        flash('error', 'Nothing was removed: type DELETE to confirm.');
    }
    redirect('trash.php');
}

$items = db()->query('SELECT id, kind, label, deleted_by, deleted_at, data FROM trash ORDER BY id DESC')->fetchAll();
$kinds = trash_kinds();
admin_header('Deleted items', 'trash');
?>
<section class="panel">
  <h2>Deleted items</h2>
  <p class="muted">Everything deleted in the admin panel is kept here for <?= TRASH_DAYS ?> days, with everything that belonged to it (a patient's invoices, appointments, payments and lab results). <strong>Put back</strong> restores it as it was. After <?= TRASH_DAYS ?> days it is removed for good.</p>
  <?php if (!$items): ?>
    <p class="muted">Nothing has been deleted.</p>
  <?php else: ?>
  <div class="table-scroll" tabindex="0" role="region" aria-label="Deleted items">
  <table class="table table--stack">
    <thead><tr><th>What</th><th>Deleted</th><th>With it</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($items as $t): $rows = json_decode($t['data'], true)['rows'] ?? []; $mainTable = $kinds[$t['kind']]['table'] ?? ''; ?>
      <tr>
        <td data-label="What"><strong><?= e(ucfirst($kinds[$t['kind']]['what'] ?? $t['kind'])) ?></strong><br><?= e($t['label']) ?></td>
        <td data-label="Deleted"><?= e(fmt_date($t['deleted_at'], 'j M Y, g.i a')) ?><br><small class="muted">by <?= e($t['deleted_by']) ?> · removed for good on <?= e(fmt_date(date('Y-m-d', strtotime($t['deleted_at']) + TRASH_DAYS * 86400), 'j M Y')) ?></small></td>
        <td data-label="With it"><small><?= e(implode(', ', array_map(fn($tb, $r) => count($r) . ' ' . (TRASH_TABLE_NAMES[$tb] ?? $tb) . (count($r) === 1 ? '' : 's'), array_keys(array_diff_key($rows, [$mainTable => 1])), array_diff_key($rows, [$mainTable => 1])))) ?: '–' ?></small></td>
        <td>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn--navy btn--small" type="submit">Put back</button></form>
          <details class="inline"><summary class="linkish">Remove for good</summary>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="forget"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
              <label>Type DELETE <input name="confirm" required autocomplete="off" autocapitalize="characters" spellcheck="false" size="8"></label>
              <button class="btn btn--small btn--danger" type="submit">Remove for good</button></form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
