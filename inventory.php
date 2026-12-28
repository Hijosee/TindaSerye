<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();

/* Current stock = everything that came in minus everything that went out. */
const STOCK_SQL = "COALESCE(SUM(CASE WHEN m.movement_type = 'in' THEN m.quantity ELSE -m.quantity END), 0)";

function inv_products(PDO $pdo, string $q = '', string $status = 'all'): array
{
    $sql = 'SELECT p.id, p.name, COALESCE(p.category, \'\') AS category,
                   ROUND(p.cost_price * 100) AS cost_price, ROUND(p.selling_price * 100) AS selling_price,
                   p.reorder_level, p.expiry_date, ' . STOCK_SQL . ' AS stock
            FROM products p
            LEFT JOIN stock_movements m ON m.product_id = p.id
            WHERE p.is_active = 1';
    $args = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $sql .= ' AND (p.name LIKE ? OR p.category LIKE ?)';
        $args = [$like, $like];
    }
    $sql .= ' GROUP BY p.id';
    if ($status === 'out') {
        $sql .= ' HAVING stock <= 0';
    } elseif ($status === 'low') {
        $sql .= ' HAVING stock > 0 AND stock <= p.reorder_level';
    } elseif ($status === 'in') {
        $sql .= ' HAVING stock > p.reorder_level';
    }
    $sql .= ' ORDER BY p.name';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return array_map('inv_ints', $st->fetchAll());
}

function inv_ints(array $r): array
{
    foreach (['cost_price', 'selling_price', 'reorder_level', 'stock'] as $k) {
        if (isset($r[$k])) {
            $r[$k] = (int)$r[$k];
        }
    }
    return $r;
}

function inv_stock(PDO $pdo, int $id): int
{
    $st = $pdo->prepare('SELECT ' . STOCK_SQL . ' FROM stock_movements m WHERE m.product_id = ?');
    $st->execute([$id]);
    return (int)$st->fetchColumn();
}

function inv_move(PDO $pdo, int $id, string $type, int $qty, string $reason, string $note = ''): void
{
    $label = ucfirst($reason) . ($note !== '' ? ' - ' . $note : '');
    $st = $pdo->prepare('INSERT INTO stock_movements (product_id, movement_type, quantity, note) VALUES (?, ?, ?, ?)');
    $st->execute([$id, $type, $qty, mb_substr($label, 0, 255)]);
}

function inv_status(int $stock, int $reorder): array
{
    if ($stock <= 0) {
        return ['Out of stock', 'red'];
    }
    if ($stock <= $reorder) {
        return ['Low', 'amber'];
    }
    return ['In stock', 'green'];
}

function inv_valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/** Convert the first worksheet in an XLSX workbook to a temporary CSV stream. */
function inv_xlsx_csv(string $path): string|false
{
    if (!class_exists(ZipArchive::class)) return false;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return false;
    try {
        $workbook = simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
        $rels = simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
        if (!$workbook || !$rels) return false;
        $sheets = $workbook->xpath('//*[local-name()="sheet"]');
        if (!$sheets) return false;
        $rid = (string)$sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = '';
        foreach ($rels->Relationship as $rel) if ((string)$rel['Id'] === $rid) $target = (string)$rel['Target'];
        if ($target === '') return false;
        $sheetPath = 'xl/' . ltrim($target, '/');
        $sheet = simplexml_load_string((string)$zip->getFromName($sheetPath));
        if (!$sheet) return false;
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false && ($sx = simplexml_load_string($sharedXml))) {
            foreach ($sx->si as $item) {
                $parts = $item->xpath('.//*[local-name()="t"]');
                $shared[] = implode('', array_map('strval', $parts ?: []));
            }
        }
        $tmp = tempnam(sys_get_temp_dir(), 'inv_xlsx_');
        if ($tmp === false) return false;
        $out = fopen($tmp, 'w');
        foreach ($sheet->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $row) {
            $values = [];
            foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $ref = (string)$cell['r'];
                preg_match('/^[A-Z]+/', $ref, $m);
                $col = 0;
                foreach (str_split($m[0] ?? 'A') as $char) $col = $col * 26 + ord($char) - 64;
                $type = (string)$cell['t'];
                $v = (string)($cell->v ?? '');
                if ($type === 's') $v = $shared[(int)$v] ?? '';
                elseif ($type === 'inlineStr') $v = implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]') ?: []));
                $values[$col - 1] = $v;
            }
            if ($values) { ksort($values); $last = max(array_keys($values)); $ordered = []; for ($i=0; $i<=$last; $i++) $ordered[] = $values[$i] ?? ''; fputcsv($out, $ordered); }
        }
        fclose($out);
        return $tmp;
    } finally { $zip->close(); }
}

