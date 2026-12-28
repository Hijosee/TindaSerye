<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
sales_tables($pdo);
$pdo->exec('CREATE TABLE IF NOT EXISTS store_expenses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    spent_on DATE NOT NULL,
    kind ENUM(\'restock\',\'expense\') NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT \'\',
    username VARCHAR(80) NOT NULL DEFAULT \'\'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$pdo->exec('CREATE TABLE IF NOT EXISTS liquidations (
    view VARCHAR(5) NOT NULL,
    start_date DATE NOT NULL,
    start_cash DECIMAL(10,2) NOT NULL DEFAULT 0,
    counted_cash DECIMAL(10,2) NULL,
    with_utang TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (view, start_date)
) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS admin_withdrawals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT \'\',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// Which week or month is on screen
$view = ($_REQUEST['view'] ?? '') === 'month' ? 'month' : 'week';
$startOf = static fn(string $d): string => (new DateTimeImmutable($d))
    ->modify($view === 'month' ? 'first day of this month' : 'monday this week')->format('Y-m-d');
$today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
$dates = $pdo->query('SELECT sale_date FROM sales UNION SELECT spent_on FROM store_expenses
    UNION SELECT DATE(created_at) FROM admin_withdrawals')->fetchAll(PDO::FETCH_COLUMN);
$periods = array_unique(array_map($startOf, array_merge($dates, [$today])));
rsort($periods);
$latestSale = $pdo->query('SELECT MAX(sale_date) FROM sales')->fetchColumn();
$asked = (string)($_REQUEST['period'] ?? '');
$start = in_array($asked, $periods, true) ? $asked : $startOf($latestSale ?: $today);
$end = (new DateTimeImmutable($start))->modify($view === 'month' ? 'last day of this month' : '+6 days')->format('Y-m-d');
$back = "liquidation.php?view=$view&period=$start";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tt_csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'expense') {
        $amount = tt_to_centavos((string)($_POST['amount'] ?? ''));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)($_POST['spent_on'] ?? ''));
        if (!$amount || !$date) {
            tt_flash('err', 'Enter a date and an amount.');
        } else {
            $day = $date->format('Y-m-d');
            $pdo->prepare('INSERT INTO store_expenses (spent_on, kind, amount, note, username) VALUES (?,?,?,?,?)')->execute([
                $day, ($_POST['kind'] ?? '') === 'expense' ? 'expense' : 'restock', tt_money_db($amount),
                mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255), (string)($_SESSION['username'] ?? '')]);
            $back = "liquidation.php?view=$view&period=" . $startOf($day);
            tt_flash('ok', 'Recorded.');
        }
    } elseif ($action === 'delete') {
        $pdo->prepare('DELETE FROM store_expenses WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
        tt_flash('ok', 'Entry deleted.');
    } elseif ($action === 'cash') {
        $startCash = tt_to_centavos((string)($_POST['start_cash'] ?? '')) ?? 0;
        $counted = tt_to_centavos((string)($_POST['counted_cash'] ?? ''));
        $pdo->prepare('REPLACE INTO liquidations (view, start_date, start_cash, counted_cash, with_utang) VALUES (?,?,?,?,?)')
            ->execute([$view, $start, tt_money_db($startCash), $counted === null ? null : tt_money_db($counted), isset($_POST['with_utang']) ? 1 : 0]);
        tt_flash('ok', 'Cash saved.');
    }
    tt_redirect($back);
}

$sum = static function (string $sql) use ($pdo, $start, $end): float {
    $q = $pdo->prepare($sql);
    $q->execute([$start, $end]);
    return (float)$q->fetchColumn();
};
$saved = $pdo->prepare('SELECT * FROM liquidations WHERE view = ? AND start_date = ?');
$saved->execute([$view, $start]);
$cash = $saved->fetch(PDO::FETCH_ASSOC) ?: ['start_cash' => 0, 'counted_cash' => null, 'with_utang' => 0];

$sales = $sum('SELECT SUM(amount) FROM sales WHERE sale_date BETWEEN ? AND ?');
$paid = $sum("SELECT SUM(amount) FROM utang_ledger WHERE entry_type = 'payment' AND DATE(created_at) BETWEEN ? AND ?");
$lent = $sum("SELECT SUM(amount) FROM utang_ledger WHERE entry_type = 'utang' AND DATE(created_at) BETWEEN ? AND ?");
$restock = $sum("SELECT SUM(amount) FROM store_expenses WHERE kind = 'restock' AND spent_on BETWEEN ? AND ?");
$other = $sum("SELECT SUM(amount) FROM store_expenses WHERE kind = 'expense' AND spent_on BETWEEN ? AND ?");
$q = $pdo->prepare('SELECT username, SUM(amount) FROM admin_withdrawals WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY username');
$q->execute([$start, $end]);
$taken = $q->fetchAll(PDO::FETCH_KEY_PAIR);
$q = $pdo->prepare('SELECT * FROM store_expenses WHERE spent_on BETWEEN ? AND ? ORDER BY spent_on, id');
$q->execute([$start, $end]);
$entries = $q->fetchAll(PDO::FETCH_ASSOC);

$withUtang = (int)$cash['with_utang'] === 1;
$expected = (float)$cash['start_cash'] + $sales + $paid - ($withUtang ? $lent : 0) - $restock - $other - (float)array_sum($taken);
$counted = $cash['counted_cash'] === null ? null : (float)$cash['counted_cash'];
$difference = $counted === null ? null : round($counted - $expected, 2);

$money = static fn(float $n): string => ($n < 0 ? '−' : '') . '₱' . number_format(abs($n), 2);
$label = static function (string $d) use ($view): string {
    $x = new DateTimeImmutable($d);
    return $view === 'month' ? $x->format('F Y') : $x->format('M j') . ' to ' . $x->modify('+6 days')->format('M j, Y');
};

