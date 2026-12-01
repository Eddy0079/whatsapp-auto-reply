<?php
// signup.php — email + password registration.
require_once __DIR__ . '/lib.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['password_confirm'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'The two passwords do not match.';
    } else {
        $stmt = db()->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = 'An account with this email already exists. Try logging in.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $ins = db()->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
            $ins->execute([$email, $hash]);
            start_session();
            $_SESSION['user_id'] = (int)db()->lastInsertId();
            flash('ok', 'Account created. Now connect your WhatsApp number.');
            redirect('connect.php');
        }
    }
}

page_header('Sign up');
?>
<h1>Sign up — free</h1>
<?php if ($error): ?><div class="flash err"><?= esc($error) ?></div><?php endif; ?>
<div class="card">
  <form method="post" action="signup.php">
    <?= csrf_field() ?>
    <label for="email">Email</label>
    <input type="email" id="email" name="email" required value="<?= esc($_POST['email'] ?? '') ?>">
    <label for="password">Password (at least 8 characters)</label>
    <input type="password" id="password" name="password" required minlength="8">
    <label for="password_confirm">Confirm password</label>
    <input type="password" id="password_confirm" name="password_confirm" required minlength="8">
    <button class="btn" type="submit">Create account</button>
  </form>
  <p class="muted">Already have an account? <a href="login.php">Log in</a></p>
</div>
<?php page_footer(); ?>
