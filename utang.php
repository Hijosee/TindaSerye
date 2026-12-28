<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();

/* Balance = all utang minus all payments, calculated from the ledger. */
const BAL_SQL = "ROUND(COALESCE(SUM(CASE WHEN l.entry_type = 'utang' THEN l.amount ELSE -l.amount END), 0) * 100)";

function ut_balance(PDO $pdo, int $customerId): int
{
    $st = $pdo->prepare('SELECT ' . BAL_SQL . ' FROM utang_ledger l WHERE l.customer_id = ?');
    $st->execute([$customerId]);
    return (int)$st->fetchColumn();
}

/* ----------------------------- actions (POST) ----------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tt_csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id      = (int)($_POST['id'] ?? 0);
        $name    = trim((string)($_POST['name'] ?? ''));
        $phone   = mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 30);
        $remarks = mb_substr(trim((string)($_POST['remarks'] ?? '')), 0, 255);

        if ($name === '' || mb_strlen($name) > 120) {
            tt_flash('err', 'Enter the customer name.');
            tt_redirect('utang.php' . ($id ? '?edit=' . $id : ''));
        }
        if ($id > 0) {
            $pdo->prepare('UPDATE customers SET name=?, phone=?, remarks=? WHERE id=?')->execute([$name, $phone, $remarks, $id]);
            tt_flash('ok', "Saved changes to $name.");
        } else {
            $pdo->prepare('INSERT INTO customers (name, phone, remarks) VALUES (?,?,?)')->execute([$name, $phone, $remarks]);
            tt_flash('ok', "Added $name.");
        }
        tt_redirect('utang.php');
    }

    if ($action === 'entry') {
        $id     = (int)($_POST['id'] ?? 0);
        $type   = ($_POST['type'] ?? '') === 'payment' ? 'payment' : 'utang';
        $amount = tt_to_centavos((string)($_POST['amount'] ?? ''));
        $note   = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
        $back   = (int)($_POST['view'] ?? 0) === 1 ? 'utang.php?customer=' . $id : 'utang.php';

        $exists = $pdo->prepare('SELECT COUNT(*) FROM customers WHERE id = ? AND is_active = 1');
        $exists->execute([$id]);

        if (!$exists->fetchColumn()) {
            tt_flash('err', 'Customer not found.');
        } elseif ($amount === null || $amount < 1) {
            tt_flash('err', 'Enter an amount greater than 0.');
        } elseif ($type === 'payment' && $amount > ut_balance($pdo, $id)) {
            tt_flash('err', 'That payment is more than the balance of ' . tt_peso(ut_balance($pdo, $id)) . '.');
        } else {
            $pdo->prepare('INSERT INTO utang_ledger (customer_id, entry_type, amount, note) VALUES (?,?,?,?)')->execute([$id, $type, tt_money_db($amount), $note]);
            tt_flash('ok', ($type === 'payment' ? 'Payment of ' : 'Utang of ') . tt_peso($amount) . ' recorded.');
        }
        tt_redirect($back);
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (ut_balance($pdo, $id) !== 0) {
            tt_flash('err', 'This customer still has a balance. Record the payment first.');
        } else {
            $pdo->prepare('UPDATE customers SET is_active = 0 WHERE id = ?')->execute([$id]);
            tt_flash('ok', 'Customer removed from the list.');
        }
        tt_redirect('utang.php');
    }

    tt_redirect('utang.php');
}

/* -------------------------------- page data -------------------------------- */

$view = null;
if (isset($_GET['customer'])) {
    $st = $pdo->prepare('SELECT c.*, ' . BAL_SQL . ' AS balance FROM customers c LEFT JOIN utang_ledger l ON l.customer_id = c.id WHERE c.id = ? AND c.is_active = 1 GROUP BY c.id');
    $st->execute([(int)$_GET['customer']]);
    $view = $st->fetch() ?: null;
}

