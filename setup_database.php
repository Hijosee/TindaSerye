<?php
declare(strict_types=1);

require_once __DIR__ . '/php/config/database.php';
require_once __DIR__ . '/php/includes/auth.php';

$message = '';
$error = '';
$accountExists = false;

try {
    // Connect without selecting a database so this page also works on a fresh XAMPP install.
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=4306;charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $sqlFile = __DIR__ . '/php/database.sql';
    $sql = file_get_contents($sqlFile);
    if ($sql === false) {
        throw new RuntimeException('Could not read php/database.sql.');
    }

    // The schema file contains only CREATE DATABASE, USE, and CREATE TABLE statements.
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (explode(';', (string)$sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }

    // Upgrade existing installations without dropping any account data.
    $columns = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetchAll();
    if (!$columns) {
        $pdo->exec("ALTER TABLE users ADD COLUMN role ENUM('admin','user') NOT NULL DEFAULT 'user' AFTER password_hash");
    }

    $pdo->exec('USE `' . str_replace('`', '``', DB_NAME) . '`');
    $accountExists = (bool)$pdo->query('SELECT EXISTS(SELECT 1 FROM users LIMIT 1)')->fetchColumn();
    $message = 'Database is ready.';
} catch (Throwable $ex) {
    $error = 'Setup failed. Make sure MySQL is running and the database credentials in php/config/config.php are correct.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Database setup | TindaTrack</title>
  <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
  <style>body{min-height:100vh;background:#f3f0fb;color:#24213a;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;display:grid;place-items:center;padding:1rem}.card{width:min(100%,520px);border:0;border-radius:18px;box-shadow:0 24px 80px #17112622}.card-body{padding:2rem}h1{font-size:1.6rem;font-weight:700}</style>
</head>
<body>
  <main class="card"><div class="card-body">
    <div class="small text-uppercase fw-bold text-primary mb-2">TindaTrack</div>
    <h1>Database setup</h1>
    <?php if ($error !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <p>For a standard XAMPP install, start MySQL in the XAMPP Control Panel and try again.</p>
    <?php else: ?>
      <div class="alert alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
      <?php if ($accountExists): ?>
        <p>An account already exists. Sign in using its username and password.</p>
        <a class="btn btn-primary w-100" href="index.php">Go to sign in</a>
      <?php else: ?>
        <p>Create two administrator accounts and one regular user account.</p>
        <a class="btn btn-primary w-100" href="setup_accounts.php">Set up accounts</a>
      <?php endif; ?>
    <?php endif; ?>
  </div></main>
</body>
</html>
