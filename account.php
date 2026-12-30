<?php
/**
 * Patient account. Sign in with name and mobile: a 6-digit code goes by normal SMS (or WhatsApp if chosen in settings),
 * valid 5 minutes, 5 tries. Codes are stored hashed. Signed in, the patient sees their appointments (date, doctor,
 * token, price), bills (paid and due) and lab reports, which download only once their lab bill is fully paid.
 * Optional (Hospital settings): Firebase phone sign-in, where Google sends the SMS code and we check its ID token
 * (includes/firebase.php, assets/js/account-firebase.js); the code above stays the fallback and the no-JavaScript path.
 */
require __DIR__ . '/includes/functions.php';

const OTP_TTL = 300;
const OTP_TRIES = 5;
const OTP_RESEND = 60;     // seconds between two codes
const OTP_PER_DEVICE = 10; // codes per 15 minutes from one address (a phone company's or the hospital Wi-Fi's address is shared by many)
const OTP_PER_NUMBER = 3;  // codes per 15 minutes to one mobile

function current_patient(): ?array
{
    if (empty($_SESSION['patient_id']) || time() - ($_SESSION['patient_seen'] ?? 0) > 7200) return null;
    $_SESSION['patient_seen'] = time();
    return get_patient((int)$_SESSION['patient_id']);
}

