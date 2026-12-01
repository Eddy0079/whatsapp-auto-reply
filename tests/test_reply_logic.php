<?php
// tests/test_reply_logic.php — tests the reply-decision rules in reply.php
// against an in-memory SQLite database (same schema, SQLite flavour).
// Run: php tests/test_reply_logic.php
// Exits 0 when every check passes, 1 otherwise.

require_once __DIR__ . '/../reply.php';

$passed = 0;
$failed = 0;
function check(string $name, $actual, $expected): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "PASS: $name\n";
    } else {
        $failed++;
        echo "FAIL: $name — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
    }
}

// Fixed "now" so delay math is deterministic.
$now = strtotime('2026-11-14 18:00:00');
function dt(int $base, int $minutes): string
{
    return date('Y-m-d H:i:s', $base + $minutes * 60);
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, created_at TEXT NOT NULL)");
$db->exec("CREATE TABLE whatsapp_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL UNIQUE, phone_number_id TEXT NOT NULL, access_token TEXT NOT NULL, verify_token TEXT NOT NULL, app_secret TEXT, business_name TEXT, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)");
$db->exec("CREATE TABLE conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, contact_phone TEXT NOT NULL, contact_name TEXT, last_message_at TEXT, greeted_once INTEGER NOT NULL DEFAULT 0, needs_reply INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, UNIQUE(account_id, contact_phone))");
$db->exec("CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL, direction TEXT NOT NULL, body TEXT NOT NULL, created_at TEXT NOT NULL)");
$db->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL UNIQUE, new_chat_greeting TEXT NOT NULL DEFAULT 'Hi! Thanks for messaging us. How can I help you?', old_chat_greeting TEXT NOT NULL DEFAULT 'Hi! We are currently offline. How can I help you?', reply_delay_minutes INTEGER NOT NULL DEFAULT 5, auto_reply_on INTEGER NOT NULL DEFAULT 1)");
$db->exec("CREATE TABLE faq_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, keyword TEXT NOT NULL, reply TEXT NOT NULL, created_at TEXT NOT NULL)");

$accountId = 1;
$db->exec("INSERT INTO settings (account_id) VALUES ($accountId)");
$db->exec("INSERT INTO faq_rules (account_id, keyword, reply, created_at) VALUES ($accountId, 'price', 'Our prices start at 499.', '" . dt($now, 0) . "')");
$db->exec("INSERT INTO faq_rules (account_id, keyword, reply, created_at) VALUES ($accountId, 'timing', 'We are open 9am to 9pm.', '" . dt($now, 0) . "')");

// Re-fetch a conversation so _is_new is false (existing thread).
function existing_conv(PDO $db, int $accountId, string $phone): array
{
    return find_or_create_conversation($db, $accountId, $phone, null);
}

// --- 1. New conversation: greeting at once -------------------------------
$conv = find_or_create_conversation($db, $accountId, '919111111111', 'Asha');
check('1a new chat is flagged new', $conv['_is_new'], true);
$d = decide_reply($db, $accountId, $conv, 'Hello', $now);
check('1b new chat -> greet_new', $d['action'], 'greet_new');
check('1c new chat reply is the new greeting', $d['reply'], 'Hi! Thanks for messaging us. How can I help you?');

// --- 2. Existing chat, never greeted, owner silent: old greeting --------
$conv = find_or_create_conversation($db, $accountId, '919222222222', 'Ravi');
store_message($db, (int)$conv['id'], 'in', 'Hi again', dt($now, -10));
$conv = existing_conv($db, $accountId, '919222222222');
$d = decide_reply($db, $accountId, $conv, 'Are you there?', $now);
check('2 existing silent chat -> greet_old', $d['action'], 'greet_old');
check('2b old greeting text', $d['reply'], 'Hi! We are currently offline. How can I help you?');

// --- 3. Already greeted: follow-up waits, no auto-answer ----------------
mark_greeted($db, (int)$conv['id']);
$conv = existing_conv($db, $accountId, '919222222222');
$d = decide_reply($db, $accountId, $conv, 'Hello??', $now);
check('3 greeted thread follow-up -> wait', $d['action'], 'wait');
check('3b no reply text', $d['reply'], null);

// --- 4. Owner replied 2 min ago (delay 5): no greeting ------------------
$conv = find_or_create_conversation($db, $accountId, '919333333333', 'Meena');
store_message($db, (int)$conv['id'], 'out', 'Yes, how can I help?', dt($now, -2));
$conv = existing_conv($db, $accountId, '919333333333');
$d = decide_reply($db, $accountId, $conv, 'Hi', $now);
check('4 owner active 2 min ago -> none', $d['action'], 'none');

// --- 5. Owner replied 10 min ago (delay 5): greeting allowed ------------
$conv = find_or_create_conversation($db, $accountId, '919444444444', 'Karan');
store_message($db, (int)$conv['id'], 'out', 'Sure, let me check.', dt($now, -10));
$conv = existing_conv($db, $accountId, '919444444444');
$d = decide_reply($db, $accountId, $conv, 'Any update?', $now);
check('5 owner silent 10 min -> greet_old', $d['action'], 'greet_old');

// --- 6. FAQ keyword (case-insensitive) beats the greeting on a new chat -
$conv = find_or_create_conversation($db, $accountId, '919555555555', 'Neha');
$d = decide_reply($db, $accountId, $conv, 'What is the PRICE please?', $now);
check('6 FAQ match on new chat -> faq', $d['action'], 'faq');
check('6b FAQ reply text', $d['reply'], 'Our prices start at 499.');

