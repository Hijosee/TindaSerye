<?php
declare(strict_types=1);

// Include the authentication and configuration files
require_once __DIR__ . '/php/includes/auth.php';

if (is_logged_in()) {
    // Redirect to the dashboard if the user is already logged in
    header('Location: dashboard.php');
    exit;
}

// Generate a CSRF token if it doesn't already exist
if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

$error = ''; // Error message for login issues
$dbError = ''; // Error message for database connection issues
$pdo = null; // PDO instance
$hasUsers = false; // Flag to check if users exist in the database

try {
    // Connect to the database
    $pdo = db();
    // Check if there are any users in the database
    $hasUsers = (bool)$pdo->query('SELECT EXISTS(SELECT 1 FROM users LIMIT 1)')->fetchColumn();
} catch (PDOException $ex) {
    // Handle database connection errors
    $dbError = 'Cannot connect to the database. Start MySQL and import php/database.sql.';
}

// Handle the login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf'] ?? ''); // CSRF token from the form

    // Validate the CSRF token
    if (!hash_equals($_SESSION['login_csrf'], $csrf)) {
        $error = 'Your session expired. Please try again.';
    } elseif (!$pdo) {
        // Check if the database connection is available
        $error = 'Database is unavailable. Please try again after checking MySQL.';
    } else {
        // Process the login
        $username = trim((string)($_POST['username'] ?? '')); // Get the username from the form
        $stmt = $pdo->prepare('SELECT id, username, password_hash, role FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        // Verify the password
        if ($user && password_verify((string)($_POST['password'] ?? ''), $user['password_hash'])) {
            // Successful login
            session_regenerate_id(true); // Regenerate the session ID for security
            $_SESSION['authenticated'] = true;
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'] ?? 'user';
            unset($_SESSION['login_csrf']); // Remove the CSRF token
            header('Location: dashboard.php'); // Redirect to the dashboard
            exit;
        }

        // If the username or password is incorrect
        $error = 'Incorrect username or password.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in | TindaTrack</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; background: #f3efe6; color: #201e1a; font-family: "Segoe UI", system-ui, sans-serif; }
  .backdrop { min-height: 100vh; display: grid; grid-template-columns: 248px 1fr; filter: blur(4px); user-select: none; }
  .side { background: #1d2b24; }
  .ghost { padding: 40px; display: grid; grid-template-columns: repeat(3, 1fr); grid-template-rows: 90px 300px; gap: 20px; align-content: start; }
  .ghost i { background: #fffdf8; border: 1px solid #ddd5c5; border-radius: 6px; }
  .ghost i:nth-child(4) { grid-column: span 2; }
  .shade { position: fixed; inset: 0; background: rgba(29, 43, 36, .55); }
  .wrap { position: fixed; inset: 0; overflow-y: auto; display: flex; padding: 20px; }
  .card { width: 100%; max-width: 410px; margin: auto; background: #fffdf8; border: 1px solid #ddd5c5; border-radius: 6px;
    overflow: hidden; box-shadow: 0 24px 60px rgba(10, 20, 15, .35); animation: enter .5s ease; }
  @keyframes enter { from { opacity: 0; transform: translateY(16px); } }
  .head { display: flex; align-items: center; gap: 14px; padding: 22px 32px; background: #1d2b24; color: #e9e4d8; }
  .logo { width: 46px; height: 46px; border-radius: 6px; background: #e0a33a; display: grid; place-items: center; }
  .name { font: 22px Georgia, serif; }
  .tag { font-size: 12px; color: #8d9c90; }
  .body { padding: 28px 32px 32px; }
  h1 { margin: 0; font: 400 28px Georgia, serif; }
  .sub { margin: 6px 0 22px; color: #7a746a; font-size: 14px; }
  label { display: block; margin-bottom: 6px; font-size: 13px; font-weight: 600; }
  .field { position: relative; margin-bottom: 16px; }
  input:not([type=hidden]) { width: 100%; padding: 12px 14px; font: 15px inherit; font-family: inherit; background: #fff;
    border: 1px solid #ddd5c5; border-radius: 4px; color: inherit; }
  input:focus { outline: 2px solid #1f5c45; outline-offset: 1px; border-color: #1f5c45; }
  #password { padding-right: 68px; }
  .peek { position: absolute; right: 6px; top: 6px; bottom: 6px; border: 0; background: none; color: #1f5c45;
    font: 600 13px inherit; cursor: pointer; }
  .submit { width: 100%; margin-top: 6px; padding: 13px; border: 0; border-radius: 4px; background: #1f5c45; color: #fff;
    font: 600 15px "Segoe UI", system-ui, sans-serif; cursor: pointer; }
  .submit:hover { background: #174736; }
  .alert { margin-bottom: 16px; padding: 11px 14px; border-radius: 4px; background: #f5e1da; color: #8f301d; font-size: 14px; }
  .first { margin: 16px 0 0; text-align: center; font-size: 14px; }
  .first a { color: #1f5c45; }
  @media (max-width: 700px) { .backdrop { grid-template-columns: 1fr; } .side { display: none; } }
</style>
</head>
<body>
  <!-- Decorative outline of the dashboard behind the sign-in box -->
  <div class="backdrop" aria-hidden="true">
    <div class="side"></div>
    <div class="ghost"><i></i><i></i><i></i><i></i><i></i></div>
  </div>
  <div class="shade"></div>

  <main class="wrap">
    <section class="card" role="dialog" aria-modal="true" aria-labelledby="login-title">
      <div class="head">
        <div class="logo">
          <svg width="36" height="36" viewBox="0 0 40 40" fill="none" stroke="#1d2b24" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M11 9h18l4 8H7z"/><path fill="#1d2b24" d="M7 17a4.33 4.33 0 0 0 8.67 0zM15.67 17a4.33 4.33 0 0 0 8.66 0zM24.33 17a4.33 4.33 0 0 0 8.67 0z"/><path d="M10 22v10h20V22M17 32v-6h6v6"/></svg>
        </div>
        <div><div class="name">TindaTrack</div><div class="tag">Sari-sari store</div></div>
      </div>
      <div class="body">
        <h1 id="login-title">Sign in</h1>
        <p class="sub">Enter your username and password to continue.</p>
        <?php if ($dbError !== ''): ?>
          <div class="alert" role="alert"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
          <div class="alert" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <form method="post" action="index.php">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['login_csrf'], ENT_QUOTES, 'UTF-8') ?>">
          <label for="username">Username</label>
          <div class="field"><input id="username" name="username" autocomplete="username" required autofocus></div>
          <label for="password">Password</label>
          <div class="field">
            <input type="password" id="password" name="password" autocomplete="current-password" required>
            <button type="button" class="peek" id="peek" aria-pressed="false">Show</button>
          </div>
          <button class="submit" type="submit">Sign in</button>
        </form>
        <?php if (!$hasUsers): ?>
          <p class="first">First time here? <a href="register.php">Create the first account</a></p>
        <?php endif; ?>
      </div>
    </section>
  </main>
  <script>
    const peek = document.getElementById('peek'), pass = document.getElementById('password');
    peek.addEventListener('click', () => {
      const show = pass.type === 'password';
      pass.type = show ? 'text' : 'password';
      peek.textContent = show ? 'Hide' : 'Show';
      peek.setAttribute('aria-pressed', show);
    });
  </script>
</body>
</html>