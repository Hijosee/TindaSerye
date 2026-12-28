<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tt_csrf_check();
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="tindatrack_backup_' . date('Y-m-d_His') . '.sql"');
    echo "-- TindaTrack backup. Restore with phpMyAdmin > Import.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$table]) {
        $name = '`' . str_replace('`', '``', $table) . '`';
        $create = $pdo->query("SHOW CREATE TABLE $name")->fetch(PDO::FETCH_NUM)[1];
        echo "DROP TABLE IF EXISTS $name;\n$create;\n";
        $rows = $pdo->query("SELECT * FROM $name");
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $columns = implode(',', array_map(static fn($c) => '`' . str_replace('`', '``', (string)$c) . '`', array_keys($row)));
            $values = implode(',', array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row));
            echo "INSERT INTO $name ($columns) VALUES ($values);\n";
        }
        echo "\n";
    }
    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    exit;
}

tt_header('Backup', 'backup', 'Keep a copy of your store records');
theme_extras();
?>
<div class="panel">
    <h2 class="panel-title">Download everything</h2>
    <p>One file with your products, sales, utang, expenses, money taken and accounts.</p>
    <p>Copy it to a USB drive or your private Google Drive. Do not put it on GitHub or share it.</p>
    <form method="post" action="backup.php">
        <?= tt_csrf_field() ?>
        <button class="t-btn primary" type="submit">Download backup</button>
    </form>
</div>
<?php tt_footer(); ?>