<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

echo "=== Attendance Table Rows on Today (2026-09-08) ===\n";
$todayRows = $pdo->query("
    SELECT a.id, a.employee_id, u.full_name, u.email, u.status as user_status, a.date, a.check_in, a.check_out, a.status as att_status, a.total_hours, a.effective_hours
    FROM attendance a
    LEFT JOIN users u ON u.id = a.employee_id
    WHERE a.date = '2026-09-08'
    ORDER BY a.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($todayRows as $r) {
    echo "ID: {$r['id']} | EmpID: {$r['employee_id']} | Name: {$r['full_name']} | Email: {$r['email']} | UserStatus: {$r['user_status']} | In: {$r['check_in']} | Out: {$r['check_out']} | AttStatus: {$r['att_status']}\n";
}

echo "\n=== All Inactive / Test / Deleted Users ===\n";
$testUsers = $pdo->query("
    SELECT id, full_name, email, role, status, created_at
    FROM users
    WHERE email LIKE '%test%' OR email LIKE '%brij%' OR status IN ('inactive', 'rejected', 'pending')
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($testUsers as $u) {
    echo "User ID: {$u['id']} | Name: {$u['full_name']} | Email: {$u['email']} | Role: {$u['role']} | Status: {$u['status']}\n";
}
