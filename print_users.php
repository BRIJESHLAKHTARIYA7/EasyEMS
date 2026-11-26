<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

$pdo = App\Database::getConnection();
$users = $pdo->query('SELECT id, full_name, email, role, status, created_at FROM users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($users, JSON_PRETTY_PRINT);
