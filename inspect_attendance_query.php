<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

$stmt = $pdo->query("
    SELECT 
        a.id, a.employee_id, a.date, a.check_in, a.check_out, a.status, a.total_hours,
        u.full_name AS employee_name, u.email AS employee_email,
        d.name AS department_name
    FROM attendance a
    INNER JOIN users u ON u.id = a.employee_id
    LEFT JOIN departments d ON d.id = u.department_id
    ORDER BY a.date DESC, a.id DESC
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Query row count: " . count($rows) . "\n";

// Check if any (employee_id, date) or (id) is duplicated in query result
$seenIds = [];
$seenEmpDate = [];
foreach ($rows as $r) {
    if (isset($seenIds[$r['id']])) {
        echo "Duplicate Attendance ID in query: {$r['id']}\n";
    }
    $seenIds[$r['id']] = true;

    $key = $r['employee_id'] . '_' . $r['date'];
    if (isset($seenEmpDate[$key])) {
        echo "Duplicate (Emp {$r['employee_id']} - {$r['employee_name']} on Date {$r['date']}) -> Attendance IDs: {$seenEmpDate[$key]} and {$r['id']}\n";
    } else {
        $seenEmpDate[$key] = $r['id'];
    }
}

echo "\nFirst 20 attendance rows:\n";
foreach (array_slice($rows, 0, 20) as $r) {
    echo "ID: {$r['id']} | Emp: {$r['employee_name']} (ID {$r['employee_id']}) | Date: {$r['date']} | In: {$r['check_in']} | Out: {$r['check_out']} | Status: {$r['status']} | Dept: {$r['department_name']}\n";
}
