<?php
/**
 * Lab tests: the price list reception ticks from when making a lab invoice, and each test's result lines (what the lab
 * types in and the report prints). The lab and the main admin keep it.
 */
require __DIR__ . '/_layout.php';
$me = require_admin();
if (!in_array($me['role'], ['lab', 'main', 'dev'], true)) { flash('error', 'Only the lab or the main admin can change lab test prices.'); redirect('lab_orders.php'); }
$pdo = db();
if (is_post()) {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'save') {
        $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 200));
        $price = str_replace(',', '', trim((string)($_POST['price'] ?? '')));
        if ($name === '') flash('error', 'Enter the test name.');
        elseif (!is_numeric($price) || (float)$price < 0) flash('error', 'Enter the price in rupees, for example 1500.');
        elseif (array_filter(lab_tests(false), fn($t) => (int)$t['id'] !== $id && mb_strtolower(trim($t['name'])) === mb_strtolower($name))) {
            // Two tests with one name would leave reception guessing which price to tick
            flash('error', '"' . $name . '" is already in the list. Change its price there instead of adding it again.');
        } else {
            $args = [$name, round((float)$price, 2), empty($_POST['active']) ? 0 : 1, (int)($_POST['sort_order'] ?? 0)];
            if ($id) $pdo->prepare('UPDATE lab_tests SET name = ?, price = ?, active = ?, sort_order = ? WHERE id = ?')->execute([...$args, $id]);
            else $pdo->prepare('INSERT INTO lab_tests (name, price, active, sort_order) VALUES (?,?,?,?)')->execute($args);
            flash('success', 'Lab test saved.');
        }
    } elseif ($action === 'delete' && $id) {
        $pdo->prepare('DELETE FROM lab_test_params WHERE lab_test_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM lab_tests WHERE id = ?')->execute([$id]);
        flash('success', 'Lab test removed. Invoices and reports already made keep what they had.');
    } elseif ($action === 'param_save' || $action === 'param_delete') {
        // A result line of a test: what the report prints (name, a line under it, unit, normal range)
        $testId = (int)($_POST['test_id'] ?? 0);
        $pid = (int)($_POST['param_id'] ?? 0);
        if ($action === 'param_delete') {
            $pdo->prepare('DELETE FROM lab_test_params WHERE id = ? AND lab_test_id = ?')->execute([$pid, $testId]);
            flash('success', 'Result line removed. Reports already made keep it.');
        } else {
            $f = fn(string $k, int $max) => trim(mb_substr((string)($_POST[$k] ?? ''), 0, $max));
            $args = [$f('name', 120), $f('detail', 160) ?: null, $f('unit', 30) ?: null, $f('ref_range', 80) ?: null, (int)($_POST['sort_order'] ?? 0)];
            if ($args[0] === '') flash('error', 'Enter the name of the result line, for example PPBS or Haemoglobin.');
            elseif (!array_filter(lab_tests(false), fn($t) => (int)$t['id'] === $testId)) flash('error', 'That lab test was not found.');
            else {
                if ($pid) $pdo->prepare('UPDATE lab_test_params SET name = ?, detail = ?, unit = ?, ref_range = ?, sort_order = ? WHERE id = ? AND lab_test_id = ?')->execute([...$args, $pid, $testId]);
                else $pdo->prepare('INSERT INTO lab_test_params (name, detail, unit, ref_range, sort_order, lab_test_id) VALUES (?,?,?,?,?,?)')->execute([...$args, $testId]);
                flash('success', 'Result line saved.');
            }
        }
        redirect('lab_tests.php?edit=' . $testId . '#lines');
    }
    redirect('lab_tests.php');
}
$tests = lab_tests(false);
$lineCount = array_column(db()->query('SELECT lab_test_id, COUNT(*) AS n FROM lab_test_params GROUP BY lab_test_id')->fetchAll(), 'n', 'lab_test_id');
$edit = null;
foreach ($tests as $t) if ((int)$t['id'] === (int)($_GET['edit'] ?? 0)) $edit = $t;
admin_header('Lab tests', 'lab_tests');
?>
<section class="panel">
  <h2><?= $edit ? 'Edit ' . e($edit['name']) : 'Add a lab test' ?></h2>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <label class="span-2">Test name <input name="name" required maxlength="200" value="<?= e($edit['name'] ?? '') ?>" placeholder="Full blood count (FBC)"></label>
    <label>Price (Rs.) <input name="price" inputmode="decimal" required value="<?= e(isset($edit['price']) ? (string)(float)$edit['price'] : '') ?>"></label>
    <label>Order <input name="sort_order" type="number" value="<?= (int)($edit['sort_order'] ?? 0) ?>"></label>
    <label class="check"><input type="checkbox" name="active" value="1"<?= ($edit['active'] ?? 1) ? ' checked' : '' ?>> In use</label>
    <div><button class="btn btn--navy" type="submit">Save test</button><?php if ($edit): ?> <a href="lab_tests.php">Cancel</a><?php endif; ?></div>
  </form>
