<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
sales_tables($pdo);

/** Renames an item and remembers it, so future uploads follow. */
function rename_item(PDO $pdo, string $old, string $new): void
{
    $pdo->prepare('UPDATE item_aliases SET new_name = ? WHERE new_name = ?')->execute([$new, $old]);
    $pdo->prepare('DELETE FROM item_aliases WHERE old_name = ?')->execute([$new]);
    if (mb_strtolower($old) !== mb_strtolower($new)) {
        $pdo->prepare('REPLACE INTO item_aliases (old_name, new_name) VALUES (?, ?)')->execute([$old, $new]);
    }
    merge_item($pdo, $old, $new);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tt_csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'margin') {
        $pct = filter_var($_POST['margin'] ?? '', FILTER_VALIDATE_FLOAT);
        if ($pct === false || $pct <= 0 || $pct >= 100) {
            tt_flash('err', 'Enter a percentage between 1 and 99.');
        } else {
            $pdo->prepare("REPLACE INTO store_settings (name, value) VALUES ('margin', ?)")->execute([round($pct, 2)]);
            tt_flash('ok', 'Profit is now estimated automatically.');
        }
    } elseif ($action === 'undo') {
        $pdo->exec('UPDATE products SET cost_price = 0');
        $pdo->exec("DELETE FROM store_settings WHERE name = 'margin'");
        tt_flash('ok', 'All cost prices and the profit percentage were cleared.');
    } elseif ($action === 'rename') {
        $old = trim((string)($_POST['old'] ?? ''));
        $new = mb_substr(trim((string)($_POST['new'] ?? '')), 0, 120);
        if ($old === '' || $new === '' || $old === $new) {
            tt_flash('err', 'Choose an item and type a different name.');
        } else {
            rename_item($pdo, $old, $new);
            tt_flash('ok', "$old is now $new.");
        }
    } elseif ($action === 'save_product') {
        $id = (int)($_POST['id'] ?? 0);
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        $price = tt_to_centavos((string)($_POST['price'] ?? ''));
        $costText = trim((string)($_POST['cost'] ?? ''));
        $cost = $costText === '' ? 0 : tt_to_centavos($costText);
        $same = $pdo->prepare('SELECT id, is_active FROM products WHERE LOWER(name) = LOWER(?) AND id <> ? ORDER BY is_active DESC LIMIT 1');
        $same->execute([$name, $id]);
        $other = $same->fetch(PDO::FETCH_ASSOC);
        if ($name === '' || $price === null || $cost === null) {
            tt_flash('err', 'Enter a name and valid prices.');
        } elseif ($other && (int)$other['is_active']) {
            tt_flash('err', "$name is already in the list. Edit that one instead.");
        } elseif ($id > 0) {
            $q = $pdo->prepare('SELECT name FROM products WHERE id = ?');
            $q->execute([$id]);
            $old = (string)$q->fetchColumn();
            $pdo->prepare('UPDATE products SET name = ?, selling_price = ?, cost_price = ? WHERE id = ?')
                ->execute([$name, tt_money_db($price), tt_money_db($cost), $id]);
            if ($old !== '' && $old !== $name) rename_item($pdo, $old, $name);
            tt_flash('ok', "Saved $name.");
        } else {
            if ($other) {
                // It was deleted before, so bring it back
                $pdo->prepare('UPDATE products SET is_active = 1, selling_price = ?, cost_price = ? WHERE id = ?')
                    ->execute([tt_money_db($price), tt_money_db($cost), (int)$other['id']]);
            } else {
                $pdo->prepare("INSERT INTO products (name, category, selling_price, cost_price) VALUES (?, '', ?, ?)")
                    ->execute([$name, tt_money_db($price), tt_money_db($cost)]);
            }
            tt_flash('ok', "Added $name.");
        }
    } elseif ($action === 'delete_product') {
        // Hidden rather than erased, so past sales and stock history stay
        $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
        tt_flash('ok', 'Product deleted.');
    }
    tt_redirect('costs.php');
}

$margin = $pdo->query("SELECT value FROM store_settings WHERE name = 'margin'")->fetchColumn();
$items = $pdo->query('SELECT MIN(item) AS item, COUNT(*) AS times FROM sales GROUP BY item ORDER BY item')->fetchAll(PDO::FETCH_KEY_PAIR);

// Names that look alike. These are only suggestions, because they may be different products.
$similar = [];
$names = array_map('strval', array_keys($items));
foreach ($names as $i => $a) {
    foreach (array_slice($names, $i + 1) as $b) {
        similar_text(name_key($a), name_key($b), $percent);
        if ($percent >= 78) $similar[] = $items[$a] >= $items[$b] ? [$b, $a] : [$a, $b];
    }
}

tt_header('Profit and names', 'costs', 'One number for profit, and tidy item names');
theme_extras();
?>

