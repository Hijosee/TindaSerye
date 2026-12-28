<?php
declare(strict_types=1);

// Correct the path to config.php
require_once __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function is_logged_in(): bool
{
    return isset($_SESSION['authenticated']) && $_SESSION['authenticated'] === true;
}

function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: /TindaSerye/index .php');
        exit;
    }
}