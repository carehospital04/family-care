<?php
/** Greeting messages (includes/greetings.php): switch them on, change the words and the days, see what went out */
require __DIR__ . '/_layout.php';
require_main();
$pdo = db();
$now = page_now();
$today = date('Y-m-d', $now);

if (is_post()) {
    verify_csrf();
    $action = input_str($_POST, 'action');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'switch') {
        save_setting('greetings_on', empty($_POST['on']) ? '0' : '1');
        flash('success', empty($_POST['on']) ? 'Greeting messages are off. Nothing goes out.' : 'Greeting messages are on.');
    } elseif ($action === 'save') {
        $st = $pdo->prepare('SELECT * FROM greetings WHERE id = ?');
        $st->execute([$id]);
        $old = $st->fetch();
        $kind = $old['kind'] ?? 'date';
        $name = trim(mb_substr(input_str($_POST, 'name'), 0, 80));
        $message = trim(str_replace("\r\n", "\n", input_str($_POST, 'message')));
        $date = input_str($_POST, 'send_on');
        $yearly = !empty($_POST['yearly']);
        if ($id && !$old) flash('error', 'That greeting was not found.');
        elseif ($name === '' || $message === '') flash('error', 'Not saved: give the greeting a name and a message.');
        elseif (mb_strlen($message) > GREETING_MESSAGE_MAX) flash('error', 'Not saved: the message can have up to ' . GREETING_MESSAGE_MAX . ' letters.');
        elseif ($kind === 'date' && !valid_ymd($date)) flash('error', 'Not saved: pick the day the greeting goes out.');
        else {
            $on = $kind === 'date' ? ($yearly ? substr($date, 5) : $date) : null;
            $active = empty($_POST['active']) ? 0 : 1;
            if ($old) $pdo->prepare('UPDATE greetings SET name = ?, message = ?, send_on = ?, active = ? WHERE id = ?')->execute([$name, $message, $on, $active, $id]);
            else $pdo->prepare('INSERT INTO greetings (kind, name, message, send_on, active) VALUES (?,?,?,?,?)')->execute(['date', $name, $message, $on, $active]);
            flash('success', 'Saved "' . $name . '".');
        }
    } elseif ($action === 'remove') {
        $pdo->prepare("DELETE FROM greetings WHERE id = ? AND kind = 'date'")->execute([$id]);
        flash('success', 'Greeting removed.');
    } elseif ($action === 'test') {
        $st = $pdo->prepare('SELECT * FROM greetings WHERE id = ?');
        $st->execute([$id]);
        $g = $st->fetch();
        $to = setting('official_number');
        if (!$g) flash('error', 'That greeting was not found.');
        elseif ($to === '') flash('error', 'Save the hospital\'s official number in SMS messages first.');
        else {
            $res = send_sms($to, greeting_text($g, ['name' => 'Test Patient']), 'test');
            flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Test sent to ' . $to . '.' : 'The test was not sent: ' . $res['response']);
        }
    } elseif ($action === 'run' || $action === 'retry') {
        if ($action === 'retry' && greetings_blocked($now) === null) greetings_retry_failed($today);
        $r = greetings_run(20);
        if ($r['blocked'] !== null) flash('error', $r['blocked']);
        else flash($r['failed'] ? 'error' : 'success', $r['sent'] . ' sent' . ($r['failed'] ? ', ' . $r['failed'] . ' failed (see SMS messages for the reason)' : '') . '.' . ($r['waiting'] ? ' ' . $r['waiting'] . ' still waiting: press Send again.' : ''));
    }
    redirect('greetings.php');
}

$on = setting('greetings_on', '0') === '1';
$list = greetings();
$waiting = [];
foreach ($list as $g) $waiting[$g['id']] = greeting_waiting($g, $today);
$ready = array_sum(array_map(fn($g) => (int)$g['active'] ? $waiting[$g['id']] : 0, $list));
$st = $pdo->prepare('SELECT status, COUNT(*) n FROM greeting_sends WHERE created_at >= ? AND created_at <= ? GROUP BY status');
$st->execute(["$today 00:00:00", "$today 23:59:59"]);
$did = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$counts = $pdo->query('SELECT COUNT(*) AS everyone, COUNT(birthday) AS birthdays, COALESCE(SUM(1 - greet), 0) AS stopped FROM patients')->fetch();
$blocked = greetings_blocked($now);

