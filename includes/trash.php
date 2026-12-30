<?php
/**
 * Deleting with a backup (admin/delete.php, admin/trash.php). Every delete goes through 3 steps: the Delete button,
 * a page that lists everything that goes, then typing a word to confirm. The rows are copied as JSON into `trash`
 * first, so the main admin can restore them for TRASH_DAYS days. Files (photos, PDFs, CVs) stay until the backup is
 * removed for good, so a restore brings them back too.
 */

const TRASH_DAYS = 90;

/**
 * What can be deleted. table: its main table; page: the admin page it belongs to (who may open that page may delete
 * it, unless roles narrows it); back: where to go afterwards; open: its own page (the Cancel link).
 */
function trash_kinds(): array
{
    $desk = ['main', 'dev', 'reception'];
    return [
        'patient'     => ['what' => 'patient', 'table' => 'patients', 'page' => 'patient.php', 'roles' => $desk, 'back' => 'reception.php', 'open' => 'patient.php?id=%d',
                          'name' => fn($r) => $r['patient_no'] . ' · ' . $r['name'], 'type' => fn($r) => $r['patient_no']],
        'invoice'     => ['what' => 'invoice', 'table' => 'invoices', 'page' => 'invoice.php', 'roles' => $desk, 'back' => 'reception.php', 'open' => 'invoice.php?id=%d',
                          'name' => fn($r) => $r['invoice_no'], 'type' => fn($r) => $r['invoice_no']],
        // only the invoice page's "Take back" makes these (delete_payment()): roles is empty so delete.php refuses them
        'payment'     => ['what' => 'payment', 'table' => 'payments', 'page' => 'invoice.php', 'roles' => [], 'back' => 'reception.php', 'open' => 'reception.php',
                          'name' => fn($r) => (get_invoice((int)$r['invoice_id'])['invoice_no'] ?? '') . ' · ' . money($r['amount']) . ' · ' . (PAY_METHODS[$r['method']] ?? $r['method']) . ' · taken ' . $r['created_at']],
        'appointment' => ['what' => 'appointment', 'table' => 'appointments', 'page' => 'appointments.php', 'roles' => $desk, 'back' => 'appointments.php', 'open' => 'appointments.php',
                          'name' => fn($r) => $r['ref'] . ' · ' . $r['patient_name'] . ' · ' . $r['appt_date'], 'type' => fn($r) => $r['ref']],
        'doctor'      => ['what' => 'doctor', 'table' => 'doctors', 'page' => 'doctors.php', 'roles' => ['main', 'dev'], 'back' => 'doctors.php', 'open' => 'doctor_edit.php?id=%d', 'name' => fn($r) => $r['name']],
        'specialty'   => ['what' => 'department', 'table' => 'specialties', 'page' => 'specialties.php', 'back' => 'specialties.php', 'open' => 'specialties.php', 'name' => fn($r) => $r['name']],
        'service'     => ['what' => 'service', 'table' => 'services', 'page' => 'services.php', 'back' => 'services.php', 'open' => 'services.php', 'name' => fn($r) => $r['name']],
        'lab_test'    => ['what' => 'lab test', 'table' => 'lab_tests', 'page' => 'lab_tests.php', 'back' => 'lab_tests.php', 'open' => 'lab_tests.php?edit=%d', 'name' => fn($r) => $r['name']],
        'lab_report'  => ['what' => 'lab report', 'table' => 'lab_reports', 'page' => 'lab_reports.php', 'back' => 'lab_reports.php', 'open' => 'lab_reports.php', 'name' => fn($r) => $r['test_name'] . ' · ' . $r['patient_name']],
        'media'       => ['what' => 'photo or video', 'table' => 'media', 'page' => 'media.php', 'back' => 'media.php', 'open' => 'media.php?id=%d', 'name' => fn($r) => $r['title']],
        'enquiry'     => ['what' => 'message', 'table' => 'enquiries', 'page' => 'inbox.php', 'back' => 'inbox.php', 'open' => 'inbox.php?id=%d', 'name' => fn($r) => $r['name'] . ' · ' . $r['created_at']],
        'package'     => ['what' => 'health check', 'table' => 'packages', 'page' => 'packages.php', 'back' => 'packages.php', 'open' => 'packages.php?id=%d', 'name' => fn($r) => $r['name']],
        'page'        => ['what' => 'page', 'table' => 'pages', 'page' => 'pages.php', 'back' => 'pages.php', 'open' => 'pages.php?id=%d', 'name' => fn($r) => $r['title']],
        'post'        => ['what' => 'article', 'table' => 'posts', 'page' => 'posts.php', 'back' => 'posts.php', 'open' => 'posts.php?id=%d', 'name' => fn($r) => $r['title']],
        'testimonial' => ['what' => 'review', 'table' => 'testimonials', 'page' => 'testimonials.php', 'back' => 'testimonials.php', 'open' => 'testimonials.php?id=%d', 'name' => fn($r) => $r['name']],
        'vacancy'     => ['what' => 'vacancy', 'table' => 'vacancies', 'page' => 'vacancies.php', 'back' => 'vacancies.php', 'open' => 'vacancies.php?id=%d', 'name' => fn($r) => $r['title']],
        'course'      => ['what' => 'course', 'table' => 'courses', 'page' => 'courses.php', 'back' => 'courses.php', 'open' => 'courses.php?id=%d', 'name' => fn($r) => $r['title']],
    ];
}

