<?php
// Shared helpers: database, sessions, CSRF protection, auth, page chrome.
// Included by every page except webhook.php (which needs only the DB part
// plus reply.php — it still includes this file, which is harmless).

require_once __DIR__ . '/config.php';

/** PDO connection to MySQL. Dies with a plain message if the DB is unreachable. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            exit('Database connection failed. Check the credentials in config.php (see README.md).');
        }
    }
    return $pdo;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'use_strict_mode' => true,
        ]);
    }
}

/** Per-session CSRF token, created on first use. */
function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . esc(csrf_token()) . '">';
}

/** Abort the request unless the posted CSRF token matches the session one. */
function verify_csrf(): void
{
    start_session();
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || !hash_equals($_SESSION['csrf_token'] ?? '', $sent)) {
        http_response_code(403);
        exit('Invalid CSRF token. Please go back and try again.');
    }
}

function esc(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/** Trim a string to $width chars (like mb_strimwidth), without requiring mbstring. */
function strimwidth(string $s, int $width, string $trimMarker = '…'): string
{
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($s, 0, $width, $trimMarker);
    }
    if (strlen($s) <= $width) {
        return $s;
    }
    return substr($s, 0, max(0, $width - strlen($trimMarker))) . $trimMarker;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function flash(string $type, string $message): void
{
    start_session();
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/** Returns the flash message once, then clears it. */
function get_flash(): ?array
{
    start_session();
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Logged-in user row, or null. */
function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, email, created_at FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    return $user ?: null;
}

/** Redirect to login unless signed in; returns the user row. */
function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    return $user;
}

/** The signed-in user's WhatsApp account row, or null. */
function current_account(int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM whatsapp_accounts WHERE user_id = ?');
    $stmt->execute([$userId]);
    $account = $stmt->fetch();
    return $account ?: null;
}

/** Make sure a settings row exists for an account (defaults come from the table). */
function ensure_settings(int $accountId): void
{
    $stmt = db()->prepare('INSERT IGNORE INTO settings (account_id) VALUES (?)');
    $stmt->execute([$accountId]);
}

// ---------------------------------------------------------------------------
// Page chrome (shared header/footer with one small inline stylesheet, so the
// whole site stays self-contained and mobile-friendly with no dependencies).
// ---------------------------------------------------------------------------

function page_header(string $title, ?array $user = null): void
{
    $flash = get_flash();
    $flashHtml = '';
    if ($flash) {
        $cls = $flash['type'] === 'ok' ? 'ok' : 'err';
        $flashHtml = '<div class="flash ' . $cls . '">' . esc($flash['message']) . '</div>';
    }
    $nav = '<a href="index.php">Home</a>';
    if ($user) {
        $nav .= ' &middot; <a href="dashboard.php">Dashboard</a> &middot; <a href="connect.php">Connect WhatsApp</a> &middot; <a href="logout.php">Log out (' . esc($user['email']) . ')</a>';
    } else {
        $nav .= ' &middot; <a href="login.php">Log in</a> &middot; <a href="signup.php">Sign up</a>';
    }
    echo '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . esc($title) . ' — ' . esc(APP_NAME) . '</title>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1c1c1c;background:#f7f7f5;line-height:1.55}
header{background:#075e54;color:#fff;padding:14px 16px}
header a{color:#fff;text-decoration:none}
header .brand{font-weight:700;font-size:1.1rem}
header nav{font-size:.9rem;margin-top:4px}
.wrap{max-width:760px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #e3e3e0;border-radius:12px;padding:16px;margin:14px 0}
h1{font-size:1.5rem;margin:.2em 0}
h2{font-size:1.15rem;margin:.2em 0}
.btn{display:inline-block;background:#25d366;color:#fff;border:0;border-radius:8px;padding:10px 16px;font-size:1rem;cursor:pointer;text-decoration:none}
.btn.secondary{background:#ece5dd;color:#111}
.btn.danger{background:#dc3545}
.btn.small{padding:6px 10px;font-size:.9rem}
input[type=text],input[type=password],input[type=email],input[type=number],textarea{width:100%;padding:10px;border:1px solid #ccc;border-radius:8px;font-size:1rem;margin:4px 0 12px;font-family:inherit}
label{font-weight:600}
.badge{display:inline-block;background:#ffecb3;border-radius:20px;padding:2px 10px;font-size:.85rem}
.badge.green{background:#d4edda}
.muted{color:#666;font-size:.9rem}
table{width:100%;border-collapse:collapse}
td,th{padding:8px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
.chat{max-height:420px;overflow:auto}
.msg{margin:8px 0;padding:8px 12px;border-radius:10px;max-width:85%;word-wrap:break-word}
.msg.in{background:#fff;border:1px solid #e3e3e0}
.msg.out{background:#dcf8c6;margin-left:auto}
.flash{padding:10px 14px;border-radius:8px;margin:12px 0}
.flash.ok{background:#d4edda}
.flash.err{background:#f8d7da}
code{background:#f1f1f1;padding:2px 5px;border-radius:4px;word-break:break-all}
pre{background:#f1f1f1;padding:10px;border-radius:8px;overflow:auto}
footer{color:#888;font-size:.85rem;text-align:center;padding:20px}
</style>
</head>
<body>
<header><div class="wrap" style="padding:0"><span class="brand">' . esc(APP_NAME) . '</span><nav>' . $nav . '</nav></div></header>
<main class="wrap">
' . $flashHtml;
}

function page_footer(): void
{
    echo '</main>
<footer>' . esc(APP_NAME) . ' — free WhatsApp auto-replies with memory, powered by Meta\'s official WhatsApp Cloud API.<br>© UK14EXPLORER · Made by Devam</footer>
</body>
</html>';
}
