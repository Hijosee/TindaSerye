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
  <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
  <style>
    body {
      min-height: 100vh;
      background: #f3f0fb;
      color: #24213a;
      font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
    }
    .screen {
      min-height: 100vh;
      padding: 28px;
    }
    .brand {
      font-weight: 750;
      color: #33215c;
      font-size: 1.35rem;
    }
    .hero {
      margin: 12vh auto 0;
      max-width: 850px;
      background: white;
      border-radius: 24px;
      padding: 56px;
      box-shadow: 0 20px 70px #37256816;
    }
    .hero h1 {
      font-size: clamp(2rem, 5vw, 3.6rem);
      font-weight: 750;
    }
    .hero p {
      color: #77728a;
      max-width: 560px;
    }
    .modal-backdrop.show {
      opacity: .55;
      backdrop-filter: blur(5px);
      -webkit-backdrop-filter: blur(5px);
    }
    .login-modal {
      display: block;
      background: transparent;
      overflow-y: auto;
    }
    .login-modal .modal-dialog {
      max-width: 440px;
      min-height: calc(100% - 2rem);
      display: flex;
      align-items: center;
      margin: 1rem auto;
    }
    .login-card {
      width: 100%;
      border: 0;
      border-radius: 18px;
      box-shadow: 0 24px 80px #17112655;
    }
    .login-card .card-body {
      padding: 2rem;
    }
    .login-card h1 {
      font-size: 1.6rem;
      font-weight: 700;
    }
    .login-card .form-label {
      font-weight: 600;
    }
  </style>
</head>
<body>
  <main class="screen" aria-hidden="true" inert>
    <div class="container">
      <div class="brand">TindaTrack</div>
      <section class="hero">
        <p class="text-uppercase small fw-bold text-primary">Store inventory</p>
        <h1>Products &amp; stock, in sync.</h1>
        <p>Track products, stock levels, and every movement in one simple place.</p>
        <div class="mt-4">
          <span class="badge text-bg-light p-3 me-2">Inventory</span>
          <span class="badge text-bg-light p-3">Stock ledger</span>
        </div>
      </section>
    </div>
  </main>
  <div class="modal-backdrop fade show" aria-hidden="true"></div>

  <div class="modal fade show login-modal" role="dialog" aria-modal="true" aria-labelledby="login-title" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1">
    <div class="modal-dialog">
      <section class="modal-content card login-card">
        <div class="card-body">
          <div class="small text-uppercase fw-bold text-primary mb-2">TindaTrack</div>
          <h1 id="login-title">Sign in to your account</h1>
          <p class="text-secondary mb-4">Enter your username and password to continue.</p>
          <?php if ($dbError !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
          <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
          <form method="post" action="index.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['login_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="mb-3">
              <label class="form-label" for="username">Username</label>
              <input class="form-control form-control-lg" id="username" name="username" autocomplete="username" required autofocus>
            </div>
            <div class="mb-4">
              <label class="form-label" for="password">Password</label>
              <input class="form-control form-control-lg" type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            <button class="btn btn-primary btn-lg w-100" type="submit">Sign in</button>
          </form>
          <?php if (!$hasUsers): ?>
            <p class="text-center mt-3 mb-0">First time here? <a href="register.php">Create the first account</a></p>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </div>
</body>
</html>