/**
 * Import products from a CSV file.
 * Columns (any order, header row required): name, category, cost_price,
 * selling_price, stock, reorder_level, expiry_date
 * A product with the same name is updated; otherwise it is added.
 */
function inv_import(PDO $pdo, string $path, ?string $format = null): array
{
    $converted = false;
    // PHP stores uploaded files under extensionless temporary names, so use the
    // original upload extension when the caller has it.
    $format = strtolower($format ?? pathinfo($path, PATHINFO_EXTENSION));
    if ($format === 'xlsx') {
        $converted = inv_xlsx_csv($path);
        if ($converted === false) return ['added' => 0, 'updated' => 0, 'errors' => ['Could not read the XLSX workbook.']];
        $path = $converted;
    }
    $fh = fopen($path, 'r');
    if ($fh === false) {
        if ($converted) @unlink($converted);
        return ['added' => 0, 'updated' => 0, 'errors' => ['Could not read the file.']];
    }

    $header = fgetcsv($fh, 0, ',', '"', '\\');
    if (!$header) {
        fclose($fh); if ($converted) @unlink($converted);
        return ['added' => 0, 'updated' => 0, 'errors' => ['The file is empty.']];
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);

    $alias = [
        'product' => 'name', 'product name' => 'name', 'item' => 'name',
        'price' => 'selling_price', 'selling price' => 'selling_price', 'srp' => 'selling_price',
        'cost' => 'cost_price', 'cost price' => 'cost_price',
        'qty' => 'stock', 'quantity' => 'stock',
        'reorder' => 'reorder_level', 'reorder level' => 'reorder_level',
        'expiry' => 'expiry_date', 'expiry date' => 'expiry_date',
    ];
    $cols = [];
    foreach ($header as $i => $h) {
        $k = strtolower(trim((string)$h));
        $k = $alias[$k] ?? str_replace(' ', '_', $k);
        $cols[$k] = $i;
    }
    if (!isset($cols['name'])) {
        fclose($fh); if ($converted) @unlink($converted);
        return ['added' => 0, 'updated' => 0, 'errors' => ['The spreadsheet needs a "name" column in the first row.']];
    }

    $added = 0;
    $updated = 0;
    $errors = [];
    $line = 1;
    $find = $pdo->prepare('SELECT id FROM products WHERE LOWER(name) = LOWER(?) LIMIT 1');

    $pdo->beginTransaction();
    try {
        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            $line++;
            if ($line > 5001) {
                $errors[] = 'Stopped at 5,000 rows.';
                break;
            }
            if (count($row) === 1 && trim((string)$row[0]) === '') {
                continue; // blank line
            }
            $get = fn(string $k): ?string => isset($cols[$k]) && isset($row[$cols[$k]]) ? trim((string)$row[$cols[$k]]) : null;

            $name = (string)$get('name');
            if ($name === '' || mb_strlen($name) > 120) {
                $errors[] = "Row $line: missing or too long product name.";
                continue;
            }

            $fields = [];
            foreach (['cost_price', 'selling_price'] as $m) {
                $v = $get($m);
                if ($v !== null && $v !== '') {
                    $c = tt_to_centavos($v);
                    if ($c === null) {
                        $errors[] = "Row $line ($name): $m is not a valid amount.";
                        continue 2;
                    }
                    $fields[$m] = tt_money_db($c);
                }
            }
            $v = $get('reorder_level');
            if ($v !== null && $v !== '') {
                if (!ctype_digit($v)) {
                    $errors[] = "Row $line ($name): reorder_level must be a whole number.";
                    continue;
                }
                $fields['reorder_level'] = (int)$v;
            }
            $v = $get('expiry_date');
            if ($v !== null && $v !== '') {
                if (!inv_valid_date($v)) {
                    $errors[] = "Row $line ($name): expiry_date must look like 2026-12-31.";
                    continue;
                }
                $fields['expiry_date'] = $v;
            }
            $v = $get('category');
            if ($v !== null) {
                $fields['category'] = mb_substr($v, 0, 60);
            }

            $target = null;
            $v = $get('stock');
            if ($v !== null && $v !== '') {
                if (!ctype_digit($v)) {
                    $errors[] = "Row $line ($name): stock must be a whole number.";
                    continue;
                }
                $target = (int)$v;
            }

            $find->execute([$name]);
            $id = $find->fetchColumn();

            if ($id) {
                $id = (int)$id;
                $fields['is_active'] = 1;
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
                $st = $pdo->prepare("UPDATE products SET $set WHERE id = ?");
                $st->execute([...array_values($fields), $id]);
                $updated++;
                $current = inv_stock($pdo, $id);
            } else {
                $fields['name'] = $name;
                $cols_sql = implode(', ', array_keys($fields));
                $marks = implode(', ', array_fill(0, count($fields), '?'));
                $st = $pdo->prepare("INSERT INTO products ($cols_sql) VALUES ($marks)");
                $st->execute(array_values($fields));
                $id = (int)$pdo->lastInsertId();
                $added++;
                $current = 0;
            }

            if ($target !== null && $target !== $current) {
                if ($target > $current) {
                    inv_move($pdo, $id, 'in', $target - $current, $current === 0 ? 'import' : 'correction', 'CSV import');
                } else {
                    inv_move($pdo, $id, 'out', $current - $target, 'correction', 'CSV import');
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fclose($fh); if ($converted) @unlink($converted);
        return ['added' => 0, 'updated' => 0, 'errors' => ['Import failed and nothing was saved: ' . $e->getMessage()]];
    }
    fclose($fh); if ($converted) @unlink($converted);
    return ['added' => $added, 'updated' => $updated, 'errors' => $errors];
}

/* ------------------------- CSV downloads (GET) ------------------------- */

if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tindatrack_inventory_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['name', 'category', 'cost_price', 'selling_price', 'stock', 'reorder_level', 'expiry_date'], ',', '"', '\\');
    fputcsv($out, ['Lucky Me Pancit Canton', 'Noodles', '11.50', '14.00', '48', '12', '2027-03-31'], ',', '"', '\\');
    fputcsv($out, ['Coke Mismo 295ml', 'Drinks', '14.00', '18.00', '24', '6', ''], ',', '"', '\\');
    fclose($out);
    exit;
}

