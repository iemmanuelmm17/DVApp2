<?php
/**
 * Features tab: enable or disable each IVR capability with a dropdown.
 */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

use App\Config;

portal_require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_check_csrf();
    foreach (array_keys(Config::FEATURE_LABELS) as $feature) {
        $value = ($_POST['features'][$feature] ?? 'off') === 'on' ? 'on' : 'off';
        Config::set('features.' . $feature, $value);
    }
    if (Config::save()) {
        \App\Log::info('portal: features updated by ' . (string)($_SESSION['admin_user'] ?? ''));
        portal_flash_set('Features saved. The changes apply to the next call step.');
    } else {
        portal_flash_set('Could not write config/settings.json. Check file permissions.', 'err');
    }
    header('Location: features.php');
    exit;
}

$featureDescriptions = [
    'verification' => 'Required for any account access (review, renew, add a subscription, change address or card). The code channel — email only, or text first with email offered — is chosen in Settings. Callers who cannot verify are transferred to the office.',
    'renewal' => 'Renew ended subscriptions (charges the card after confirmation).',
    'add_subscription' => 'Order additional subscriptions for a verified customer.',
    'update_subscription' => 'Review subscriptions on the account menu.',
    'add_card' => 'Save a new card on the account (no charge).',
    'update_card' => 'Change the card on a subscription and remove saved cards.',
    'auto_renew' => 'Turn automatic renewal on or off for a subscription.',
    'quotes' => 'Read plan prices for a ZIP code.',
    'promos' => 'Check promotion codes.',
    'update_address' => 'Change a subscription delivery address.',
    'signup' => 'Sign up brand-new customers over the phone.',
    'terms' => 'Read the terms and conditions aloud.',
    'zip_lookup' => 'Confirm the city and state of a ZIP code via zippopotam.us. On by default.',
];

portal_header('Features', 'features');
?>
<h1>Enabled features</h1>
<p class="lead">Choose which options callers can use. Disabled options disappear from the phone menus; direct access replies “That option is not available right now.”</p>

<form method="post">
  <input type="hidden" name="csrf" value="<?= portal_e(portal_csrf_token()) ?>">
  <div class="card-list">
  <?php foreach (Config::FEATURE_LABELS as $feature => $label):
      $on = Config::feature($feature); ?>
    <div class="card-row">
      <div>
        <strong><?= portal_e($label) ?></strong>
        <small><?= portal_e($featureDescriptions[$feature] ?? '') ?></small>
      </div>
      <select name="features[<?= portal_e($feature) ?>]" class="<?= $on ? 'sel-on' : 'sel-off' ?>"
              onchange="this.className = this.value === 'on' ? 'sel-on' : 'sel-off'">
        <option value="on" <?= $on ? 'selected' : '' ?>>Enabled</option>
        <option value="off" <?= !$on ? 'selected' : '' ?>>Disabled</option>
      </select>
    </div>
  <?php endforeach; ?>
  </div>
  <button class="btn btn-primary" type="submit">Save features</button>
</form>
<?php
portal_footer();
