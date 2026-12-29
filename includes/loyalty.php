<?php
/**
 * Loyalty customers. A registered patient is a loyalty customer unless staff untick it on their profile. Each one has
 * a card number of their own (FC + 8 digits), given the first time their card is opened; it stays the same if the
 * patient number is changed. Typing or scanning it on Reception brings the patient up.
 */

/** FC12345678 → "FC 1234 5678" */
function loyalty_no_text(string $no): string
{
    return trim(substr($no, 0, 2) . ' ' . implode(' ', str_split(substr($no, 2), 4)));
}

/** A card number as typed or scanned ("fc 1234-5678") → FC12345678; null when it is not one */
function clean_loyalty_no(string $raw): ?string
{
    $no = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');
    return preg_match('/^FC\d{8}$/', $no) ? $no : null;
}

/** This loyalty customer's card number, given now if they have none; null for someone who is not a loyalty customer */
function loyalty_no(array $patient): ?string
{
    if (!(int)$patient['loyalty']) return null;
    if (!empty($patient['loyalty_no'])) return $patient['loyalty_no'];
    $set = db()->prepare('UPDATE patients SET loyalty_no = ? WHERE id = ? AND loyalty_no IS NULL');
    for ($i = 0; $i < 20; $i++) {
        try {
            $set->execute(['FC' . random_int(10000000, 99999999), $patient['id']]);
            break;
        } catch (PDOException $e) {
            if (!db_is_duplicate($e)) throw $e; // someone else has that number: draw another
        }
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

/** Bar and space widths of Code 128, by symbol value (103-105: start A, B, C; 106: stop) */
const CODE128 = ['212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212',
    '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131', '311222', '321122',
    '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331', '231131', '213113', '213311', '213131',
    '311123', '311321', '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122',
    '141221', '112214', '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111', '111242', '121142',
    '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
    '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112'];

/** A Code 128 (set B) barcode as an inline SVG, 10 modules of white on each side; any USB or phone scanner reads it */
function code128_svg(string $text, string $label): string
{
    $codes = [104];
    foreach (str_split($text) as $c) $codes[] = ord($c) - 32;
    $sum = 104;
    foreach ($codes as $i => $c) $sum += $i * $c;
    array_push($codes, $sum % 103, 106);
    $x = 10;
    $path = '';
    foreach ($codes as $c) {
        foreach (str_split(CODE128[$c]) as $i => $w) {
            if ($i % 2 === 0) $path .= "M{$x} 0h{$w}v40h-{$w}z";
            $x += (int)$w;
        }
    }
    $x += 10;
    return '<svg class="barcode" viewBox="0 0 ' . $x . ' 40" preserveAspectRatio="none" shape-rendering="crispEdges" role="img" aria-label="' . e($label) . '">'
        . '<rect width="' . $x . '" height="40" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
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
