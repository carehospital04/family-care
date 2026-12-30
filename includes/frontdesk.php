<?php
/**
 * The front desk: patients, invoices (channelling and lab tests, always kept apart), payments and the loyalty discount.
 *
 * - A patient is registered once, by mobile number. Reception decides who is a loyalty customer (a tick when booking or
 *   registering, or on the profile), and they stay one. Every invoice made for them after that, at the desk, online or for
 *   the lab, has the loyalty discount (setting loyalty_pct, 10%) taken off; reception can take it off one invoice.
 * - Every appointment gets a channelling invoice. Online channelling is one price (setting online_channel_price,
 *   Rs. 5,000) that covers the consultation and the medicine; a desk booking is the doctor's fee plus the hospital charge.
 *   It is paid at reception, in cash or online.
 * - Lab tests the doctor asks for go on a separate lab invoice. A lab report opens for the patient only when its lab
 *   invoice is fully paid.
 */

const PAY_METHODS = ['cash' => 'Cash', 'online' => 'Online / bank transfer'];
const INVOICE_STATUSES = ['unpaid' => 'Unpaid', 'part' => 'Part paid', 'paid' => 'Paid', 'void' => 'Cancelled'];

function get_patient(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM patients WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function patient_by_phone(string $phone): ?array
{
    $st = db()->prepare('SELECT * FROM patients WHERE phone = ?');
    $st->execute([normalize_phone($phone)]);
    return $st->fetch() ?: null;
}

/**
 * The patient with this mobile number, registered now if new. Details already on file are kept; empty ones are filled in.
 * $p: name, phone, age, gender, nic (validate_patient() output). A new patient is not a loyalty customer until staff
 * say so (make_loyalty_customer()).
 */
function find_or_create_patient(array $p): array
{
    $pdo = db();
    $phone = normalize_phone((string)$p['phone']);
    if ($row = patient_by_phone($phone)) {
        $fill = [];
        $p['birthday'] = $row['nic'] ? '' : nic_birthday($p['nic'] ?? ''); // a NIC given now carries the date of birth
        foreach (['age', 'gender', 'nic', 'birthday'] as $k) {
            if (($row[$k] === null || $row[$k] === '') && ($p[$k] ?? '') !== '') $fill[$k] = $k === 'age' ? (int)$p[$k] : $p[$k];
        }
        if ($fill) {
            $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fill)));
            $pdo->prepare("UPDATE patients SET $set WHERE id = ?")->execute([...array_values($fill), $row['id']]);
            $row = get_patient((int)$row['id']);
        }
        return $row;
    }
    $pdo->prepare('INSERT INTO patients (patient_no, name, phone, age, gender, nic, birthday, loyalty, created_at) VALUES (?,?,?,?,?,?,?,0,?)')->execute([
        'TMP' . bin2hex(random_bytes(4)), trim((string)$p['name']), $phone,
        ($p['age'] ?? '') !== '' ? (int)$p['age'] : null, ($p['gender'] ?? '') ?: null, ($p['nic'] ?? '') ?: null, nic_birthday($p['nic'] ?? ''), date('Y-m-d H:i:s'),
    ]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE patients SET patient_no = ? WHERE id = ?')->execute([next_patient_no(), $id]);
    return get_patient($id);
}

/**
 * The next patient number, in order: 027941, 027942, … (counters row 'patient_no', db_migrate_v23). The row is
 * updated before it is read, so it stays locked until the booking is saved: two desks never get the same number, and
 * a booking that fails gives its number back. Numbers typed in by hand (set_patient_no) do not move the count; one
 * the count reaches is skipped.
 */
function next_patient_no(): string
{
    for ($i = 0; $i < 1000; $i++) {
        $no = sprintf('%06d', next_count('patient_no', 27940));
        if (!patient_no_owner($no)) return $no;
    }
    throw new RuntimeException('No free patient number in the next 1000');
}

/** The patient (id, name) who has this patient number, other than $exceptId; null when it is free */
function patient_no_owner(string $no, int $exceptId = 0): ?array
{
    $st = db()->prepare('SELECT id, name FROM patients WHERE UPPER(patient_no) = ? AND id <> ?');
    $st->execute([strtoupper($no), $exceptId]);
    return $st->fetch() ?: null;
}

/** A patient number as staff type it: spaces dropped, capitals (opd 12 → OPD12); 27941 and 0027941 both mean 027941 */
function clean_patient_no(string $no): string
{
    $no = strtoupper(preg_replace('/\s+/', '', $no));
    return ctype_digit($no) ? sprintf('%06d', (int)$no) : $no;
}

/**
 * Give a patient another patient number (patient profile, or an invoice). Invoices, doctor slips, lab bills, lab
 * reports and the patient's own page all read it from the patient, so every one of them shows the new number at once.
 * Returns an error message, or null when it is saved.
 */
