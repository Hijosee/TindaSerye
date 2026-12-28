<?php
declare(strict_types=1);

/*
 * TindaTrack shared helpers
 * Used by inventory.php, utang.php (and any new page you add).
 *
 * Put this file in:  TindaSerye/php/includes/tinda.php
 *
 * Money rule: the database stores pesos as DECIMAL(10,2); PHP works in whole
 * centavos (PHP 25.50 = 2550) to avoid rounding errors. tt_money_db() converts back.
 */

require_once __DIR__ . '/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/* ------------------------------------------------------------------
 * LOGIN CHECK
 * Your auth.php has is_logged_in(). This adds require_login() if auth.php
 * does not already have one: not logged in -> back to the login page.
 * ------------------------------------------------------------------ */
if (!function_exists('require_login')) {
    function require_login(): void
    {
        $ok = function_exists('is_logged_in')
            ? (bool)is_logged_in()
            : !empty($_SESSION['authenticated']);
        if (!$ok) {
            header('Location: index.php');
            exit;
        }
    }
}

/* ------------------------------------------------------------------
 * DATABASE
 * Uses YOUR db() function (php/config/database.php), so the host, port
 * (4306) and database name (tindaserye_db) are set in one place only.
 * ------------------------------------------------------------------ */

function tt_db(): PDO
{
    $pdo = db();
    if (empty($_SESSION['tt_schema_v2'])) {
        tt_schema($pdo);
        $_SESSION['tt_schema_v2'] = true;
    }
    return $pdo;
}

function tt_has_column(PDO $pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
}

/*
 * Runs once per login session. It never deletes or changes your data:
 *  - makes sure products and stock_movements exist (same as database.sql)
 *  - adds two columns to products: is_active, expiry_date
 *  - creates two new tables: customers, utang_ledger
 */