/** A code (ours or Firebase's) proved the patient holds this mobile: find or register them and sign in */
function patient_sign_in(string $name, string $phone): never
{
    $p = find_or_create_patient(['name' => $name, 'phone' => $phone]);
    session_regenerate_id(true);
    unset($_SESSION['otp_phone'], $_SESSION['otp_name'], $_SESSION['otp_via']);
    $_SESSION['patient_id'] = (int)$p['id'];
    $_SESSION['patient_seen'] = time();
    db()->prepare('UPDATE patients SET last_login_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $p['id']]);
    redirect(base_url('account.php'));
}

function latest_otp(string $phone): ?array
{
    $st = db()->prepare('SELECT * FROM otp_codes WHERE phone = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$phone]);
    return $st->fetch() ?: null;
}

/** Seconds until another code may be asked for */
function otp_resend_wait(?array $otp): int
{
    return $otp ? max(0, (int)$otp['created_at'] + OTP_RESEND - time()) : 0;
}

/** Make a code, store it hashed and send it; false when it could not be sent. Every code counts towards the limits */
function send_new_code(string $name, string $phone): bool
{
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    db()->prepare('DELETE FROM otp_codes WHERE phone = ? OR expires_at < ?')->execute([$phone, time()]);
    db()->prepare('INSERT INTO otp_codes (phone, name, code_hash, expires_at, attempts, created_at) VALUES (?,?,?,?,0,?)')
        ->execute([$phone, $name, password_hash($code, PASSWORD_DEFAULT), time() + OTP_TTL, time()]);
    login_failed('os:' . client_ip(), false);
    login_failed('op:' . $phone, false);
    $sent = send_login_code($phone, $code);
    if (!$sent['ok']) {
        db()->prepare('DELETE FROM otp_codes WHERE phone = ?')->execute([$phone]);
        return false;
    }
    $_SESSION['otp_phone'] = $phone;
    $_SESSION['otp_name'] = $name;
    $_SESSION['otp_via'] = $sent['via'];
    return true;
}

$error = '';
$me = current_patient();
$stage = $me ? 'profile' : (!empty($_SESSION['otp_phone']) ? 'code' : 'start');
$nameIn = input_str($_POST, 'name');
$phoneIn = input_str($_POST, 'phone');

if (is_post()) {
    verify_csrf();
    $action = input_str($_POST, 'action');

    if ($action === 'logout') {
        unset($_SESSION['patient_id'], $_SESSION['patient_seen'], $_SESSION['otp_phone'], $_SESSION['otp_name']);
        session_regenerate_id(true);
        redirect(base_url('account.php'));
    }

    if ($action === 'restart') {
        unset($_SESSION['otp_phone'], $_SESSION['otp_name']);
        redirect(base_url('account.php'));
    }

    if ($action === 'send' && !$me) {
        $phone = normalize_phone($phoneIn);
        if (mb_strlen(trim($nameIn)) < 2) $error = t('book.err_name');
        elseif (!valid_phone($phone)) $error = t('book.err_phone');
        elseif (login_blocked('os:' . client_ip(), OTP_PER_DEVICE) || login_blocked('op:' . $phone, OTP_PER_NUMBER)) $error = t_phone('account.too_many', setting('phone'));
        else {
            if (send_new_code(trim(mb_substr($nameIn, 0, 120)), $phone)) redirect(base_url('account.php'));
            $error = t_phone('account.send_failed', setting('phone'));
        }
    }

    // "Send a new code": same limits as the first one, and a minute between two codes. The code already sent stays good until a new one goes out
    if ($action === 'resend' && !$me && !empty($_SESSION['otp_phone'])) {
        $phone = (string)$_SESSION['otp_phone'];
        $wait = otp_resend_wait(latest_otp($phone));
        if ($wait > 0) $error = t('account.resend_wait', ['n' => $wait]);
        elseif (login_blocked('os:' . client_ip(), OTP_PER_DEVICE) || login_blocked('op:' . $phone, OTP_PER_NUMBER)) $error = t_phone('account.too_many', setting('phone'));
        elseif (send_new_code((string)($_SESSION['otp_name'] ?? ''), $phone)) {
            flash('success', t('account.resent'));
            redirect(base_url('account.php'));
        } else {
            unset($_SESSION['otp_phone']);
            $stage = 'start';
            $error = t_phone('account.send_failed', setting('phone'));
        }
    }

    if ($action === 'verify' && !$me && !empty($_SESSION['otp_phone'])) {
        $phone = (string)$_SESSION['otp_phone'];
        $otp = latest_otp($phone);
        $code = preg_replace('/\D+/', '', input_str($_POST, 'code'));
        // the try is counted before the code is looked at, in one statement, so many requests at once cannot get extra tries
        $try = db()->prepare('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ? AND attempts < ? AND expires_at >= ?');
        if ($otp) $try->execute([$otp['id'], OTP_TRIES, time()]);
        if (!$otp || $try->rowCount() !== 1) {
            if ($otp) db()->prepare('DELETE FROM otp_codes WHERE id = ?')->execute([$otp['id']]);
            unset($_SESSION['otp_phone']);
            $error = t('account.code_expired');
            $stage = 'start';
        } elseif (password_verify($code, $otp['code_hash'])) {
            db()->prepare('DELETE FROM otp_codes WHERE phone = ?')->execute([$phone]);
            patient_sign_in((string)$otp['name'], $phone);
        } else {
            login_failed('ov:' . client_ip());
            $left = OTP_TRIES - (int)(latest_otp($phone)['attempts'] ?? OTP_TRIES);
            $error = $left > 0 ? t('account.code_wrong', ['n' => $left]) : t('account.code_expired');
            if ($left <= 0) { unset($_SESSION['otp_phone']); $stage = 'start'; }
        }
    }

    // Firebase phone sign-in (account-firebase.js): Google sent and checked the SMS code; we check its ID token
    if ($action === 'firebase' && !$me) {
        $phone = normalize_phone($phoneIn);
        $fbKey = 'of:' . client_ip();
        if (!firebase_ready()) $error = t('account.fb_off');
        elseif (mb_strlen(trim($nameIn)) < 2) $error = t('book.err_name');
        elseif (!valid_phone($phone)) $error = t('book.err_phone');
        elseif (login_blocked($fbKey, 5)) $error = t_phone('account.too_many', setting('phone'));
        else {
            $claims = firebase_verify_id_token(input_str($_POST, 'id_token'), setting('firebase_project_id'));
            // the token must be for the number typed, and from a sign-in in the last 10 minutes
            if ($claims && normalize_phone((string)$claims['phone_number']) === $phone && (int)$claims['auth_time'] >= time() - 600) {
                patient_sign_in(trim(mb_substr($nameIn, 0, 120)), $phone);
            }
            login_failed($fbKey);
            $error = t('account.fb_failed');
        }
    }

    if ($action === 'greetings' && $me) {
        $in = input_str($_POST, 'birthday');
        $birthday = $in === '' ? null : clean_birthday($in);
        if ($in !== '' && !$birthday) $error = t('account.birthday_bad');
        else {
            db()->prepare('UPDATE patients SET birthday = ?, greet = ? WHERE id = ?')->execute([$birthday, empty($_POST['greet']) ? 0 : 1, (int)$me['id']]);
            flash('success', t('account.greet_saved'));
            redirect(base_url('account.php') . '#greetings');
        }
    }

    if ($action === 'report' && $me) {
        $st = db()->prepare('SELECT * FROM lab_reports WHERE id = ? AND patient_id = ?');
        $st->execute([(int)input_str($_POST, 'report'), (int)$me['id']]);
        $r = $st->fetch();
        $path = $r ? 'private/' . basename($r['file']) : ''; // a storage key: uploads/private or the R2 bucket
        if ($r && lab_report_unlocked($r) && storage_exists($path)) {
            if (storage_send_download($path, ['Content-Type: application/pdf', 'Content-Disposition: attachment; filename="report-' . $r['ref'] . '.pdf"',
                'Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff'])) exit;
        }
        $error = $r ? t_phone('reports.unpaid', setting('phone')) : t('reports.not_found');
    }
}

$pageTitle = t('account.title');
$pageDesc = t('account.lead');
$active = 'account';
require __DIR__ . '/includes/header.php';
?>
<section class="section section--mist my-booking account">
  <div class="wrap confirm__wrap">
    <?= breadcrumbs([[t('nav.home'), 'index.php'], [t('nav.patient')]]) ?>
    <?= render_flash() ?>
    <?php if ($error !== ''): ?><div class="alert alert--error" role="alert" tabindex="-1" data-focus><?= icon('alert') ?> <span><?= e($error) ?></span></div><?php endif; ?>

<?php if ($stage === 'start'): $fb = firebase_ready(); ?>
    <h1><?= e(t('account.title')) ?></h1>
    <p class="lead"><?= e(t('account.lead')) ?></p>
    <form class="card my-booking__form" method="post" action="<?= e(base_url('account.php')) ?>"<?php if ($fb): ?> id="fb-login" data-firebase="<?= e(json_encode(firebase_web_config())) ?>" data-sdk="<?= e(FIREBASE_SDK_VERSION) ?>" data-how="<?= e(t('account.how')) ?>"<?php endif; ?>>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="send">
      <div class="field-row">
        <div class="field">
          <label for="name"><?= e(t('book.name')) ?></label>
          <input id="name" name="name" value="<?= e($nameIn) ?>" required maxlength="120" autocomplete="name">
        </div>
        <div class="field">
          <label for="phone"><?= e(t('book.phone')) ?></label>
          <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" value="<?= e($phoneIn) ?>" placeholder="07X XXX XXXX" required maxlength="20">
        </div>
      </div>
      <p class="muted" data-fb-how><?= e(t(login_code_by_whatsapp() ? 'account.how_wa' : 'account.how')) ?></p>
      <button class="btn btn--block-phone" type="submit" data-busy="<?= e(t('account.sending')) ?>"><?= icon('chat') ?><?= e(t('account.send')) ?></button>
    </form>
<?php if ($fb): // Firebase phone sign-in: account-firebase.js shows this after Google has sent the code; without JS the form above works as before ?>
    <form class="card my-booking__form" id="fb-code" hidden data-sent="<?= e(t('account.code_sent_sms', ['phone' => '{phone}'])) ?>" data-wrong="<?= e(t('account.fb_wrong')) ?>" data-failed="<?= e(t('account.fb_failed')) ?>" data-busy-text="<?= e(t('account.sending')) ?>">
      <p class="lead" data-fb-sent></p>
      <div class="alert alert--error" role="alert" hidden data-fb-error></div>
      <div class="field">
        <label for="fb-code-input"><?= e(t('account.code')) ?></label>
        <input id="fb-code-input" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required class="otp-input">
      </div>
      <button class="btn btn--block-phone" type="submit"><?= e(t('account.verify')) ?></button>
      <p class="my-booking__links"><button type="button" class="linkish" data-fb-restart><?= e(t('account.change_number')) ?></button></p>
    </form>
    <form method="post" action="<?= e(base_url('account.php')) ?>" id="fb-token" hidden>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="firebase">
      <input type="hidden" name="name"><input type="hidden" name="phone"><input type="hidden" name="id_token">
    </form>
    <div id="fb-recaptcha"></div>
    <script type="module" src="<?= e(base_url('assets/js/account-firebase.js') . '?v=' . (@filemtime(__DIR__ . '/assets/js/account-firebase.js') ?: 1)) ?>"></script>
<?php endif; ?>

<?php elseif ($stage === 'code'): $otp = latest_otp((string)$_SESSION['otp_phone']); $wait = otp_resend_wait($otp); $left = $otp ? max(0, (int)$otp['expires_at'] - time()) : 0; ?>
    <h1><?= e(t('account.code_title')) ?></h1>
    <p class="lead"><?= e(t(($_SESSION['otp_via'] ?? '') === 'sms' ? 'account.code_sent_sms' : 'account.code_sent', ['phone' => (string)$_SESSION['otp_phone']])) ?></p>
    <form class="card my-booking__form" method="post" action="<?= e(base_url('account.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="verify">
      <div class="field">
        <label for="code"><?= e(t('account.code')) ?></label>
        <input id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus class="otp-input" data-otp aria-describedby="code-time">
        <p class="muted" id="code-time" data-otp-time="<?= $left ?>" data-text="<?= e(t('account.time_left', ['time' => '{time}'])) ?>" data-over="<?= e(t('account.time_over')) ?>"><?= e(t('account.five_minutes')) ?></p>
      </div>
      <button class="btn btn--block-phone" type="submit"><?= e(t('account.verify')) ?></button>
    </form>
    <div class="my-booking__links otp-links">
      <form method="post" action="<?= e(base_url('account.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="resend">
        <button type="submit" class="linkish" data-otp-resend="<?= $wait ?>" data-text="<?= e(t('account.resend_in', ['n' => '{n}'])) ?>" data-busy="<?= e(t('account.sending')) ?>"><?= e(t('account.resend')) ?></button>
      </form>
      <form method="post" action="<?= e(base_url('account.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="restart">
        <button type="submit" class="linkish"><?= e(t('account.change_number')) ?></button>
      </form>
    </div>
    <script src="<?= e(base_url('assets/js/otp.js') . '?v=' . (@filemtime(__DIR__ . '/assets/js/otp.js') ?: 1)) ?>" defer></script>

<?php else:
    $due = patient_due((int)$me['id']);
    $appts = patient_appointments((int)$me['id']);
    $invoices = patient_invoices((int)$me['id']);
    $reports = patient_reports((int)$me['id']);
    $apptInvoice = [];
    foreach ($invoices as $inv) if ($inv['appointment_id']) $apptInvoice[(int)$inv['appointment_id']] ??= $inv;
?>
    <div class="account__head">
      <div>
        <h1><?= e(t('account.hello', ['name' => $me['name']])) ?></h1>
        <p class="muted"><?= e(t('account.number', ['no' => $me['patient_no']])) ?> · <?= e($me['phone']) ?><?php if ((int)$me['loyalty']): ?> · <span class="pill pill--blue"><?= e(t('account.loyalty')) ?></span><?php endif; ?></p>
      </div>
      <form method="post" action="<?= e(base_url('account.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="logout">
        <button type="submit" class="btn btn--line"><?= e(t('account.logout')) ?></button>
      </form>
    </div>

    <div class="account__due card<?= $due > 0 ? ' account__due--owe' : '' ?>">
      <strong><?= e($due > 0 ? t('account.due', ['amount' => fmt_price($due)]) : t('account.no_due')) ?></strong>
      <?php if ($due > 0): ?><span class="muted"><?= e(t('account.pay_where')) ?></span><?php endif; ?>
    </div>

    <?php if ($cardNo = loyalty_no($me)): $ls = loyalty_stats((int)$me['id']); ?>
    <section class="loyalty-card" aria-labelledby="loyalty-title">
      <h2 id="loyalty-title"><?= e(t('account.card')) ?></h2>
      <div class="loyalty-card__face">
        <img src="<?= e(base_url('assets/img/loyalty/front-small.webp')) ?>" alt="" width="856" height="540" loading="lazy">
        <strong><?= e(loyalty_no_text($cardNo)) ?></strong>
      </div>
      <p><strong><?= e($me['name']) ?></strong> · <?= e(t('account.card_stats', ['visits' => $ls['visits'], 'saved' => fmt_price($ls['saved'])])) ?></p>
      <p><?= e(t('account.card_how', ['pct' => (int)setting('loyalty_pct', '10')])) ?></p>
    </section>
    <?php endif; ?>

    <h2><?= e(t('account.appointments')) ?></h2>
    <?php if (!$appts): ?>
      <p class="muted"><?= e(t('account.no_appointments')) ?> <a href="<?= e(base_url('doctors.php')) ?>"><?= e(t('nav.channel')) ?></a></p>
    <?php else: ?>
    <div class="table-scroll"><table class="data-table">
      <thead><tr><th><?= e(t('account.col_date')) ?></th><th><?= e(t('account.col_doctor')) ?></th><th><?= e(t('account.col_token')) ?></th><th><?= e(t('account.col_price')) ?></th><th><?= e(t('account.col_status')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($appts as $a): $inv = $apptInvoice[(int)$a['id']] ?? null; ?>
        <tr>
          <td data-label="<?= e(t('account.col_date')) ?>"><?= e(fmt_date($a['appt_date'])) ?><br><small class="muted"><?= e(estimated_when($a, $a['appt_date'], (int)$a['number'])) ?></small></td>
          <td data-label="<?= e(t('account.col_doctor')) ?>"><?= e($a['doctor_name']) ?><?php if ($a['specialty']): ?><br><small class="muted"><?= e(spec_name(['name' => $a['specialty'], 'name_si' => $a['specialty_si']])) ?></small><?php endif; ?></td>
          <td data-label="<?= e(t('account.col_token')) ?>"><strong>No. <?= (int)$a['number'] ?></strong><br><small class="muted"><?= e($a['ref']) ?></small></td>
          <td data-label="<?= e(t('account.col_price')) ?>"><?= $inv ? e(fmt_price((float)$inv['total'])) : '—' ?></td>
          <td data-label="<?= e(t('account.col_status')) ?>"><?= e(t('account.appt_' . ($a['status'] === 'cancelled' ? 'cancelled' : ($a['appt_date'] < date('Y-m-d') ? 'past' : 'booked')))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>

    <h2><?= e(t('account.bills')) ?></h2>
    <?php if (!$invoices): ?>
      <p class="muted"><?= e(t('account.no_bills')) ?></p>
    <?php else: ?>
    <div class="table-scroll"><table class="data-table">
      <thead><tr><th><?= e(t('account.col_bill')) ?></th><th><?= e(t('account.col_date')) ?></th><th><?= e(t('account.col_total')) ?></th><th><?= e(t('account.col_paid')) ?></th><th><?= e(t('account.col_due')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($invoices as $inv): if ($inv['status'] === 'void') continue; $owe = max(0, (float)$inv['total'] - (float)$inv['paid']); ?>
        <tr>
          <td data-label="<?= e(t('account.col_bill')) ?>"><strong><?= e($inv['invoice_no']) ?></strong><br><small class="muted"><?= e(t($inv['kind'] === 'lab' ? 'account.kind_lab' : 'account.kind_channel')) ?><?= $inv['doctor_name'] ? ' · ' . e($inv['doctor_name']) : '' ?></small></td>
          <td data-label="<?= e(t('account.col_date')) ?>"><?= e(fmt_date(substr((string)$inv['created_at'], 0, 10))) ?></td>
          <td data-label="<?= e(t('account.col_total')) ?>"><?= e(fmt_price((float)$inv['total'])) ?><?php if ((float)$inv['discount'] > 0): ?><br><small class="muted"><?= e(t('fees.discount', ['pct' => (int)$inv['discount_pct']])) ?></small><?php endif; ?></td>
          <td data-label="<?= e(t('account.col_paid')) ?>"><?= e(fmt_price((float)$inv['paid'])) ?></td>
          <td data-label="<?= e(t('account.col_due')) ?>"><?= $owe > 0 ? '<strong class="owe">' . e(fmt_price($owe)) . '</strong>' : e(t('account.paid')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>

    <h2><?= e(t('nav.reports')) ?></h2>
    <?php if (!$reports): ?>
      <p class="muted"><?= e(t('account.no_reports')) ?></p>
    <?php else: ?>
    <ul class="report-list">
      <?php foreach ($reports as $r): $open = lab_report_unlocked($r); ?>
      <li class="card report-list__item">
        <div>
          <strong><?= e($r['test_name']) ?></strong>
          <small class="muted"><?= e(fmt_date(date('Y-m-d', (int)$r['created_at']))) ?><?= $r['doctor_name'] ? ' · ' . e(t('account.ordered_by', ['doctor' => $r['doctor_name']])) : '' ?></small>
        </div>
        <?php if ($open): ?>
        <form method="post" action="<?= e(base_url('account.php')) ?>">
          <?= csrf_field() ?><input type="hidden" name="action" value="report"><input type="hidden" name="report" value="<?= (int)$r['id'] ?>">
          <button type="submit" class="btn"><?= icon('download') ?><?= e(t('account.download')) ?></button>
        </form>
        <?php else: ?>
        <span class="pill pill--amber"><?= e(t('account.report_locked')) ?></span>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <h2 id="greetings"><?= e(t('account.greetings')) ?></h2>
    <form class="card my-booking__form" method="post" action="<?= e(base_url('account.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="greetings">
      <div class="field">
        <label for="birthday"><?= e(t('account.birthday')) ?></label>
        <input id="birthday" name="birthday" type="date" autocomplete="bday" min="1900-01-01" max="<?= e(date('Y-m-d')) ?>" value="<?= e((string)$me['birthday']) ?>">
      </div>
      <label class="check"><input type="checkbox" name="greet" value="1"<?= (int)$me['greet'] ? ' checked' : '' ?>> <?= e(t('account.greet')) ?></label>
      <button class="btn" type="submit"><?= e(t('account.greet_save')) ?></button>
    </form>
<?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
