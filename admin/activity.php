<?php
/**
 * Activity log (main admin): who changed what, when, and what it was before (audit() in includes/functions.php).
 * Read only. Deleted things are in Deleted items.
 */
require __DIR__ . '/_layout.php';
require_main();
$pdo = db();
$pdo->prepare('DELETE FROM audit_log WHERE created_at < ?')->execute([date('Y-m-d H:i:s', strtotime('-' . AUDIT_DAYS . ' days'))]);
$date = valid_ymd(input_str($_GET, 'date')) ? input_str($_GET, 'date') : '';
$action = input_str($_GET, 'action');
$q = trim(input_str($_GET, 'q'));
$before = (int)input_str($_GET, 'before');
$where = ['1=1'];
$args = [];
if ($date !== '') { $where[] = 'created_at BETWEEN ? AND ?'; array_push($args, "$date 00:00:00", "$date 23:59:59"); }
if ($action !== '') { $where[] = 'action = ?'; $args[] = $action; }
if ($q !== '') { $l = db_like(); $where[] = "(who $l ? OR target $l ? OR detail $l ?)"; array_push($args, "%$q%", "%$q%", "%$q%"); }
if ($before > 0 && $before <= 2147483647) { $where[] = 'id < ?'; $args[] = $before; }
$st = $pdo->prepare('SELECT * FROM audit_log WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 101');
$st->execute($args);
$rows = $st->fetchAll();
$more = count($rows) > 100;
$rows = array_slice($rows, 0, 100);
$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
admin_header('Activity log', 'activity');
?>
<form class="filters" method="get">
  <label>Date <input type="date" name="date" value="<?= e($date) ?>"></label>
  <label>What
    <select name="action"><option value="">Everything</option><?php foreach ($actions as $a): ?><option<?= $action === $a ? ' selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?></select>
  </label>
  <label>Search <input type="search" name="q" value="<?= e($q) ?>" placeholder="Staff name, invoice no. or patient no."></label>
  <div class="filters__btns"><button class="btn btn--navy" type="submit">Filter</button></div>
</form>
<section class="panel">
  <h2>Who changed what</h2>
  <p class="muted">Changes to prices, discounts, lab results, patient details, bookings, sessions, logins and settings, newest first. Kept for two years. Deleted things and payments taken back are in <a href="trash.php">Deleted items</a>.</p>
  <?php if (!$rows): ?><p class="muted">Nothing found.</p><?php else: ?>
  <div class="table-scroll"><table class="table table--stack">
    <thead><tr><th>When</th><th>Who</th><th>What</th><th>About</th><th>Before → after</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td data-label="When" class="nowrap"><?= e(date('d M Y, g.i a', strtotime($r['created_at']))) ?></td>
        <td data-label="Who"><?= e($r['who']) ?></td>
        <td data-label="What"><?= e($r['action']) ?></td>
        <td data-label="About"><?= e($r['target']) ?></td>
        <td data-label="Before → after"><?= e($r['detail']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php if ($more): ?><p><a class="btn btn--ghost" href="activity.php?<?= e(http_build_query(['date' => $date, 'action' => $action, 'q' => $q, 'before' => (int)end($rows)['id']])) ?>">Older</a></p><?php endif; ?>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