$form = function (?array $g) use ($waiting, $today): void {
    $kind = $g['kind'] ?? 'date';
    $sendOn = (string)($g['send_on'] ?? '');
    $yearly = !$g || strlen($sendOn) === 5;
    $value = strlen($sendOn) === 5 ? substr($today, 0, 4) . '-' . $sendOn : $sendOn;
    $f = 'g' . ($g['id'] ?? 'new'); ?>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($g['id'] ?? 0) ?>">
    <label class="span-2">Name <input name="name" required maxlength="80" value="<?= e($g['name'] ?? '') ?>"></label>
    <?php if ($kind === 'date'): ?>
    <label>Day it goes out <input type="date" name="send_on" required value="<?= e($value) ?>"></label>
    <label class="check"><input type="checkbox" name="yearly" value="1"<?= $yearly ? ' checked' : '' ?>> Every year on this day</label>
    <?php endif; ?>
    <label class="span-4">Message <textarea name="message" rows="3" required maxlength="<?= GREETING_MESSAGE_MAX ?>" aria-describedby="<?= $f ?>-help"><?= e($g['message'] ?? 'Dear {name}, … - {hospital}') ?></textarea></label>
    <p class="muted span-4" id="<?= $f ?>-help"><code>{name}</code> becomes the patient's name and <code>{hospital}</code> the hospital's.
      <?php if ($g): $parts = sms_parts(greeting_text($g, ['name' => 'Nimal Bandara Perera'])); ?>For most patients this is <strong><?= $parts ?> SMS</strong> each.<?= sms_is_unicode($g['message']) ? ' Sinhala fits only 70 letters in one SMS, so it costs more than English.' : '' ?><?php endif; ?></p>
    <label class="check span-4"><input type="checkbox" name="active" value="1"<?= !empty($g['active']) ? ' checked' : '' ?>> Send this greeting</label>
    <div class="span-4"><button class="btn btn--navy" type="submit"><?= $g ? 'Save' : 'Add greeting' ?></button></div>
  </form>
<?php };

admin_header('Greeting messages', 'greetings');
?>
<section class="panel">
  <div class="panel__head">
    <h2>Automatic greetings</h2>
    <span class="badge badge--<?= $on ? 'completed' : 'cancelled' ?>"><?= $on ? 'On' : 'Off' ?></span>
  </div>
  <p>Each morning, between 9 and 12, the website texts the greetings that are due that day. Each patient gets each greeting once.</p>
  <?php if (setting('sms_provider', 'off') === 'off'): ?><div class="alert alert--error"><p>SMS is switched off, so no greeting can go out. Set it up in <a href="sms.php">SMS messages</a> first.</p></div><?php endif; ?>
  <form method="post" class="row-gap"><?= csrf_field() ?><input type="hidden" name="action" value="switch"><?php if (!$on): ?><input type="hidden" name="on" value="1"><?php endif; ?>
    <button class="btn <?= $on ? 'btn--ghost' : 'btn--red' ?>" type="submit"><?= $on ? 'Switch greetings off' : 'Switch greetings on' ?></button></form>
</section>

<div class="stat-row">
  <div class="stat-card"><strong><?= (int)($did['sent'] ?? 0) ?></strong><span>Sent today</span></div>
  <div class="stat-card"><strong><?= $ready ?></strong><span>Waiting today</span></div>
  <div class="stat-card"><strong><?= (int)$counts['birthdays'] ?> / <?= (int)$counts['everyone'] ?></strong><span>Patients with a date of birth</span></div>
  <div class="stat-card"><strong><?= (int)$counts['stopped'] ?></strong><span>Patients who said no</span></div>
</div>
<?php if ($blocked === null && ($ready || !empty($did['failed']))): ?>
<section class="panel row-gap">
  <?php if ($ready): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="run"><button class="btn btn--navy" type="submit">Send the waiting greetings now</button></form><?php endif; ?>
  <?php if (!empty($did['failed'])): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><button class="btn btn--ghost" type="submit">Try today's <?= (int)$did['failed'] ?> failed again</button></form><?php endif; ?>
</section>
<?php endif; ?>

<?php foreach ($list as $g): ?>
<section class="panel" id="g-<?= (int)$g['id'] ?>">
  <div class="panel__head">
    <h2><?= e($g['name']) ?> <small class="muted"><?= e(GREETING_KINDS[$g['kind']] ?? '') ?></small></h2>
    <span class="badge badge--<?= (int)$g['active'] ? 'completed' : 'cancelled' ?>"><?= (int)$g['active'] ? 'On' : 'Off' ?></span>
  </div>
  <p class="muted"><?= e(match ($g['kind']) {
      'welcome' => 'Goes the morning after a patient is registered for the first time.',
      'birthday' => 'Goes on the patient\'s birthday, if their date of birth is on their profile.',
      default => 'Goes to every patient who has not said no: ' . ((int)$counts['everyone'] - (int)$counts['stopped']) . ' now.',
  }) ?></p>
  <?php $form($g); ?>
  <div class="row-gap" style="margin-top:12px">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="btn btn--ghost btn--small" type="submit" aria-label="Send a test: <?= e($g['name']) ?>"<?= setting('sms_provider', 'off') === 'off' ? ' disabled' : '' ?>>Send a test to the official number</button></form>
    <?php if ($g['kind'] === 'date'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="btn btn--ghost btn--small" type="submit" aria-label="Remove <?= e($g['name']) ?>">Remove</button></form><?php endif; ?>
  </div>
</section>
<?php endforeach; ?>

<section class="panel" id="g-new">
  <h2>Add a greeting for another day</h2>
  <?php $form(null); ?>
</section>
<?php admin_footer(); ?>
