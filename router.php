<?php
/**
 * Used only when sharing the system online:
 *   php -S 127.0.0.1:8000 router.php
 * Visitors can open the pages listed here and nothing else.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/') {
    header('Location: /index.php');
    return true;
}
$pages = ['index', 'logout', 'dashboard', 'inventory', 'upload', 'archive', 'costs',
    'liquidation', 'utang', 'withdrawals', 'backup'];
$allowed = in_array($path, array_map(fn($p) => "/$p.php", $pages), true)
    || in_array($path, ['/theme.css', '/account.js'], true)
    || preg_match('#^/php/public/assets/[\w.-]+\.(css|js)$#', $path);
if ($allowed && is_file(__DIR__ . $path)) {
    return false; // let PHP serve it normally
}
http_response_code(404);
echo 'Not found';
return true;