<?php
// TindaTrack checker - read only. Put it in the main TindaSerye folder,
// open http://localhost/TindaSerye/check.php, then DELETE this file.
ob_start();
header('Content-Type: text/plain; charset=utf-8');
$root = __DIR__;

echo "TindaTrack check\n================\n";
echo 'PHP ' . PHP_VERSION . "\nMain folder: $root\n\n";

echo "Files (OK = found where it should be)\n";
$files = [
    'index.php', 'dashboard.php', 'inventory.php', 'utang.php', 'logout.php',
    'php/includes/auth.php', 'php/includes/tinda.php', 'php/config/database.php',
    'php/public/assets/tinda.css', 'php/public/assets/chart.umd.js', 'php/public/assets/bootstrap.min.css',
];
foreach ($files as $f) {
    $p = $root . '/' . $f;
    echo '  ' . str_pad($f, 38) . (is_file($p) ? 'OK (' . filesize($p) . ' bytes)' : 'MISSING') . "\n";
}

echo "\nPages in the wrong folder (should NOT exist)\n";
$bad = 0;
foreach (['index.php', 'dashboard.php', 'inventory.php', 'utang.php', 'logout.php', 'tinda.php'] as $f) {
    foreach (['php/', 'php/public/', 'php/public/assets/', 'php/includes/'] as $d) {
        $ok = ($f === 'tinda.php' && $d === 'php/includes/') || ($f === 'index.php' && $d === 'php/public/');
        if (!$ok && is_file("$root/$d$f")) {
            echo "  FOUND $d$f  <- wrong place\n";
            $bad++;
        }
    }
}
if (!$bad) {
    echo "  none, good\n";
}

echo "\ntinda.php version\n";
$t = $root . '/php/includes/tinda.php';
if (is_file($t)) {
    $c = file_get_contents($t);
    echo '  login fallback : ' . (str_contains($c, 'LOGIN CHECK') ? 'YES' : 'NO  <- OLD FILE, replace it') . "\n";
    echo '  tt_money_db    : ' . (str_contains($c, 'function tt_money_db') ? 'YES' : 'NO  <- OLD FILE, replace it') . "\n";
    echo '  uses your db() : ' . (str_contains($c, '$pdo = db();') ? 'YES' : 'NO  <- OLD FILE, replace it') . "\n";
} else {
    echo "  tinda.php is not in php/includes/\n";
}

echo "\nYour auth.php\n";
try {
    require_once $root . '/php/includes/auth.php';
    echo "  loaded OK\n";
    echo '  is_logged_in() : ' . (function_exists('is_logged_in') ? 'yes' : 'NO') . "\n";
    echo '  require_login(): ' . (function_exists('require_login') ? 'yes' : 'no (the new tinda.php adds it)') . "\n";
    echo '  db()           : ' . (function_exists('db') ? 'yes' : 'NO') . "\n";
} catch (Throwable $e) {
    echo '  ERROR: ' . $e->getMessage() . "\n";
}

echo "\nDatabase\n";
try {
    if (!function_exists('db')) {
        echo "  db() not available\n";
    } else {
        $pdo = db();
        echo '  connected to: ' . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n";
        foreach (['users', 'products', 'stock_movements', 'customers', 'utang_ledger'] as $tb) {
            $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $q->execute([$tb]);
            echo '  table ' . str_pad($tb, 16) . ($q->fetchColumn() ? 'exists' : 'not yet (created on first visit)') . "\n";
        }
    }
} catch (Throwable $e) {
    echo '  ERROR: ' . $e->getMessage() . "\n";
}

echo "\nDone. Delete check.php now.\n";
ob_end_flush();