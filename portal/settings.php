<?php
/**
 * Settings tab: API connection, IVR options, ZIP lookup, admin password,
 * and a connection test.
 */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

use App\Config;
use App\DeeVochClient;

portal_require_admin();

$testResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_check_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'test') {
        $client = new DeeVochClient(
            trim((string)($_POST['api_base_url'] ?? Config::get('api.base_url'))),
            trim((string)($_POST['api_key'] ?? Config::get('api.api_key')))
        );
        $result = $client->getTerms();
        $testResult = $result['ok']
            ? ['ok' => true, 'msg' => 'Connection OK. The API answered the terms request.']
            : ['ok' => false, 'msg' => 'Connection failed: ' . (string)($result['error']['message'] ?? ('HTTP ' . $result['status']))];
    } elseif ($action === 'password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!password_verify($current, (string)Config::get('admin.password_hash', ''))) {
            portal_flash_set('The current password is not correct.', 'err');
        } elseif (strlen($new) < 8) {
            portal_flash_set('The new password must be at least 8 characters.', 'err');
        } elseif ($new !== $confirm) {
            portal_flash_set('The new passwords do not match.', 'err');
        } else {
            Config::set('admin.password_hash', password_hash($new, PASSWORD_BCRYPT));
            if (trim((string)($_POST['username'] ?? '')) !== '') {
                Config::set('admin.username', trim((string)$_POST['username']));
            }
            Config::save();
            \App\Log::info('portal: admin password changed');
            portal_flash_set('Admin password updated.');
        }
        header('Location: settings.php');
        exit;
    } else {
        Config::set('api.base_url', rtrim(trim((string)($_POST['api_base_url'] ?? '')), '/'));
        // Keep the old key when the box is left blank (it is masked).
        $key = trim((string)($_POST['api_key'] ?? ''));
        if ($key !== '' && $key !== str_repeat('•', 8)) {
            Config::set('api.api_key', $key);
        }
        Config::set('ivr.company_name', trim((string)($_POST['company_name'] ?? 'Dee Voch')));
        Config::set('ivr.voice', in_array($_POST['voice'] ?? '', ['male', 'female'], true) ? $_POST['voice'] : 'female');
        Config::set('ivr.language', trim((string)($_POST['language'] ?? 'en-US')));
        Config::set('ivr.office_transfer', preg_replace('/[^0-9+]/', '', (string)($_POST['office_transfer'] ?? '')) ?? '');
        Config::set('ivr.verify_channel',
            in_array($_POST['verify_channel'] ?? '', [Config::VERIFY_EMAIL, Config::VERIFY_SMS], true)
                ? $_POST['verify_channel']
                : Config::VERIFY_EMAIL);
        Config::set('ivr.caller_id_sessions', ($_POST['caller_id_sessions'] ?? 'off') === 'on');
        Config::set('ivr.url_secret', trim((string)($_POST['url_secret'] ?? '')));
        Config::set('ivr.action_base', trim((string)($_POST['action_base'] ?? '')));
        Config::set('ivr.max_retries', max(1, min(10, (int)($_POST['max_retries'] ?? 3))));
        Config::set('ivr.log_speech', ($_POST['log_speech'] ?? 'on') === 'on');
        Config::set('ivr.log_card_debug', ($_POST['log_card_debug'] ?? 'on') === 'on');
        Config::set('ivr.say_inside_gather', ($_POST['say_inside_gather'] ?? 'inside') === 'inside');
        Config::set('zip_lookup.url', trim((string)($_POST['zip_url'] ?? 'https://api.zippopotam.us/us/{zip}')));
        if (Config::save()) {
            \App\Log::info('portal: settings updated by ' . (string)($_SESSION['admin_user'] ?? ''));
            portal_flash_set('Settings saved.');
        } else {
            portal_flash_set('Could not write config/settings.json. Check file permissions.', 'err');
        }
        header('Location: settings.php');
        exit;
    }
}

$apiKey = (string)Config::get('api.api_key', '');
$maskedKey = $apiKey === '' ? '' : str_repeat('•', 8);

portal_header('Settings', 'settings');
?>
<h1>Settings</h1>

<?php if ($testResult !== null): ?>
  <div class="banner banner-<?= $testResult['ok'] ? 'ok' : 'err' ?>"><?= portal_e($testResult['msg']) ?></div>
<?php endif; ?>