function set_patient_no(int $patientId, string $no): ?string
{
    $no = clean_patient_no($no);
    if (!preg_match('~^[A-Z0-9][A-Z0-9/-]{0,11}$~', $no)) return 'Patient no.: up to 12 letters and numbers (a dash or / is fine), no spaces.';
    $taken = fn(string $name) => 'Patient no. ' . $no . ' is already ' . $name . '\'s. Each patient needs their own number.';
    if ($other = patient_no_owner($no, $patientId)) return $taken($other['name']);
    try {
        db()->prepare('UPDATE patients SET patient_no = ? WHERE id = ?')->execute([$no, $patientId]);
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) throw $e;
        return $taken('another patient'); // two desks saved the same number at once; the UNIQUE key kept the second out
    }
    return null;
}

/**
 * Next invoice number for a kind: C-yymmdd-001 (channelling) or L-yymmdd-001 (lab), counting from 1 each day. The count
 * is kept apart from the invoices, so two desks never get the same number and a deleted invoice's number is not given again.
 */
function next_invoice_no(string $kind): string
{
    $prefix = ($kind === 'lab' ? 'L' : 'C') . '-' . date('ymd') . '-';
    $st = db()->prepare('SELECT invoice_no FROM invoices WHERE invoice_no LIKE ? ORDER BY id DESC LIMIT 1');
    $st->execute([$prefix . '%']);
    $last = (string)$st->fetchColumn();
    $n = next_count('inv:' . $prefix, $last !== '' ? (int)substr($last, strlen($prefix)) : 0);
    return $prefix . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
}

/**
 * Who an invoice (i) is for: a family shares one mobile number, so the person seen may not be the one the number (p) is
 * registered to. A lab invoice says so itself (for_name), a channelling invoice by its booking (a).
 */
const INVOICE_NAME_SQL = 'COALESCE(i.for_name, a.patient_name, p.name)';
const INVOICE_AGE_SQL = 'CASE WHEN i.for_name IS NOT NULL THEN i.for_age WHEN a.patient_name <> p.name THEN a.age ELSE COALESCE(p.age, a.age) END';

