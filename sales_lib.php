<?php
declare(strict_types=1);

// Shared by dashboard.php and upload.php: sales tables and the Excel reader.

/* Names that mean the same item. To merge more, add a line: 'other spelling' => 'Name to keep' (left side in small letters). */
const SAME_ITEMS = [
    'egg' => 'Eggs',
    'coffee' => 'Premium coffee',
    'premium cafe' => 'Premium coffee',
];

function item_name(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    $key = mb_strtolower($name);
    return $GLOBALS['item_aliases'][$key] ?? SAME_ITEMS[$key] ?? $name;
}

/** Ignores capitals, spaces, punctuation and a final "s": "Super stick" = "superstick" = "Super Sticks". */
function name_key(string $name): string
{
    return preg_replace('/s$/', '', preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name)));
}

/** Renames one item in the saved sales and hides its extra product. */
function merge_item(PDO $pdo, string $old, string $new): void
{
    $pdo->prepare('UPDATE sales SET item = ? WHERE LOWER(TRIM(item)) = ?')->execute([$new, mb_strtolower($old)]);
    if (mb_strtolower($old) === mb_strtolower($new)) return;
    $find = $pdo->prepare('SELECT id FROM products WHERE LOWER(name) = ? AND is_active = 1 LIMIT 1');
    $find->execute([mb_strtolower($old)]);
    $id = $find->fetchColumn();
    if (!$id) return;
    $find->execute([mb_strtolower($new)]);
    if (!$find->fetchColumn()) {
        $pdo->prepare('UPDATE products SET name = ? WHERE id = ?')->execute([$new, $id]);
    } else {
        // Hide the extra copy only if it has no stock history of its own
        $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?
            AND NOT EXISTS (SELECT 1 FROM stock_movements WHERE product_id = ?)')->execute([$id, $id]);
    }
}

/** Cleans up repeated names automatically: your renames first, then near-identical spellings. */
function merge_same_items(PDO $pdo): void
{
    $GLOBALS['item_aliases'] = [];
    foreach ($pdo->query('SELECT old_name, new_name FROM item_aliases')->fetchAll(PDO::FETCH_NUM) as [$old, $new]) {
        $GLOBALS['item_aliases'][mb_strtolower($old)] = $new;
    }
    $names = $pdo->query('SELECT MIN(item) FROM sales GROUP BY item ORDER BY COUNT(*) DESC, MIN(item)')->fetchAll(PDO::FETCH_COLUMN);
    $keep = [];
    foreach ($names as $name) {
        $new = item_name($name);
        $key = name_key($new);
        if ($key !== '') $new = $keep[$key] ??= $new; // the most used spelling wins
        if ($new !== $name) merge_item($pdo, $name, $new);
    }
}

