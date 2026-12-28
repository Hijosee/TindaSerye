<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }
function redirect(string $message, string $kind = 'success'): never {
    $_SESSION['flash'] = [$kind, $message];
    header('Location: index.php');
    exit;
}
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$pdo = null;
$dbError = null;
try { $pdo = db(); } catch (PDOException $ex) { $dbError = $ex->getMessage(); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) redirect('Your session expired. Please try again.', 'danger');
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_product') {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            $unit = trim((string)($_POST['unit'] ?? 'piece'));
            $cost = filter_var($_POST['cost_price'] ?? null, FILTER_VALIDATE_FLOAT);
            $price = filter_var($_POST['selling_price'] ?? null, FILTER_VALIDATE_FLOAT);
            $reorder = filter_var($_POST['reorder_level'] ?? null, FILTER_VALIDATE_INT);
            $opening = filter_var($_POST['opening_stock'] ?? 0, FILTER_VALIDATE_INT);
            if ($name === '' || mb_strlen($name) > 150 || $unit === '' || mb_strlen($unit) > 40 || $cost === false || $price === false || $cost < 0 || $price < 0 || $reorder === false || $reorder < 0 || $opening === false || $opening < 0) {
                redirect('Enter a product name and valid non-negative prices, reorder level, and opening stock.', 'danger');
            }
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE products SET name=?, category=?, unit=?, cost_price=?, selling_price=?, reorder_level=? WHERE id=?');
                $stmt->execute([$name, $category ?: null, $unit, $cost, $price, $reorder, $id]);
                if (!$stmt->rowCount() && !$pdo->query('SELECT 1 FROM products WHERE id=' . $id)->fetchColumn()) redirect('Product not found.', 'danger');
                redirect('Product details updated.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO products (name, category, unit, cost_price, selling_price, reorder_level) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$name, $category ?: null, $unit, $cost, $price, $reorder]);
            $productId = (int)$pdo->lastInsertId();
            if ($opening > 0) {
                $stmt = $pdo->prepare("INSERT INTO stock_movements (product_id, movement_type, quantity, note) VALUES (?, 'in', ?, 'Opening stock')");
                $stmt->execute([$productId, $opening]);
            }
            $pdo->commit();
            redirect('Product added to inventory.');
        }
        if ($action === 'stock') {
            $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
            $qty = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $type = (string)($_POST['movement_type'] ?? '');
            $note = trim((string)($_POST['note'] ?? ''));
            if (!$productId || !$qty || $qty < 1 || !in_array($type, ['in', 'out'], true) || mb_strlen($note) > 255) redirect('Choose a product and enter a valid quantity.', 'danger');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id FROM products WHERE id=? FOR UPDATE');
            $stmt->execute([$productId]);
            if (!$stmt->fetch()) { $pdo->rollBack(); redirect('Product not found.', 'danger'); }
            if ($type === 'out') {
                $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN movement_type='in' THEN quantity ELSE -quantity END),0) FROM stock_movements WHERE product_id=?");
                $stmt->execute([$productId]);
                if ((int)$stmt->fetchColumn() < $qty) { $pdo->rollBack(); redirect('Stock out quantity is greater than the available stock.', 'danger'); }
            }
            $stmt = $pdo->prepare('INSERT INTO stock_movements (product_id, movement_type, quantity, note) VALUES (?, ?, ?, ?)');
            $stmt->execute([$productId, $type, $qty, $note ?: null]);
            $pdo->commit();
            redirect($type === 'in' ? 'Stock-in movement recorded.' : 'Stock-out movement recorded.');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        redirect('Could not save the change. Check your entries and try again.', 'danger');
    }
}

