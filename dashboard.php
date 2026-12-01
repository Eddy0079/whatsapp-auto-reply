<?php
// dashboard.php — the owner's control panel: connection status, auto-reply
// on/off, greetings + delay settings, keyword (FAQ) replies, conversation
// list with full history, "needs reply" badges, monthly stats, and a reply
// box so the owner can answer waiting chats (which also resets the thread,
// so a later message may be greeted again).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/reply.php';

$user = require_login();
$userId = (int)$user['id'];
$account = current_account($userId);

// ---- POST actions (all CSRF-protected) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if (!$account && $action !== '') {
        flash('err', 'Connect your WhatsApp number first.');
        redirect('connect.php');
    }

    if ($action === 'toggle_auto_reply') {
        ensure_settings((int)$account['id']);
        $stmt = db()->prepare('UPDATE settings SET auto_reply_on = 1 - auto_reply_on WHERE account_id = ?');
        $stmt->execute([(int)$account['id']]);
        $s = get_settings(db(), (int)$account['id']);
        flash('ok', 'Auto-reply is now ' . (!empty($s['auto_reply_on']) ? 'ON' : 'OFF') . '.');
        redirect('dashboard.php');
    }

    if ($action === 'save_settings') {
        ensure_settings((int)$account['id']);
        $newGreeting = trim($_POST['new_chat_greeting'] ?? '');
        $oldGreeting = trim($_POST['old_chat_greeting'] ?? '');
        $delay = (int)($_POST['reply_delay_minutes'] ?? 5);
        if ($delay < 0) $delay = 0;
        if ($delay > 1440) $delay = 1440; // max 24h
        if ($newGreeting === '' || $oldGreeting === '') {
            flash('err', 'Both greetings are required.');
        } else {
            $stmt = db()->prepare('UPDATE settings SET new_chat_greeting = ?, old_chat_greeting = ?, reply_delay_minutes = ? WHERE account_id = ?');
            $stmt->execute([$newGreeting, $oldGreeting, $delay, (int)$account['id']]);
            flash('ok', 'Settings saved.');
        }
        redirect('dashboard.php');
    }

    if ($action === 'add_faq') {
        $keyword = trim($_POST['keyword'] ?? '');
        $reply = trim($_POST['reply'] ?? '');
        if ($keyword === '' || $reply === '') {
            flash('err', 'Keyword and reply are both required.');
        } else {
            $stmt = db()->prepare('INSERT INTO faq_rules (account_id, keyword, reply) VALUES (?, ?, ?)');
            $stmt->execute([(int)$account['id'], $keyword, $reply]);
            flash('ok', 'Keyword reply added.');
        }
        redirect('dashboard.php');
    }

    if ($action === 'delete_faq') {
        $faqId = (int)($_POST['faq_id'] ?? 0);
        $stmt = db()->prepare('DELETE FROM faq_rules WHERE id = ? AND account_id = ?');
        $stmt->execute([$faqId, (int)$account['id']]);
        flash('ok', 'Keyword reply deleted.');
        redirect('dashboard.php');
    }

    if ($action === 'reply') {
        $convId = (int)($_POST['conversation_id'] ?? 0);
        $body = trim($_POST['body'] ?? '');
        // The conversation must belong to this user's account.
        $stmt = db()->prepare('SELECT * FROM conversations WHERE id = ? AND account_id = ?');
        $stmt->execute([$convId, (int)$account['id']]);
        $conv = $stmt->fetch();
        if (!$conv) {
            flash('err', 'Conversation not found.');
        } elseif ($body === '') {
            flash('err', 'Write a message first.');
        } else {
            $result = send_whatsapp_message($account['phone_number_id'], $account['access_token'], $conv['contact_phone'], $body);
            if ($result['ok']) {
                store_message(db(), $convId, 'out', $body);
                mark_owner_replied(db(), $convId);
                flash('ok', 'Reply sent.');
            } else {
                flash('err', 'Could not send: ' . ($result['error'] ?? 'unknown error'));
            }
        }
        redirect('dashboard.php?chat=' . $convId);
    }
}