<div class="panel" style="margin-bottom:20px">
    <h2 class="panel-title">Your usual profit</h2>
    <p>Out of every ₱100 you sell, how many pesos are profit? This is applied to all items automatically.</p>
    <form method="post" action="costs.php" class="t-toolbar" style="margin:0">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="margin">
        <input class="t-input" type="number" name="margin" min="1" max="99" step="0.01" required style="width:110px" value="<?= $margin === false ? '' : (float)$margin ?>"> %
        <button class="t-btn primary" type="submit">Save</button>
    </form>
    <form method="post" action="costs.php" onsubmit="return confirm('Clear ALL cost prices and the percentage?')" style="margin-top:12px">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="undo">
        <button class="t-btn danger" type="submit">Undo: clear all cost prices</button>
    </form>
</div>

<?php if ($similar): ?>
<div class="panel" style="margin-bottom:20px">
    <h2 class="panel-title">These look alike</h2>
    <p>Merge only if they are the same product.</p>
    <?php foreach ($similar as [$from, $to]): ?>
    <form method="post" action="costs.php" class="t-toolbar" style="margin-bottom:8px">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="rename">
        <input type="hidden" name="old" value="<?= tt_e($from) ?>"><input type="hidden" name="new" value="<?= tt_e($to) ?>">
        <span><b><?= tt_e($from) ?></b> → <?= tt_e($to) ?></span>
        <button class="t-btn sm" type="submit">Merge</button>
    </form>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php
$shownPct = $margin === false ? 20.0 : (float)$margin;
$products = $pdo->query('SELECT id, name, selling_price, cost_price FROM products WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$edit = null;
foreach ($products as $row) {
    if ((int)$row['id'] === (int)($_GET['edit'] ?? 0)) $edit = $row;
}
?>
<div class="panel" id="form" style="margin-bottom:20px">
    <h2 class="panel-title"><?= $edit ? 'Edit product' : 'Add a product' ?></h2>
    <form method="post" action="costs.php" class="t-toolbar" style="margin:0" autocomplete="off">
        <?= tt_csrf_field() ?><input type="hidden" name="action" value="save_product">
        <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
        <input class="t-input" name="name" maxlength="120" required placeholder="Product name" value="<?= tt_e($edit['name'] ?? '') ?>">
        <input class="t-input" type="number" name="price" min="0" step="0.01" required placeholder="Selling price ₱" value="<?= tt_e($edit['selling_price'] ?? '') ?>">
        <input class="t-input" type="number" name="cost" min="0" step="0.01" placeholder="Cost ₱ (optional)" value="<?= $edit && (float)$edit['cost_price'] > 0 ? tt_e($edit['cost_price']) : '' ?>">
        <button class="t-btn primary" type="submit"><?= $edit ? 'Save changes' : 'Add' ?></button>
        <?php if ($edit): ?><a class="t-btn" href="costs.php">Cancel</a><?php endif; ?>
    </form>
</div>

<div class="panel">
    <h2 class="panel-title">All products (<?= count($products) ?>)</h2>
    <p class="t-muted">"est." means the cost is estimated at <?= $shownPct ?>% profit<?= $margin === false ? ' (a sample only, not saved until you set your percentage above)' : '' ?>. Use Edit to type the real cost.</p>
    <div class="t-wrap">
        <table class="t-table">
            <thead><tr><th>Product</th><th class="t-num">Price per piece</th><th class="t-num">Cost per piece</th><th class="t-num">Profit per piece</th><th></th></tr></thead>
            <tbody>
            <?php if (!$products): ?><tr><td colspan="5" class="t-empty">No products yet.</td></tr><?php endif; ?>
            <?php foreach ($products as $row):
                $sell = (float)$row['selling_price'];
                $real = (float)$row['cost_price'] > 0;
                $cost = $real ? (float)$row['cost_price'] : $sell * (1 - $shownPct / 100); ?>
                <tr>
                    <td><div class="t-name"><?= tt_e($row['name']) ?></div></td>
                    <td class="t-num">₱<?= number_format($sell, 2) ?></td>
                    <td class="t-num">₱<?= number_format($cost, 2) ?><?= $real ? '' : ' <span class="t-muted">est.</span>' ?></td>
                    <td class="t-num"><b>₱<?= number_format($sell - $cost, 2) ?></b></td>
                    <td>
                        <div class="t-actions">
                            <a class="t-btn sm" href="costs.php?edit=<?= (int)$row['id'] ?>#form">Edit</a>
                            <form method="post" action="costs.php" onsubmit="return confirm('Delete this product?')">
                                <?= tt_csrf_field() ?><input type="hidden" name="action" value="delete_product">
                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                <button class="t-btn sm danger" type="submit">Delete</button>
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