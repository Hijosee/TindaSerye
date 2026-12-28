<?php
declare(strict_types=1);
require_once __DIR__ . '/php/includes/config.php';
require_once __DIR__ . '/php/includes/auth.php';

if (is_logged_in()) {
    header('Location: dashboard.php');
    exit;
}
if (empty($_SESSION['register_csrf'])) $_SESSION['register_csrf'] = bin2hex(random_bytes(32));
$error = '';
$pdo = null;
$dbAvailable = false;
$hasUsers = false;
try {
    $pdo = db();
    $dbAvailable = true;
    $hasUsers = (bool)$pdo->query('SELECT EXISTS(SELECT 1 FROM users LIMIT 1)')->fetchColumn();
} catch (PDOException $ex) {
    $error = 'Cannot connect to the database. Start MySQL and import php/database.sql.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    if (!hash_equals($_SESSION['register_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Your session expired. Please try again.';
    } elseif ($hasUsers) {
        $error = 'An account already exists. Please sign in.';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $username)) {
            $error = 'Username must be 3–80 characters and use letters, numbers, dots, underscores, or hyphens.';
        } elseif (strlen($password) < 10) {
            $error = 'Use a password with at least 10 characters.';
        } elseif ($password !== $confirm) {
            $error = 'The passwords do not match.';
        } else {
            // Lock the empty account table during setup so concurrent requests cannot create extra accounts.
            try {
                $pdo->beginTransaction();
                $pdo->query('SELECT id FROM users FOR UPDATE');
                if ((bool)$pdo->query('SELECT EXISTS(SELECT 1 FROM users LIMIT 1)')->fetchColumn()) {
                    $pdo->rollBack();
                    $error = 'An account already exists. Please sign in.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)');
                    $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
                    $userId = (int)$pdo->lastInsertId();
                    $pdo->commit();
                    session_regenerate_id(true);
                    $_SESSION['authenticated'] = true;
                    $_SESSION['user_id'] = $userId;
                    $_SESSION['username'] = $username;
                    unset($_SESSION['register_csrf']);
                    header('Location: dashboard.php');
                    exit;
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Could not create the account. Check the username and try again.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Create account | TindaTrack</title>
  <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
  <style>body{min-height:100vh;background:#f3f0fb;color:#24213a;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}.screen{position:relative;z-index:1;min-height:100vh;display:grid;place-items:center;padding:1rem}.modal-backdrop{position:fixed;z-index:0;inset:0;background:#171126;opacity:.55;backdrop-filter:blur(5px);-webkit-backdrop-filter:blur(5px);pointer-events:none}.account-modal{position:relative;z-index:1;width:min(100%,440px);border:0;border-radius:18px;box-shadow:0 24px 80px #17112655}.card-body{padding:2rem}h1{font-size:1.6rem;font-weight:700}.form-label{font-weight:600}</style>
</head>
<body>
  <div class="modal-backdrop" aria-hidden="true"></div>
  <main class="screen"><section class="modal-content card account-modal" role="dialog" aria-modal="true" aria-labelledby="register-title"><div class="card-body">
    <div class="small text-uppercase fw-bold text-primary mb-2">TindaTrack</div>
    <h1 id="register-title">Create your account</h1>
    <p class="text-secondary mb-4">Set up the first account to access your inventory. Your password is saved as a secure hash.</p>
    <?php if ($error !== ''): ?><div class="alert alert-<?= $dbAvailable ? 'danger' : 'warning' ?>" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if (!$dbAvailable): ?><a class="btn btn-primary w-100" href="setup_database.php">Set up database</a>
    <?php elseif ($hasUsers): ?><div class="alert alert-info">An account is already set up. Please sign in.</div><a class="btn btn-primary w-100" href="index.php">Go to sign in</a>
    <?php else: ?>
    <form method="post" action="register.php">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['register_csrf'], ENT_QUOTES, 'UTF-8') ?>">
      <div class="mb-3"><label class="form-label" for="username">Username</label><input class="form-control form-control-lg" id="username" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]+" autocomplete="username" required autofocus></div>
      <div class="mb-3"><label class="form-label" for="password">Password</label><input class="form-control form-control-lg" type="password" id="password" name="password" minlength="10" autocomplete="new-password" required><div class="form-text">At least 10 characters.</div></div>
      <div class="mb-4"><label class="form-label" for="confirm_password">Confirm password</label><input class="form-control form-control-lg" type="password" id="confirm_password" name="confirm_password" minlength="10" autocomplete="new-password" required></div>
      <button class="btn btn-primary btn-lg w-100" type="submit">Create account</button>
    </form>
    <?php endif; ?>
    <p class="text-center mt-3 mb-0"><a href="index.php">Back to sign in</a></p>
  </div></section></main>
</body>
</html>