function get_invoice(int $id): ?array
{
    $st = db()->prepare('SELECT i.*, ' . INVOICE_NAME_SQL . ' AS patient_name, p.phone, ' . INVOICE_AGE_SQL . ' AS age, p.gender, p.patient_no, p.loyalty,
            d.name AS doctor_name, d.title AS doctor_title, a.number AS token, a.appt_date, a.ref AS appt_ref, a.created_at AS booked_at,
            a.source, sc.start_time, sc.minutes_per_patient, sc.room, ad.name AS created_by_name
        FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id LEFT JOIN doctors d ON d.id = i.doctor_id
        LEFT JOIN appointments a ON a.id = i.appointment_id LEFT JOIN schedules sc ON sc.id = a.schedule_id
        LEFT JOIN admins ad ON ad.id = i.created_by WHERE i.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function invoice_items(int $invoiceId): array
{
    $st = db()->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id');
    $st->execute([$invoiceId]);
    return $st->fetchAll();
}

function invoice_payments(int $invoiceId): array
{
    $st = db()->prepare('SELECT pa.*, ad.name AS by_name FROM payments pa LEFT JOIN admins ad ON ad.id = pa.admin_id WHERE pa.invoice_id = ? ORDER BY pa.id');
    $st->execute([$invoiceId]);
    return $st->fetchAll();
}

/** The loyalty discount (setting loyalty_pct), 0 to 100 */
function loyalty_pct(): int
{
    return max(0, min(100, (int)setting('loyalty_pct', '10')));
}

/** Insert an invoice with its items and work out the totals, a loyalty customer's discount included. $items: [['description', 'price', 'qty'?, 'lab_test_id'?], ...] */
function create_invoice(string $kind, ?int $patientId, array $items, array $extra = []): int
{
    $pdo = db();
    $pdo->prepare('INSERT INTO invoices (invoice_no, kind, patient_id, appointment_id, doctor_id, created_by, note, created_at, discount_pct) VALUES (?,?,?,?,?,?,?,?,?)')->execute([
        next_invoice_no($kind), $kind, $patientId, $extra['appointment_id'] ?? null, $extra['doctor_id'] ?? null,
        $extra['created_by'] ?? null, $extra['note'] ?? null, date('Y-m-d H:i:s'),
        $patientId && (int)(get_patient($patientId)['loyalty'] ?? 0) ? loyalty_pct() : 0,
    ]);
    $id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare('INSERT INTO invoice_items (invoice_id, lab_test_id, description, qty, price) VALUES (?,?,?,?,?)');
    foreach ($items as $it) $st->execute([$id, $it['lab_test_id'] ?? null, $it['description'], max(1, (int)($it['qty'] ?? 1)), round((float)$it['price'], 2)]);
    invoice_recalc($id);
    return $id;
}

/** Subtotal from the items, discount from the percentage, total, and the status from what has been paid */
function invoice_recalc(int $id): void
{
    $pdo = db();
    $st = $pdo->prepare('SELECT COALESCE(SUM(qty * price), 0) FROM invoice_items WHERE invoice_id = ?');
    $st->execute([$id]);
    $sub = round((float)$st->fetchColumn(), 2);
    $st = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?');
    $st->execute([$id]);
    $paid = round((float)$st->fetchColumn(), 2);
    $inv = $pdo->prepare('SELECT discount_pct, status FROM invoices WHERE id = ?');
    $inv->execute([$id]);
    $row = $inv->fetch();
    $pct = (int)$row['discount_pct'];
    $discount = round($sub * $pct / 100, 2);
    $total = round($sub - $discount, 2);
    $status = $row['status'] === 'void' ? 'void' : ($paid <= 0 ? ($total <= 0 ? 'paid' : 'unpaid') : ($paid + 0.001 >= $total ? 'paid' : 'part'));
    $pdo->prepare('UPDATE invoices SET subtotal = ?, discount = ?, total = ?, paid = ?, status = ? WHERE id = ?')->execute([$sub, $discount, $total, $paid, $status, $id]);
}

/** Tick or untick the loyalty discount (setting loyalty_pct, 10%); the totals update. Only a loyalty customer gets it. */
function set_invoice_loyalty(int $id, bool $on): bool
{
    if ($on && !(int)(get_invoice($id)['loyalty'] ?? 0)) return false;
    $pct = $on ? loyalty_pct() : 0;
    db()->prepare('UPDATE invoices SET discount_pct = ? WHERE id = ?')->execute([$pct, $id]);
    invoice_recalc($id);
    return true;
}

/** Record a payment (part or full). @return ?string error */
function add_payment(int $invoiceId, float $amount, string $method, ?int $adminId): ?string
{
    if (!isset(PAY_METHODS[$method])) return 'Choose cash or online.';
    if ($amount <= 0) return 'Enter the amount paid.';
    // the invoice stays locked from reading the amount due to saving the payment, so two desks can't both take it
    return in_transaction(function (PDO $pdo) use ($invoiceId, $amount, $method, $adminId): ?string {
        lock_invoice($invoiceId);
        $inv = get_invoice($invoiceId);
        if (!$inv || $inv['status'] === 'void') return 'That invoice can\'t take payments.';
        $due = round((float)$inv['total'] - (float)$inv['paid'], 2);
        if ($amount > $due + 0.001) return 'That is more than the amount due (' . money($due) . ').';
        $pdo->prepare('INSERT INTO payments (invoice_id, amount, method, admin_id, created_at) VALUES (?,?,?,?,?)')
            ->execute([$invoiceId, round($amount, 2), $method, $adminId, date('Y-m-d H:i:s')]);
        invoice_recalc($invoiceId);
        return null;
    });
}

/** Inside a transaction: nobody else can change this invoice until it ends */
function lock_invoice(int $id): void
{
    db()->prepare('UPDATE invoices SET status = status WHERE id = ?')->execute([$id]);
}

/** Cancel an invoice by hand (main admin). Refused while money is on it: the day's takings would keep a payment nobody can take back. */
function void_invoice(int $id): ?string
{
    return in_transaction(function (PDO $pdo) use ($id): ?string {
        lock_invoice($id);
        $inv = get_invoice($id);
        if (!$inv || $inv['status'] === 'void') return 'That invoice is already cancelled.';
        if ((float)$inv['paid'] > 0) return money($inv['paid']) . ' is paid on this invoice. Pay it back, press Take back on the payment, then cancel the invoice.';
        $pdo->prepare("UPDATE invoices SET status = 'void' WHERE id = ?")->execute([$id]);
        return null;
    });
}

/** Marks an invoice closed by cancelling its booking (invoices.note), apart from one the main admin cancelled by hand */
const BOOKING_CANCELLED_NOTE = 'Booking cancelled';

/** A cancelled booking owes nothing: close its channelling invoice, unless money was already taken (reception pays it back first) */
function void_cancelled_booking_invoice(int $appointmentId): void
{
    db()->prepare("UPDATE invoices SET status = 'void', note = ? WHERE appointment_id = ? AND kind = 'channel' AND status <> 'void'
        AND NOT EXISTS (SELECT 1 FROM payments WHERE payments.invoice_id = invoices.id)")->execute([BOOKING_CANCELLED_NOTE, $appointmentId]);
}

/** The booking is back: open the invoice its cancellation closed (one cancelled by hand stays cancelled) */
function reopen_cancelled_booking_invoice(int $appointmentId): void
{
    $st = db()->prepare("SELECT id FROM invoices WHERE appointment_id = ? AND kind = 'channel' AND status = 'void' AND note = ?");
    $st->execute([$appointmentId, BOOKING_CANCELLED_NOTE]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        db()->prepare("UPDATE invoices SET status = 'unpaid', note = NULL WHERE id = ?")->execute([$id]);
        invoice_recalc((int)$id);
    }
}

/**
 * Take a payment entry back (a mistake at the counter); the invoice's paid amount and status update. A backup with who
 * took it back and when goes to Deleted items. When its booking is cancelled and nothing is left paid, the invoice closes.
 */
function delete_payment(int $paymentId): ?int
{
    $st = db()->prepare('SELECT pa.invoice_id, a.id AS appointment_id, a.status FROM payments pa JOIN invoices i ON i.id = pa.invoice_id
        LEFT JOIN appointments a ON a.id = i.appointment_id WHERE pa.id = ?');
    $st->execute([$paymentId]);
    $row = $st->fetch();
    if (!$row || is_string(trash_delete('payment', $paymentId))) return null;
    if ($row['status'] === 'cancelled') void_cancelled_booking_invoice((int)$row['appointment_id']);
    return (int)$row['invoice_id'];
}

/** The channelling price for an appointment: online channelling is one price; a desk booking is fee + hospital charge */
function channel_invoice_items(array $appt): array
{
    $online = ($appt['source'] ?? 'online') === 'online';
    $onlinePrice = (float)setting('online_channel_price', '5000');
    if ($online && $onlinePrice > 0) {
        return [['description' => 'Online channelling: ' . $appt['doctor_name'] . ' (consultation and medicine)', 'price' => $onlinePrice]];
    }
    $items = [];
    // the doctor fee line is always there (Rs. 0 when the doctor has no usual fee), so reception can set it on the invoice
    $items[] = ['description' => 'Doctor fee: ' . $appt['doctor_name'], 'price' => max(0, (float)($appt['fee'] ?? 0))];
    if ((float)setting('hospital_fee') > 0) $items[] = ['description' => 'Hospital charge', 'price' => (float)setting('hospital_fee')];
    return $items;
}

/**
 * Link a new appointment to its patient (registering them) and give it a channelling invoice. Runs inside
 * book_appointment()'s transaction, so the booking, the patient and the invoice are saved together or not at all.
 * $moved (Change date, same doctor): the booking this one takes the place of. Its invoice moves here with its price and
 * payments, so the patient is not charged again and a desk booking keeps its desk price.
 */
function attach_appointment_to_frontdesk(int $appointmentId, array $patient, ?int $adminId = null, ?array $moved = null): void
{
    $st = db()->prepare('SELECT a.*, d.name AS doctor_name, d.fee FROM appointments a JOIN doctors d ON d.id = a.doctor_id WHERE a.id = ?');
    $st->execute([$appointmentId]);
    $a = $st->fetch();
    if (!$a) return;
    $p = find_or_create_patient($patient);
    db()->prepare('UPDATE appointments SET patient_id = ? WHERE id = ?')->execute([$p['id'], $appointmentId]);
    $inv = $moved && (int)$moved['doctor_id'] === (int)$a['doctor_id'] ? appointment_invoice((int)$moved['id']) : null;
    if ($inv && $inv['status'] !== 'void') {
        lock_invoice((int)$inv['id']);
        db()->prepare('UPDATE invoices SET appointment_id = ? WHERE id = ?')->execute([$appointmentId, $inv['id']]);
        db()->prepare('UPDATE appointments SET source = ? WHERE id = ?')->execute([$moved['source'], $appointmentId]);
        return;
    }
    create_invoice('channel', (int)$p['id'], channel_invoice_items($a), [
        'appointment_id' => $appointmentId, 'doctor_id' => (int)$a['doctor_id'], 'created_by' => $adminId,
    ]);
}

function appointment_invoice(int $appointmentId): ?array
{
    $st = db()->prepare("SELECT id FROM invoices WHERE appointment_id = ? AND kind = 'channel' ORDER BY id DESC LIMIT 1");
    $st->execute([$appointmentId]);
    $id = (int)$st->fetchColumn();
    return $id ? get_invoice($id) : null;
}

/* ---------- lab ---------- */

function lab_tests(bool $activeOnly = true): array
{
    return db()->query('SELECT * FROM lab_tests' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY sort_order, name')->fetchAll();
}

/** The result lines of one lab test (lab_test_params), in print order */
function lab_test_params(int $testId): array
{
    $st = db()->prepare('SELECT * FROM lab_test_params WHERE lab_test_id = ? ORDER BY sort_order, id');
    $st->execute([$testId]);
    return $st->fetchAll();
}

/** The saved results of a lab invoice, in print order */
function lab_results(int $invoiceId): array
{
    $st = db()->prepare('SELECT * FROM lab_results WHERE invoice_id = ? ORDER BY sort_order, id');
    $st->execute([$invoiceId]);
    return $st->fetchAll();
}

/**
 * A normal range as typed ("70 - 140", "< 200", "> 40", "up to 5") read into [low, high]; null for a side with no
 * limit. [null, null] when it is words ("Negative"), so nothing is flagged.
 */
function lab_range_limits(string $range): array
{
    $r = str_replace([',', '–', '—'], ['', '-', '-'], strtolower(trim($range, " ()\t")));
    $n = '(\d+(?:\.\d+)?)';
    if (preg_match("/^$n\s*-\s*$n$/", $r, $m)) return [(float)$m[1], (float)$m[2]];
    if (preg_match("/^(?:<|<=|≤|up to|below|less than)\s*$n$/u", $r, $m)) return [null, (float)$m[1]];
    if (preg_match("/^(?:>|>=|≥|above|more than)\s*$n$/u", $r, $m)) return [(float)$m[1], null];
    return [null, null];
}

/** "90,5": a comma used as the decimal point (not 1,500), which would be read as 905 */
function lab_comma_decimal(string $value): bool
{
    $v = trim($value);
    return (bool)preg_match('/^\d+,\d+$/', $v) && !preg_match('/^\d{1,3}(,\d{3})+$/', $v);
}

/** 'H' above the normal range, 'L' below it, '' inside it or when the value or range is not a plain number */
function lab_flag(string $value, string $range): string
{
    if (lab_comma_decimal($value)) return '';
    $v = str_replace(',', '', trim($value));
    if (!is_numeric($v)) return '';
    [$low, $high] = lab_range_limits($range);
    if ($high !== null && (float)$v > $high) return 'H';
    if ($low !== null && (float)$v < $low) return 'L';
    return '';
}

/**
 * Save the results of a lab invoice: $values[param id] = typed value, for every result line of every test on it.
 * The line's name, unit and range are copied in. Returns an error message, or null when saved.
 */
function save_lab_results(int $invoiceId, array $values): ?string
{
    $inv = get_invoice($invoiceId);
    if (!$inv || $inv['kind'] !== 'lab') return 'That lab order was not found.';
    if ($inv['status'] === 'void') return 'That lab invoice is cancelled.';
    $rows = [];
    foreach (invoice_items($invoiceId) as $it) {
        $params = $it['lab_test_id'] ? lab_test_params((int)$it['lab_test_id']) : [];
        if (!$params) return '"' . $it['description'] . '" has no result lines yet. Add them in Lab tests first.';
        foreach ($params as $p) {
            $v = trim(mb_substr((string)($values[$p['id']] ?? ''), 0, 60));
            if ($v === '') return 'Enter the result for ' . $p['name'] . ' (' . $it['description'] . ').';
            if (lab_comma_decimal($v)) return $p['name'] . ': write ' . $v . ' with a dot, like ' . str_replace(',', '.', $v) . '.';
            $rows[] = [$it['description'], $p['name'], $p['detail'], $p['unit'], $p['ref_range'], $v];
        }
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM lab_results WHERE invoice_id = ?')->execute([$invoiceId]);
        $ins = $pdo->prepare('INSERT INTO lab_results (invoice_id, test_name, name, detail, unit, ref_range, value, sort_order) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($rows as $i => $r) $ins->execute([$invoiceId, ...$r, $i]);
        $pdo->prepare('UPDATE invoices SET results_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $invoiceId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return null;
}

/**
 * A lab invoice for the tests the doctor wrote on the slip. $testIds: lab_tests ids; $doctorId: the doctor who asked for them.
 * $forName and $forAge: the person tested, when it is someone else in the family of the registered patient.
 * @return int|string the invoice id, or an error
 */
function create_lab_invoice(int $patientId, array $testIds, ?int $doctorId, ?int $adminId, string $forName = '', string $forAge = '')
{
    $tests = array_column(lab_tests(), null, 'id');
    $items = [];
    foreach (array_unique(array_map('intval', $testIds)) as $tid) {
        if (isset($tests[$tid])) $items[] = ['description' => $tests[$tid]['name'], 'price' => (float)$tests[$tid]['price'], 'lab_test_id' => $tid];
    }
    if (!$items) return 'Tick at least one lab test.';
    if (!$p = get_patient($patientId)) return 'Patient not found.';
    $forName = trim(mb_substr($forName, 0, 120));
    if ($forAge !== '' && (!ctype_digit($forAge) || (int)$forAge > 120)) return 'Age must be a number up to 120.';
    return in_transaction(function (PDO $pdo) use ($patientId, $items, $doctorId, $adminId, $forName, $forAge, $p): int {
        $id = create_invoice('lab', $patientId, $items, ['doctor_id' => $doctorId, 'created_by' => $adminId]);
        if ($forName !== '' && !same_name($forName, (string)$p['name'])) {
            $pdo->prepare('UPDATE invoices SET for_name = ?, for_age = ? WHERE id = ?')->execute([$forName, $forAge !== '' ? (int)$forAge : null, $id]);
        }
        return $id;
    });
}

/** The same person's name typed twice: capitals, spaces and dots don't matter */
function same_name(string $a, string $b): bool
{
    $clean = fn(string $n): string => mb_strtolower(preg_replace('/[\s.]+/u', '', $n) ?? $n);
    return $clean($a) === $clean($b);
}

/**
 * Give a patient another mobile number (a new SIM, or a typing mistake). Bookings still to come and lab reports under
 * the old number follow, so "My booking" and the report page open with the new one. @return ?string what is wrong
 */
function set_patient_phone(int $patientId, string $phone): ?string
{
    $phone = normalize_phone($phone);
    if (!valid_phone($phone)) return 'Enter a 10-digit mobile number, like 0771234567.';
    $p = get_patient($patientId);
    if (!$p || $p['phone'] === $phone) return $p ? null : 'Patient not found.';
    $other = patient_by_phone($phone);
    if ($other) return $phone . ' is already ' . $other['name'] . '\'s number (' . $other['patient_no'] . ').';
    try {
        in_transaction(function (PDO $pdo) use ($patientId, $phone, $p): void {
            $pdo->prepare('UPDATE patients SET phone = ? WHERE id = ?')->execute([$phone, $patientId]);
            $pdo->prepare('UPDATE appointments SET phone = ? WHERE patient_id = ? AND phone = ? AND appt_date >= ?')->execute([$phone, $patientId, $p['phone'], date('Y-m-d')]);
            $pdo->prepare('UPDATE lab_reports SET phone = ? WHERE patient_id = ? AND phone = ?')->execute([$phone, $patientId, $p['phone']]);
        });
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) throw $e;
        return $phone . ' is already another patient\'s number.';
    }
    return null;
}

/** A report opens only when its lab invoice is fully paid (reports uploaded before invoices existed have none and stay open) */
function lab_report_unlocked(array $report): bool
{
    if (empty($report['invoice_id'])) return true;
    $inv = get_invoice((int)$report['invoice_id']);
    return $inv && $inv['status'] === 'paid';
}

/** Everything a patient owes: unpaid and part-paid invoices, channelling and lab */
function patient_due(int $patientId): float
{
    $st = db()->prepare("SELECT COALESCE(SUM(total - paid), 0) FROM invoices WHERE patient_id = ? AND status IN ('unpaid', 'part')");
    $st->execute([$patientId]);
    return round((float)$st->fetchColumn(), 2);
}

function patient_invoices(int $patientId, ?string $kind = null): array
{
    $st = db()->prepare('SELECT i.*, d.name AS doctor_name, a.number AS token, a.appt_date FROM invoices i
        LEFT JOIN doctors d ON d.id = i.doctor_id LEFT JOIN appointments a ON a.id = i.appointment_id
        WHERE i.patient_id = ?' . ($kind ? ' AND i.kind = ?' : '') . ' ORDER BY i.id DESC');
    $st->execute($kind ? [$patientId, $kind] : [$patientId]);
    return $st->fetchAll();
}

function patient_appointments(int $patientId): array
{
    $st = db()->prepare('SELECT a.*, d.name AS doctor_name, sp.name AS specialty, sp.name_si AS specialty_si, sc.start_time, sc.minutes_per_patient FROM appointments a
        JOIN doctors d ON d.id = a.doctor_id JOIN schedules sc ON sc.id = a.schedule_id LEFT JOIN specialties sp ON sp.id = d.specialty_id
        WHERE a.patient_id = ? ORDER BY a.appt_date DESC, sc.start_time DESC');
    $st->execute([$patientId]);
    return $st->fetchAll();
}

function patient_reports(int $patientId): array
{
    $st = db()->prepare('SELECT r.*, d.name AS doctor_name FROM lab_reports r LEFT JOIN doctors d ON d.id = r.doctor_id
        WHERE r.patient_id = ? ORDER BY r.created_at DESC');
    $st->execute([$patientId]);
    return $st->fetchAll();
}

/** Today's (or a day's) front desk numbers: patients, invoices by kind, cash and online, totals */
function day_summary(string $date): array
{
    $pdo = db();
    $from = "$date 00:00:00";
    $to = "$date 23:59:59";
    $st = $pdo->prepare("SELECT COUNT(DISTINCT patient_id) FROM appointments WHERE appt_date = ? AND status <> 'cancelled' AND patient_id IS NOT NULL");
    $st->execute([$date]);
    $patients = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT kind, COUNT(*) n, COALESCE(SUM(total), 0) total, COALESCE(SUM(discount), 0) discount FROM invoices WHERE created_at BETWEEN ? AND ? AND status <> 'void' GROUP BY kind");
    $st->execute([$from, $to]);
    $byKind = ['channel' => ['n' => 0, 'total' => 0.0, 'discount' => 0.0], 'lab' => ['n' => 0, 'total' => 0.0, 'discount' => 0.0]];
    foreach ($st as $r) $byKind[$r['kind']] = ['n' => (int)$r['n'], 'total' => (float)$r['total'], 'discount' => (float)$r['discount']];
    $st = $pdo->prepare('SELECT i.kind, pa.method, COALESCE(SUM(pa.amount), 0) amount FROM payments pa JOIN invoices i ON i.id = pa.invoice_id
        WHERE pa.created_at BETWEEN ? AND ? GROUP BY i.kind, pa.method');
    $st->execute([$from, $to]);
    $paid = ['cash' => 0.0, 'online' => 0.0];
    $paidByKind = ['channel' => 0.0, 'lab' => 0.0];
    foreach ($st as $r) {
        $paid[$r['method']] = ($paid[$r['method']] ?? 0) + (float)$r['amount'];
        $paidByKind[$r['kind']] = ($paidByKind[$r['kind']] ?? 0) + (float)$r['amount'];
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE created_at BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    return [
        'patients' => $patients, 'new_patients' => (int)$st->fetchColumn(), 'by_kind' => $byKind,
        'paid' => $paid, 'paid_by_kind' => $paidByKind, 'collected' => array_sum($paid),
        'billed' => $byKind['channel']['total'] + $byKind['lab']['total'],
    ];
}

/* ---------- "Issued by" on A5 prints ---------- */

/** The longest "Issued by" name a print carries */
const PRINT_NAME_MAX = 60;

/** A name for "Issued by": one line, no control characters (the Sinhala joiner U+200D stays), at most PRINT_NAME_MAX characters */
function clean_print_name(string $name): string
{
    $name = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', mb_scrub($name, 'UTF-8')) ?? '';
    return trim(mb_substr(trim($name), 0, PRINT_NAME_MAX));
}

/** The name a staff member's prints say "Issued by": the one they saved (admins.print_name), else their account name */
function admin_print_name(array $admin): string
{
    $st = db()->prepare('SELECT print_name, name FROM admins WHERE id = ?');
    $st->execute([(int)($admin['id'] ?? 0)]);
    $row = $st->fetch() ?: ['print_name' => null, 'name' => $admin['name'] ?? ''];
    $saved = clean_print_name((string)$row['print_name']);
    return $saved !== '' ? $saved : clean_print_name((string)$row['name']);
}

/** Save the "Issued by" name for next time ('' clears it: the account name is used). @return string the name saved */
function save_print_name(int $adminId, string $name): string
{
    $name = clean_print_name($name);
    db()->prepare('UPDATE admins SET print_name = ? WHERE id = ?')->execute([$name !== '' ? $name : null, $adminId]);
    return $name;
}

/**
 * A one-day extra session, so reception can book a patient with a doctor who has no session that day.
 * The doctor's extra session on that date at that time is reused, so the second patient gets token 2.
 * @return array{0: int, 1: bool}|string [schedule id, made now] or what is wrong, for the desk
 */
function extra_session(int $doctorId, string $date, string $start): array|string
{
    if (!get_doctor($doctorId)) return 'Pick a doctor for the extra session.';
    if (!valid_ymd($date) || $date < date('Y-m-d')) return 'Pick today or a later date.';
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) return 'Give the time the doctor will see the patient.';
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM schedules WHERE doctor_id = ? AND on_date = ? AND start_time = ?');
    $st->execute([$doctorId, $date, $start]);
    if ($id = (int)$st->fetchColumn()) {
        $pdo->prepare('UPDATE schedules SET active = 1 WHERE id = ?')->execute([$id]);
        return [$id, false];
    }
    // three hours, ending by midnight (an extra session never runs into the next day)
    $end = date('H:i', min(strtotime("$date $start") + 3 * 3600, strtotime("$date 23:59")));
    $pdo->prepare('INSERT INTO schedules (doctor_id, weekday, start_time, end_time, max_patients, minutes_per_patient, room, active, on_date)
        VALUES (?, ?, ?, ?, 50, 10, NULL, 1, ?)')->execute([$doctorId, weekday_of($date), $start, $end, $date]);
    return [(int)$pdo->lastInsertId(), true];
}

/**
 * Book at the front desk, from the Reception and New patient forms: registers a new patient by mobile number, books
 * the session (or an extra session: schedule "new:<doctor id>" with extra_time), makes the channelling invoice, adds
 * a loyalty customer's discount and records the payment when paid now. make_loyalty: reception makes this patient a
 * loyalty customer, with the discount on this bill too. loyalty_shown without loyalty: staff took it off this bill.
 * @return array{ok: bool, error?: string, message?: string, invoice?: ?array, appointment?: array}
 */
function desk_book(array $in, int $adminId): array
{
    [$p, $errors] = validate_patient($in);
    // a doctor fee typed at the desk (empty: the doctor's usual fee)
    $feeTyped = trim((string)($in['doctor_fee'] ?? ''));
    $fee = $feeTyped === '' ? null : parse_price($feeTyped);
    if ($feeTyped !== '' && $fee === null) $errors['doctor_fee'] = 'Enter the doctor fee as an amount, like 1500, or leave it empty for the usual fee.';
    if ($errors) return ['ok' => false, 'error' => implode(' ', $errors)];
    $date = (string)($in['date'] ?? '');
    $choice = (string)($in['schedule'] ?? '');
    $made = false;
    if (str_starts_with($choice, 'new:')) {
        $extra = extra_session((int)substr($choice, 4), $date, (string)($in['extra_time'] ?? ''));
        if (is_string($extra)) return ['ok' => false, 'error' => $extra];
        [$scheduleId, $made] = $extra;
    } else {
        $scheduleId = (int)$choice;
        if ($scheduleId <= 0) return ['ok' => false, 'error' => 'Pick a doctor and session.'];
    }
    $res = book_appointment($scheduleId, $date, $p, 'admin');
    if (!$res['ok']) {
        // an extra session made for this booking only goes again when the booking did not happen
        if ($made) {
            $st = db()->prepare('SELECT COUNT(*) FROM appointments WHERE schedule_id = ?');
            $st->execute([$scheduleId]);
            if ((int)$st->fetchColumn() === 0) db()->prepare('DELETE FROM schedules WHERE id = ? AND on_date IS NOT NULL')->execute([$scheduleId]);
        }
        return ['ok' => false, 'error' => $res['error']];
    }
    $appt = $res['appointment'];
    $inv = appointment_invoice((int)$appt['id']);
    $msg = 'Booked token No. ' . $appt['number'] . ' with ' . $appt['doctor_name'] . ' for ' . $p['name'] . '.';
    $owner = !empty($appt['patient_id']) ? get_patient((int)$appt['patient_id']) : null;
    if ($owner && !same_name((string)$owner['name'], $p['name'])) $msg .= ' The mobile number is ' . $owner['name'] . '\'s; the invoice and slip say ' . $p['name'] . '.';
    if ($inv && $fee !== null) {
        set_invoice_doctor_fee((int)$inv['id'], $fee, (string)$appt['doctor_name']);
        $inv = get_invoice((int)$inv['id']);
        $msg .= ' Doctor fee ' . money($fee) . '.';
    }
    if (!empty($in['make_loyalty']) && !empty($appt['patient_id'])) {
        make_loyalty_customer((int)$appt['patient_id']);
        if ($inv) {
            set_invoice_loyalty((int)$inv['id'], true);
            $inv = get_invoice((int)$inv['id']);
        }
        $msg .= ' Now a loyalty customer: press Loyalty card to print the card.';
    } elseif ($inv && loyalty_unticked($in)) { // before the payment below, so "Paid in full" is the whole price
        set_invoice_loyalty((int)$inv['id'], false);
        $inv = get_invoice((int)$inv['id']);
    }
    if ($inv && (int)$inv['discount_pct'] > 0) $msg .= ' Loyalty discount (' . (int)$inv['discount_pct'] . '%) taken off.';
    // Paid at the counter now: the whole invoice, cash or online. "Not paid yet" leaves it unpaid (pay later on the invoice).
    $pay = (string)($in['payment'] ?? '');
    if ($inv && isset(PAY_METHODS[$pay])) {
        $err = add_payment((int)$inv['id'], round((float)$inv['total'] - (float)$inv['paid'], 2), $pay, $adminId);
        $msg .= $err ? ' The payment was not recorded: ' . $err : ' Paid in full (' . PAY_METHODS[$pay] . ').';
    } else {
        $msg .= ' Not paid yet.';
    }
    return ['ok' => true, 'message' => $msg . ' Print the invoice and the doctor slip here.', 'invoice' => $inv, 'appointment' => $appt];
}

/** "1,500" or "1500.00" → 1500.0; null when it is not an amount from 0 up to Rs. 10,000,000 */
function parse_price(string $raw): ?float
{
    $raw = str_replace([',', ' '], '', trim($raw));
    if (preg_match('/^rs\.?/i', $raw)) $raw = (string)preg_replace('/^rs\.?/i', '', $raw);
    if ($raw === '' || !is_numeric($raw) || (float)$raw < 0 || (float)$raw > 10000000) return null;
    return round((float)$raw, 2);
}

/**
 * Change item prices on an invoice (the doctor fee, hospital charge or a lab test price for this patient). The loyalty
 * discount and the total are worked out again. Refused when the invoice is cancelled, or when the new total would be
 * less than what is already paid (take the payment back first).
 * $prices: item id => price as typed. @return ?string what is wrong, or null when saved
 */
function set_invoice_prices(int $invoiceId, array $prices): ?string
{
    return in_transaction(function () use ($invoiceId, $prices): ?string {
        lock_invoice($invoiceId);
        $inv = get_invoice($invoiceId);
        if (!$inv || $inv['status'] === 'void') return 'That invoice is cancelled.';
        $items = invoice_items($invoiceId);
        $new = [];
        $sub = 0.0;
        foreach ($items as $it) {
            $id = (int)$it['id'];
            if (array_key_exists($id, $prices)) {
                $p = parse_price((string)$prices[$id]);
                if ($p === null) return 'Enter each price as an amount (0 or more), like 1500.';
                $new[$id] = $p;
            }
            $sub += ($new[$id] ?? (float)$it['price']) * max(1, (int)$it['qty']);
        }
        $total = round($sub - round($sub * (int)$inv['discount_pct'] / 100, 2), 2);
        if ((float)$inv['paid'] > $total + 0.001) {
            return 'The new total (' . money($total) . ') is less than what is already paid (' . money($inv['paid']) . '). Take the payment back first, change the price, then record the payment again.';
        }
        $st = db()->prepare('UPDATE invoice_items SET price = ? WHERE id = ? AND invoice_id = ?');
        foreach ($new as $id => $p) $st->execute([$p, $id, $invoiceId]);
        invoice_recalc($invoiceId);
        return null;
    });
}

/** The doctor's fee on a channelling invoice: the doctor fee line (or the one channelling line) gets this price; added when there is none */
function set_invoice_doctor_fee(int $invoiceId, float $fee, string $doctorName): ?string
{
    foreach (invoice_items($invoiceId) as $it) {
        if (preg_match('/^(Doctor fee|Channelling|Online channelling):/', (string)$it['description'])) {
            return set_invoice_prices($invoiceId, [(int)$it['id'] => (string)$fee]);
        }
    }
    db()->prepare('INSERT INTO invoice_items (invoice_id, lab_test_id, description, qty, price) VALUES (?,?,?,?,?)')
        ->execute([$invoiceId, null, 'Doctor fee: ' . $doctorName, 1, round($fee, 2)]);
    invoice_recalc($invoiceId);
    return null;
}
