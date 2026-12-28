<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
sales_tables($pdo);
$pdo->exec('CREATE TABLE IF NOT EXISTS admin_withdrawals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT \'\',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$me = (string)($_SESSION['username'] ?? '');
if (empty($_SESSION['money_csrf'])) $_SESSION['money_csrf'] = bin2hex(random_bytes(32));

// Each admin can only add or remove entries under their own login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $me !== ''
    && hash_equals($_SESSION['money_csrf'], (string)($_POST['csrf'] ?? ''))) {
    if (isset($_POST['remove'])) {
        $pdo->prepare('DELETE FROM admin_withdrawals WHERE id = ? AND username = ?')->execute([(int)$_POST['remove'], $me]);
    } else {
        $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_FLOAT);
        if ($amount !== false && $amount >= 0.01 && $amount <= 1000000) {
            $pdo->prepare('INSERT INTO admin_withdrawals (username, amount, note) VALUES (?, ?, ?)')
                ->execute([$me, round($amount, 2), mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255)]);
        }
    }
    header('Location: withdrawals.php');
    exit;
}

$totals = $pdo->query('SELECT username, SUM(amount) FROM admin_withdrawals GROUP BY username ORDER BY username')->fetchAll(PDO::FETCH_KEY_PAIR);
if ($me !== '') $totals += [$me => 0];
$rows = $pdo->query('SELECT * FROM admin_withdrawals ORDER BY id DESC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC);

// Data for the menu in the top right corner
if (isset($_GET['json'])) {
    header('Content-Type: application/json');
    $mine = array_slice(array_values(array_filter($rows, static fn(array $r): bool => $r['username'] === $me)), 0, 5);
    echo json_encode([
        'me' => $me,
        'totals' => array_map('floatval', $totals),
        'recent' => array_map(static fn(array $r): array => [
            'date' => date('M j', strtotime($r['created_at'])), 'amount' => (float)$r['amount'], 'note' => $r['note']], $mine),
    ]);
    exit;
}

$p = $pdo->query('SELECT SUM(amount - quantity * ' . SALE_COST . ') AS profit, COUNT(*) - COUNT(' . SALE_COST . ') AS missing FROM sales')->fetch(PDO::FETCH_ASSOC);
$profit = (int)$p['missing'] === 0 && $p['profit'] !== null ? (float)$p['profit'] : null;
$taken = (float)array_sum($totals);
$money = static fn(float $n): string => ($n < 0 ? '−' : '') . '₱' . number_format(abs($n), 2);

tt_header('Money taken', 'money', 'What each admin took from the store');
theme_extras();
?>

<section class="grid stats" style="grid-template-columns:repeat(3,1fr)">
    <div class="panel"><div class="stat-label">Total profit</div><div class="stat-value"><?= $profit === null ? '—' : $money($profit) ?></div></div>
    <div class="panel"><div class="stat-label">Taken by admins</div><div class="stat-value"><?= $money($taken) ?></div></div>
    <div class="panel"><div class="stat-label">Profit left</div><div class="stat-value"><?= $profit === null ? '—' : $money($profit - $taken) ?></div></div>
</section>
<?php if ($profit === null): ?><p>Profit appears once every item sold has a cost. <a href="costs.php">Add cost prices</a></p><?php endif; ?>

<section class="grid stats" style="grid-template-columns:repeat(<?= max(1, count($totals)) ?>,1fr);margin-top:20px">
    <?php foreach ($totals as $name => $sum): ?>
    <div class="panel"><div class="stat-label"><?= tt_e((string)$name) ?><?= $name === $me ? ' (you)' : '' ?></div><div class="stat-value"><?= $money((float)$sum) ?></div></div>
    <?php endforeach; ?>
</section>

<div class="panel" style="margin:20px 0">
    <form method="post" action="withdrawals.php" class="t-toolbar" style="margin:0" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= $_SESSION['money_csrf'] ?>">
        <input class="t-input" type="number" name="amount" step="0.01" min="0.01" max="1000000" placeholder="Amount ₱" required>
        <input class="t-input" name="note" maxlength="255" placeholder="What for? (optional)" style="flex:1;min-width:200px">
        <button class="t-btn primary" type="submit">Record what I took</button>
    </form>
</div>

<div class="panel">
    <div class="t-wrap">
        <table class="t-table">
            <thead><tr><th>Date</th><th>Admin</th><th class="t-num">Amount</th><th>Note</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="5" class="t-empty">Nothing recorded yet.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= date('M j, Y g:i a', strtotime($r['created_at'])) ?></td>
                    <td><?= tt_e($r['username']) ?></td>
                    <td class="t-num"><b><?= $money((float)$r['amount']) ?></b></td>
                    <td><?= tt_e($r['note'] ?: '—') ?></td>
                    <td class="t-num">
                        <?php if ($r['username'] === $me): ?>
                        <form method="post" action="withdrawals.php" onsubmit="return confirm('Remove this entry?')">
                            <input type="hidden" name="csrf" value="<?= $_SESSION['money_csrf'] ?>">
                            <button class="t-btn sm danger" name="remove" value="<?= (int)$r['id'] ?>">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php tt_footer(); ?>