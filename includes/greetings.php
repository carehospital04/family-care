<?php
/**
 * Automatic greeting messages by SMS (Admin → Greeting messages): a welcome to a newly registered patient, a birthday
 * wish, and greetings on set dates (New Year, Avurudu, …). cron.php sends the day's greetings each morning.
 *
 * Nothing is sent until SMS is set up, greetings are switched on AND the greeting itself is on. greeting_sends has one
 * row per greeting, patient and occasion with a UNIQUE key, written before the SMS goes, so running this twice, or two
 * runs at once, never sends the same greeting twice. A patient can say no (patients.greet = 0).
 */

const GREETING_KINDS = ['welcome' => 'New patient', 'birthday' => 'Birthday', 'date' => 'On a date'];
const GREETING_MESSAGE_MAX = 480;
/** Greetings go only between these hours (Sri Lanka time) */
const GREETING_HOURS = [8, 20];
/** A welcome still goes to someone registered this many days ago (a missed morning), never to older patients */
const GREETING_WELCOME_DAYS = 3;

function greetings(): array
{
    return db()->query('SELECT * FROM greetings ORDER BY id')->fetchAll();
}

function greeting_text(array $g, array $patient): string
{
    return trim(strtr((string)$g['message'], ['{name}' => $patient['name'], '{hospital}' => sms_signature()]));
}

/** How many SMS the gateway charges for a text: 160 letters each in English (153 when split), 70 with Sinhala or emoji (67) */
function sms_parts(string $text): int
{
    $unicode = sms_is_unicode($text);
    $n = $unicode ? intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2) : strlen($text);
    [$one, $each] = $unicode ? [70, 67] : [160, 153];
    return $n <= $one ? 1 : (int)ceil($n / $each);
}

/** What makes today's sending of this greeting unique; null when it is not due on $date */
function greeting_occasion(array $g, string $date): ?string
{
    if ($g['kind'] === 'welcome') return 'once';
    if ($g['kind'] === 'birthday') return substr($date, 0, 4);
    $on = (string)$g['send_on']; // MM-DD: every year; YYYY-MM-DD: that day only
    return $on !== '' && ($on === $date || $on === substr($date, 5)) ? $date : null;
}

/** The FROM/WHERE for the patients who should get this greeting on $date and have no row for it yet; null when not due */
function greeting_query(array $g, string $date): ?array
{
    $occasion = greeting_occasion($g, $date);
    if ($occasion === null) return null;
    $sql = 'FROM patients p WHERE p.greet = 1 AND NOT EXISTS (SELECT 1 FROM greeting_sends s WHERE s.greeting_id = ? AND s.patient_id = p.id AND s.occasion = ?)';
    $args = [$g['id'], $occasion];
    if ($g['kind'] === 'welcome') {
        $sql .= ' AND p.created_at >= ? AND p.created_at <= ?';
        array_push($args, date('Y-m-d', strtotime("$date -" . GREETING_WELCOME_DAYS . ' days')) . ' 00:00:00', "$date 23:59:59");
    } elseif ($g['kind'] === 'birthday') {
        $days = [substr($date, 5)];
        if ($days[0] === '02-28' && !checkdate(2, 29, (int)substr($date, 0, 4))) $days[] = '02-29'; // born on a leap day
        $sql .= ' AND SUBSTR(p.birthday, 6, 5) IN (' . implode(',', array_fill(0, count($days), '?')) . ')';
        array_push($args, ...$days);
    }
    return [$sql, $args, $occasion];
}

/** How many patients still get this greeting on $date */
function greeting_waiting(array $g, string $date): int
{
    if (!$q = greeting_query($g, $date)) return 0;
    $st = db()->prepare('SELECT COUNT(*) ' . $q[0]);
    $st->execute($q[1]);
    return (int)$st->fetchColumn();
}

/** Why nothing can be sent now, or null when greetings may go */
function greetings_blocked(int $now): ?string
{
    if (setting('sms_provider', 'off') === 'off') return 'SMS is switched off. Set it up in SMS messages first.';
    if (setting('greetings_on', '0') !== '1') return 'Greeting messages are switched off.';
    $h = (int)date('G', $now);
    if ($h < GREETING_HOURS[0] || $h >= GREETING_HOURS[1]) return 'Greetings go only between 8 am and 8 pm.';
    return null;
}

/**
 * Send today's greetings, for at most $seconds; the rest wait for the next run. Three failures in a row stop the run
 * (the gateway is down or out of credit), so the others are still waiting when it works again.
 * @return array{sent: int, failed: int, waiting: int, blocked: ?string}
 */
function greetings_run(int $seconds = 20, ?int $now = null): array
{
    $now ??= page_now();
    $out = ['sent' => 0, 'failed' => 0, 'waiting' => 0, 'blocked' => greetings_blocked($now)];
    if ($out['blocked'] !== null) return $out;
    $pdo = db();
    $date = date('Y-m-d', $now);
    $stop = microtime(true) + $seconds;
    $claim = $pdo->prepare('INSERT INTO greeting_sends (greeting_id, patient_id, occasion, status, created_at) VALUES (?,?,?,?,?)');
    $done = $pdo->prepare('UPDATE greeting_sends SET status = ? WHERE greeting_id = ? AND patient_id = ? AND occasion = ?');
    $due = array_filter(greetings(), fn($g) => (int)$g['active'] && greeting_occasion($g, $date) !== null);
    $bad = 0;
    foreach ($due as $g) {
        [$sql, $args, $occasion] = greeting_query($g, $date);
        $st = $pdo->prepare('SELECT p.id, p.name, p.phone ' . $sql . ' ORDER BY p.id LIMIT 500');
        $st->execute($args);
        foreach ($st->fetchAll() as $p) {
            if (microtime(true) >= $stop || $bad >= 3) break 2;
            try {
                $claim->execute([$g['id'], $p['id'], $occasion, 'sending', date('Y-m-d H:i:s')]);
            } catch (PDOException $e) {
                if (!db_is_duplicate($e)) throw $e;
                continue; // another run has this one
            }
            $ok = send_sms($p['phone'], greeting_text($g, $p), 'greet_' . $g['kind'])['ok'];
            $done->execute([$ok ? 'sent' : 'failed', $g['id'], $p['id'], $occasion]);
            $out[$ok ? 'sent' : 'failed']++;
            $bad = $ok ? 0 : $bad + 1;
        }
    }
    foreach ($due as $g) $out['waiting'] += greeting_waiting($g, $date);
    return $out;
}

/** Let today's failed greetings go again (the main admin asks for it: a text that timed out may have arrived) */
function greetings_retry_failed(string $date): int
{
    $st = db()->prepare("DELETE FROM greeting_sends WHERE status = 'failed' AND created_at >= ? AND created_at <= ?");
    $st->execute(["$date 00:00:00", "$date 23:59:59"]);
    return $st->rowCount();
}