<form method="post">
  <input type="hidden" name="csrf" value="<?= portal_e(portal_csrf_token()) ?>">
  <input type="hidden" name="action" value="save">

  <details class="script-group" open>
    <summary>Dee Voch API</summary>
    <div class="form-grid">
      <label>API base URL
        <input type="text" name="api_base_url" value="<?= portal_e((string)Config::get('api.base_url')) ?>">
        <small>Test: https://dev.deevoch.com/api/phone/v1 — the live URL is sent when Dee Voch goes live.</small>
      </label>
      <label>API key
        <input type="text" name="api_key" value="<?= portal_e($maskedKey) ?>" autocomplete="off"
               onfocus="if (this.value === '<?= $maskedKey ?>' ) this.value = ''">
        <small>Leave blank to keep the current key. It is never shown again or written to logs.</small>
      </label>
    </div>
    <button class="btn btn-ghost" type="submit" name="action" value="test" formnovalidate>Test connection</button>
  </details>

  <details class="script-group" open>
    <summary>Phone system</summary>
    <div class="form-grid">
      <label>Company name
        <input type="text" name="company_name" value="<?= portal_e((string)Config::get('ivr.company_name')) ?>">
      </label>
      <label>TTS voice
        <select name="voice">
          <option value="female" <?= Config::get('ivr.voice') === 'female' ? 'selected' : '' ?>>Female</option>
          <option value="male" <?= Config::get('ivr.voice') === 'male' ? 'selected' : '' ?>>Male</option>
        </select>
      </label>
      <label>Language
        <input type="text" name="language" value="<?= portal_e((string)Config::get('ivr.language')) ?>">
        <small>BCP-47 code, e.g. en-US.</small>
      </label>
      <label>Office transfer number
        <input type="text" name="office_transfer" value="<?= portal_e((string)Config::get('ivr.office_transfer')) ?>">
        <small>Where “press 9”, problem calls and callers who cannot be verified are forwarded. Leave empty to hide the “press 9” option.</small>
      </label>
      <label>Caller-ID sessions (no code)
        <select name="caller_id_sessions">
          <option value="off" <?= !Config::get('ivr.caller_id_sessions') ? 'selected' : '' ?>>Off (recommended)</option>
          <option value="on" <?= Config::get('ivr.caller_id_sessions') ? 'selected' : '' ?>>On — only if Dee Voch enables it</option>
        </select>
      </label>
      <label>URL secret
        <input type="text" name="url_secret" value="<?= portal_e((string)Config::get('ivr.url_secret')) ?>">
        <small>Optional: if set, append <code>?key=…</code> to the Web Responder URLs in the dial translation so only the phone switch can call this app.</small>
      </label>
      <label>Action URL base
        <input type="text" name="action_base" value="<?= portal_e((string)Config::get('ivr.action_base')) ?>">
        <small>Leave empty when the app is at the web root; set a path if it lives in a subfolder.</small>
      </label>
      <label>Max input retries
        <input type="number" name="max_retries" min="1" max="10" value="<?= portal_e((string)Config::get('ivr.max_retries')) ?>">
      </label>
      <label>Log speech transcripts
        <select name="log_speech">
          <option value="on" <?= Config::get('ivr.log_speech') ? 'selected' : '' ?>>On</option>
          <option value="off" <?= !Config::get('ivr.log_speech') ? 'selected' : '' ?>>Off (recommended)</option>
        </select>
        <small>Off keeps speech transcripts — names, addresses — out of the logs. On writes them to <code>var/logs</code> for troubleshooting. Card numbers, security codes and one-time codes are always redacted, and API paths are always logged masked.</small>
      </label>
      <label>Log card debug info
        <select name="log_card_debug">
          <option value="on" <?= Config::get('ivr.log_card_debug') ? 'selected' : '' ?>>On</option>
          <option value="off" <?= !Config::get('ivr.log_card_debug') ? 'selected' : '' ?>>Off (recommended)</option>
        </select>
        <small>Troubleshooting metadata for card steps: how many digits arrived, brand, last four, validity. The card number and security code values themselves are never logged. Use this to diagnose missing keypad digits.</small>
      </label>
      <label>Gather prompt placement
        <select name="say_inside_gather">
          <option value="inside" <?= Config::get('ivr.say_inside_gather', true) ? 'selected' : '' ?>>Prompt inside the gather</option>
          <option value="outside" <?= !Config::get('ivr.say_inside_gather', true) ? 'selected' : '' ?>>Prompt before the gather</option>
        </select>
        <small>Inside folds every prompt and retry message into the gather, so input is collected while the prompt is still speaking. Choose “before” to play the messages before the gather opens.</small>
      </label>
    </div>
  </details>

  <details class="script-group" open>
    <summary>Verification codes</summary>
    <div class="form-grid">
      <label>Send verification codes by
        <select name="verify_channel">
          <option value="email" <?= Config::verifyChannel() === Config::VERIFY_EMAIL ? 'selected' : '' ?>>Email only (live until text codes are approved)</option>
          <option value="sms" <?= Config::verifyChannel() === Config::VERIFY_SMS ? 'selected' : '' ?>>Text first (SMS), email offered if the text does not arrive</option>
        </select>
        <small>Existing accounts always need a successful code before anything is shown or changed; callers who cannot verify are transferred to the office number above. New customers never need a code — ZIP lookup, prices and sign-up stay open. Switch to <strong>Text first</strong> when Dee Voch approves text codes; no code or API change is needed.</small>
      </label>
    </div>
  </details>

  <details class="script-group" open>
    <summary>ZIP lookup (zippopotam.us)</summary>
    <div class="form-grid">
      <label>Lookup URL
        <input type="text" name="zip_url" value="<?= portal_e((string)Config::get('zip_lookup.url')) ?>">
        <small>The <code>{zip}</code> placeholder is replaced with the five-digit ZIP. Enable or disable the lookup on the Features tab — enabled by default.</small>
      </label>
    </div>
  </details>

  <button class="btn btn-primary" type="submit">Save settings</button>
</form>

<form method="post" class="danger-zone">
  <input type="hidden" name="csrf" value="<?= portal_e(portal_csrf_token()) ?>">
  <input type="hidden" name="action" value="password">
  <details class="script-group">
    <summary>Admin login</summary>
    <div class="form-grid">
      <label>Username
        <input type="text" name="username" value="<?= portal_e((string)Config::get('admin.username')) ?>">
      </label>
      <label>Current password
        <input type="password" name="current_password" required autocomplete="current-password">
      </label>
      <label>New password (min 8 characters)
        <input type="password" name="new_password" required autocomplete="new-password">
      </label>
      <label>Confirm new password
        <input type="password" name="confirm_password" required autocomplete="new-password">
      </label>
    </div>
    <button class="btn btn-danger" type="submit">Change admin login</button>
  </details>
</form>
<?php
portal_footer();