$lines = [['Cash at the start', (float)$cash['start_cash']], ['Sales from Excel', $sales], ['Utang paid back', $paid]];
if ($withUtang) $lines[] = ['Less: new utang (not yet paid)', -$lent];
$lines[] = ['Less: restocking', -$restock];
$lines[] = ['Less: other expenses', -$other];
foreach ($taken as $name => $amount) $lines[] = ["Less: taken by $name", -(float)$amount];

tt_header('Liquidation', 'liquidation', 'Where the store money went');
theme_extras();
?>
<style>
@media print { .sidebar, .user-chip, .acct, .menu-btn, .no-print, .t-alert { display: none !important; }
    body { background: #fff !important; } .panel { border: 0 !important; padding: 0 !important; } }
</style>

<div class="t-toolbar no-print">
    <form method="get" action="liquidation.php">
        <select class="t-select" name="view" onchange="this.form.period.value=''; this.form.submit()">
            <option value="week" <?= $view === 'week' ? 'selected' : '' ?>>By week</option>
            <option value="month" <?= $view === 'month' ? 'selected' : '' ?>>By month</option>
        </select>
        <select class="t-select" name="period" onchange="this.form.submit()">
            <option value="" hidden></option>
            <?php foreach ($periods as $p): ?><option value="<?= $p ?>" <?= $p === $start ? 'selected' : '' ?>><?= $label($p) ?></option><?php endforeach; ?>
        </select>
    </form>
    <span class="t-spacer"></span>
    <button class="t-btn primary" type="button" onclick="window.print()">Print</button>
</div>

<div class="panel" style="margin-bottom:20px">
    <h2 class="panel-title">Liquidation: <?= $label($start) ?></h2>
    <table class="t-table">
        <tbody>
        <?php foreach ($lines as [$name, $value]): ?>
            <tr><td><?= tt_e($name) ?></td><td class="t-num"><?= $money($value) ?></td></tr>
        <?php endforeach; ?>
            <tr><td><b>Money that should be on hand</b></td><td class="t-num"><b><?= $money($expected) ?></b></td></tr>
            <tr><td>Cash you counted</td><td class="t-num"><?= $counted === null ? '—' : $money($counted) ?></td></tr>
            <tr><td><b><?= $difference === null ? 'Difference' : ($difference < 0 ? 'Short' : ($difference > 0 ? 'Over' : 'Balanced')) ?></b></td>
                <td class="t-num"><b style="<?= $difference !== null && $difference < 0 ? 'color:#b4432b' : '' ?>"><?= $difference === null ? '—' : $money(abs($difference)) ?></b></td></tr>
        </tbody>
    </table>
</div>

<div class="panel no-print" style="margin-bottom:20px">
    <h2 class="panel-title">Count your cash</h2>
    <form method="post" action="liquidation.php" class="t-toolbar" style="margin:0" autocomplete="off">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="cash">
        <input type="hidden" name="view" value="<?= $view ?>"><input type="hidden" name="period" value="<?= $start ?>">
        <label>Cash at the start <input class="t-input" type="number" step="0.01" min="0" name="start_cash" value="<?= tt_e((string)$cash['start_cash']) ?>"></label>
        <label>Cash counted now <input class="t-input" type="number" step="0.01" min="0" name="counted_cash" value="<?= tt_e((string)($cash['counted_cash'] ?? '')) ?>"></label>
        <label><input type="checkbox" name="with_utang" <?= $withUtang ? 'checked' : '' ?>> My Excel sales include unpaid utang</label>
        <button class="t-btn primary" type="submit">Save</button>
    </form>
</div>

<div class="panel">
    <h2 class="panel-title">Restocking and expenses</h2>
    <form method="post" action="liquidation.php" class="t-toolbar no-print" autocomplete="off">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="expense">
        <input type="hidden" name="view" value="<?= $view ?>"><input type="hidden" name="period" value="<?= $start ?>">
        <input class="t-input" type="date" name="spent_on" required value="<?= $today >= $start && $today <= $end ? $today : $start ?>">
        <select class="t-select" name="kind"><option value="restock">Restocking</option><option value="expense">Other expense</option></select>
        <input class="t-input" type="number" name="amount" step="0.01" min="0.01" placeholder="Amount ₱" required>
        <input class="t-input" name="note" maxlength="255" placeholder="What was it?" style="flex:1;min-width:160px">
        <button class="t-btn primary" type="submit">Add</button>
    </form>
    <table class="t-table">
        <thead><tr><th>Date</th><th>Type</th><th>Note</th><th class="t-num">Amount</th><th class="no-print"></th></tr></thead>
        <tbody>
        <?php if (!$entries): ?><tr><td colspan="5" class="t-empty">Nothing recorded for this period.</td></tr><?php endif; ?>
        <?php foreach ($entries as $x): ?>
            <tr>
                <td><?= date('M j', strtotime($x['spent_on'])) ?></td>
                <td><?= $x['kind'] === 'restock' ? 'Restocking' : 'Expense' ?></td>
                <td><?= tt_e($x['note'] ?: '—') ?></td>
                <td class="t-num"><?= $money((float)$x['amount']) ?></td>
                <td class="t-num no-print">
                    <form method="post" action="liquidation.php" onsubmit="return confirm('Delete this entry?')">
                        <?= tt_csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
                        <input type="hidden" name="view" value="<?= $view ?>"><input type="hidden" name="period" value="<?= $start ?>">
                        <button class="t-btn sm danger" type="submit">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php tt_footer(); ?>