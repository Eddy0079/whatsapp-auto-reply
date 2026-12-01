<?php
// webhook.php — Meta WhatsApp webhook (no login, no page chrome).
//
// GET  : Meta verifies the webhook — checks hub.mode=subscribe and that
//        hub.verify_token matches a stored account's token, then echoes
//        hub.challenge.
// POST : Meta delivers incoming messages. For each text message we store it,
//        decide the reply (reply.php), send it via the Graph API, and store
//        the outgoing message. Always answers HTTP 200 quickly.
//
// Notes:
//  - The account is found by phone_number_id in the payload metadata.
//  - If an app_secret is stored for the account, X-Hub-Signature-256 is
//    verified; if it is empty the check is skipped and a note is logged.
//  - Only message bodies' metadata is logged (never the message text itself).
//  - Runs on plain PHP/MySQL: no background process, everything happens
//    on the webhook hit.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/reply.php';

/** Append one line to webhook.log (metadata only, no message bodies). */
function webhook_log(string $msg): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    @file_put_contents(__DIR__ . '/webhook.log', $line, FILE_APPEND);
}

// ---------------------------------------------------------------------------
// GET — webhook verification
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // PHP turns dots in query keys into underscores (hub.mode -> hub_mode).
    $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '';

    if ($mode === 'subscribe' && $token !== '' && $challenge !== '') {
        $stmt = db()->prepare('SELECT id FROM whatsapp_accounts WHERE verify_token = ? AND is_active = 1');
        $stmt->execute([$token]);
        if ($stmt->fetch()) {
            http_response_code(200);
            echo $challenge;
            exit;
        }
    }
    webhook_log('GET verification failed (mode=' . $mode . ').');
    http_response_code(403);
    echo 'Verification failed.';
    exit;
}

// ---------------------------------------------------------------------------
// POST — incoming messages
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo 'Bad JSON.';
    exit;
}

foreach ($data['entry'] ?? [] as $entry) {
    foreach ($entry['changes'] ?? [] as $change) {
        $value = $change['value'] ?? [];
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
        if (!$phoneNumberId) {
            continue;
        }

        $stmt = db()->prepare('SELECT * FROM whatsapp_accounts WHERE phone_number_id = ? AND is_active = 1');
        $stmt->execute([$phoneNumberId]);
        $account = $stmt->fetch();
        if (!$account) {
            webhook_log('No active account for phone_number_id ' . $phoneNumberId . '; ignoring payload.');
            continue;
        }
        $accountId = (int)$account['id'];

        // Signature check (only when an app secret is stored).
        $signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null;
        if (!empty($account['app_secret'])) {
            if (!verify_signature($raw, $signature, $account['app_secret'])) {
                webhook_log('Bad X-Hub-Signature-256 for account ' . $accountId . '; rejecting payload.');
                http_response_code(403);
                echo 'Bad signature.';
                exit;
            }
        } else {
            webhook_log('Account ' . $accountId . ' has no app_secret; signature check skipped.');
        }

        // Contact display names, keyed by phone number.
        $nameByPhone = [];
        foreach ($value['contacts'] ?? [] as $c) {
            $waId = $c['wa_id'] ?? '';
            if ($waId !== '') {
                $nameByPhone[$waId] = $c['profile']['name'] ?? null;
            }
        }

        foreach ($value['messages'] ?? [] as $msg) {
            if (is_group_message($msg)) {
                webhook_log('Skipping group message for account ' . $accountId . '.');
                continue;
            }
            $from = $msg['from'] ?? null;
            if (!$from) {
                continue;
            }
            $type = $msg['type'] ?? '';
            $conv = find_or_create_conversation(db(), $accountId, $from, $nameByPhone[$from] ?? null);
            $convId = (int)$conv['id'];

            if ($type === 'text') {
                $text = $msg['text']['body'] ?? '';
                store_message(db(), $convId, 'in', $text);
                $decision = decide_reply(db(), $accountId, $conv, $text, time());
                if ($decision['reply'] !== null) {
                    $result = send_whatsapp_message($account['phone_number_id'], $account['access_token'], $from, $decision['reply']);
                    if ($result['ok']) {
                        store_message(db(), $convId, 'out', $decision['reply']);
                        mark_greeted(db(), $convId);
                        webhook_log('Account ' . $accountId . ': sent "' . $decision['action'] . '" reply to ' . $from . '.');
                    } else {
                        webhook_log('Account ' . $accountId . ': send failed (' . ($result['error'] ?? 'unknown error') . ').');
                    }
                } elseif ($decision['action'] === 'wait' || $decision['action'] === 'off') {
                    mark_needs_reply(db(), $convId);
                }
            } else {
                // Non-text (image, audio, etc.): store a placeholder so the
                // dashboard shows the activity, but never auto-reply.
                store_message(db(), $convId, 'in', '[' . $type . ' message]');
                mark_needs_reply(db(), $convId);
                webhook_log('Account ' . $accountId . ': non-text (' . $type . ') message from ' . $from . ' stored, no auto-reply.');
            }
        }
    }
}

http_response_code(200);
echo 'OK';