if (isset($_GET['export'])) {
    $rows = inv_products($pdo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tindatrack_inventory_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // lets Excel read Filipino/UTF-8 characters correctly
    fputcsv($out, ['name', 'category', 'cost_price', 'selling_price', 'stock', 'reorder_level', 'expiry_date'], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            tt_csv_safe((string)$r['name']),
            tt_csv_safe((string)$r['category']),
            number_format($r['cost_price'] / 100, 2, '.', ''),
            number_format($r['selling_price'] / 100, 2, '.', ''),
            (int)$r['stock'],
            (int)$r['reorder_level'],
            (string)($r['expiry_date'] ?? ''),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/* ----------------------------- actions (POST) ----------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tt_csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $id       = (int)($_POST['id'] ?? 0);
        $name     = trim((string)($_POST['name'] ?? ''));
        $category = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 60);
        $cost     = tt_to_centavos((string)($_POST['cost_price'] ?? '0'));
        $sell     = tt_to_centavos((string)($_POST['selling_price'] ?? ''));
        $reorder  = (string)($_POST['reorder_level'] ?? '5');
        $expiry   = trim((string)($_POST['expiry_date'] ?? ''));
        $initial  = (string)($_POST['initial_stock'] ?? '0');

        $err = null;
        if ($name === '' || mb_strlen($name) > 120) {
            $err = 'Enter a product name (up to 120 characters).';
        } elseif ($sell === null) {
            $err = 'Enter a valid selling price.';
        } elseif ($cost === null) {
            $err = 'Enter a valid cost price (or leave it 0).';
        } elseif (!ctype_digit($reorder)) {
            $err = 'Reorder level must be a whole number.';
        } elseif ($expiry !== '' && !inv_valid_date($expiry)) {
            $err = 'Expiry date is not valid.';
        } elseif ($id === 0 && !ctype_digit($initial)) {
            $err = 'Starting stock must be a whole number.';
        }

        if ($err !== null) {
            tt_flash('err', $err);
            tt_redirect('inventory.php' . ($id ? '?edit=' . $id : ''));
        }

        if ($id > 0) {
            $st = $pdo->prepare('UPDATE products SET name=?, category=?, cost_price=?, selling_price=?, reorder_level=?, expiry_date=? WHERE id=?');
            $st->execute([$name, $category, tt_money_db($cost), tt_money_db($sell), (int)$reorder, $expiry ?: null, $id]);
            tt_flash('ok', "Saved changes to $name.");
        } else {
            $st = $pdo->prepare('INSERT INTO products (name, category, cost_price, selling_price, reorder_level, expiry_date) VALUES (?,?,?,?,?,?)');
            $st->execute([$name, $category, tt_money_db($cost), tt_money_db($sell), (int)$reorder, $expiry ?: null]);
            $newId = (int)$pdo->lastInsertId();
            if ((int)$initial > 0) {
                inv_move($pdo, $newId, 'in', (int)$initial, 'restock', 'Starting stock');
            }
            tt_flash('ok', "Added $name.");
        }
        tt_redirect('inventory.php');
    }

    if ($action === 'stock') {
        $id   = (int)($_POST['id'] ?? 0);
        $type = ($_POST['type'] ?? '') === 'out' ? 'out' : 'in';
        $qty  = (string)($_POST['qty'] ?? '');
        $reason = $type === 'in' ? 'restock' : (in_array($_POST['reason'] ?? '', ['sold', 'damaged', 'expired'], true) ? $_POST['reason'] : 'sold');

        if (!ctype_digit($qty) || (int)$qty < 1 || (int)$qty > 100000) {
            tt_flash('err', 'Enter a quantity of 1 or more.');
        } elseif ($type === 'out' && (int)$qty > inv_stock($pdo, $id)) {
            tt_flash('err', 'Not enough stock. Only ' . inv_stock($pdo, $id) . ' left.');
        } else {
            inv_move($pdo, $id, $type, (int)$qty, $reason);
            tt_flash('ok', ($type === 'in' ? 'Added ' : 'Removed ') . (int)$qty . ' pcs.');
        }
        tt_redirect('inventory.php' . (isset($_POST['back']) ? '?' . http_build_query(['q' => (string)$_POST['back']]) : ''));
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        // Products are hidden, never deleted, so stock history stays correct.
        $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$id]);
        tt_flash('ok', 'Product removed from the list.');
        tt_redirect('inventory.php');
    }

    if ($action === 'import') {
        $f = $_FILES['inventory_file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            tt_flash('err', 'Choose a CSV or XLSX file first.');
        } elseif ($f['size'] > 2 * 1024 * 1024) {
            tt_flash('err', 'File is too big (max 2 MB).');
        } elseif (!in_array(strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)), ['csv', 'txt', 'xlsx'], true)) {
            tt_flash('err', 'Only .csv or .xlsx files are accepted.');
        } else {
            $res = inv_import($pdo, $f['tmp_name'], strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)));
            $msg = "Import finished: {$res['added']} added, {$res['updated']} updated.";
            if ($res['errors']) {
                $msg .= ' Skipped: ' . implode(' ', array_slice($res['errors'], 0, 5));
                if (count($res['errors']) > 5) {
                    $msg .= ' (+' . (count($res['errors']) - 5) . ' more)';
                }
            }
            tt_flash($res['added'] + $res['updated'] > 0 ? 'ok' : 'err', $msg);
        }
        tt_redirect('inventory.php');
    }

    tt_redirect('inventory.php');
}

/* Add sold items to the product list, and bring removed ones back */
sales_tables($pdo);
$soldRows = static fn(): array => $pdo->query('SELECT sale_date, item, quantity, amount, cost_each FROM sales')->fetchAll(PDO::FETCH_NUM);
$cast = static fn(array $r): array => [$r[0], $r[1], (float)$r[2], (float)$r[3], $r[4] === null ? null : (float)$r[4]];
if (isset($_GET['sync'])) {
    add_new_products($pdo, array_map($cast, $soldRows()));
    $pdo->exec('UPDATE products SET is_active = 1 WHERE LOWER(CONVERT(name USING utf8mb4)) COLLATE utf8mb4_general_ci
        IN (SELECT LOWER(CONVERT(item USING utf8mb4)) COLLATE utf8mb4_general_ci FROM sales)');
    tt_redirect('inventory.php');
}
// First time: the product list is still empty, so fill it automatically
if (!(int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn()) {
    add_new_products($pdo, array_map($cast, $soldRows()));
}

/* -------------------------------- page data -------------------------------- */

$q      = trim((string)($_GET['q'] ?? ''));
$status = in_array($_GET['status'] ?? '', ['in', 'low', 'out'], true) ? (string)$_GET['status'] : 'all';
$list   = inv_products($pdo, $q, $status);

$all = inv_products($pdo);
$cnt = ['total' => count($all), 'in' => 0, 'low' => 0, 'out' => 0];
foreach ($all as $p) {
    $s = (int)$p['stock'];
    if ($s <= 0) { $cnt['out']++; }
    elseif ($s <= (int)$p['reorder_level']) { $cnt['low']++; }
    else { $cnt['in']++; }
}

/* Products sold per week or month, from the uploaded Excel files */
sales_tables($pdo);
$view = ($_GET['view'] ?? '') === 'month' ? 'month' : 'week';
$bucket = $view === 'month'
    ? "DATE_FORMAT(sale_date, '%Y-%m-01')"
    : 'DATE_SUB(sale_date, INTERVAL WEEKDAY(sale_date) DAY)';
$periods = $pdo->query("SELECT DISTINCT $bucket AS start FROM sales ORDER BY start DESC")->fetchAll(PDO::FETCH_COLUMN);
$period = in_array($_GET['period'] ?? '', $periods, true) ? (string)$_GET['period'] : ($periods[0] ?? '');
$periodName = static function (string $start) use ($view): string {
    $d = new DateTimeImmutable($start);
    return $view === 'month' ? $d->format('F Y') : $d->format('M j') . ' to ' . $d->modify('+6 days')->format('M j, Y');
};
$sold = [];
if ($period !== '') {
    $st = $pdo->prepare("SELECT MIN(item) AS item, SUM(quantity) AS qty, SUM(amount) AS total
        FROM sales WHERE $bucket = ? GROUP BY item ORDER BY qty DESC, item");
    $st->execute([$period]);
    $sold = $st->fetchAll();
}
$byName = [];
foreach ($all as $p) {
    $byName[mb_strtolower($p['name'])] = $p;
}

$edit = null;
if (isset($_GET['edit'])) {
    $st = $pdo->prepare('SELECT id, name, COALESCE(category, \'\') AS category, ROUND(cost_price * 100) AS cost_price,
                                ROUND(selling_price * 100) AS selling_price, reorder_level, expiry_date
                         FROM products WHERE id = ? AND is_active = 1');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
    if ($edit) {
        $edit = inv_ints($edit);
    }
}

tt_header('Inventory', 'inventory', 'Products, prices and stock left');
?>
<link rel="stylesheet" href="theme.css?v=3">

<section class="grid stats">
    <a class="panel stat" style="text-decoration:none;color:inherit" href="inventory.php?status=all#list">
        <div class="stat-icon i-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/></svg></div>
        <div><div class="stat-label">Products</div><div class="stat-value"><?= $cnt['total'] ?></div></div>
    </a>
    <a class="panel stat" style="text-decoration:none;color:inherit" href="inventory.php?status=in#list">
        <div class="stat-icon i-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></div>
        <div><div class="stat-label">In stock</div><div class="stat-value"><?= $cnt['in'] ?></div></div>
    </a>
    <a class="panel stat" style="text-decoration:none;color:inherit" href="inventory.php?status=low#list">
        <div class="stat-icon i-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg></div>
        <div><div class="stat-label">Low stock</div><div class="stat-value"><?= $cnt['low'] ?></div></div>
    </a>
    <a class="panel stat" style="text-decoration:none;color:inherit" href="inventory.php?status=out#list">
        <div class="stat-icon i-red"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/></svg></div>
        <div><div class="stat-label">Out of stock</div><div class="stat-value"><?= $cnt['out'] ?></div></div>
    </a>
</section>

<!-- Add / edit product -->
<details class="panel t-details" <?= $edit ? 'open' : '' ?>>
    <summary><?= $edit ? 'Edit product: ' . tt_e($edit['name']) : 'Add a product' ?></summary>
    <div class="t-body">
        <form method="post" action="inventory.php" autocomplete="off">
            <?= tt_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
            <div class="t-form-grid">
                <div class="t-field"><label>Product name *</label>
                    <input class="t-input" name="name" required maxlength="120" value="<?= tt_e($edit['name'] ?? '') ?>"></div>
                <div class="t-field"><label>Category</label>
                    <input class="t-input" name="category" maxlength="60" placeholder="Noodles, Drinks, Load..." value="<?= tt_e($edit['category'] ?? '') ?>"></div>
                <div class="t-field"><label>Cost price (₱)</label>
                    <input class="t-input" name="cost_price" inputmode="decimal" value="<?= $edit ? number_format($edit['cost_price'] / 100, 2, '.', '') : '0' ?>"></div>
                <div class="t-field"><label>Selling price (₱) *</label>
                    <input class="t-input" name="selling_price" inputmode="decimal" required value="<?= $edit ? number_format($edit['selling_price'] / 100, 2, '.', '') : '' ?>"></div>
                <div class="t-field"><label>Reorder level</label>
                    <input class="t-input" name="reorder_level" inputmode="numeric" value="<?= $edit ? (int)$edit['reorder_level'] : 5 ?>"></div>
                <div class="t-field"><label>Expiry date (optional)</label>
                    <input class="t-input" type="date" name="expiry_date" value="<?= tt_e($edit['expiry_date'] ?? '') ?>"></div>
                <?php if (!$edit): ?>
                <div class="t-field"><label>Starting stock</label>
                    <input class="t-input" name="initial_stock" inputmode="numeric" value="0"></div>
                <?php endif; ?>
            </div>
            <?php if ($edit): ?><p class="t-hint">To change the stock count, use the Stock in / out box in the list. That keeps a history.</p><?php endif; ?>
            <div class="t-actions">
                <button class="t-btn primary" type="submit"><?= $edit ? 'Save changes' : 'Add product' ?></button>
                <?php if ($edit): ?><a class="t-btn" href="inventory.php">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</details>

<!-- Spreadsheet import -->
<details class="panel t-details">
    <summary>Import products from CSV or Excel</summary>
    <div class="t-body">
        <p class="t-hint">Drop a .csv or .xlsx file here, or click to choose one. The first worksheet is used. Columns: name, category, cost_price, selling_price, stock, reorder_level, expiry_date.</p>
        <form id="inventory-import-form" method="post" action="inventory.php" enctype="multipart/form-data" class="t-toolbar" style="margin-bottom:0">
            <?= tt_csrf_field() ?>
            <input type="hidden" name="action" value="import">
            <input id="inventory-file" type="file" name="inventory_file" accept=".csv,.txt,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required hidden>
            <label id="inventory-drop" for="inventory-file" style="display:block;flex:1;min-width:240px;padding:22px;border:2px dashed #9aa9bd;border-radius:12px;text-align:center;cursor:pointer;background:#f8fafc">
                <strong id="inventory-file-label">Drop your spreadsheet here or click to browse</strong><br><small>CSV or XLSX · max 2 MB</small>
            </label>
            <button class="t-btn primary" type="submit">Import</button>
            <a class="t-btn" href="inventory.php?template=1">Download blank template</a>
        </form>
        <script>
        (() => {
            const input = document.getElementById('inventory-file');
            const drop = document.getElementById('inventory-drop');
            const label = document.getElementById('inventory-file-label');
            const show = file => { label.textContent = file ? file.name : 'Drop your spreadsheet here or click to browse'; };
            input.addEventListener('change', () => show(input.files[0]));
            ['dragenter', 'dragover'].forEach(type => drop.addEventListener(type, event => { event.preventDefault(); drop.style.background = '#e8f1ff'; drop.style.borderColor = '#2563eb'; }));
            ['dragleave', 'drop'].forEach(type => drop.addEventListener(type, event => { event.preventDefault(); drop.style.background = '#f8fafc'; drop.style.borderColor = '#9aa9bd'; }));
            drop.addEventListener('drop', event => { const file = event.dataTransfer.files[0]; if (!file) return; const ext = file.name.split('.').pop().toLowerCase(); if (!['csv', 'txt', 'xlsx'].includes(ext)) { label.textContent = 'Please choose a CSV or XLSX file'; return; } input.files = event.dataTransfer.files; show(file); });
        })();
        </script>
    </div>
</details>

<!-- Sold by week or month -->
<div class="panel" id="sold" style="margin-bottom:20px">
    <div class="t-toolbar">
        <form method="get" action="inventory.php#sold">
            <select class="t-select" name="view" onchange="this.form.period.value=''; this.form.submit()">
                <option value="week" <?= $view === 'week' ? 'selected' : '' ?>>By week</option>
                <option value="month" <?= $view === 'month' ? 'selected' : '' ?>>By month</option>
            </select>
            <select class="t-select" name="period" onchange="this.form.submit()">
                <?php if (!$periods): ?><option value="">No uploads yet</option><?php endif; ?>
                <?php foreach ($periods as $start): ?>
                <option value="<?= tt_e($start) ?>" <?= $start === $period ? 'selected' : '' ?>><?= tt_e($periodName($start)) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <span class="t-spacer"></span>
        <?php $missing = count(array_filter($sold, static fn(array $r): bool => !isset($byName[mb_strtolower(mb_substr($r['item'], 0, 120))]))); ?>
        <?php if ($missing): ?><a class="t-btn" href="inventory.php?sync=1">Add <?= $missing ?> to product list</a><?php endif; ?>
        <a class="t-btn" href="archive.php">Excel archive</a>
        <a class="t-btn primary" href="upload.php">Upload sales Excel</a>
    </div>
    <div class="t-wrap" style="max-height:420px;overflow:auto">
        <table class="t-table">
            <thead><tr><th>Product sold</th><th class="t-num">Qty sold</th><th class="t-num">Sales</th><th class="t-num">Stock left</th></tr></thead>
            <tbody>
            <?php if (!$sold): ?><tr><td colspan="4" class="t-empty">Upload your sales Excel to see products here.</td></tr><?php endif; ?>
            <?php foreach ($sold as $row): $p = $byName[mb_strtolower(mb_substr($row['item'], 0, 120))] ?? null; ?>
                <tr>
                    <td><div class="t-name"><?= tt_e($row['item']) ?></div></td>
                    <td class="t-num"><b><?= (float)$row['qty'] ?></b></td>
                    <td class="t-num">₱<?= number_format((float)$row['total'], 2) ?></td>
                    <td class="t-num"><?= $p ? (int)$p['stock'] : 'Not in list' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Search + list -->
<div class="panel" id="list">
    <div class="t-toolbar">
        <form method="get" action="inventory.php">
            <input class="t-input" type="search" name="q" placeholder="Search product or category" value="<?= tt_e($q) ?>" style="min-width:220px">
            <select class="t-select" name="status" onchange="this.form.submit()">
                <option value="all"  <?= $status === 'all' ? 'selected' : '' ?>>All products</option>
                <option value="in"   <?= $status === 'in' ? 'selected' : '' ?>>In stock</option>
                <option value="low"  <?= $status === 'low' ? 'selected' : '' ?>>Low stock</option>
                <option value="out"  <?= $status === 'out' ? 'selected' : '' ?>>Out of stock</option>
            </select>
            <button class="t-btn" type="submit">Search</button>
            <?php if ($q !== '' || $status !== 'all'): ?><a class="t-btn" href="inventory.php">Clear</a><?php endif; ?>
        </form>
        <span class="t-spacer"></span>
        <a class="t-btn primary" href="inventory.php?export=1">Export CSV</a>
    </div>

    <div class="t-wrap">
        <table class="t-table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th class="t-num">Price</th>
                    <th class="t-num">Cost</th>
                    <th class="t-num">Stock</th>
                    <th>Status</th>
                    <th>Stock in / out</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$list): ?>
                <tr><td colspan="7" class="t-empty"><?= ($q !== '' || $status !== 'all') ? 'No products match your search.' : 'No products yet. Add one above or import a CSV.' ?></td></tr>
            <?php endif; ?>
            <?php foreach ($list as $p):
                [$label, $color] = inv_status((int)$p['stock'], (int)$p['reorder_level']);
                $expired = $p['expiry_date'] && $p['expiry_date'] < date('Y-m-d');
            ?>
                <tr>
                    <td>
                        <div class="t-name"><?= tt_e($p['name']) ?></div>
                        <div class="t-muted" style="font-size:12px">
                            <?= tt_e($p['category'] ?: 'No category') ?>
                            <?php if ($p['expiry_date']): ?> · exp <?= tt_e($p['expiry_date']) ?><?= $expired ? ' (expired)' : '' ?><?php endif; ?>
                        </div>
                    </td>
                    <td class="t-num"><b><?= tt_peso($p['selling_price']) ?></b></td>
                    <td class="t-num t-muted"><?= tt_peso($p['cost_price']) ?></td>
                    <td class="t-num"><b><?= (int)$p['stock'] ?></b> <span class="t-muted" style="font-size:12px">/ <?= (int)$p['reorder_level'] ?></span></td>
                    <td><span class="t-badge <?= $color ?>"><?= $label ?></span></td>
                    <td>
                        <form method="post" action="inventory.php" class="t-inline">
                            <?= tt_csrf_field() ?>
                            <input type="hidden" name="action" value="stock">
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <input type="hidden" name="back" value="<?= tt_e($q) ?>">
                            <input class="t-input" name="qty" inputmode="numeric" placeholder="Qty" required>
                            <select class="t-select" name="type">
                                <option value="in">In</option>
                                <option value="out">Out</option>
                            </select>
                            <button class="t-btn sm" type="submit">Go</button>
                        </form>
                    </td>
                    <td>
                        <div class="t-actions">
                            <a class="t-btn sm" href="inventory.php?edit=<?= (int)$p['id'] ?>">Edit</a>
                            <form method="post" action="inventory.php" onsubmit="return confirm('Remove this product from the list? Its stock history is kept.');">
                                <?= tt_csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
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

<!-- Adds Upload sales and Excel archive to the sidebar, styled like the Inventory link -->
<script>
(() => {
    const link = [...document.querySelectorAll('a[href$="inventory.php"]')].find(a => a.querySelector('svg'));
    if (!link || document.querySelector('a[href$="upload.php"] svg')) return;
    let after = link;
    [
        ['upload.php', 'Upload sales', '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>'],
        ['archive.php', 'Excel archive', '<rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v12h14V8M10 12h4"/>']
    ].forEach(([href, label, icon]) => {
        const item = link.cloneNode(true);
        item.href = href;
        item.classList.remove('active');
        item.removeAttribute('aria-current');
        item.querySelector('svg').innerHTML = icon;
        const text = [...item.childNodes].reverse().find(n => n.textContent.trim() && n.nodeName.toLowerCase() !== 'svg');
        if (text) text.textContent = label;
        // If each link sits in its own <li>, give the new one its own <li> too
        const li = after.closest('li');
        if (li) {
            const wrap = li.cloneNode(false);
            wrap.classList.remove('active');
            wrap.appendChild(item);
            li.after(wrap);
        } else {
            after.after(item);
        }
        after = item;
    });
})();
</script>

<script src="account.js"></script>

<?php tt_footer(); ?>