// --- 7. FAQ still respects once-per-thread: greeted thread waits --------
mark_greeted($db, (int)$conv['id']);
$conv = existing_conv($db, $accountId, '919555555555');
$d = decide_reply($db, $accountId, $conv, 'And the price of delivery?', $now);
check('7 FAQ on greeted thread -> wait', $d['action'], 'wait');

// --- 8. Auto-reply OFF: nothing is sent ---------------------------------
$db->exec("UPDATE settings SET auto_reply_on = 0 WHERE account_id = $accountId");
$conv = find_or_create_conversation($db, $accountId, '919666666666', 'Vikram');
$d = decide_reply($db, $accountId, $conv, 'Hello', $now);
check('8 auto-reply off -> off', $d['action'], 'off');
check('8b no reply when off', $d['reply'], null);
$db->exec("UPDATE settings SET auto_reply_on = 1 WHERE account_id = $accountId");

// --- 9. Owner reply resets the thread: next message greets again --------
$conv = existing_conv($db, $accountId, '919222222222'); // greeted in test 3
store_message($db, (int)$conv['id'], 'out', 'Sorry, I am here now.', dt($now, -10));
mark_owner_replied($db, (int)$conv['id']);
$conv = existing_conv($db, $accountId, '919222222222');
check('9a greeted flag reset by owner reply', (int)$conv['greeted_once'], 0);
$d = decide_reply($db, $accountId, $conv, 'Thanks!', $now);
check('9b after owner reply + delay -> greet_old', $d['action'], 'greet_old');

// --- 10. Delay 0 means "greet even if the owner just replied" -----------
$db->exec("UPDATE settings SET reply_delay_minutes = 0 WHERE account_id = $accountId");
$conv = find_or_create_conversation($db, $accountId, '919777777777', 'Anil');
store_message($db, (int)$conv['id'], 'out', 'One sec.', dt($now, -1));
$conv = existing_conv($db, $accountId, '919777777777');
$d = decide_reply($db, $accountId, $conv, 'Hello', $now);
check('10 delay 0 -> greet_old despite recent owner reply', $d['action'], 'greet_old');
$db->exec("UPDATE settings SET reply_delay_minutes = 5 WHERE account_id = $accountId");

// --- 11. FAQ first-match wins --------------------------------------------
$d = find_faq_reply($db, $accountId, 'What are your timing and price?');
check('11 first matching rule wins', $d, 'Our prices start at 499.');
check('11b no keyword -> null', find_faq_reply($db, $accountId, 'Just saying hi'), null);

// --- 12. Group guard + signature verification ---------------------------
check('12a group_id message is a group', is_group_message(['group_id' => '12345', 'type' => 'text']), true);
check('12b context group_id is a group', is_group_message(['context' => ['group_id' => 'x']]), true);
check('12c plain 1:1 message is not a group', is_group_message(['from' => '919111111111', 'type' => 'text']), false);
$body = '{"entry":[]}';
$sig = 'sha256=' . hash_hmac('sha256', $body, 'secret123');
check('12d valid signature verifies', verify_signature($body, $sig, 'secret123'), true);
check('12e wrong secret fails', verify_signature($body, $sig, 'wrong'), false);
check('12f missing header fails', verify_signature($body, null, 'secret123'), false);

// --- 13. Fake send: URL + payload shape ----------------------------------
$calls = [];
$fake = function (string $url, string $token, array $payload) use (&$calls): array {
    $calls[] = [$url, $token, $payload];
    return ['ok' => true, 'message_id' => 'wamid.test123'];
};
$r = send_whatsapp_message('123456789', 'TOKENXYZ', '919888888888', 'Hello there', $fake);
check('13a fake send ok', $r['ok'], true);
check('13b send URL targets the number id', $calls[0][0], 'https://graph.facebook.com/v21.0/123456789/messages');
check('13c send payload to + body', [$calls[0][2]['to'], $calls[0][2]['text']['body']], ['919888888888', 'Hello there']);

// --- 14. End-to-end flow (as webhook.php does it) ------------------------
// New chat arrives -> greeting sent -> follow-up waits + needs_reply flag.
$conv = find_or_create_conversation($db, $accountId, '919999999999', 'Zoya');
store_message($db, (int)$conv['id'], 'in', 'Hi', dt($now, 0));
$d = decide_reply($db, $accountId, $conv, 'Hi', $now);
if ($d['reply'] !== null) {
    store_message($db, (int)$conv['id'], 'out', $d['reply'], dt($now, 0));
    mark_greeted($db, (int)$conv['id']);
}
store_message($db, (int)$conv['id'], 'in', 'I need help with my order', dt($now, 1));
$conv = existing_conv($db, $accountId, '919999999999');
$d = decide_reply($db, $accountId, $conv, 'I need help with my order', $now + 60);
if ($d['action'] === 'wait') {
    mark_needs_reply($db, (int)$conv['id']);
}
$conv = existing_conv($db, $accountId, '919999999999');
check('14a follow-up not auto-answered', $d['action'], 'wait');
check('14b conversation flagged needs_reply', (int)$conv['needs_reply'], 1);
$cnt = $db->query("SELECT COUNT(*) FROM messages WHERE conversation_id = " . (int)$conv['id'])->fetchColumn();
check('14c three messages stored (in, out, in)', (int)$cnt, 3);

echo "\n$passed passed, $failed failed.\n";
exit($failed === 0 ? 0 : 1);