</section>
<?php if ($edit): $params = lab_test_params((int)$edit['id']); ?>
<section class="panel" id="lines">
  <h2>Result lines of <?= e($edit['name']) ?></h2>
  <p class="muted">Each line is one result the lab types in and the report prints: the name, a line under it (optional), the unit and the normal range. A result outside a range like 70 - 140, &lt; 200 or &gt; 40 prints with H (high) or L (low).</p>
  <?php if (!$params): ?><p><strong>No result lines yet.</strong> Add at least one, or the lab cannot type in the results of this test.</p><?php endif; ?>
  <?php foreach ([...$params, null] as $p): $fid = 'line-' . (int)($p['id'] ?? 0); ?>
  <form method="post" class="grid-form" id="<?= $fid ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="param_save"><input type="hidden" name="test_id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="param_id" value="<?= (int)($p['id'] ?? 0) ?>">
    <label>Name <input name="name" required maxlength="120" value="<?= e($p['name'] ?? '') ?>" placeholder="PPBS"></label>
    <label>Line under it <input name="detail" maxlength="160" value="<?= e((string)($p['detail'] ?? '')) ?>" placeholder="Postprandial plasma glucose"></label>
    <label>Unit <input name="unit" maxlength="30" value="<?= e((string)($p['unit'] ?? '')) ?>" placeholder="mg/dL"></label>
    <label>Normal range <input name="ref_range" maxlength="80" value="<?= e((string)($p['ref_range'] ?? '')) ?>" placeholder="70 - 140"></label>
    <label>Order <input name="sort_order" type="number" value="<?= (int)($p['sort_order'] ?? count($params) + 1) ?>"></label>
    <div class="row-gap"><button class="btn btn--navy btn--small" type="submit"><?= $p ? 'Save line' : 'Add line' ?></button>
      <?php if ($p): ?><button class="linkish" type="submit" name="action" value="param_delete" formnovalidate onclick="return confirm('Remove this result line?')">Remove</button><?php endif; ?></div>
  </form>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<section class="panel">
  <h2><?= count($tests) ?> lab tests</h2>
  <?php if (!$tests): ?><p class="muted">No tests yet. Add the tests the lab does, with their prices.</p><?php else: ?>
  <div class="table-scroll"><table class="table table--stack">
    <thead><tr><th>Test</th><th>Price</th><th>In use</th><th></th></tr></thead>
    <tbody><?php foreach ($tests as $t): ?>
      <tr class="<?= $t['active'] ? '' : 'is-muted' ?>"><td data-label="Test"><strong><?= e($t['name']) ?></strong><br><small class="muted"><?= ($n = (int)($lineCount[$t['id']] ?? 0)) ? $n . ' result line' . ($n === 1 ? '' : 's') : 'No result lines yet: Edit to add them' ?></small></td><td data-label="Price"><?= e(money($t['price'])) ?></td><td data-label="In use"><?= $t['active'] ? 'Yes' : 'No' ?></td>
        <td data-label=""><div class="row-gap"><a class="btn btn--ghost btn--small" href="lab_tests.php?edit=<?= (int)$t['id'] ?>">Edit</a>
          <form method="post" class="inline" onsubmit="return confirm('Remove this test?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="linkish" type="submit">Remove</button></form></div></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