function sales_tables(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS sales (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        sale_date DATE NOT NULL,
        item VARCHAR(150) NOT NULL,
        quantity DECIMAL(10,2) NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        cost_each DECIMAL(10,2) NULL,
        INDEX (sale_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS low_stock_list (
        item VARCHAR(150) NOT NULL PRIMARY KEY
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS item_aliases (
        old_name VARCHAR(150) NOT NULL PRIMARY KEY,
        new_name VARCHAR(150) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS store_settings (
        name VARCHAR(40) NOT NULL PRIMARY KEY,
        value DECIMAL(10,2) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    merge_same_items($pdo);
}

/** Returns ['Sheet name' => [ [columnLetter => value], ... ]] */
function xlsx_read(string $path): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Enable extension=zip in php.ini, then restart Apache.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('This is not a valid .xlsx file.');
    }
    $xml = static function (string $name) use ($zip): ?SimpleXMLElement {
        $data = $zip->getFromName($name);
        return $data === false ? null : (simplexml_load_string($data) ?: null);
    };
    $text = static function (SimpleXMLElement $node): string {
        $out = (string)$node->t;
        foreach ($node->r as $run) $out .= (string)$run->t;
        return $out;
    };

    $strings = [];
    if ($shared = $xml('xl/sharedStrings.xml')) {
        foreach ($shared->si as $si) $strings[] = $text($si);
    }
    $book = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    if (!$book || !$rels) throw new RuntimeException('Could not read this Excel file.');
    $targets = [];
    foreach ($rels->Relationship as $r) $targets[(string)$r['Id']] = (string)$r['Target'];

    $sheets = [];
    foreach ($book->sheets->sheet as $s) {
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $targets[$rid] ?? '';
        $file = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
        $sheet = $xml($file);
        if (!$sheet) continue;
        $rows = [];
        foreach ($sheet->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $col = preg_replace('/\d+/', '', (string)$c['r']);
                $type = (string)$c['t'];
                if ($type === 's') $value = $strings[(int)$c->v] ?? '';
                elseif ($type === 'inlineStr') $value = $text($c->is);
                else $value = (string)$c->v;
                if (trim($value) !== '') $cells[$col] = trim($value);
            }
            if ($cells) $rows[] = $cells;
        }
        $sheets[(string)$s['name']] = $rows;
    }
    $zip->close();
    return $sheets;
}

/** A date heading is either "November 29, 2026" or a real Excel date alone on its row. */
function row_date(array $row): ?string
{
    if (count($row) !== 1 || !isset($row['A'])) return null;
    $v = $row['A'];
    if (is_numeric($v) && $v > 40000 && $v < 80000) {
        return gmdate('Y-m-d', (int)(((float)$v - 25569) * 86400));
    }
    $d = DateTimeImmutable::createFromFormat('!F j, Y', $v);
    return $d ? $d->format('Y-m-d') : null;
}

function parse_sales(array $sheets): array
{
    $sales = [];
    $low = null;
    $skipped = 0;
    foreach ($sheets as $name => $rows) {
        if (strcasecmp(trim($name), 'Low Stock') === 0) {
            $low = [];
            foreach ($rows as $row) {
                $item = $row['A'] ?? '';
                if ($item !== '' && !in_array(strtolower($item), ['item', 'low stock'], true)) $low[] = $item;
            }
            continue;
        }
        $date = null;
        $cols = [];
        foreach ($rows as $row) {
            if ($found = row_date($row)) { $date = $found; continue; }
            $lower = array_map('strtolower', $row);
            if (in_array('item', $lower, true) && in_array('quantity', $lower, true)) {
                $cols = [];
                foreach ($lower as $col => $title) {
                    if ($title === 'item') $cols['item'] = $col;
                    elseif ($title === 'quantity') $cols['qty'] = $col;
                    elseif (str_starts_with($title, 'amount')) $cols['amount'] = $col;
                    elseif (str_starts_with($title, 'cost')) $cols['cost'] = $col;
                }
                continue;
            }
            if (!$date || !isset($cols['item'], $cols['qty'], $cols['amount'])) continue;
            $item = $row[$cols['item']] ?? '';
            if ($item === '' || stripos($item, 'total') !== false) continue;
            $qty = $row[$cols['qty']] ?? '';
            $amount = $row[$cols['amount']] ?? '';
            if (!is_numeric($qty) || !is_numeric($amount)) { $skipped++; continue; }
            $cost = isset($cols['cost']) ? ($row[$cols['cost']] ?? '') : '';
            $sales[] = [$date, mb_substr(item_name($item), 0, 150), (float)$qty, (float)$amount, is_numeric($cost) ? (float)$cost : null];
        }
    }
    return [$sales, $low, $skipped];
}

/** Adds items that are not in the product list yet. Existing products are left as they are. */
function add_new_products(PDO $pdo, array $sales): int
{
    usort($sales, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $items = [];
    foreach ($sales as [, $name, $qty, $amount, $cost]) {
        if ($qty <= 0) continue;
        $name = mb_substr($name, 0, 120);
        // The newest date wins for the price
        $items[mb_strtolower($name)] = [$name, round($amount / $qty, 2), $cost ?? ($items[mb_strtolower($name)][2] ?? 0)];
    }
    $find = $pdo->prepare('SELECT 1 FROM products WHERE LOWER(name) = LOWER(?) LIMIT 1');
    $insert = $pdo->prepare("INSERT INTO products (name, category, selling_price, cost_price, is_active) VALUES (?, '', ?, ?, 1)");
    $added = 0;
    foreach ($items as $item) {
        $find->execute([$item[0]]);
        if ($find->fetchColumn()) continue;
        $insert->execute($item);
        $added++;
    }
    return $added;
}

/** Uploading the same dates again replaces them, so nothing is counted twice. Returns new products added. */
function save_sales(PDO $pdo, array $sales, ?array $low): int
{
    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE FROM sales WHERE sale_date = ?');
        foreach (array_unique(array_column($sales, 0)) as $date) $delete->execute([$date]);
        $insert = $pdo->prepare('INSERT INTO sales (sale_date, item, quantity, amount, cost_each) VALUES (?, ?, ?, ?, ?)');
        foreach ($sales as $row) $insert->execute($row);
        if ($low !== null) {
            $pdo->exec('DELETE FROM low_stock_list');
            $add = $pdo->prepare('INSERT IGNORE INTO low_stock_list (item) VALUES (?)');
            foreach ($low as $item) $add->execute([mb_substr($item, 0, 150)]);
        }
        $added = add_new_products($pdo, $sales);
        $pdo->commit();
        return $added;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

const ARCHIVE_DIR = __DIR__ . '/excel_archive';

function archive_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS excel_uploads (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        original_name VARCHAR(200) NOT NULL,
        stored_name VARCHAR(60) NOT NULL,
        line_count INT UNSIGNED NOT NULL,
        total DECIMAL(12,2) NOT NULL,
        uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/** Keeps a copy of the uploaded file. Direct browser access to the folder is blocked. */
function archive_upload(PDO $pdo, array $file, int $lines, float $total): void
{
    archive_table($pdo);
    if (!is_dir(ARCHIVE_DIR) && !mkdir(ARCHIVE_DIR, 0755)) {
        throw new RuntimeException('Sales were saved, but the archive folder could not be created.');
    }
    file_put_contents(ARCHIVE_DIR . '/.htaccess', "Require all denied\n");
    $stored = bin2hex(random_bytes(16)) . '.xlsx';
    if (!move_uploaded_file($file['tmp_name'], ARCHIVE_DIR . '/' . $stored)) {
        throw new RuntimeException('Sales were saved, but the file could not be archived.');
    }
    $pdo->prepare('INSERT INTO excel_uploads (original_name, stored_name, line_count, total) VALUES (?, ?, ?, ?)')
        ->execute([mb_substr(basename($file['name']), 0, 200), $stored, $lines, $total]);
}

/** Theme plus the Upload sales and Excel archive sidebar links, for pages built with tt_header(). */
function theme_extras(): void
{
    echo <<<'HTML'
<link rel="stylesheet" href="theme.css?v=3">
<script src="account.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const link = [...document.querySelectorAll('a[href$="inventory.php"]')].find(a => a.querySelector('svg'));
    if (!link) return;
    const menu = link.closest('nav') || link.parentElement;
    let after = link;
    [
        ['upload.php', 'Upload sales', '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>'],
        ['archive.php', 'Excel archive', '<rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v12h14V8M10 12h4"/>']
    ].forEach(([href, label, icon]) => {
        const found = menu.querySelector('a[href$="' + href + '"]');
        if (found) { after = found; return; }
        const item = link.cloneNode(true);
        item.href = href;
        item.classList.remove('active');
        item.removeAttribute('aria-current');
        item.querySelector('svg').innerHTML = icon;
        const text = [...item.childNodes].reverse().find(n => n.textContent.trim() && n.nodeName.toLowerCase() !== 'svg');
        if (text) text.textContent = label;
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
    const page = location.pathname.split('/').pop();
    menu.querySelectorAll('a').forEach(a => a.classList.toggle('active', a.getAttribute('href') === page));
});
</script>
HTML;
}

/**
 * Cost of one piece for a sales line: the Excel value, then the product's cost price,
 * then an estimate from your usual profit percentage.
 */
const SALE_COST = 'COALESCE(sales.cost_each, (SELECT NULLIF(p.cost_price, 0) FROM products p
    WHERE LOWER(CONVERT(p.name USING utf8mb4)) COLLATE utf8mb4_general_ci
        = LOWER(CONVERT(LEFT(sales.item, 120) USING utf8mb4)) COLLATE utf8mb4_general_ci
    ORDER BY p.is_active DESC, p.id LIMIT 1),
    (SELECT sales.amount / NULLIF(sales.quantity, 0) * (1 - st.value / 100) FROM store_settings st WHERE st.name = \'margin\'))';