// ---- Load data for display ----
$settings = $account ? get_settings(db(), (int)$account['id']) : default_settings();
if ($account) {
    ensure_settings((int)$account['id']);
    $settings = get_settings(db(), (int)$account['id']);
}

$faqRules = [];
$conversations = [];
$stats = ['received' => 0, 'sent' => 0];
if ($account) {
    $stmt = db()->prepare('SELECT * FROM faq_rules WHERE account_id = ? ORDER BY id ASC');
    $stmt->execute([(int)$account['id']]);
    $faqRules = $stmt->fetchAll();

    $stmt = db()->prepare('SELECT cv.*,
        (SELECT body FROM messages WHERE conversation_id = cv.id ORDER BY id DESC LIMIT 1) AS last_body,
        (SELECT COUNT(*) FROM messages WHERE conversation_id = cv.id) AS msg_count
        FROM conversations cv WHERE cv.account_id = ? ORDER BY cv.last_message_at DESC');
    $stmt->execute([(int)$account['id']]);
    $conversations = $stmt->fetchAll();

    $stmt = db()->prepare("SELECT
        SUM(CASE WHEN m.direction = 'in' THEN 1 ELSE 0 END) AS received,
        SUM(CASE WHEN m.direction = 'out' THEN 1 ELSE 0 END) AS sent
        FROM messages m JOIN conversations c ON c.id = m.conversation_id
        WHERE c.account_id = ? AND m.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')");
    $stmt->execute([(int)$account['id']]);
    $row = $stmt->fetch();
    $stats = ['received' => (int)($row['received'] ?? 0), 'sent' => (int)($row['sent'] ?? 0)];
}

// Open chat view (verified to belong to this account).
$openChat = null;
$openMessages = [];
$chatId = (int)($_GET['chat'] ?? 0);
if ($chatId && $account) {
    $stmt = db()->prepare('SELECT * FROM conversations WHERE id = ? AND account_id = ?');
    $stmt->execute([$chatId, (int)$account['id']]);
    $openChat = $stmt->fetch();
    if ($openChat) {
        $stmt = db()->prepare('SELECT * FROM messages WHERE conversation_id = ? ORDER BY id ASC');
        $stmt->execute([$chatId]);
        $openMessages = $stmt->fetchAll();
    }
}

page_header('Dashboard', $user);
?>
<h1>Dashboard</h1>

<div class="card">
  <h2>Connection</h2>
  <?php if ($account): ?>
    <p>✅ Connected: <strong><?= esc($account['business_name'] ?: 'WhatsApp Business') ?></strong><br>
    Phone Number ID: <code><?= esc($account['phone_number_id']) ?></code><br>
    Status: <?= $account['is_active'] ? 'Active' : 'Inactive' ?></p>
    <p><a class="btn secondary small" href="connect.php">Change connection</a></p>
  <?php else: ?>
    <p>❌ No WhatsApp number connected yet.</p>
    <p><a class="btn" href="connect.php">Connect your number →</a></p>
  <?php endif; ?>
  <p class="muted">📊 This month: <strong><?= $stats['received'] ?></strong> messages received, <strong><?= $stats['sent'] ?></strong> sent. (Meta gives 1,000 free conversations a month per number.)</p>
</div>

<?php if ($account): ?>
<div class="card">
  <h2>Auto-reply: <?= !empty($settings['auto_reply_on']) ? 'ON ✅' : 'OFF ⏸️' ?></h2>
  <form method="post" action="dashboard.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="toggle_auto_reply">
    <button class="btn <?= !empty($settings['auto_reply_on']) ? 'danger' : '' ?>" type="submit">
      Turn auto-reply <?= !empty($settings['auto_reply_on']) ? 'OFF' : 'ON' ?>
    </button>
  </form>
</div>

<div class="card">
  <h2>Greetings &amp; delay</h2>
  <form method="post" action="dashboard.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_settings">
    <label for="new_chat_greeting">New-chat greeting (sent at once to first-time senders)</label>
    <textarea id="new_chat_greeting" name="new_chat_greeting" rows="2" required><?= esc($settings['new_chat_greeting']) ?></textarea>
    <label for="old_chat_greeting">Old-chat greeting (sent only if you have not replied in the last X minutes)</label>
    <textarea id="old_chat_greeting" name="old_chat_greeting" rows="2" required><?= esc($settings['old_chat_greeting']) ?></textarea>
    <label for="reply_delay_minutes">Reply delay (minutes) — how long you must be silent before an old chat is greeted</label>
    <input type="number" id="reply_delay_minutes" name="reply_delay_minutes" min="0" max="1440" value="<?= (int)$settings['reply_delay_minutes'] ?>">
    <button class="btn" type="submit">Save settings</button>
  </form>
  <p class="muted">Rules: a greeting is sent at most once per conversation thread. After a greeting, follow-ups wait for you (see "Needs reply" below). When you answer a chat, the thread resets, so a later message may be greeted again.</p>
</div>

<div class="card">
  <h2>Keyword replies (FAQ)</h2>
  <p class="muted">If an incoming message contains the keyword (case-insensitive), this reply is sent instead of the greeting — still only once per thread.</p>
  <?php if ($faqRules): ?>
    <table>
      <?php foreach ($faqRules as $rule): ?>
        <tr>
          <td><strong><?= esc($rule['keyword']) ?></strong></td>
          <td><?= esc($rule['reply']) ?></td>
          <td>
            <form method="post" action="dashboard.php" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_faq">
              <input type="hidden" name="faq_id" value="<?= (int)$rule['id'] ?>">
              <button class="btn danger small" type="submit" onclick="return confirm('Delete this keyword reply?')">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php else: ?>
    <p class="muted">No keyword replies yet.</p>
  <?php endif; ?>
  <form method="post" action="dashboard.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_faq">
    <label for="keyword">Keyword</label>
    <input type="text" id="keyword" name="keyword" required placeholder="e.g. price">
    <label for="reply">Reply</label>
    <textarea id="reply" name="reply" rows="2" required placeholder="e.g. Our prices start at ₹499. See the full list here: ..."></textarea>
    <button class="btn" type="submit">Add keyword reply</button>
  </form>
</div>

<div class="card">
  <h2>Conversations (<?= count($conversations) ?>)</h2>
  <?php if (!$conversations): ?>
    <p class="muted">No chats yet. When someone messages your number, they will appear here.</p>
  <?php else: ?>
    <table>
      <?php foreach ($conversations as $c): ?>
        <tr>
          <td>
            <a href="dashboard.php?chat=<?= (int)$c['id'] ?>"><strong><?= esc($c['contact_name'] ?: $c['contact_phone']) ?></strong></a>
            <?php if (!empty($c['needs_reply'])): ?> <span class="badge">Needs reply</span><?php endif; ?>
            <br><span class="muted"><?= esc($c['contact_phone']) ?> · <?= (int)$c['msg_count'] ?> messages · <?= esc($c['last_message_at'] ?? '') ?></span>
            <br><?= esc(strimwidth((string)($c['last_body'] ?? ''), 90)) ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<?php if ($openChat): ?>
<div class="card">
  <h2>Chat with <?= esc($openChat['contact_name'] ?: $openChat['contact_phone']) ?></h2>
  <div class="chat">
    <?php foreach ($openMessages as $m): ?>
      <div class="msg <?= $m['direction'] === 'in' ? 'in' : 'out' ?>">
        <?= nl2br(esc($m['body'])) ?>
        <br><span class="muted"><?= esc($m['created_at']) ?></span>
      </div>
    <?php endforeach; ?>
  </div>
  <form method="post" action="dashboard.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reply">
    <input type="hidden" name="conversation_id" value="<?= (int)$openChat['id'] ?>">
    <label for="body">Reply to this chat</label>
    <textarea id="body" name="body" rows="2" required placeholder="Type your reply…"></textarea>
    <button class="btn" type="submit">Send reply</button>
  </form>
  <p class="muted">Replying here also resets the thread, so the next message from this person may be greeted again after the delay.</p>
</div>
<?php endif; ?>
<?php endif; ?>

<?php page_footer(); ?>