/** How the delete page names each table it lists */
const TRASH_TABLE_NAMES = [
    'patients' => 'patient', 'appointments' => 'appointment', 'invoices' => 'invoice', 'invoice_items' => 'invoice line',
    'payments' => 'payment', 'lab_results' => 'lab result', 'lab_reports' => 'lab report PDF', 'doctors' => 'doctor',
    'schedules' => 'session', 'leaves' => 'leave day', 'doctor_faqs' => 'doctor question', 'lab_tests' => 'lab test',
    'lab_test_params' => 'result line', 'specialties' => 'department', 'services' => 'service', 'media' => 'photo or video',
    'enquiries' => 'message', 'packages' => 'health check', 'pages' => 'page', 'posts' => 'article',
    'testimonials' => 'review', 'vacancies' => 'vacancy', 'courses' => 'course',
];

/** May the signed-in admin delete this kind? */
function trash_allowed(string $kind): bool
{
    $k = trash_kinds()[$kind] ?? null;
    $role = current_admin()['role'] ?? '';
    return $k && admin_can($k['page'], $role) && (!isset($k['roles']) || in_array($role, $k['roles'], true));
}

function trash_select(string $table, string $col, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $st = db()->prepare("SELECT * FROM $table WHERE $col IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
    $st->execute($ids);
    return $st->fetchAll();
}

/**
 * Everything one delete removes, parents first: ['rows' => [table => rows], 'unlink' => [...], 'error' => ?string].
 * rows is empty when the item does not exist.
 */
function trash_collect(string $kind, int $id): array
{
    $k = trash_kinds()[$kind];
    $main = trash_select($k['table'], 'id', [$id]);
    $out = ['rows' => [], 'unlink' => [], 'error' => null];
    if (!$main) return $out;
    $out['rows'][$k['table']] = $main;
    $ids = fn(array $rows) => array_column($rows, 'id');
    $invoices = [];
    if ($kind === 'patient') {
        $out['rows']['appointments'] = trash_select('appointments', 'patient_id', [$id]);
        $invoices = trash_select('invoices', 'patient_id', [$id]);
        foreach (trash_select('invoices', 'appointment_id', $ids($out['rows']['appointments'])) as $i) if (!in_array($i['id'], $ids($invoices))) $invoices[] = $i;
    } elseif ($kind === 'appointment') {
        $invoices = trash_select('invoices', 'appointment_id', [$id]);
    } elseif ($kind === 'invoice') {
        $invoices = $main;
    } elseif ($kind === 'doctor') {
        $st = db()->prepare('SELECT COUNT(*) FROM appointments WHERE doctor_id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) $out['error'] = 'This doctor has appointment records, so they can\'t be deleted. Hide them from the website instead.';
        foreach (['schedules', 'leaves', 'doctor_faqs'] as $t) $out['rows'][$t] = trash_select($t, 'doctor_id', [$id]);
    } elseif ($kind === 'lab_test') {
        $out['rows']['lab_test_params'] = trash_select('lab_test_params', 'lab_test_id', [$id]);
    } elseif ($kind === 'specialty') {
        // doctors stay, without the department; a restore puts them back in it
        $out['unlink']['doctors.specialty_id'] = $ids(trash_select('doctors', 'specialty_id', [$id]));
    }
    if ($invoices && $kind !== 'invoice') $out['rows']['invoices'] = $invoices;
    if ($invoices) {
        $iids = $ids($invoices);
        foreach (['invoice_items', 'payments', 'lab_results'] as $t) $out['rows'][$t] = trash_select($t, 'invoice_id', $iids);
        $out['rows']['lab_reports'] = trash_select('lab_reports', 'invoice_id', $iids);
    }
    if ($kind === 'patient') { // also reports uploaded without an invoice
        $have = $ids($out['rows']['lab_reports'] ?? []);
        foreach (trash_select('lab_reports', 'patient_id', [$id]) as $r) if (!in_array($r['id'], $have)) $out['rows']['lab_reports'][] = $r;
    }
    $out['rows'] = array_filter($out['rows']);
    return $out;
}

/** Delete with a backup. Returns the trash id, or an error message (string). */
function trash_delete(string $kind, int $id): int|string
{
    $k = trash_kinds()[$kind];
    $c = trash_collect($kind, $id);
    if (!$c['rows']) return 'That ' . $k['what'] . ' is already deleted.';
    if ($c['error']) return $c['error'];
    $main = $c['rows'][$k['table']][0];
    $admin = current_admin();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO trash (kind, label, data, deleted_by, deleted_at) VALUES (?,?,?,?,?)')->execute([
            $kind, mb_substr(($k['name'])($main), 0, 250), json_encode($c, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            mb_substr(($admin['name'] ?? '') . ' (' . ($admin['username'] ?? '') . ')', 0, 120), date('Y-m-d H:i:s'),
        ]);
        $trashId = (int)$pdo->lastInsertId();
        foreach ($c['unlink'] as $col => $rowIds) {
            [$t, $f] = explode('.', $col);
            foreach ($rowIds as $rid) $pdo->prepare("UPDATE $t SET $f = NULL WHERE id = ?")->execute([$rid]);
        }
        foreach ($c['rows']['appointments'] ?? [] as $r) keep_token((int)$r['schedule_id'], (string)$r['appt_date'], (int)$r['number']);
        foreach (array_reverse($c['rows'], true) as $t => $rows) {
            foreach ($rows as $r) $pdo->prepare("DELETE FROM $t WHERE id = ?")->execute([$r['id']]);
        }
        if ($kind === 'payment') invoice_recalc((int)$main['invoice_id']);
        $pdo->commit();
        return $trashId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Delete failed: ' . $e->getMessage());
        return 'Nothing was deleted: something went wrong while saving. Try again.';
    }
}

