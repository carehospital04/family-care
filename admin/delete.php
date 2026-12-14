<?php
/**
 * Steps 2 and 3 of every delete: this page lists everything that goes (the item and the records that belong to it),
 * then the admin types the item's number (or DELETE) and presses the red button. A backup goes to Deleted items.
 */
require __DIR__ . '/_layout.php';
require_admin();

$kind = (string)($_GET['kind'] ?? $_POST['kind'] ?? '');
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$k = trash_kinds()[$kind] ?? null;
if (!$k || !trash_allowed($kind)) {
    flash('error', 'Your account can\'t delete that.');
    redirect('index.php');
}
$c = trash_collect($kind, $id);
if (!$c['rows']) {
    flash('error', 'That ' . $k['what'] . ' is already deleted.');
    redirect($k['back']);
}
$main = $c['rows'][$k['table']][0];
$word = isset($k['type']) ? (string)($k['type'])($main) : 'DELETE';
$cancel = sprintf($k['open'], $id);

if (is_post()) {
    verify_csrf();
    if (strcasecmp(trim((string)($_POST['confirm'] ?? '')), $word) !== 0) {
        flash('error', 'Nothing was deleted: type ' . $word . ' exactly to confirm.');
        redirect('delete.php?kind=' . urlencode($kind) . '&id=' . $id);
    }
    $res = trash_delete($kind, $id);
    if (is_string($res)) {
        flash('error', $res);
        redirect('delete.php?kind=' . urlencode($kind) . '&id=' . $id);
    }
    flash('success', ucfirst($k['what']) . ' deleted. A backup is kept in Deleted items for ' . TRASH_DAYS . ' days; the main admin can put it back from there.');
    redirect($k['back']);
}

admin_header('Delete ' . $k['what'], '');
?>
<section class="panel">
  <h2>Delete this <?= e($k['what']) ?>?</h2>
  <p><strong><?= e(($k['name'])($main)) ?></strong></p>
  <?php if ($c['error']): ?>
    <div class="alert alert--error" role="status"><?= e($c['error']) ?></div>
    <p><a class="btn btn--ghost" href="<?= e($cancel) ?>">Back</a></p>
  <?php else: ?>
  <p>These will be deleted:</p>
  <ul>
    <?php foreach ($c['rows'] as $t => $rows): ?><li><?= count($rows) ?> <?= e(TRASH_TABLE_NAMES[$t] . (count($rows) === 1 ? '' : 's')) ?></li><?php endforeach; ?>
    <?php foreach ($c['unlink'] as $rowIds): if ($rowIds): ?><li><?= count($rowIds) ?> doctor<?= count($rowIds) === 1 ? '' : 's' ?> will have no department (the doctors stay)</li><?php endif; endforeach; ?>
  </ul>
  <p class="muted">A backup is kept in Deleted items for <?= TRASH_DAYS ?> days, and the main admin can put it all back from there. After that it is gone for good.</p>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="id" value="<?= $id ?>">
    <label class="span-2">To confirm, type <strong><?= e($word) ?></strong>
      <input name="confirm" required autocomplete="off" autocapitalize="characters" spellcheck="false"></label>
    <div class="span-2 row-gap">
      <button class="btn btn--red" type="submit">Delete for good</button>
      <a class="btn btn--ghost" href="<?= e($cancel) ?>">Cancel</a>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
