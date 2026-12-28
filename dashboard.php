<?php
declare(strict_types=1);

require_once __DIR__ . '/php/includes/tinda.php';
require_once __DIR__ . '/sales_lib.php';
require_login();

$pdo = tt_db();
sales_tables($pdo);
$username = (string)($_SESSION['username'] ?? 'User');

const DASH_BALANCE_SQL = "ROUND(COALESCE(SUM(CASE WHEN l.entry_type = 'utang' THEN l.amount ELSE -l.amount END), 0) * 100)";

$topDebtors = $pdo->query('SELECT c.id, c.name, ' . DASH_BALANCE_SQL . ' AS balance
    FROM customers c JOIN utang_ledger l ON l.customer_id = c.id
    WHERE c.is_active = 1 GROUP BY c.id HAVING balance > 0
    ORDER BY balance DESC, c.name LIMIT 5')->fetchAll();
$totalUtang = (int)$pdo->query('SELECT ' . DASH_BALANCE_SQL . '
    FROM customers c JOIN utang_ledger l ON l.customer_id = c.id WHERE c.is_active = 1')->fetchColumn();

// "Week" and "month" follow the newest date in your uploaded Excel file
$latest = $pdo->query('SELECT MAX(sale_date) FROM sales')->fetchColumn();
$last = new DateTimeImmutable($latest ?: 'today');
$weekStart = $last->modify('monday this week');
$weekEnd = $weekStart->modify('+6 days');
$monthStart = $last->modify('first day of this month');
$monthEnd = $last->modify('last day of this month');

// Profit is null when any line has no cost, so it is never guessed
function totals(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $q = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS sales,
        SUM(amount - quantity * ' . SALE_COST . ') AS profit,
        COUNT(*) - COUNT(' . SALE_COST . ') AS missing
        FROM sales WHERE sale_date BETWEEN ? AND ?');
    $q->execute([$from->format('Y-m-d'), $to->format('Y-m-d')]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    $known = (int)$r['missing'] === 0 && $r['profit'] !== null;
    return ['sales' => (float)$r['sales'], 'profit' => $known ? (float)$r['profit'] : null];
}
$week = totals($pdo, $weekStart, $weekEnd);
$month = totals($pdo, $monthStart, $monthEnd);

$q = $pdo->prepare('SELECT sale_date, SUM(amount) FROM sales WHERE sale_date BETWEEN ? AND ? GROUP BY sale_date');
$q->execute([$weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d')]);
$daily = $q->fetchAll(PDO::FETCH_KEY_PAIR);
$sales = ['labels' => [], 'data' => []];
for ($i = 0; $i < 7; $i++) {
    $day = $weekStart->modify("+$i days");
    $sales['labels'][] = $day->format('D j');
    $sales['data'][] = (float)($daily[$day->format('Y-m-d')] ?? 0);
}

// Necessary items: what sold the most pieces this month
$q = $pdo->prepare('SELECT item, SUM(quantity) AS qty, SUM(amount) AS total FROM sales
    WHERE sale_date BETWEEN ? AND ? GROUP BY item ORDER BY qty DESC, total DESC LIMIT 5');
$q->execute([$monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d')]);
$best = $q->fetchAll(PDO::FETCH_ASSOC);

$lowStock = $pdo->query('SELECT item FROM low_stock_list ORDER BY item')->fetchAll(PDO::FETCH_COLUMN);

// Analytics across everything uploaded
$allDays = $pdo->query('SELECT sale_date, SUM(amount) AS total FROM sales GROUP BY sale_date ORDER BY sale_date')->fetchAll(PDO::FETCH_KEY_PAIR);
$weeks = $months = [];
$weekdays = array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], []);
foreach ($allDays as $date => $total) {
    $d = new DateTimeImmutable($date);
    $w = $d->modify('monday this week')->format('M j');
    $m = $d->format('M Y');
    $weeks[$w] = ($weeks[$w] ?? 0) + (float)$total;
    $months[$m] = ($months[$m] ?? 0) + (float)$total;
    $weekdays[$d->format('D')][] = (float)$total;
}
$average = $allDays ? array_sum($allDays) / count($allDays) : 0;
$bestDay = $allDays ? array_search(max($allDays), $allDays) : null;
$top = $pdo->query('SELECT item, SUM(amount) AS total FROM sales GROUP BY item ORDER BY total DESC')->fetchAll(PDO::FETCH_KEY_PAIR);
$top = array_map('floatval', $top);
$share = array_slice($top, 0, 5, true);
if (count($top) > 5) $share['Others'] = array_sum(array_slice($top, 5));
$charts = [
    'weekly' => ['line', array_keys($weeks), array_values($weeks)],
    'monthly' => ['bar', array_keys($months), array_values($months)],
    'weekday' => ['bar', array_keys($weekdays), array_values(array_map(static fn(array $v) => $v ? round(array_sum($v) / count($v), 2) : 0, $weekdays))],
    'items' => ['bar', array_keys(array_slice($top, 0, 8, true)), array_values(array_slice($top, 0, 8, true))],
    'share' => ['doughnut', array_keys($share), array_values($share)],
];

function peso(int|float $n): string
{
    return '₱' . number_format($n, 0);
}
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
$range = $latest ? $weekStart->format('M j') . ' to ' . $weekEnd->format('M j') : 'No sales uploaded yet';
$cards = [
    'Sales this week' => peso($week['sales']),
    'Profit this week' => $week['profit'] === null ? '—' : peso($week['profit']),
    'Sales in ' . $last->format('F') => peso($month['sales']),
    'Profit in ' . $last->format('F') => $month['profit'] === null ? '—' : peso($month['profit']),
    'Total utang' => peso($totalUtang / 100),
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard | TindaTrack</title>
    <link rel="stylesheet" href="php/public/assets/bootstrap.min.css">
    <style>
        :root {
            --bg: #f4f6fb;
            --surface: #ffffff;
            --ink: #1b2430;
            --muted: #6b778c;
            --line: #e6eaf2;
            --brand: #4f46e5;
            --brand-soft: #eef0ff;
            --green: #16a34a;
            --green-soft: #e8f7ee;
            --amber: #d97706;
            --amber-soft: #fff4e0;
            --red: #dc2626;
            --red-soft: #fdeaea;
            --blue: #2563eb;
            --blue-soft: #e8f0ff;
            --radius: 16px;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--ink);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
        }

        /* ---------- Layout ---------- */
        .app { display: flex; min-height: 100vh; }
        .sidebar {
            width: 248px;
            background: var(--surface);
            border-right: 1px solid var(--line);
            padding: 24px 16px;
            display: flex;
            flex-direction: column;
            position: sticky;
            top: 0;
            height: 100vh;
        }
        .brand { display: flex; align-items: center; gap: 12px; padding: 0 8px 24px; }
        .brand-logo {
            width: 40px; height: 40px; border-radius: 12px;
            background: var(--brand); color: #fff;
            display: grid; place-items: center; font-weight: 700; font-size: 18px;
        }
        .brand-name { font-weight: 700; font-size: 18px; letter-spacing: -.2px; }
        .brand-sub { font-size: 12px; color: var(--muted); }
        .nav-label {
            font-size: 11px; text-transform: uppercase; letter-spacing: .08em;
            color: var(--muted); padding: 8px 12px; margin-top: 8px;
        }
        .menu a {
            display: flex; align-items: center; gap: 12px;
            padding: 11px 12px; border-radius: 12px;
            color: var(--ink); text-decoration: none; font-weight: 500; font-size: 15px;
        }
        .menu a:hover { background: var(--bg); }
        .menu a.active { background: var(--brand-soft); color: var(--brand); }
        .menu svg { width: 20px; height: 20px; flex: none; }
        .sidebar-foot { margin-top: auto; }
        .logout {
            display: flex; align-items: center; gap: 12px; padding: 11px 12px;
            border-radius: 12px; color: var(--red); text-decoration: none; font-weight: 500;
        }
        .logout:hover { background: var(--red-soft); }
        .logout svg { width: 20px; height: 20px; }

        .main { flex: 1; min-width: 0; padding: 28px 32px 48px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
        .menu-btn {
            display: none; border: 1px solid var(--line); background: var(--surface);
            border-radius: 12px; width: 42px; height: 42px; cursor: pointer;
        }
        .menu-btn svg { width: 22px; height: 22px; }
        .topbar h1 { font-size: 26px; font-weight: 700; margin: 0; letter-spacing: -.4px; }
        .topbar p { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
        .user-chip {
            display: flex; align-items: center; gap: 10px;
            background: var(--surface); border: 1px solid var(--line);
            padding: 6px 14px 6px 6px; border-radius: 999px; font-weight: 500; font-size: 14px;
        }
        .avatar {
            width: 32px; height: 32px; border-radius: 50%;
            background: var(--brand); color: #fff; display: grid; place-items: center; font-weight: 600;
        }

        /* ---------- Cards ---------- */
        .grid { display: grid; gap: 20px; }
        .stats { grid-template-columns: repeat(5, 1fr); margin-bottom: 20px; }
        .panel {
            background: var(--surface); border: 1px solid var(--line);
            border-radius: var(--radius); padding: 20px;
        }
        .stat { display: flex; gap: 16px; align-items: center; }
        .stat-icon { width: 48px; height: 48px; border-radius: 14px; display: grid; place-items: center; flex: none; }
        .stat-icon svg { width: 24px; height: 24px; }
        .stat-label { font-size: 13px; color: var(--muted); }
        .stat-value { font-size: 26px; font-weight: 700; letter-spacing: -.5px; line-height: 1.2; }
        .i-green { background: var(--green-soft); color: var(--green); }
        .i-blue  { background: var(--blue-soft);  color: var(--blue); }
        .i-amber { background: var(--amber-soft); color: var(--amber); }
        .i-red   { background: var(--red-soft);   color: var(--red); }

        .two { grid-template-columns: 1.6fr 1fr; margin-bottom: 20px; }
        .two-equal { grid-template-columns: 1fr 1fr; }
        .panel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
        .panel-title { font-size: 16px; font-weight: 600; margin: 0; }
        .panel-sub { font-size: 13px; color: var(--muted); margin: 2px 0 0; }
        .fill { display: flex; flex-direction: column; }
        .chart-box { position: relative; flex: 1; min-height: 280px; }
        .chart-box canvas { position: absolute; inset: 0; width: 100% !important; height: 100% !important; }

        .seg { display: inline-flex; background: var(--bg); border-radius: 10px; padding: 3px; }
        .seg button {
            border: 0; background: transparent; padding: 6px 14px; border-radius: 8px;
            font-size: 13px; font-weight: 500; color: var(--muted); cursor: pointer;
        }
        .seg button.on { background: var(--surface); color: var(--brand); box-shadow: 0 1px 3px rgba(20, 30, 60, .12); }

        /* ---------- Lists ---------- */
        .list { list-style: none; margin: 0; padding: 0; }
        .list li { padding: 12px 0; border-top: 1px solid var(--line); }
        .list li:first-child { border-top: 0; padding-top: 0; }
        .between { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .item-name { font-weight: 500; font-size: 14px; }
        .item-meta { font-size: 12px; color: var(--muted); }
        .bar { height: 6px; border-radius: 999px; background: var(--bg); margin-top: 8px; overflow: hidden; }
        .bar span { display: block; height: 100%; border-radius: 999px; }
        .badge-pill { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; }
        .b-red   { background: var(--red-soft);   color: var(--red); }
        .b-amber { background: var(--amber-soft); color: var(--amber); }
        .amount { font-weight: 600; font-size: 14px; }
        .link { color: var(--brand); font-size: 13px; font-weight: 500; text-decoration: none; }
        .link:hover { text-decoration: underline; }

        .quick { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .quick a {
            display: flex; flex-direction: column; gap: 6px;
            padding: 16px; border-radius: 14px; border: 1px solid var(--line);
            text-decoration: none; color: var(--ink); background: var(--surface);
            transition: .15s;
        }
        .quick a:hover { border-color: var(--brand); background: var(--brand-soft); transform: translateY(-2px); }
        .quick b { font-size: 15px; }
        .quick span { font-size: 12px; color: var(--muted); }

        /* ---------- Responsive ---------- */
        @media (max-width: 1100px) {
            .stats { grid-template-columns: repeat(2, 1fr); }
            .two, .two-equal { grid-template-columns: 1fr; }
        }
        @media (max-width: 860px) {
            .sidebar { position: fixed; left: 0; top: 0; z-index: 50; transform: translateX(-100%); transition: .2s; box-shadow: 0 10px 40px rgba(0,0,0,.2); }
            .sidebar.open { transform: translateX(0); }
            .menu-btn { display: grid; place-items: center; }
            .main { padding: 20px 16px 40px; }
            .user-name { display: none; }
        }
        @media (max-width: 520px) {
            .stats { grid-template-columns: 1fr; }
            .quick { grid-template-columns: 1fr; }
        }
        .main { animation: enter .6s ease; }
        @keyframes enter { from { opacity: 0; transform: translateY(16px); } }
    </style>
<link rel="stylesheet" href="theme.css?v=3">
</head>
<body>
<div class="app">

    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <div class="brand-logo">T</div>
            <div>
                <div class="brand-name">TindaTrack</div>
                <div class="brand-sub">Sari-sari store</div>
            </div>
        </div>

        <div class="nav-label">Menu</div>
        <nav class="menu">
            <a class="active" href="dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>
                Dashboard
            </a>
            <a href="inventory.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/></svg>
                Inventory
            </a>
            <a href="upload.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5M4 20h16"/></svg>
                Upload sales
            </a>
            <a href="archive.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v12h14V8M10 12h4"/></svg>
                Excel archive
            </a>
            <a href="costs.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12l-8 8-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/></svg>
                Cost prices
            </a>
            <a href="liquidation.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/></svg>
                Liquidation
            </a>
            <a href="backup.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11M7 11l5 5 5-5M4 20h16"/></svg>
                Backup
            </a>
            <a href="utang.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                Utang
            </a>
        </nav>

        <div class="sidebar-foot">
            <a class="logout" href="logout.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
                Log out
            </a>
        </div>
    </aside>

    <!-- Main -->
    <main class="main">
        <div class="topbar">
            <div style="display:flex;align-items:center;gap:14px;">
                <button class="menu-btn" id="menuBtn" aria-label="Open menu">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div>
                    <h1>Hello, <?= e($username) ?></h1>
                    <p>Here is what is happening in your store.</p>
                </div>
            </div>
            <?php tt_account_menu(); ?>
        </div>

        <p class="panel-sub" style="margin-bottom:14px;">Latest week: <?= e($range) ?><?php if ($week['profit'] === null || $month['profit'] === null): ?>. <a class="link" href="costs.php">Set your usual profit</a><?php endif; ?><?php $margin = $pdo->query("SELECT value FROM store_settings WHERE name = 'margin'")->fetchColumn(); if ($margin !== false): ?>. Profit is an estimate at <?= (float)$margin ?>% of sales.<?php endif; ?></p>

        <section class="grid stats">
            <?php foreach ($cards as $label => $value): ?>
            <div class="panel"><div class="stat-label"><?= e($label) ?></div><div class="stat-value"><?= e($value) ?></div></div>
            <?php endforeach; ?>
        </section>

        <section class="grid two">
            <div class="panel fill">
                <div class="panel-head"><div>
                    <h2 class="panel-title">Sales this week</h2>
                    <p class="panel-sub">Daily sales in pesos</p>
                </div></div>
                <div class="chart-box"><canvas id="salesChart"></canvas></div>
            </div>
            <div class="panel">
                <div class="panel-head"><div>
                    <h2 class="panel-title">Necessary items</h2>
                    <p class="panel-sub">Most bought in <?= e($last->format('F')) ?></p>
                </div></div>
                <ul class="list">
                    <?php foreach ($best as $b): ?>
                    <li class="between"><span class="item-name"><?= e($b['item']) ?></span><span class="amount"><?= (float)$b['qty'] ?> sold · <?= peso((float)$b['total']) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>

        <section class="grid two-equal">
            <div class="panel">
                <div class="panel-head"><div>
                    <h2 class="panel-title">Low stock</h2>
                    <p class="panel-sub">From the "Low Stock" sheet in your Excel</p>
                </div></div>
                <ul class="list">
                    <?php foreach ($lowStock as $item): ?>
                    <li class="between"><span class="item-name"><?= e($item) ?></span><span class="badge-pill b-amber">Low</span></li>
                    <?php endforeach; ?>
                    <?php if (!$lowStock): ?><li class="item-meta">No items listed.</li><?php endif; ?>
                </ul>
            </div>
            <div class="panel">
                <div class="panel-head">
                    <div><h2 class="panel-title">Top utang balances</h2><p class="panel-sub">Customers who owe the most</p></div>
                    <a class="link" href="utang.php">View all</a>
                </div>
                <ul class="list">
                    <?php foreach ($topDebtors as $d): ?>
                    <li class="between"><span class="item-name"><?= e($d['name']) ?></span><span class="amount"><?= peso($d['balance'] / 100) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
        <h2 class="panel-title" style="margin:28px 0 14px;">Analytics <span class="item-meta">all uploaded sales</span></h2>
        <section class="grid two-equal" style="margin-bottom:20px;">
            <div class="panel"><div class="stat-label">Average sales per recorded day</div><div class="stat-value"><?= peso($average) ?></div></div>
            <div class="panel"><div class="stat-label">Best day</div><div class="stat-value"><?= $bestDay ? e(date('M j', strtotime($bestDay))) . ' · ' . peso((float)$allDays[$bestDay]) : '—' ?></div></div>
        </section>
        <section class="grid two-equal" style="margin-bottom:20px;">
            <div class="panel fill">
                <div class="panel-head"><div><h2 class="panel-title">Weekly trend</h2><p class="panel-sub">Week starting Monday</p></div></div>
                <div class="chart-box"><canvas id="weekly"></canvas></div>
            </div>
            <div class="panel fill">
                <div class="panel-head"><div><h2 class="panel-title">Monthly sales</h2><p class="panel-sub">Totals per month</p></div></div>
                <div class="chart-box"><canvas id="monthly"></canvas></div>
            </div>
            <div class="panel fill">
                <div class="panel-head"><div><h2 class="panel-title">Busiest days</h2><p class="panel-sub">Average sales by weekday</p></div></div>
                <div class="chart-box"><canvas id="weekday"></canvas></div>
            </div>
            <div class="panel fill">
                <div class="panel-head"><div><h2 class="panel-title">Where sales come from</h2><p class="panel-sub">Top 5 items and the rest</p></div></div>
                <div class="chart-box"><canvas id="share"></canvas></div>
            </div>
        </section>
            <div class="panel fill">
                <div class="panel-head"><div><h2 class="panel-title">Top earning items</h2><p class="panel-sub">Top 8 by pesos</p></div></div>
                <div class="chart-box"><canvas id="items"></canvas></div>
            </div>
    </main>
</div>

<script src="php/public/assets/chart.umd.js"></script>
<script>
    const sidebar = document.getElementById('sidebar');
    document.getElementById('menuBtn').addEventListener('click', () => sidebar.classList.toggle('open'));
    const sales = <?= json_encode($sales) ?>;
    new Chart(document.getElementById('salesChart'), {
        type: 'bar',
        data: { labels: sales.labels, datasets: [{ label: 'Sales (PHP)', data: sales.data, backgroundColor: '#1f5c45', borderRadius: 8 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });
    const charts = <?= json_encode($charts, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
    for (const [id, [type, labels, data]] of Object.entries(charts)) {
        const round = type === 'doughnut';
        const colors = round ? ['#1f5c45', '#e0a33a', '#c8452d', '#2f6db5', '#8a4f9e', '#b9b2a3'] : '#1f5c45';
        new Chart(document.getElementById(id), {
            type,
            data: { labels, datasets: [{ label: 'Sales (PHP)', data, backgroundColor: colors, borderColor: round ? '#fff' : '#1f5c45', borderRadius: round ? 0 : 6, tension: .3 }] },
            options: { responsive: true, maintainAspectRatio: false, indexAxis: id === 'items' ? 'y' : 'x',
                plugins: { legend: { display: round, position: 'right' } },
                scales: round ? {} : { [id === 'items' ? 'x' : 'y']: { beginAtZero: true } } }
        });
    }
</script>
</body>
</html>