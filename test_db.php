<?php
declare(strict_types=1);

// Include the config.php file, which loads database.php
require_once __DIR__ . '/php/includes/config.php';

// Test the database connection
try {
    $pdo = db(); // Call the db() function from database.php
    echo 'Database connection successful!';
} catch (PDOException $e) {
    die('Database connection failed: ' . $e->getMessage());
}