function trash_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM trash WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Put a deleted item back as it was, with the same ids. Returns null when restored, or an error message. */
function trash_restore(int $trashId): ?string
{
    $t = trash_get($trashId);
    if (!$t) return 'That backup is gone.';
    $c = json_decode($t['data'], true);
    $payment = $t['kind'] === 'payment' ? $c['rows']['payments'][0] : null;
    if ($payment) {
        $inv = get_invoice((int)$payment['invoice_id']);
        if (!$inv || $inv['status'] === 'void') return 'It can\'t be put back: its invoice is deleted or cancelled.';
        if ((float)$payment['amount'] > (float)$inv['total'] - (float)$inv['paid'] + 0.001) return 'It can\'t be put back: it is more than the amount still due on ' . $inv['invoice_no'] . '.';
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($c['rows'] as $table => $rows) {
            if (!isset(TRASH_TABLE_NAMES[$table])) throw new RuntimeException("unknown table $table");
            foreach ($rows as $r) {
                $cols = array_keys($r);
                foreach ($cols as $col) if (!preg_match('/^[a-z_][a-z0-9_]*$/', $col)) throw new RuntimeException("bad column $col");
                $pdo->prepare("INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                    ->execute(array_values($r));
            }
        }
        $mainId = (int)$c['rows'][trash_kinds()[$t['kind']]['table']][0]['id'];
        foreach ($c['unlink'] ?? [] as $col => $rowIds) {
            [$tb, $f] = explode('.', $col);
            foreach ($rowIds as $rid) $pdo->prepare("UPDATE $tb SET $f = ? WHERE id = ? AND $f IS NULL")->execute([$mainId, $rid]);
        }
        if ($payment) invoice_recalc((int)$payment['invoice_id']);
        $pdo->prepare('DELETE FROM trash WHERE id = ?')->execute([$trashId]);
        $pdo->commit();
        db_fix_sequences($pdo, array_keys($c['rows']));
        return null;
    } catch (Throwable $e) {
        $pdo->rollBack();
        if (!$e instanceof PDOException || !db_is_duplicate($e)) error_log('Restore failed: ' . $e->getMessage());
        return $e instanceof PDOException && db_is_duplicate($e)
            ? 'It can\'t be put back: something with the same number or name was added since (for example a new patient with the same Patient no.). Change that one first.'
            : 'It could not be put back: something went wrong while saving. Try again.';
    }
}

/** PostgreSQL: rows put back with their old ids must not leave a sequence behind the table */
function db_fix_sequences(PDO $pdo, array $tables): void
{
    if (!db_is_pgsql()) return;
    foreach ($tables as $t) $pdo->query("SELECT setval(pg_get_serial_sequence('$t', 'id'), GREATEST((SELECT COALESCE(MAX(id), 1) FROM $t), 1))");
}

/** Remove a backup for good, with the files it kept */
function trash_forget(int $trashId): void
{
    $t = trash_get($trashId);
    if (!$t) return;
    $rows = json_decode($t['data'], true)['rows'] ?? [];
    foreach ($rows['doctors'] ?? [] as $r) delete_photo($r['photo'] ?? null, 'doctors');
    foreach (['courses', 'pages', 'posts', 'specialties'] as $tb) foreach ($rows[$tb] ?? [] as $r) delete_site_image($r['image'] ?? null);
    foreach ($rows['media'] ?? [] as $r) media_delete_files($r);
    foreach ($rows['enquiries'] ?? [] as $r) if (!empty($r['attachment'])) storage_delete('private/' . basename($r['attachment']));
    foreach ($rows['lab_reports'] ?? [] as $r) if (!empty($r['file'])) storage_delete('private/' . basename($r['file']));
    db()->prepare('DELETE FROM trash WHERE id = ?')->execute([$trashId]);
}

/** Backups older than TRASH_DAYS are removed for good */
function trash_purge(): void
{
    $st = db()->prepare('SELECT id FROM trash WHERE deleted_at < ?');
    $st->execute([date('Y-m-d H:i:s', time() - TRASH_DAYS * 86400)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) trash_forget((int)$id);
}

/** The Delete button (step 1) for any item */
function delete_button(string $kind, int $id, string $text = 'Delete'): string
{
    if (!trash_allowed($kind)) return '';
    return '<a class="btn btn--small btn--danger" href="delete.php?kind=' . e($kind) . '&amp;id=' . $id . '">' . e($text) . '</a>';
}