function tt_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        category VARCHAR(100) NULL,
        unit VARCHAR(40) NOT NULL DEFAULT 'piece',
        cost_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        selling_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        reorder_level INT UNSIGNED NOT NULL DEFAULT 5,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_products_name (name)
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        product_id INT UNSIGNED NOT NULL,
        movement_type ENUM('in','out') NOT NULL,
        quantity INT UNSIGNED NOT NULL,
        note VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_stock_movements_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
        INDEX idx_stock_movements_product_date (product_id, created_at)
    ) ENGINE=InnoDB");

    if (!tt_has_column($pdo, 'products', 'is_active')) {
        $pdo->exec('ALTER TABLE products ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!tt_has_column($pdo, 'products', 'expiry_date')) {
        $pdo->exec('ALTER TABLE products ADD COLUMN expiry_date DATE NULL');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        phone VARCHAR(30) NOT NULL DEFAULT '',
        remarks VARCHAR(255) NOT NULL DEFAULT '',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_customers_name (name)
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS utang_ledger (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        customer_id INT UNSIGNED NOT NULL,
        entry_type ENUM('utang','payment') NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        note VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_utang_ledger_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
        INDEX idx_utang_ledger_customer (customer_id, created_at)
    ) ENGINE=InnoDB");
}

/* ---------------------------- small helpers ---------------------------- */

function tt_e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Money is stored as whole centavos (PHP 25.50 = 2550). */
function tt_peso(int|float|string $centavos): string
{
    return '₱' . number_format(((float)$centavos) / 100, 2);
}

/** centavos -> "25.50" for saving into a DECIMAL(10,2) column. */
function tt_money_db(int $centavos): string
{
    return number_format($centavos / 100, 2, '.', '');
}

/** "25.50", "₱1,200" -> centavos. Returns null if it is not a valid amount. */
function tt_to_centavos(string $v): ?int
{
    $v = trim(str_replace(['₱', 'PHP', 'php', ',', ' '], '', $v));
    if ($v === '' || !is_numeric($v) || (float)$v < 0 || (float)$v > 100000000) {
        return null;
    }
    return (int)round((float)$v * 100);
}

function tt_flash(string $type, string $msg): void
{
    $_SESSION['tt_flash'] = ['type' => $type, 'msg' => $msg];
}

function tt_flash_show(): void
{
    if (empty($_SESSION['tt_flash'])) {
        return;
    }
    $f = $_SESSION['tt_flash'];
    unset($_SESSION['tt_flash']);
    $cls = $f['type'] === 'ok' ? 't-alert ok' : 't-alert err';
    echo '<div class="' . $cls . '">' . tt_e($f['msg']) . '</div>';
}

function tt_redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function tt_csrf_field(): string
{
    if (empty($_SESSION['tt_csrf'])) {
        $_SESSION['tt_csrf'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf" value="' . tt_e($_SESSION['tt_csrf']) . '">';
}

function tt_csrf_check(): void
{
    $ok = !empty($_SESSION['tt_csrf'])
        && isset($_POST['csrf'])
        && hash_equals($_SESSION['tt_csrf'], (string)$_POST['csrf']);
    if (!$ok) {
        http_response_code(400);
        exit('Invalid or expired form. Go back, refresh the page and try again.');
    }
}

/** Stops Excel from running text that starts with = + - @ as a formula. */
function tt_csv_safe(string $s): string
{
    return ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) ? "'" . $s : $s;
}

/* ------------------------- menu under the user name ------------------------- */

/* Opens with a plain <details> element, so it works without JavaScript. */
function tt_account_menu(): void
{
    $me = (string)($_SESSION['username'] ?? 'User');
    $totals = [$me => 0];
    try {
        foreach (db()->query('SELECT username, SUM(amount) AS total FROM admin_withdrawals GROUP BY username ORDER BY username')->fetchAll() as $r) {
            $totals[$r['username']] = (float)$r['total'];
        }
    } catch (PDOException $e) {
        // The table is created the first time withdrawals.php is opened
    }
    ?>
    <style>
        .acct { position: relative; }
        .acct summary { list-style: none; cursor: pointer; }
        .acct summary::-webkit-details-marker { display: none; }
        .acct-pop { position: absolute; right: 0; top: calc(100% + 8px); z-index: 70; width: 270px; max-width: 85vw;
            padding: 16px; background: #fffdf8; color: #201e1a; border: 1px solid #ddd5c5; border-radius: 6px;
            box-shadow: 0 14px 34px rgba(29,43,36,.18); font-size: 14px; }
        .acct-pop small { display: block; margin-bottom: 4px; color: #7a746a; }
        .acct-pop div { display: flex; justify-content: space-between; gap: 12px; padding: 6px 0; border-top: 1px solid #ddd5c5; }
        .acct-pop a { display: block; margin-top: 10px; padding: 9px; text-align: center; text-decoration: none;
            border: 1px solid #ddd5c5; border-radius: 4px; color: #1f5c45; }
        .acct-pop a.out { color: #b4432b !important; }
        .acct-menu { display: none !important; } /* hides the older script-made menu */
    </style>
    <details class="acct">
        <summary class="user-chip">
            <div class="avatar"><?= tt_e(strtoupper(substr($me, 0, 1))) ?></div>
            <span class="user-name"><?= tt_e($me) ?></span>
        </summary>
        <div class="acct-pop">
            <small>Money taken</small>
            <?php foreach ($totals as $name => $total): ?>
                <div><span><?= tt_e((string)$name) ?><?= $name === $me ? ' (you)' : '' ?></span><b>₱<?= number_format((float)$total, 2) ?></b></div>
            <?php endforeach; ?>
            <a href="withdrawals.php">Record or view all</a>
            <a class="out" href="logout.php">Log out</a>
        </div>
    </details>
    <?php
}

/* ------------------------------ page layout ------------------------------ */

function tt_header(string $title, string $active, string $subtitle = ''): void
{
    $username = (string)($_SESSION['username'] ?? 'User');
    $nav = [
        'dashboard' => ['dashboard.php', 'Dashboard', '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>'],
        'inventory' => ['inventory.php', 'Inventory', '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>'],
        'upload'    => ['upload.php', 'Upload sales', '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>'],
        'archive'   => ['archive.php', 'Excel archive', '<rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v12h14V8M10 12h4"/>'],
        'costs'     => ['costs.php', 'Cost prices', '<path d="M20 12l-8 8-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/>'],
        'liquidation' => ['liquidation.php', 'Liquidation', '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>'],
        'backup'    => ['backup.php', 'Backup', '<path d="M12 4v11M7 11l5 5 5-5M4 20h16"/>'],
        'utang'     => ['utang.php', 'Utang', '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= tt_e($title) ?> | TindaTrack</title>
    <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
    <link rel="stylesheet" href="php/public/assets/tinda.css">
    <link rel="stylesheet" href="theme.css?v=4">
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <div class="brand-logo">T</div>
            <div>
                <div class="brand-name">TindaTrack</div>
                <div class="brand-sub">Sari-sari store</div>
            </div>
        </div>
        <div class="nav-label">Menu</div>
        <nav class="menu">
            <?php foreach ($nav as $key => [$href, $label, $icon]): ?>
                <a href="<?= $href ?>" class="<?= $key === $active ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><?= $icon ?></svg>
                    <?= $label ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-foot">
            <a class="logout" href="logout.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
                Log out
            </a>
        </div>
    </aside>

    <main class="main">
        <div class="topbar">
            <div style="display:flex;align-items:center;gap:14px;">
                <button class="menu-btn" id="menuBtn" aria-label="Open menu" type="button">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div>
                    <h1><?= tt_e($title) ?></h1>
                    <?php if ($subtitle !== ''): ?><p><?= tt_e($subtitle) ?></p><?php endif; ?>
                </div>
            </div>
            <?php tt_account_menu(); ?>
        </div>
        <?php tt_flash_show(); ?>
<?php
}

function tt_footer(): void
{
    ?>
    </main>
</div>
<script>
    document.getElementById('menuBtn').addEventListener('click', function () {
        document.getElementById('sidebar').classList.toggle('open');
    });
</script>
</body>
</html>
<?php
}