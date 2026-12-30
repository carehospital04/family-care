<?php
require __DIR__ . '/_layout.php';

if (admin_count() === 0) redirect('setup.php');
if ($fcMe = current_admin()) redirect(ROLE_PAGES[$fcMe['role']][0] ?? 'index.php');

$error = '';

if (is_post()) {
    verify_csrf();
    $username = strtolower(trim(input_str($_POST, 'username')));
    $st = db()->prepare('SELECT * FROM admins WHERE username = ? AND removed_at IS NULL');
    $st->execute([$username]);
    $admin = $st->fetch();
    $st->closeCursor(); // on SQLite an open read makes the write below fail when someone else signs in at the same moment
    $error = check_login('admin', $username, input_str($_POST, 'password'), $admin ? (string)$admin['password_hash'] : null) ?? '';
    if ($error === '') {
        admin_sign_in((int)$admin['id'], (string)$admin['password_hash']);
        db()->prepare('UPDATE admins SET last_login_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $admin['id']]);
        redirect(ROLE_PAGES[$admin['role']][0] ?? 'index.php');
    }
}

admin_header('Staff sign in');
?>
<div class="login">
  <img src="../assets/img/logo.png" alt="" width="70" height="89">
  <h1>Staff sign in</h1>
  <p class="muted"><?= e(setting('hospital_name')) ?>, <?= e(setting('hospital_town')) ?></p>
  <?php if ($error): ?><div class="alert alert--error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Username <input name="username" required autocomplete="username" autofocus></label>
    <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
    <button class="btn btn--navy" type="submit">Sign in</button>
  </form>
  <p><a href="../index.php">Back to website</a></p>
</div>
<?php admin_footer(); ?>
