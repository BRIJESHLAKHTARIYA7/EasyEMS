<?php
require __DIR__ . '/backend/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/backend')->load();
$pdo = App\Database::getConnection();

echo "Users count: " . $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() . "\n";
$users = $pdo->query('SELECT id, full_name, email, role, status FROM users')->fetchAll(PDO::FETCH_ASSOC);
foreach ($users as $u) {
    echo "ID: {$u['id']} | {$u['full_name']} ({$u['role']}, {$u['status']}) - {$u['email']}\n";
}

echo "\nAttendance records count: " . $pdo->query('SELECT COUNT(*) FROM attendance')->fetchColumn() . "\n";
$atts = $pdo->query('SELECT * FROM attendance ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
foreach ($atts as $a) {
    echo "Att ID: {$a['id']} | Emp: {$a['employee_id']} | Date: {$a['date']} | In: {$a['check_in']} | Out: {$a['check_out']} | Status: {$a['status']}\n";
}
