<?php
require __DIR__ . '/_layout.php';
if (current_doctor()) redirect('index.php');

$error = '';
if (is_post()) {
    verify_csrf();
    $username = strtolower(trim(input_str($_POST, 'username')));
    $st = db()->prepare('SELECT * FROM doctors WHERE username = ? AND login_enabled = 1');
    $st->execute([$username]);
    $doc = $st->fetch();
    $st->closeCursor(); // on SQLite an open read makes the write below fail when someone else signs in at the same moment
    $error = check_login('doc', $username, input_str($_POST, 'password'), $doc ? (string)$doc['password_hash'] : null) ?? '';
    if ($error === '') {
        doctor_sign_in((int)$doc['id'], (string)$doc['password_hash']);
        db()->prepare('UPDATE doctors SET last_login_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $doc['id']]);
        redirect('index.php');
    }
}

portal_header('Doctor sign in');
?>
<div class="login">
  <img src="../assets/img/logo.png" alt="" width="70" height="89">
  <h1>Doctor sign in</h1>
  <p class="muted">See the patients who have channelled you at <?= e(setting('hospital_name')) ?>, <?= e(setting('hospital_town')) ?>.</p>
  <?php if ($error): ?><div class="alert alert--error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Username <input name="username" required autocomplete="username" autofocus></label>
    <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
    <button class="btn btn--navy" type="submit">Sign in</button>
  </form>
  <p class="muted">No login yet? <a href="register.php">Request a doctor login</a>, or ask the hospital admin to set one up for you.</p>
</div>
<?php portal_footer(); ?>
