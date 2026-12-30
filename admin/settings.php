<?php
require __DIR__ . '/_layout.php';
require_main();

$fields = [
    'hospital_name'      => ['Hospital name', 'text'],
    'hospital_town'      => ['Town', 'text'],
    'tagline'            => ['Short welcome line on the home page', 'text'],
    'address'            => ['Address', 'text'],
    'phone'              => ['Channelling phone', 'text'],
    'emergency_phone'    => ['Emergency phone', 'text'],
    'email'              => ['Email', 'email'],
    'map_url'            => ['Google Maps link', 'url'],
    'map_embed_url'      => ['Google Maps embed link (from Share → Embed a map: copy only the https://www.google.com/maps/embed?… part)', 'url'],
    'facebook_url'       => ['Facebook page link (shown in the footer; leave empty to hide)', 'url'],
    'youtube_url'        => ['YouTube channel link', 'url'],
    'instagram_url'      => ['Instagram link', 'url'],
    'tiktok_url'         => ['TikTok link', 'url'],
    'opening_hours'      => ['Opening hours (one per line)', 'textarea'],
    'opening_hours_si'   => ['Opening hours in Sinhala (one per line; empty shows the English)', 'textarea'],
    'hospital_fee'       => ['Hospital charge per appointment (Rs.)', 'number'],
    'booking_days_ahead' => ['How many days ahead patients can book', 'number'],
    'close_before_min'   => ['Close online booking this many minutes before a session starts', 'number'],
    'online_channel_price' => ['Online channelling price (Rs.): covers the consultation and the medicine; 0 to use the doctor fee + hospital charge', 'number'],
    'loyalty_pct'        => ['Loyalty discount for loyalty customers (%)', 'number'],
    'founded_year'       => ['Year the dispensary opened (shown on the home page; empty to hide)', 'text'],
    'hospital_year'      => ['Year it became a hospital', 'text'],
    'experience_years_hospital' => ['Years of experience shown on the home page, as "40+ years of care" (empty: worked out from the year the dispensary opened)', 'text'],
    'otp_channel'        => ['Patient sign-in codes go by', 'select', ['sms' => 'Normal SMS (through the SMS gateway in SMS messages)', 'whatsapp' => 'WhatsApp (needs the WhatsApp details below; falls back to SMS)']],
    'wa_phone_id'        => ['WhatsApp Cloud API: phone number ID (only if sign-in codes go by WhatsApp)', 'text'],
    'wa_template'        => ['WhatsApp Cloud API: approved authentication template name', 'text'],
    'wa_lang'            => ['WhatsApp template language code (for example en or en_US)', 'text'],
    'wa_token'           => ['WhatsApp Cloud API: access token (never shown again; leave empty to keep the saved one)', 'secret'],
    'firebase_enabled'   => ['Patient sign-in with Firebase phone authentication (Google sends the SMS code; the code above stays the fallback)', 'select', ['0' => 'Off', '1' => 'On (needs the Firebase web app details below)']],
    'firebase_api_key'   => ['Firebase web app: apiKey (public: it is sent to the browser)', 'text'],
    'firebase_project_id' => ['Firebase web app: projectId', 'text'],
    'firebase_auth_domain' => ['Firebase web app: authDomain (for example your-project.firebaseapp.com)', 'text'],
    'lh_name'           => ['Lab report letterhead: lab name', 'text'],
    'lh_tagline'        => ['Lab report letterhead: line under the name', 'text'],
    'lh_address'        => ['Lab report letterhead: address', 'text'],
    'lh_phone'          => ['Lab report letterhead: phone', 'text'],
    'lh_mobile'         => ['Lab report letterhead: mobile', 'text'],
    'lh_email'          => ['Lab report letterhead: email', 'text'],
    'lh_web'            => ['Lab report letterhead: website', 'text'],
    'lh_mlt_name'       => ['Lab report letterhead: medical laboratory technologist\'s name', 'text'],
    'lh_mlt_title'      => ['Lab report letterhead: technologist\'s title', 'text'],
    'lh_mlt_reg'        => ['Lab report letterhead: technologist\'s registration (for example S.L.M.C Reg No: 0225)', 'text'],
    'lh_services'       => ['Lab report letterhead: services line at the bottom', 'text'],
    'lh_top_mm'   => ['Lab report: blank space at the top of the letterhead paper, in mm (20 to 120; more moves the report down)', 'number'],
    'lh_bottom_mm' => ['Lab report: blank space at the bottom of the letterhead paper, in mm (20 to 120)', 'number'],
];

