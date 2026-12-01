<?php
// Reply-decision logic for the WhatsApp Auto-Reply webhook.
//
// The rules (matching what the site owner uses himself):
//  1. NEW conversation (first message ever from this number): reply AT ONCE
//     with the new-chat greeting.
//  2. EXISTING conversation: reply with the old-chat greeting ONLY if
//       a) the owner has not sent any message in this chat within the last
//          reply_delay_minutes minutes, AND
//       b) no greeting has been sent yet in this "thread" (greeted_once = 0).
//  3. Once a greeting (or FAQ reply) has been sent in a thread, further
//     incoming messages are NOT auto-answered — the conversation is marked
//     as needing a reply so the owner can answer from the dashboard.
//     A "thread" ends when the owner replies (from the dashboard): that
//     resets greeted_once, so a later message after the delay may greet again.
//  4. Before any greeting, FAQ rules are checked: if the incoming text
//     contains a keyword (case-insensitive), that rule's reply is sent
//     INSTEAD of the greeting — still respecting rules 2a/2b.
//  5. Group chats are never auto-replied to (the Cloud API is 1:1 anyway;
//     this is a belt-and-braces guard).
//  6. If auto-reply is switched off, nothing is sent; the chat is marked
//     as needing a reply.
//
// These functions work against any PDO handle with the project schema, so
// the same code runs in production (MySQL) and in tests/test_reply_logic.php
// (in-memory SQLite).

require_once __DIR__ . '/config.php';

function default_settings(): array
{
    return [
        'new_chat_greeting' => 'Hi! Thanks for messaging us. How can I help you?',
        'old_chat_greeting' => 'Hi! We are currently offline. How can I help you?',
        'reply_delay_minutes' => 5,
        'auto_reply_on' => 1,
    ];
}

/** Settings for an account, falling back to defaults when no row exists yet. */
function get_settings(PDO $db, int $accountId): array
{
    $stmt = $db->prepare('SELECT new_chat_greeting, old_chat_greeting, reply_delay_minutes, auto_reply_on FROM settings WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $row = $stmt->fetch();
    return $row ? array_merge(default_settings(), $row) : default_settings();
}

/**
 * Find the conversation for a contact, or create it.
 * The returned row carries a '_is_new' flag (true only when just created).
 */
function find_or_create_conversation(PDO $db, int $accountId, string $phone, ?string $name): array
{
    $stmt = $db->prepare('SELECT * FROM conversations WHERE account_id = ? AND contact_phone = ?');
    $stmt->execute([$accountId, $phone]);
    $row = $stmt->fetch();
    if ($row) {
        if ($name !== null && $name !== '' && ($row['contact_name'] ?? '') !== $name) {
            $upd = $db->prepare('UPDATE conversations SET contact_name = ? WHERE id = ?');
            $upd->execute([$name, $row['id']]);
            $row['contact_name'] = $name;
        }
        $row['_is_new'] = false;
        return $row;
    }
    $now = date('Y-m-d H:i:s');
    $ins = $db->prepare('INSERT INTO conversations (account_id, contact_phone, contact_name, last_message_at, greeted_once, needs_reply, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)');
    $ins->execute([$accountId, $phone, $name, $now, $now]);
    $id = (int)$db->lastInsertId();
    return [
        'id' => $id, 'account_id' => $accountId, 'contact_phone' => $phone,
        'contact_name' => $name, 'last_message_at' => $now,
        'greeted_once' => 0, 'needs_reply' => 0, 'created_at' => $now,
        '_is_new' => true,
    ];
}

/** Store a message and bump the conversation's last_message_at. */
function store_message(PDO $db, int $conversationId, string $direction, string $body, ?string $createdAt = null): void
{
    $createdAt = $createdAt ?? date('Y-m-d H:i:s');
    $stmt = $db->prepare('INSERT INTO messages (conversation_id, direction, body, created_at) VALUES (?, ?, ?, ?)');
    $stmt->execute([$conversationId, $direction, $body, $createdAt]);
    $upd = $db->prepare('UPDATE conversations SET last_message_at = ? WHERE id = ?');
    $upd->execute([$createdAt, $conversationId]);
}

/** First FAQ rule whose keyword appears in the text (case-insensitive), or null. */
function find_faq_reply(PDO $db, int $accountId, string $text): ?string
{
    $stmt = $db->prepare('SELECT keyword, reply FROM faq_rules WHERE account_id = ? ORDER BY id ASC');
    $stmt->execute([$accountId]);
    foreach ($stmt->fetchAll() as $rule) {
        $keyword = trim((string)$rule['keyword']);
        if ($keyword !== '' && stripos($text, $keyword) !== false) {
            return $rule['reply'];
        }
    }
    return null;
}

/** Has the owner (or an auto-reply) sent anything in this chat within the delay? */
function owner_replied_recently(PDO $db, int $conversationId, int $delayMinutes, int $now): bool
{
    $stmt = $db->prepare("SELECT MAX(created_at) AS last_out FROM messages WHERE conversation_id = ? AND direction = 'out'");
    $stmt->execute([$conversationId]);
    $last = $stmt->fetchColumn();
    if (!$last) {
        return false;
    }
    $lastTs = strtotime((string)$last);
    if ($lastTs === false) {
        return false;
    }
    return ($now - $lastTs) < ($delayMinutes * 60);
}

/** A greeting/FAQ reply was sent in this thread: no more auto-replies until the owner engages. */
function mark_greeted(PDO $db, int $conversationId): void
{
    $stmt = $db->prepare('UPDATE conversations SET greeted_once = 1, needs_reply = 0 WHERE id = ?');
    $stmt->execute([$conversationId]);
}

/** A message arrived that we did not auto-answer: show it as waiting in the dashboard. */
function mark_needs_reply(PDO $db, int $conversationId): void
{
    $stmt = $db->prepare('UPDATE conversations SET needs_reply = 1 WHERE id = ?');
    $stmt->execute([$conversationId]);
}

/** The owner replied (from the dashboard): the thread is answered, a later message may greet again. */
function mark_owner_replied(PDO $db, int $conversationId): void
{
    $stmt = $db->prepare('UPDATE conversations SET greeted_once = 0, needs_reply = 0 WHERE id = ?');
    $stmt->execute([$conversationId]);
}

/**
 * Decide what to do with an incoming text message.
 * Returns ['action' => 'greet_new'|'greet_old'|'faq'|'wait'|'none'|'off', 'reply' => ?string].
 * The caller (webhook.php) sends the reply when one is returned, then calls
 * mark_greeted(); for 'wait'/'off' it calls mark_needs_reply().
 */
function decide_reply(PDO $db, int $accountId, array $conversation, string $text, int $now): array
{
    $settings = get_settings($db, $accountId);
    if (empty($settings['auto_reply_on'])) {
        return ['action' => 'off', 'reply' => null];
    }
    $faq = find_faq_reply($db, $accountId, $text);
    if (!empty($conversation['_is_new'])) {
        return ['action' => $faq !== null ? 'faq' : 'greet_new', 'reply' => $faq ?? $settings['new_chat_greeting']];
    }
    if (!empty($conversation['greeted_once'])) {
        return ['action' => 'wait', 'reply' => null];
    }
    $delay = (int)$settings['reply_delay_minutes'];
    if ($delay > 0 && owner_replied_recently($db, (int)$conversation['id'], $delay, $now)) {
        return ['action' => 'none', 'reply' => null];
    }
    return ['action' => $faq !== null ? 'faq' : 'greet_old', 'reply' => $faq ?? $settings['old_chat_greeting']];
}

/** True when a webhook message object looks like a group message (never auto-reply). */
function is_group_message(array $message): bool
{
    if (!empty($message['group_id'])) {
        return true;
    }
    if (!empty($message['context']['group_id'])) {
        return true;
    }
    return false;
}

/** Verify Meta's X-Hub-Signature-256 header against the app secret. */
function verify_signature(string $rawBody, ?string $signatureHeader, string $appSecret): bool
{
    if ($signatureHeader === null || $signatureHeader === '') {
        return false;
    }
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);
    return hash_equals($expected, $signatureHeader);
}

