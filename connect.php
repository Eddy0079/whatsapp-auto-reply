<?php
// connect.php — connect (or update) the user's WhatsApp Business number.
// Stores the Phone Number ID + permanent access token, shows the webhook URL
// and verify token to paste into Meta, and can test the connection live
// against the Graph API.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/reply.php';

$user = require_login();
$account = current_account((int)$user['id']);

$testResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'regenerate') {
        // New random verify token (shown on the page; also paste it into Meta).
        $newToken = bin2hex(random_bytes(16));
        if ($account) {
            $stmt = db()->prepare('UPDATE whatsapp_accounts SET verify_token = ? WHERE id = ?');
            $stmt->execute([$newToken, $account['id']]);
        } else {
            // No account yet: keep it in the session until the form is saved.
            start_session();
            $_SESSION['pending_verify_token'] = $newToken;
        }
        flash('ok', 'New verify token generated. Remember to update it in Meta too.');
        redirect('connect.php');
    }

    if ($action === 'save') {
        $phoneNumberId = trim($_POST['phone_number_id'] ?? '');
        $accessToken = trim($_POST['access_token'] ?? '');
        $appSecret = trim($_POST['app_secret'] ?? '');
        $businessName = trim($_POST['business_name'] ?? '');
        $verifyToken = trim($_POST['verify_token'] ?? '');

        if ($phoneNumberId === '' || $accessToken === '' || $verifyToken === '') {
            flash('err', 'Phone Number ID, access token and verify token are all required.');
            redirect('connect.php');
        }
        if ($account) {
            $stmt = db()->prepare('UPDATE whatsapp_accounts SET phone_number_id = ?, access_token = ?, verify_token = ?, app_secret = ?, business_name = ?, is_active = 1 WHERE id = ?');
            $stmt->execute([$phoneNumberId, $accessToken, $verifyToken, $appSecret !== '' ? $appSecret : null, $businessName !== '' ? $businessName : null, $account['id']]);
            $accountId = (int)$account['id'];
        } else {
            $stmt = db()->prepare('INSERT INTO whatsapp_accounts (user_id, phone_number_id, access_token, verify_token, app_secret, business_name, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)');
            $stmt->execute([(int)$user['id'], $phoneNumberId, $accessToken, $verifyToken, $appSecret !== '' ? $appSecret : null, $businessName !== '' ? $businessName : null]);
            $accountId = (int)db()->lastInsertId();
        }
        ensure_settings($accountId);
        start_session();
        unset($_SESSION['pending_verify_token']);
        flash('ok', 'WhatsApp account saved. Now set the webhook in Meta (details below).');
        redirect('connect.php');
    }

    if ($action === 'test') {
        $phoneNumberId = trim($_POST['phone_number_id'] ?? '');
        $accessToken = trim($_POST['access_token'] ?? '');
        if ($phoneNumberId === '' || $accessToken === '') {
            $testResult = ['ok' => false, 'error' => 'Enter the Phone Number ID and access token first, then test.'];
        } else {
            $url = 'https://graph.facebook.com/' . GRAPH_API_VERSION . '/' . rawurlencode($phoneNumberId) . '?fields=verified_name,display_name';
            $testResult = graph_api_get($url, $accessToken);
        }
    }
}

$account = current_account((int)$user['id']);
start_session();
$verifyToken = $account['verify_token'] ?? $_SESSION['pending_verify_token'] ?? bin2hex(random_bytes(16));
if (!$account) {
    $_SESSION['pending_verify_token'] = $verifyToken;
}
$webhookUrl = rtrim(BASE_URL, '/') . '/webhook.php';

page_header('Connect WhatsApp', $user);
?>
<h1>Connect your WhatsApp number</h1>
<p class="muted">You need a Meta developer account with the WhatsApp product added (see the README for the full steps). Paste the values from Meta below.</p>

<?php if ($testResult !== null): ?>
  <?php if ($testResult['ok']): ?>
    <div class="flash ok">✅ Connected! Meta reports this number as: <strong><?= esc($testResult['data']['verified_name'] ?? $testResult['data']['display_name'] ?? 'unknown') ?></strong> (ID <?= esc($testResult['data']['id'] ?? '') ?>)</div>
  <?php else: ?>
    <div class="flash err">❌ Connection failed: <?= esc($testResult['error']) ?></div>
  <?php endif; ?>
<?php endif; ?>

<div class="card">
  <form method="post" action="connect.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <label for="phone_number_id">Phone Number ID</label>
    <input type="text" id="phone_number_id" name="phone_number_id" required value="<?= esc($account['phone_number_id'] ?? '') ?>" placeholder="e.g. 123456789012345">
    <p class="muted">In Meta's App Dashboard → WhatsApp → API Setup, under "Phone number".</p>

    <label for="access_token">Permanent access token</label>
    <input type="text" id="access_token" name="access_token" required value="<?= esc($account['access_token'] ?? '') ?>" placeholder="EAA..." autocomplete="off">
    <p class="muted">Create a permanent (never-expiring) token in Meta's App Dashboard → WhatsApp → API Setup, or via a system user. Temporary tokens expire in hours — do not use one here.</p>

    <label for="app_secret">App secret (optional, recommended)</label>
    <input type="text" id="app_secret" name="app_secret" value="<?= esc($account['app_secret'] ?? '') ?>" placeholder="Leave empty to skip signature checks" autocomplete="off">
    <p class="muted">From App Dashboard → Settings → Basic. When set, the webhook verifies Meta's signature on every incoming message. Leave it empty and the check is skipped (a note is logged instead).</p>

    <label for="business_name">Business / display name (optional)</label>
    <input type="text" id="business_name" name="business_name" value="<?= esc($account['business_name'] ?? '') ?>" placeholder="e.g. My Shop">

    <label for="verify_token">Verify token</label>
    <input type="text" id="verify_token" name="verify_token" required value="<?= esc($verifyToken) ?>" readonly>
    <p class="muted">This token is generated for you. Paste this exact value into Meta when you set up the webhook.</p>

    <button class="btn" type="submit">Save connection</button>
    <button class="btn secondary" type="submit" name="action" value="test" formnovalidate>Test connection</button>
  </form>
  <form method="post" action="connect.php" style="margin-top:10px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="regenerate">
    <button class="btn secondary small" type="submit">Generate a new verify token</button>
  </form>
</div>

<div class="card">
  <h2>Webhook settings for Meta</h2>
  <p>Paste these into Meta's App Dashboard → WhatsApp → Configuration → Webhook:</p>
  <p>Callback URL:<br><code><?= esc($webhookUrl) ?></code></p>
  <p>Verify token:<br><code><?= esc($verifyToken) ?></code></p>
  <p>Then click <strong>Verify and save</strong>, and subscribe to the <strong>messages</strong> webhook field. Meta will call this URL to verify it (GET) and to deliver incoming messages (POST).</p>
</div>

<div class="card">
  <h2>⚠️ Important</h2>
  <p>Connecting a number to the Cloud API moves it off the WhatsApp phone app. Use Meta's free test number first, or a spare number, until you are sure.</p>
</div>

<?php page_footer(); ?>