// The groups on the page: the first field of each => its heading. Hospital and Booking are open, the rest open when pressed.
$groups = ['hospital_name' => 'Hospital name, address and phones', 'map_url' => 'Map and social media links', 'opening_hours' => 'Opening hours, booking and prices',
    'founded_year' => 'Years shown on the home page', 'otp_channel' => 'Patient sign-in codes (technical)', 'lh_name' => 'Lab report letterhead'];
$openGroups = ['hospital_name', 'opening_hours'];

if (is_post()) {
    verify_csrf();
    $st = db()->prepare('UPDATE settings SET svalue = ? WHERE skey = ?');
    foreach ($fields as $key => [$label, $type]) {
        if ($type === 'select' && !isset($fields[$key][2][(string)($_POST[$key] ?? '')])) continue;
        $val = trim((string)($_POST[$key] ?? ''));
        if ($type === 'secret' && $val === '') continue; // keep the saved token
        if ($key === 'loyalty_pct') $val = (string)min(100, max(0, (int)$val));
        if ($type === 'number') $val = (string)max(0, (int)$val);
        if ($key === 'lh_top_mm' || $key === 'lh_bottom_mm') $val = (string)min(120, max(20, (int)$val));
        if ($key === 'booking_days_ahead') $val = (string)min(180, max(1, (int)$val));
        if ($key === 'experience_years_hospital' && $val !== '') $val = ctype_digit($val) && (int)$val > 0 ? (string)min(200, (int)$val) : '';
        if ($type === 'url' && $val !== '' && !preg_match('#^https?://#i', $val)) $val = '';
        if ($key === 'firebase_project_id') $val = strtolower(preg_replace('/[^A-Za-z0-9-]/', '', $val));
        if ($key === 'map_embed_url' && preg_match('#src="([^"]+)"#', (string)($_POST[$key] ?? ''), $m)) $val = html_entity_decode($m[1]); // pasted the whole <iframe>
        $was = setting($key);
        $st->execute([$val, $key]);
        if (str_replace("\r", '', $val) !== str_replace("\r", '', $was)) audit('Hospital settings', $label, $type === 'secret' ? 'changed' : ($was === '' ? '(empty)' : $was) . ' → ' . ($val === '' ? '(empty)' : $val));
    }
    flash('success', 'Settings saved.');
    redirect('settings.php');
}

admin_header('Hospital settings', 'settings');
?>
<section class="panel">
  <form method="post" class="form--sticky">
    <?= csrf_field() ?>
    <?php foreach ($fields as $key => [$label, $type]): $opts = $fields[$key][2] ?? []; ?>
      <?php if (isset($groups[$key])): ?><?= $key === array_key_first($fields) ? '' : '</div></details>' ?><details class="fold"<?= in_array($key, $openGroups, true) ? ' open' : '' ?>><summary><?= e($groups[$key]) ?></summary><div class="grid-form"><?php endif; ?>
      <label class="<?= $type === 'textarea' || $key === 'tagline' || $key === 'address' ? 'span-4' : 'span-2' ?>"><?= e($label) ?>
        <?php if ($type === 'textarea'): ?>
          <textarea name="<?= e($key) ?>" rows="3"><?= e(setting($key)) ?></textarea>
        <?php elseif ($type === 'select'): ?>
          <select name="<?= e($key) ?>"><?php foreach ($opts as $ov => $ol): ?><option value="<?= e($ov) ?>"<?= setting($key) === (string)$ov ? ' selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?></select>
        <?php elseif ($type === 'secret'): ?>
          <input type="password" name="<?= e($key) ?>" value="" autocomplete="off" placeholder="<?= setting($key) !== '' ? 'Saved' : 'Not set' ?>">
        <?php else: ?>
          <input type="<?= e($type) ?>" name="<?= e($key) ?>" value="<?= e(setting($key)) ?>"<?= $type === 'number' ? ' min="0"' : '' ?>>
        <?php endif; ?>
      </label>
    <?php endforeach; ?>
    </div></details>
    <div><button class="btn btn--red" type="submit">Save settings</button></div>
  </form>
</section>
<?php admin_footer(); ?>