if ($view) {
    $st = $pdo->prepare('SELECT entry_type, ROUND(amount * 100) AS amount, note, created_at FROM utang_ledger WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 200');
    $st->execute([(int)$view['id']]);
    $history = $st->fetchAll();

    tt_header($view['name'], 'utang', 'Utang history');
    theme_extras();
    ?>
    <div class="t-toolbar">
        <a class="t-btn" href="utang.php">← Back to all customers</a>
    </div>

    <section class="grid stats" style="grid-template-columns:repeat(3,1fr)">
        <div class="panel stat">
            <div class="stat-icon <?= (int)$view['balance'] > 0 ? 'i-red' : 'i-green' ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg></div>
            <div><div class="stat-label">Current balance</div><div class="stat-value"><?= tt_peso((int)$view['balance']) ?></div></div>
        </div>
        <div class="panel" style="grid-column: span 2">
            <div class="stat-label">Phone</div>
            <div style="font-weight:600;margin-bottom:8px"><?= tt_e($view['phone'] ?: 'Not set') ?></div>
            <div class="stat-label">Remarks</div>
            <div style="font-weight:500"><?= tt_e($view['remarks'] ?: 'No remarks') ?></div>
        </div>
    </section>

    <div class="panel" style="margin-bottom:20px">
        <h2 class="panel-title" style="margin-bottom:12px">Record utang or payment</h2>
        <form method="post" action="utang.php" class="t-toolbar" style="margin-bottom:0" autocomplete="off">
            <?= tt_csrf_field() ?>
            <input type="hidden" name="action" value="entry">
            <input type="hidden" name="id" value="<?= (int)$view['id'] ?>">
            <input type="hidden" name="view" value="1">
            <select class="t-select" name="type">
                <option value="utang">Utang (took items)</option>
                <option value="payment">Payment</option>
            </select>
            <input class="t-input" name="amount" inputmode="decimal" placeholder="Amount ₱" required style="width:130px">
            <input class="t-input" name="note" maxlength="255" placeholder="Remark (optional)" style="flex:1;min-width:200px">
            <button class="t-btn primary" type="submit">Save</button>
        </form>
    </div>

    <div class="panel">
        <h2 class="panel-title" style="margin-bottom:12px">History</h2>
        <div class="t-wrap">
            <table class="t-table">
                <thead><tr><th>Date</th><th>Type</th><th class="t-num">Amount</th><th>Remark</th></tr></thead>
                <tbody>
                <?php if (!$history): ?>
                    <tr><td colspan="4" class="t-empty">No entries yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($history as $h): ?>
                    <tr>
                        <td class="t-muted"><?= tt_e(date('M j, Y g:i A', strtotime((string)$h['created_at']))) ?></td>
                        <td><span class="t-badge <?= $h['entry_type'] === 'utang' ? 'red' : 'green' ?>"><?= $h['entry_type'] === 'utang' ? 'Utang' : 'Payment' ?></span></td>
                        <td class="t-num"><b><?= ($h['entry_type'] === 'utang' ? '+' : '−') . tt_peso($h['amount']) ?></b></td>
                        <td><?= tt_e($h['note'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    tt_footer();
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$sql = 'SELECT c.*, ' . BAL_SQL . ' AS balance FROM customers c LEFT JOIN utang_ledger l ON l.customer_id = c.id WHERE c.is_active = 1';
$args = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $sql .= ' AND (c.name LIKE ? OR c.phone LIKE ? OR c.remarks LIKE ?)';
    $args = [$like, $like, $like];
}
$sql .= ' GROUP BY c.id ORDER BY balance DESC, c.name';
$st = $pdo->prepare($sql);
$st->execute($args);
$list = $st->fetchAll();

$tot = $pdo->query('SELECT ' . BAL_SQL . ' FROM utang_ledger l JOIN customers c ON c.id = l.customer_id AND c.is_active = 1')->fetchColumn();
$owing = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT c.id FROM customers c JOIN utang_ledger l ON l.customer_id = c.id WHERE c.is_active = 1 GROUP BY c.id HAVING " . BAL_SQL . " > 0) t")->fetchColumn();
$custCount = (int)$pdo->query('SELECT COUNT(*) FROM customers WHERE is_active = 1')->fetchColumn();

$edit = null;
if (isset($_GET['edit'])) {
    $st = $pdo->prepare('SELECT * FROM customers WHERE id = ? AND is_active = 1');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
}

tt_header('Utang', 'utang', 'Customer balances and remarks');
theme_extras();
?>

<section class="grid stats" style="grid-template-columns:repeat(3,1fr)">
    <div class="panel stat">
        <div class="stat-icon i-red"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg></div>
        <div><div class="stat-label">Total utang</div><div class="stat-value"><?= tt_peso((int)$tot) ?></div></div>
    </div>
    <div class="panel stat">
        <div class="stat-icon i-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div>
        <div><div class="stat-label">Customers with balance</div><div class="stat-value"><?= $owing ?></div></div>
    </div>
    <div class="panel stat">
        <div class="stat-icon i-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></div>
        <div><div class="stat-label">Customers</div><div class="stat-value"><?= $custCount ?></div></div>
    </div>
</section>

<details class="panel t-details" <?= $edit ? 'open' : '' ?>>
    <summary><?= $edit ? 'Edit customer: ' . tt_e($edit['name']) : 'Add a customer' ?></summary>
    <div class="t-body">
        <form method="post" action="utang.php" autocomplete="off">
            <?= tt_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
            <div class="t-form-grid">
                <div class="t-field"><label>Name *</label>
                    <input class="t-input" name="name" required maxlength="120" value="<?= tt_e($edit['name'] ?? '') ?>"></div>
                <div class="t-field"><label>Phone</label>
                    <input class="t-input" name="phone" maxlength="30" value="<?= tt_e($edit['phone'] ?? '') ?>"></div>
                <div class="t-field" style="grid-column: span 2"><label>Remarks</label>
                    <input class="t-input" name="remarks" maxlength="255" placeholder="Example: pays every 15th and 30th" value="<?= tt_e($edit['remarks'] ?? '') ?>"></div>
            </div>
            <div class="t-actions">
                <button class="t-btn primary" type="submit"><?= $edit ? 'Save changes' : 'Add customer' ?></button>
                <?php if ($edit): ?><a class="t-btn" href="utang.php">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</details>

<div class="panel">
    <div class="t-toolbar">
        <form method="get" action="utang.php">
            <input class="t-input" type="search" name="q" placeholder="Search name, phone or remarks" value="<?= tt_e($q) ?>" style="min-width:240px">
            <button class="t-btn" type="submit">Search</button>
            <?php if ($q !== ''): ?><a class="t-btn" href="utang.php">Clear</a><?php endif; ?>
        </form>
    </div>

    <div class="t-wrap">
        <table class="t-table">
            <thead>
                <tr>
                    <th>Customer</th>
                    <th class="t-num">Balance</th>
                    <th>Remarks</th>
                    <th>Record</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$list): ?>
                <tr><td colspan="5" class="t-empty"><?= $q !== '' ? 'No customers match your search.' : 'No customers yet. Add one above.' ?></td></tr>
            <?php endif; ?>
            <?php foreach ($list as $c): $bal = (int)$c['balance']; ?>
                <tr>
                    <td>
                        <div class="t-name"><a href="utang.php?customer=<?= (int)$c['id'] ?>" style="color:inherit;text-decoration:none"><?= tt_e($c['name']) ?></a></div>
                        <div class="t-muted" style="font-size:12px"><?= tt_e($c['phone'] ?: 'No phone') ?></div>
                    </td>
                    <td class="t-num <?= $bal > 0 ? 't-pos' : 't-zero' ?>"><?= $bal > 0 ? tt_peso($bal) : 'Paid up' ?></td>
                    <td style="max-width:260px"><?= tt_e($c['remarks'] ?: '—') ?></td>
                    <td>
                        <form method="post" action="utang.php" class="t-inline" autocomplete="off">
                            <?= tt_csrf_field() ?>
                            <input type="hidden" name="action" value="entry">
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <input class="t-input" name="amount" inputmode="decimal" placeholder="₱" required>
                            <select class="t-select" name="type">
                                <option value="utang">Utang</option>
                                <option value="payment">Paid</option>
                            </select>
                            <button class="t-btn sm" type="submit">Go</button>
                        </form>
                    </td>
                    <td>
                        <div class="t-actions">
                            <a class="t-btn sm" href="utang.php?customer=<?= (int)$c['id'] ?>">History</a>
                            <a class="t-btn sm" href="utang.php?edit=<?= (int)$c['id'] ?>">Edit</a>
                            <form method="post" action="utang.php" onsubmit="return confirm('Remove this customer from the list?');">
                                <?= tt_csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button class="t-btn sm danger" type="submit">Remove</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php tt_footer(); ?>