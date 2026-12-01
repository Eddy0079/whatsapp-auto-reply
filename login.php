<?php
// login.php — email + password sign-in.
require_once __DIR__ . '/lib.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = db()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    // One generic error either way, so nobody can probe which emails exist.
    if ($row && password_verify($password, $row['password_hash'])) {
        start_session();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$row['id'];
        redirect('dashboard.php');
    }
    $error = 'Email or password is incorrect.';
}

page_header('Log in');
?>
<h1>Log in</h1>
<?php if ($error): ?><div class="flash err"><?= esc($error) ?></div><?php endif; ?>
<div class="card">
  <form method="post" action="login.php">
    <?= csrf_field() ?>
    <label for="email">Email</label>
    <input type="email" id="email" name="email" required value="<?= esc($_POST['email'] ?? '') ?>">
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required>
    <button class="btn" type="submit">Log in</button>
  </form>
  <p class="muted">No account yet? <a href="signup.php">Sign up free</a></p>
</div>
<?php page_footer(); ?>
