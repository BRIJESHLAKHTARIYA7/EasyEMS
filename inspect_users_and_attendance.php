<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

echo "=== All Users in DB ===\n";
$users = $pdo->query("SELECT id, full_name, email, role, status FROM users ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($users as $u) {
    echo "User ID: {$u['id']} | Name: {$u['full_name']} | Email: {$u['email']} | Role: {$u['role']} | Status: {$u['status']}\n";
}

echo "\n=== Check for identical names or emails ===\n";
$nameDups = $pdo->query("SELECT full_name, COUNT(*) as cnt, GROUP_CONCAT(id) as ids, GROUP_CONCAT(email) as emails FROM users GROUP BY full_name HAVING cnt > 1")->fetchAll(PDO::FETCH_ASSOC);
foreach ($nameDups as $nd) {
    echo "Duplicate Name '{$nd['full_name']}': Count {$nd['cnt']}, IDs [{$nd['ids']}], Emails [{$nd['emails']}]\n";
}

echo "\n=== All Attendance Records by Employee and Date ===\n";
$att = $pdo->query("
    SELECT a.id, a.employee_id, u.full_name, a.date, a.check_in, a.check_out, a.status, a.reason
    FROM attendance a
    LEFT JOIN users u ON u.id = a.employee_id
    ORDER BY a.date DESC, u.full_name ASC, a.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($att as $a) {
    echo "Att ID: {$a['id']} | EmpID: {$a['employee_id']} ({$a['full_name']}) | Date: {$a['date']} | In: {$a['check_in']} | Out: {$a['check_out']} | Status: {$a['status']} | Reason: {$a['reason']}\n";
}
