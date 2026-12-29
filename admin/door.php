<?php
/** The private staff address: hide admin/ from everyone who has not opened it once (includes/door.php) */
require __DIR__ . '/_layout.php';
require_main();

if (is_post()) {
    verify_csrf();
    $action = input_str($_POST, 'action');
    if ($action === 'on') {
        if (empty($_POST['saved'])) flash('error', 'Save the private address first, then tick the box to say you have it.');
        else {
            save_setting('admin_door', '1');
            staff_door_remember(setting('admin_door_key'));
            flash('success', 'The admin panel is now hidden. People who type /admin see "Not found".');
        }
    } elseif ($action === 'off') {
        save_setting('admin_door', '0');
        flash('success', 'The admin panel opens at /admin/ again.');
    } elseif ($action === 'new') {
        $key = staff_door_new_key();
        save_setting('admin_door_key', $key);
        staff_door_remember($key);
        flash('success', 'New private address made. The old one no longer works: save the new one and give it to the staff.');
    }
    redirect('door.php');
}

$on = staff_door_on();
admin_header('Staff address', 'door');
?>
<section class="panel">
  <div class="panel__head">
    <h2>Hide the admin panel</h2>
    <span class="badge badge--<?= $on ? 'completed' : 'cancelled' ?>"><?= $on ? 'Hidden' : 'Not hidden' ?></span>
  </div>
  <p><?= $on ? 'Anyone who types <code>/admin</code> sees "Not found". The "Staff sign in" link is off the website.' : 'Now anyone who types <code>/admin</code> sees the sign-in page. Turn this on and they see "Not found" instead.' ?>
    Staff open the private address below once on each phone or computer. After that, <code>/admin/</code> works there as usual. The username and password are always needed.</p>
  <label>Private address <input value="<?= e(staff_door_url()) ?>" readonly onfocus="this.select()"></label>
  <p class="muted">Save it as a bookmark, and give it only to staff. Phones and computers where staff have signed in since this was added are already let in.</p>
  <?php if (!$on): ?>
  <form method="post" class="stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="on">
    <label class="check"><input type="checkbox" name="saved" value="1" required> I have saved the private address</label>
    <div><button class="btn btn--red" type="submit">Hide the admin panel</button></div>
  </form>
  <?php else: ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="off"><button class="btn btn--ghost" type="submit">Stop hiding it</button></form>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Someone who left knows the address?</h2>
  <p>Make a new one. The old address stops working, and every phone and computer that is signed out needs the new one.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="new"><button class="btn btn--navy" type="submit">Make a new private address</button></form>
</section>
<?php admin_footer(); ?>
