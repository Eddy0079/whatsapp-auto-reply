<?php
// index.php — public landing page.
require_once __DIR__ . '/lib.php';

$user = current_user();
page_header('Free WhatsApp auto-replies with memory', $user);
?>
<h1>Your WhatsApp replies itself — even while you sleep.</h1>
<p>Connect your WhatsApp Business number and this site answers new chats instantly, greets old chats when you have been away, and remembers every past conversation — so replies feel personal, not robotic.</p>

<div class="card">
  <h2>What it does</h2>
  <ul>
    <li><strong>New chats</strong> get an instant greeting the moment they message you.</li>
    <li><strong>Old chats</strong> get a greeting only if you have not replied within a few minutes (you choose how many).</li>
    <li><strong>Follow-ups</strong> are never auto-answered — they show up in your dashboard as <em>waiting for you</em>, so you stay in control.</li>
    <li><strong>Keyword replies:</strong> teach it answers — if a message contains "price", it replies with your price list automatically.</li>
    <li><strong>Memory:</strong> every message is stored, so you can open any chat and see the full history.</li>
  </ul>
</div>

<div class="card">
  <h2>It really is free</h2>
  <ul>
    <li>Hosting is free (this site runs on free hosting).</li>
    <li>Meta gives every WhatsApp Business number <strong>1,000 free conversations a month</strong>. After that, Meta charges a small per-chat fee — this site simply pauses replies past the limit instead of spending your money.</li>
    <li>Smart replies are <strong>keyword-based</strong> — no paid AI service is needed at all.</li>
    <li>Each person who signs up connects their own number, so nobody pays for anyone else's chats.</li>
  </ul>
</div>

<div class="card">
  <h2>How it works — 3 steps</h2>
  <ol>
    <li><strong>Sign up</strong> — just an email and password.</li>
    <li><strong>Connect your number</strong> — create a free Meta developer account, add the WhatsApp product, and paste your Phone Number ID and access token here. We show you the exact webhook URL to paste into Meta.</li>
    <li><strong>Set your greetings</strong> — write what new and old chats should hear, add keyword replies, and you are done. Messages start flowing automatically.</li>
  </ol>
</div>

<div class="card">
  <h2>⚠️ Read this before connecting a number</h2>
  <p>Connecting a number to Meta's Cloud API <strong>moves it off the WhatsApp phone app</strong> — the number can no longer be used in the app while it is connected here. Use Meta's free test number first, or a spare number, until you are sure this is what you want.</p>
</div>

<p>
  <?php if ($user): ?>
    <a class="btn" href="dashboard.php">Go to your dashboard →</a>
  <?php else: ?>
    <a class="btn" href="signup.php">Sign up free</a>
    &nbsp;<a class="btn secondary" href="login.php">Log in</a>
  <?php endif; ?>
</p>

<?php page_footer(); ?>