$edit = null;
if ($pdo && isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch() ?: null;
}
$products = [];
$movements = [];
if ($pdo) {
    $products = $pdo->query("SELECT p.*, COALESCE(SUM(CASE WHEN sm.movement_type='in' THEN sm.quantity ELSE -sm.quantity END), 0) AS stock FROM products p LEFT JOIN stock_movements sm ON sm.product_id=p.id GROUP BY p.id ORDER BY p.name")->fetchAll();
    $movements = $pdo->query('SELECT sm.*, p.name AS product_name, p.unit FROM stock_movements sm JOIN products p ON p.id=sm.product_id ORDER BY sm.created_at DESC, sm.id DESC LIMIT 12')->fetchAll();
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>TindaTrack | Inventory</title>
  <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
  <link rel="stylesheet" href="php/public/assets/app.css">
</head>
<body>
<nav class="navbar"><div class="container nav-inner"><a class="brand" href="dashboard.php"><span class="brand-mark">T</span><span>TindaTrack<small>Store inventory</small></span></a><div class="d-flex align-items-center gap-3"><span class="offline"><i></i> Local &amp; offline</span><a href="logout.php" class="btn btn-outline-secondary btn-sm">Logout</a></div></div></nav>
<main class="container page">
  <header class="page-heading"><div><p class="eyebrow">STORE / INVENTORY</p><h1>Products &amp; stock</h1><p class="muted">A clear view of what is on your shelves.</p></div><div class="heading-meta"><span class="today"><?= e(date('l, M j')) ?></span><strong><?= count($products) ?> products</strong></div></header>
  <?php if ($dbError): ?><div class="alert alert-danger"><strong>Database connection failed.</strong> Start Apache and MySQL in XAMPP, import <code>php/database.sql</code> in phpMyAdmin, then confirm the credentials in <code>php/config/config.php</code>.<br><small><?= e($dbError) ?></small></div><?php endif; ?>
  <?php if ($flash): ?><div class="alert alert-<?= e($flash[0]) ?>"><?= e($flash[1]) ?></div><?php endif; ?>
  <section class="stats"><article class="stat-card"><span class="stat-icon icon-purple">▦</span><div><span class="stat-label">Products tracked</span><strong><?= count($products) ?></strong></div></article><article class="stat-card"><span class="stat-icon icon-orange">!</span><div><span class="stat-label">Low stock</span><strong><?= count(array_filter($products, fn($p) => (int)$p['stock'] <= (int)$p['reorder_level'])) ?></strong></div></article><article class="stat-card"><span class="stat-icon icon-green">↗</span><div><span class="stat-label">Units on hand</span><strong><?= array_sum(array_map(fn($p) => (int)$p['stock'], $products)) ?></strong></div></article></section>
  <div class="layout">
    <section class="panel inventory-panel"><div class="panel-heading"><div><h2>Inventory</h2><p class="muted">Current quantity is calculated from every stock movement.</p></div><span class="pill"><?= count($products) ?> items</span></div>
      <?php if (!$products): ?><div class="empty"><span>▦</span><strong>Your inventory starts here</strong><p>Add your first product using the form.</p></div><?php else: ?>
      <div class="table-wrap"><table class="table"><thead><tr><th>Product</th><th>Category</th><th>Price</th><th>In stock</th><th>Reorder at</th><th></th></tr></thead><tbody>
      <?php foreach ($products as $p): $low = (int)$p['stock'] <= (int)$p['reorder_level']; ?><tr><td><strong><?= e($p['name']) ?></strong><small><?= e($p['unit']) ?></small></td><td><?= e($p['category'] ?: '—') ?></td><td>₱<?= number_format((float)$p['selling_price'], 2) ?></td><td><span class="stock <?= $low ? 'stock-low' : '' ?>"><?= (int)$p['stock'] ?> <?= e($p['unit']) ?><?= $low ? ' · Low' : '' ?></span></td><td><?= (int)$p['reorder_level'] ?></td><td><a class="edit-link" href="?edit=<?= (int)$p['id'] ?>">Edit</a></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
    <aside class="side-column">
      <section class="panel form-panel"><div class="panel-heading"><div><h2><?= $edit ? 'Edit product' : 'Add a product' ?></h2><p class="muted"><?= $edit ? 'Update its name, pricing, and reorder level.' : 'Set up a product for your shelves.' ?></p></div><span class="form-symbol">＋</span></div>
        <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_product"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
          <label class="full">Product name<input required maxlength="150" name="name" placeholder="e.g. Sardines 155g" value="<?= e($edit['name'] ?? '') ?>"></label>
          <label>Category<input maxlength="100" name="category" placeholder="Canned goods" value="<?= e($edit['category'] ?? '') ?>"></label><label>Unit<input required maxlength="40" name="unit" placeholder="piece" value="<?= e($edit['unit'] ?? 'piece') ?>"></label>
          <label>Cost price <span>₱</span><input required type="number" min="0" step="0.01" name="cost_price" value="<?= e((string)($edit['cost_price'] ?? '0.00')) ?>"></label><label>Selling price <span>₱</span><input required type="number" min="0" step="0.01" name="selling_price" value="<?= e((string)($edit['selling_price'] ?? '0.00')) ?>"></label>
          <label class="full">Low-stock alert at<input required type="number" min="0" step="1" name="reorder_level" value="<?= e((string)($edit['reorder_level'] ?? 5)) ?>"></label>
          <?php if (!$edit): ?><label class="full">Opening stock <span>units</span><input type="number" min="0" step="1" name="opening_stock" value="0"><small>This is recorded as the first stock-in entry.</small></label><?php endif; ?>
          <div class="full form-actions"><button class="btn btn-primary" type="submit"><?= $edit ? 'Save changes' : 'Add product' ?></button><?php if ($edit): ?><a class="btn btn-light" href="index.php">Cancel</a><?php endif; ?></div>
        </form>
      </section>
      <section class="panel form-panel movement-panel"><div class="panel-heading"><div><h2>Record stock</h2><p class="muted">Every adjustment is saved to the ledger.</p></div><span class="form-symbol">↕</span></div>
        <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="stock">
          <label class="full">Product<select required name="product_id"><option value="">Select a product</option><?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?> (<?= (int)$p['stock'] ?> <?= e($p['unit']) ?>)</option><?php endforeach; ?></select></label>
          <label>Movement<select name="movement_type"><option value="in">Stock in</option><option value="out">Stock out</option></select></label><label>Quantity<input required type="number" min="1" step="1" name="quantity" value="1"></label>
          <label class="full">Note <span>optional</span><input maxlength="255" name="note" placeholder="e.g. New delivery"></label><div class="full form-actions"><button class="btn btn-secondary" type="submit" <?= !$products ? 'disabled' : '' ?>>Save movement</button></div>
        </form>
      </section>
    </aside>
  </div>
  <section class="panel recent-panel"><div class="panel-heading"><div><h2>Recent stock movements</h2><p class="muted">Latest entries in your stock ledger.</p></div><span class="pill">Last 12</span></div>
    <?php if (!$movements): ?><div class="empty compact"><p>Stock movements will appear here as you record them.</p></div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Product</th><th>Movement</th><th>Quantity</th><th>Note</th><th>Date &amp; time</th></tr></thead><tbody><?php foreach ($movements as $m): ?><tr><td><strong><?= e($m['product_name']) ?></strong></td><td><span class="movement <?= $m['movement_type'] === 'in' ? 'movement-in' : 'movement-out' ?>"><?= $m['movement_type'] === 'in' ? 'Stock in' : 'Stock out' ?></span></td><td><?= $m['movement_type'] === 'in' ? '+' : '−' ?><?= (int)$m['quantity'] ?> <?= e($m['unit']) ?></td><td><?= e($m['note'] ?: '—') ?></td><td><?= e(date('M j, Y · g:i a', strtotime($m['created_at']))) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
  <footer>© <?= date('Y') ?> TindaTrack <span>·</span> Inventory stays on this computer.</footer>
</main>
</body></html>
