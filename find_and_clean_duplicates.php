<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

echo "=== All Attendance Records ===\n";
$stmt = $pdo->query("
    SELECT a.id, a.employee_id, u.full_name, a.date, a.check_in, a.check_out, a.status, a.created_at
    FROM attendance a
    LEFT JOIN users u ON u.id = a.employee_id
    ORDER BY a.date DESC, a.employee_id ASC, a.id ASC
");
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Total Attendance Records: " . count($records) . "\n\n";

$duplicates = $pdo->query("
    SELECT employee_id, date, COUNT(*) as cnt, GROUP_CONCAT(id ORDER BY id ASC) as ids
    FROM attendance
    GROUP BY employee_id, date
    HAVING cnt > 1
")->fetchAll(PDO::FETCH_ASSOC);

echo "Duplicate Groups Found: " . count($duplicates) . "\n";
foreach ($duplicates as $dup) {
    echo "Employee ID: {$dup['employee_id']}, Date: {$dup['date']}, Count: {$dup['cnt']}, IDs: [{$dup['ids']}]\n";
}

echo "\nDetailed records in duplicates:\n";
foreach ($duplicates as $dup) {
    $ids = explode(',', $dup['ids']);
    $in = implode(',', array_map('intval', $ids));
    $detStmt = $pdo->query("SELECT a.*, u.full_name FROM attendance a LEFT JOIN users u ON u.id = a.employee_id WHERE a.id IN ($in) ORDER BY a.id ASC");
    $rows = $detStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        echo "  - ID {$r['id']} | Emp {$r['employee_id']} ({$r['full_name']}) | Date: {$r['date']} | In: {$r['check_in']} | Out: {$r['check_out']} | Status: {$r['status']} | Created: {$r['created_at']}\n";
    }
}
