<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
archive_table($pdo);

if (isset($_GET['id'])) {
    $q = $pdo->prepare('SELECT original_name, stored_name FROM excel_uploads WHERE id = ?');
    $q->execute([(int)$_GET['id']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $path = $row ? ARCHIVE_DIR . '/' . basename($row['stored_name']) : '';
    if (!$row || !is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($row['original_name']));
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
$files = $pdo->query('SELECT * FROM excel_uploads ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
tt_header('Excel archive', 'archive', 'Download the sales files you uploaded');
theme_extras();
?>

<div class="panel">
    <div class="t-toolbar">
        <span class="t-spacer"></span>
        <a class="t-btn primary" href="upload.php">Upload sales Excel</a>
    </div>
    <div class="t-wrap">
        <table class="t-table">
            <thead><tr><th>File</th><th>Uploaded</th><th class="t-num">Lines</th><th class="t-num">Total</th><th></th></tr></thead>
            <tbody>
            <?php if (!$files): ?><tr><td colspan="5" class="t-empty">No files yet. Files you upload appear here.</td></tr><?php endif; ?>
            <?php foreach ($files as $f): ?>
                <tr>
                    <td><div class="t-name"><?= tt_e($f['original_name']) ?></div></td>
                    <td><?= date('M j, Y · g:i a', strtotime($f['uploaded_at'])) ?></td>
                    <td class="t-num"><?= (int)$f['line_count'] ?></td>
                    <td class="t-num">₱<?= number_format((float)$f['total'], 2) ?></td>
                    <td class="t-num"><a class="t-btn sm" href="archive.php?id=<?= (int)$f['id'] ?>">Download</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php tt_footer(); ?>