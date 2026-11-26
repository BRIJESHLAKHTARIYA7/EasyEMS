<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

echo "=== All Attendance by Employee ===\n";
$stmt = $pdo->query("
    SELECT a.id, a.employee_id, u.full_name, u.email, a.date, a.check_in, a.check_out, a.status, a.reason
    FROM attendance a
    LEFT JOIN users u ON u.id = a.employee_id
    ORDER BY u.full_name ASC, a.date DESC
");
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

$byEmp = [];
foreach ($records as $r) {
    $emp = $r['full_name'] . ' (' . $r['employee_id'] . ')';
    $byEmp[$emp][] = $r;
}

foreach ($byEmp as $emp => $list) {
    echo "\nEmployee: $emp - " . count($list) . " records:\n";
    foreach ($list as $r) {
        echo "  [ID {$r['id']}] Date: {$r['date']} | In: {$r['check_in']} | Out: {$r['check_out']} | Status: {$r['status']} | Reason: {$r['reason']}\n";
    }
}
