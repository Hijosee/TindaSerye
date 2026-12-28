<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

try {
    $pdo = db(); // Call the db() function from database.php
    echo 'Database connection successful!';
} catch (PDOException $e) {
    die('Database connection failed: ' . $e->getMessage());
}