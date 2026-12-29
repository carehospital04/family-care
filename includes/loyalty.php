<?php
/**
 * Loyalty customers. Reception chooses them: a tick when booking or registering, or on the patient's profile. Each one has
 * a card number of their own, FCH 00001, FCH 00002 and so on, given the first time their card is opened; it stays the
 * same if the patient number is changed. Typing it on Reception brings the patient up.
 */

/** Reception made this patient a loyalty customer: they get the discount and a card */
function make_loyalty_customer(int $patientId): void
{
    db()->prepare('UPDATE patients SET loyalty = 1 WHERE id = ?')->execute([$patientId]);
}

/** The form showed this loyalty customer's discount and staff unticked it: this one bill goes without */
function loyalty_unticked(array $in): bool
{
    return !empty($in['loyalty_shown']) && empty($in['loyalty']);
}

/** FCH00001 → "FCH 00001" */
function loyalty_no_text(string $no): string
{
    return substr($no, 0, 3) . ' ' . substr($no, 3);
}

/** A card number as typed ("fch 1", "FCH-00001") → FCH00001; null when it is not one */
function clean_loyalty_no(string $raw): ?string
{
    $no = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');
    return preg_match('/^FCH0*([1-9]\d{0,8})$/', $no, $m) ? 'FCH' . str_pad($m[1], 5, '0', STR_PAD_LEFT) : null;
}

/** This loyalty customer's card number, given now if they have none; null for someone who is not a loyalty customer */
function loyalty_no(array $patient): ?string
{
    if (!(int)$patient['loyalty']) return null;
    if (!empty($patient['loyalty_no'])) return $patient['loyalty_no'];
    $pdo = db();
    $set = $pdo->prepare('UPDATE patients SET loyalty_no = ? WHERE id = ? AND loyalty_no IS NULL');
    // The last number given is kept in the settings too, so the number on a printed card never goes to someone else,
    // even after the newest patient is deleted
    $last = $pdo->prepare("SELECT svalue FROM settings WHERE skey = 'loyalty_last_no'");
    for ($i = 0; $i < 50; $i++) {
        $last->execute();
        $top = (string)$pdo->query('SELECT loyalty_no FROM patients WHERE loyalty_no IS NOT NULL ORDER BY LENGTH(loyalty_no) DESC, loyalty_no DESC LIMIT 1')->fetchColumn();
        $n = max((int)$last->fetchColumn(), (int)substr($top, 3)) + 1;
        try {
            $set->execute(['FCH' . str_pad((string)$n, 5, '0', STR_PAD_LEFT), $patient['id']]);
        } catch (PDOException $e) {
            if (!db_is_duplicate($e)) throw $e;
            continue; // another desk took this number a moment ago: take the next
        }
        if ($set->rowCount()) save_setting('loyalty_last_no', (string)$n);
        break;
    }
    return get_patient((int)$patient['id'])['loyalty_no'] ?? null; // read back: another desk may have given it first
}

/** The loyalty customer with this card number */
function patient_by_loyalty_no(string $raw): ?array
{
    if (!$no = clean_loyalty_no($raw)) return null;
    $st = db()->prepare('SELECT * FROM patients WHERE loyalty_no = ?');
    $st->execute([$no]);
    return $st->fetch() ?: null;
}

/** @return array{visits: int, saved: float} visits so far (not cancelled or missed) and all loyalty discounts given */
function loyalty_stats(int $patientId): array
{
    $st = db()->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id = ? AND appt_date <= ? AND status NOT IN ('cancelled', 'no_show')");
    $st->execute([$patientId, date('Y-m-d')]);
    $visits = (int)$st->fetchColumn();
    $st = db()->prepare("SELECT COALESCE(SUM(discount), 0) FROM invoices WHERE patient_id = ? AND status <> 'void'");
    $st->execute([$patientId]);
    return ['visits' => $visits, 'saved' => round((float)$st->fetchColumn(), 2)];
}

/* ---------- birthdays (used by the birthday greeting) ---------- */

/** The date of birth inside a Sri Lankan NIC (old 9 digits + V/X, or 12 digits), YYYY-MM-DD; null when it holds none */
function nic_birthday(?string $nic): ?string
{
    $nic = strtoupper(trim((string)$nic));
    if (preg_match('/^(\d{2})(\d{3})\d{4}[VX]$/', $nic, $m)) $year = 1900 + (int)$m[1];
    elseif (preg_match('/^((?:19|20)\d{2})(\d{3})\d{5}$/', $nic, $m)) $year = (int)$m[1];
    else return null;
    $day = (int)$m[2] % 500; // women's numbers have 500 added
    if ($day < 1 || $day > 366) return null;
    $md = date('m-d', mktime(12, 0, 0, 1, $day, 2000)); // every NIC counts February as 29 days
    return clean_birthday("$year-$md");
}

/** A date of birth that can be real (1900 to today), or null */
function clean_birthday(string $ymd): ?string
{
    return valid_ymd($ymd) && $ymd >= '1900-01-01' && $ymd <= date('Y-m-d') ? $ymd : null;
}
