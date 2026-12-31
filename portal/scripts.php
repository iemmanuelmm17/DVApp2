<?php
/**
 * Scripts tab: edit the spoken prompts. Placeholders like {company},
 * {amount}, {card} are filled in by the IVR at call time.
 */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

use App\Config;

portal_require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_check_csrf();
    $reset = (string)($_POST['reset'] ?? '');
    $scripts = [];
    foreach (array_keys(Config::DEFAULT_SCRIPTS) as $key) {
        if ($reset === $key) {
            continue; // fall back to the built-in default
        }
        $value = trim((string)($_POST['scripts'][$key] ?? ''));
        if ($value !== '') {
            $scripts[$key] = $value;
        }
    }
    $modes = [];
    foreach (array_keys(Config::DEFAULT_SCRIPTS) as $key) {
        $mode = (string)($_POST['script_input'][$key] ?? '');
        if (in_array($mode, ['dtmf', 'speech', 'both'], true)) {
            $modes[$key] = $mode;
        }
    }
    Config::set('scripts', $scripts);
    Config::set('script_input', $modes);
    if (Config::save()) {
        \App\Log::info('portal: scripts updated by ' . (string)($_SESSION['admin_user'] ?? ''));
        portal_flash_set($reset !== '' ? 'Script reset to its default.' : 'Scripts saved.');
    } else {
        portal_flash_set('Could not write config/settings.json. Check file permissions.', 'err');
    }
    header('Location: scripts.php');
    exit;
}

$current = (array)Config::get('scripts', []);

$groups = [
    'Main menu' => ['welcome', 'opt_account', 'opt_signup', 'opt_quotes', 'opt_promos', 'opt_terms', 'opt_office', 'opt_repeat', 'goodbye'],
    'Account menu' => ['opt_review', 'opt_address', 'opt_autorenew', 'opt_changecard', 'opt_renew', 'opt_cards', 'opt_newsub', 'opt_terms_account', 'opt_endcall'],
    'Verification' => ['verify_intro', 'verify_lookup_found', 'verify_lookup_none', 'verify_ask_phone', 'verify_sending_sms', 'verify_sms_enter', 'verify_sms_email_option', 'verify_sms_office_option', 'verify_sending_email', 'verify_sending_email_fallback', 'verify_no_email', 'verify_could_not', 'verify_code_prompt', 'verify_code_wrong', 'verify_code_expired', 'verify_pick_person', 'verify_done'],
    'Orders and payments' => ['ask_zip', 'zip_not_served', 'ask_name', 'ask_street', 'ask_apt', 'ask_promo', 'ask_card_length', 'ask_card_number', 'ask_card_expiry', 'ask_card_cvv_size', 'ask_card_cvv', 'ask_card_zip', 'confirm_charge', 'quote_total', 'signup_done', 'renew_done', 'card_declined', 'charge_never_completed'],
    'Account changes' => ['address_saved', 'auto_renew_on', 'auto_renew_off', 'card_saved', 'card_on_subscription', 'zip_confirm_city'],
    'System' => ['invalid_input', 'too_many_retries', 'not_available', 'rate_limited', 'system_trouble', 'transfer_office', 'terms_intro'],
];

portal_header('Scripts', 'scripts');
?>
<h1>Spoken scripts</h1>
<p class="lead">These are the prompts the phone system reads to callers. Placeholders such as <code>{company}</code>, <code>{amount}</code>, <code>{card}</code>, <code>{subid}</code>, <code>{start}</code>, <code>{end}</code>, <code>{city}</code>, <code>{state}</code>, <code>{people}</code> are replaced at call time. The dropdown sets how each question collects the answer: Keypad (the switch default), Speech, or both. Clear a box and save to restore that line to its default.</p>

<form method="post">
  <input type="hidden" name="csrf" value="<?= portal_e(portal_csrf_token()) ?>">
  <?php foreach ($groups as $group => $keys): ?>
    <details class="script-group" open>
      <summary><?= portal_e($group) ?></summary>
      <?php foreach ($keys as $key): ?>
        <div class="script-row">
          <label for="s_<?= portal_e($key) ?>">
            <code><?= portal_e($key) ?></code>
            <small>Default: <?= portal_e(Config::DEFAULT_SCRIPTS[$key] ?? '') ?></small>
          </label>
          <textarea id="s_<?= portal_e($key) ?>" name="scripts[<?= portal_e($key) ?>]" rows="2"><?= portal_e((string)($current[$key] ?? '')) ?></textarea>
          <select name="script_input[<?= portal_e($key) ?>]" title="How this question collects the answer">
            <?php $mode = Config::scriptInputMode($key); ?>
            <option value="dtmf" <?= $mode === 'dtmf' ? 'selected' : '' ?>>Keypad</option>
            <option value="speech" <?= $mode === 'speech' ? 'selected' : '' ?>>Speech</option>
            <option value="both" <?= $mode === 'both' ? 'selected' : '' ?>>Keypad + speech</option>
          </select>
          <button class="btn btn-ghost btn-small" type="submit" name="reset" value="<?= portal_e($key) ?>" onclick="return confirm('Reset this line to its default?')">Reset</button>
        </div>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
  <button class="btn btn-primary" type="submit">Save scripts</button>
</form>
<?php
portal_footer();
