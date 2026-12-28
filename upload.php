<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
sales_tables($pdo);
if (empty($_SESSION['upload_csrf'])) $_SESSION['upload_csrf'] = bin2hex(random_bytes(32));
$message = '';
$ok = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!hash_equals($_SESSION['upload_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Your session expired. Please try again.');
        }
        $file = $_FILES['excel'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2_000_000
            || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new RuntimeException('Choose an .xlsx file smaller than 2 MB.');
        }
        [$sales, $low, $skipped] = parse_sales(xlsx_read($file['tmp_name']));
        if (!$sales) throw new RuntimeException('No sales found. Each day needs a date line, then Item, Quantity and Amount columns.');

        // Has this exact file, or any of its dates, been uploaded before?
        archive_table($pdo);
        $hash = hash_file('sha256', $file['tmp_name']);
        $sameFile = null;
        foreach ($pdo->query('SELECT stored_name, uploaded_at FROM excel_uploads ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $old) {
            $path = ARCHIVE_DIR . '/' . $old['stored_name'];
            if (is_file($path) && hash_file('sha256', $path) === $hash) { $sameFile = $old['uploaded_at']; break; }
        }
        $dates = array_values(array_unique(array_column($sales, 0)));
        $find = $pdo->prepare('SELECT COUNT(DISTINCT sale_date) FROM sales WHERE sale_date IN (' . implode(',', array_fill(0, count($dates), '?')) . ')');
        $find->execute($dates);
        $savedDates = (int)$find->fetchColumn();
        $warning = $sameFile ? 'This exact file was already uploaded on ' . date('M j, Y g:i a', strtotime($sameFile)) . '.'
            : ($savedDates ? "Sales for $savedDates of the " . count($dates) . ' dates in this file are already saved.' : '');

        // The page asks first, before anything is saved
        if (isset($_POST['check'])) {
            header('Content-Type: application/json');
            echo json_encode(['warning' => $warning]);
            exit;
        }
        if ($warning !== '' && ($_POST['confirmed'] ?? '') !== '1') {
            throw new RuntimeException($warning . ' Nothing was changed.');
        }
        $newProducts = save_sales($pdo, $sales, $low);
        if (!$sameFile) archive_upload($pdo, $file, count($sales), (float)array_sum(array_column($sales, 3)));
        $ok = true;
        $message = count($sales) . ' sales lines saved, total ₱' . number_format(array_sum(array_column($sales, 3)), 2)
            . ". $newProducts new products added to Inventory."
            . ($skipped ? " Skipped $skipped lines with no quantity or amount." : '');
    } catch (Throwable $ex) {
        $message = $ex->getMessage();
        if (isset($_POST['check'])) {
            header('Content-Type: application/json');
            echo json_encode(['error' => $message]);
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Upload sales | TindaTrack</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; color: #1b2430;
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        background: radial-gradient(circle at 15% 10%, #e0e7ff, transparent 45%),
                    radial-gradient(circle at 90% 90%, #dcfce7, transparent 45%), #f4f6fb; }
    .card { width: 100%; max-width: 540px; background: #fff; border-radius: 24px; padding: 32px;
        box-shadow: 0 24px 60px rgba(40, 45, 110, .14); }
    h1 { margin: 0; font-size: 26px; letter-spacing: -.5px; }
    .sub { margin: 6px 0 22px; color: #6b778c; font-size: 14px; }
    .drop { display: block; text-align: center; padding: 40px 20px; border: 2px dashed #c7cbf5;
        border-radius: 18px; background: #f8f8ff; cursor: pointer; transition: .2s; }
    .drop:hover, .drop.over, .drop:focus-within { border-color: #4f46e5; background: #eef0ff; }
    .drop.over { transform: scale(1.02); box-shadow: 0 0 0 6px rgba(79, 70, 229, .12); }
    .drop.ready { border-style: solid; border-color: #16a34a; background: #e8f7ee; }
    .icon { width: 68px; height: 68px; margin: 0 auto 14px; border-radius: 20px; display: grid; place-items: center;
        color: #fff; background: linear-gradient(135deg, #6366f1, #4f46e5); box-shadow: 0 10px 22px rgba(79, 70, 229, .35); }
    .drop.over .icon { animation: bounce .6s infinite alternate; }
    .ready .icon { background: linear-gradient(135deg, #22c55e, #16a34a); box-shadow: 0 10px 22px rgba(22, 163, 74, .3); }
    @keyframes bounce { to { transform: translateY(-8px); } }
    .drop strong { display: block; font-size: 17px; overflow-wrap: anywhere; }
    .drop span { font-size: 13px; color: #6b778c; }
    input[type=file] { position: absolute; opacity: 0; width: 1px; height: 1px; }
    button { width: 100%; margin-top: 18px; padding: 14px; border: 0; border-radius: 14px; cursor: pointer;
        font: 600 15px system-ui, sans-serif; color: #fff; background: #4f46e5; transition: .2s; }
    button:hover:not(:disabled) { background: #4338ca; }
    button:disabled { background: #c9ccda; cursor: not-allowed; }
    .msg { padding: 12px 16px; border-radius: 12px; margin-bottom: 18px; font-size: 14px; }
    .good { background: #e8f7ee; color: #146c34; }
    .bad { background: #fdeaea; color: #b91c1c; }
    .back { display: block; margin-top: 16px; text-align: center; color: #4f46e5; font-size: 14px; text-decoration: none; }
    .done { position: fixed; inset: 0; z-index: 9; display: grid; place-content: center; justify-items: center; gap: 12px;
        padding: 20px; text-align: center; background: #f4f6fb; animation: fade .35s ease both; }
    .done .check { width: 96px; height: 96px; border-radius: 50%; display: grid; place-items: center; font-size: 48px;
        color: #fff; background: #16a34a; animation: pop .5s .15s cubic-bezier(.2, 1.6, .4, 1) both; }
    .done h2 { margin: 8px 0 0; }
    .done p { margin: 0; color: #6b778c; }
    .track { width: 220px; height: 6px; border-radius: 9px; background: #e6eaf2; overflow: hidden; }
    .track i { display: block; height: 100%; background: #4f46e5; animation: load 2s linear both; }
    .done.leave { opacity: 0; transform: scale(1.06); transition: .4s; animation: none; }
    @keyframes fade { from { opacity: 0; } }
    @keyframes pop { from { transform: scale(0); } }
    @keyframes load { from { width: 0; } to { width: 100%; } }
</style>
<link rel="stylesheet" href="theme.css?v=1">
<style>
    html body dialog { max-width: 420px; padding: 26px; border: 1px solid var(--line); border-radius: 6px; background: var(--surface); color: var(--ink); }
    dialog::backdrop { background: rgba(29, 43, 36, .6); }
    dialog h2 { margin: 0 0 10px; }
    dialog p { font-size: 14px; line-height: 1.5; }
    .choices { display: flex; gap: 10px; }
    html body .choices button { flex: 1; margin-top: 8px; }
    html body .card dialog button, html body dialog #cancel { background: transparent; color: var(--ink); border: 1px solid var(--line); }
    html body dialog #replace { background: var(--red); border: 0; color: #fff; }
</style>
</head>
<body>
<?php if ($ok): ?>
<div class="done" id="done" role="status">
    <div class="check">✓</div>
    <h2>Upload complete</h2>
    <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    <p>Opening your dashboard…</p>
    <div class="track"><i></i></div>
</div>
<script>
    setTimeout(() => document.getElementById('done').classList.add('leave'), 2000);
    setTimeout(() => location.replace('dashboard.php'), 2400);
</script>
<noscript><meta http-equiv="refresh" content="3;url=dashboard.php"></noscript>
<?php endif; ?>
<main class="card">
    <h1>Upload sales</h1>
    <p class="sub">Uploading the same dates again replaces them, so nothing is counted twice.</p>
    <?php if ($message): ?>
        <div class="msg <?= $ok ? 'good' : 'bad' ?>"><?= $ok ? '✓ ' : '⚠ ' ?><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" id="form">
        <input type="hidden" name="csrf" value="<?= $_SESSION['upload_csrf'] ?>">
        <input type="hidden" name="confirmed" id="confirmed" value="">
        <label class="drop" id="drop">
            <div class="icon"><svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5M4 20h16"/></svg></div>
            <strong id="title">Drag and drop your Excel file here</strong>
            <span id="hint">or click to browse · .xlsx up to 2 MB</span>
            <input type="file" name="excel" id="file" accept=".xlsx">
        </label>
        <button id="send" disabled>Upload file</button>
    </form>
    <a class="back" href="dashboard.php">← Back to dashboard</a>
    <a class="back" href="archive.php">Excel archive</a>
</main>
<dialog id="popup">
    <h2>Already uploaded</h2>
    <p id="warning"></p>
    <p>If you continue, the saved sales for those dates are <b>replaced</b> with this file, not added twice.</p>
    <div class="choices">
        <button type="button" id="cancel">Cancel</button>
        <button type="button" id="replace">Replace</button>
    </div>
</dialog>
<script>
    const $ = id => document.getElementById(id);
    const drop = $('drop'), input = $('file'), send = $('send');

    function show() {
        const f = input.files[0];
        const good = !!f && /\.xlsx$/i.test(f.name) && f.size <= 2000000;
        drop.classList.toggle('ready', good);
        send.disabled = !good;
        $('title').textContent = good ? f.name : 'Drag and drop your Excel file here';
        $('hint').textContent = good ? Math.ceil(f.size / 1024) + ' KB · ready to upload'
            : f ? 'Please choose an .xlsx file up to 2 MB' : 'or click to browse · .xlsx up to 2 MB';
    }
    input.addEventListener('change', show);

    // Stop the browser from opening a file dropped outside the box
    ['dragover', 'drop'].forEach(n => window.addEventListener(n, e => e.preventDefault()));
    ['dragenter', 'dragover'].forEach(n => drop.addEventListener(n, () => drop.classList.add('over')));
    drop.addEventListener('dragleave', e => { if (!drop.contains(e.relatedTarget)) drop.classList.remove('over'); });
    drop.addEventListener('drop', e => {
        drop.classList.remove('over');
        if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; show(); }
    });
    const form = $('form'), popup = $('popup');
    const reset = () => { send.disabled = false; send.textContent = 'Upload file'; $('confirmed').value = ''; };
    const go = () => { send.textContent = 'Uploading…'; form.submit(); };

    form.addEventListener('submit', async e => {
        e.preventDefault();
        send.disabled = true;
        send.textContent = 'Checking…';
        const data = new FormData(form);
        data.append('check', '1');
        let answer;
        try { answer = await (await fetch('upload.php', { method: 'POST', body: data })).json(); }
        catch { answer = {}; }
        if (answer.warning) {
            $('warning').textContent = answer.warning;
            popup.showModal();
        } else {
            go(); // errors are shown by the page itself
        }
    });
    $('cancel').addEventListener('click', () => popup.close());
    $('replace').addEventListener('click', () => { $('confirmed').value = '1'; popup.close('yes'); });
    popup.addEventListener('close', () => { popup.returnValue === 'yes' ? go() : reset(); popup.returnValue = ''; });
</script>
</body>
</html>