// ---------------------------------------------------------------------------
// Graph API helpers (cURL first, file_get_contents fallback).
// ---------------------------------------------------------------------------

function send_whatsapp_message(string $phoneNumberId, string $accessToken, string $to, string $body, ?callable $httpClient = null): array
{
    $url = 'https://graph.facebook.com/' . GRAPH_API_VERSION . '/' . rawurlencode($phoneNumberId) . '/messages';
    $payload = [
        'messaging_product' => 'whatsapp',
        'to' => $to,
        'type' => 'text',
        'text' => ['body' => $body, 'preview_url' => false],
    ];
    if ($httpClient !== null) {
        return $httpClient($url, $accessToken, $payload);
    }
    return graph_api_post($url, $accessToken, $payload);
}

function graph_api_post(string $url, string $accessToken, array $payload): array
{
    $json = json_encode($payload);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return ['ok' => false, 'error' => 'cURL error: ' . $err];
        }
        $decoded = json_decode((string)$response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['messages'][0]['id'])) {
            return ['ok' => true, 'message_id' => $decoded['messages'][0]['id']];
        }
        return ['ok' => false, 'error' => 'Graph API HTTP ' . $httpCode . ': ' . (string)$response];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Authorization: Bearer $accessToken\r\nContent-Type: application/json\r\n",
        'content' => $json,
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($url, false, $ctx);
    if ($response === false) {
        return ['ok' => false, 'error' => 'HTTP request failed'];
    }
    $decoded = json_decode($response, true);
    if (isset($decoded['messages'][0]['id'])) {
        return ['ok' => true, 'message_id' => $decoded['messages'][0]['id']];
    }
    return ['ok' => false, 'error' => 'Graph API error: ' . $response];
}

function graph_api_get(string $url, string $accessToken): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return ['ok' => false, 'error' => 'cURL error: ' . $err];
        }
        $decoded = json_decode((string)$response, true);
        if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded) && !isset($decoded['error'])) {
            return ['ok' => true, 'data' => $decoded];
        }
        return ['ok' => false, 'error' => 'Graph API HTTP ' . $httpCode . ': ' . (string)$response];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "Authorization: Bearer $accessToken\r\n",
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($url, false, $ctx);
    if ($response === false) {
        return ['ok' => false, 'error' => 'HTTP request failed'];
    }
    $decoded = json_decode($response, true);
    if (is_array($decoded) && !isset($decoded['error'])) {
        return ['ok' => true, 'data' => $decoded];
    }
    return ['ok' => false, 'error' => 'Graph API error: ' . $response];
}
