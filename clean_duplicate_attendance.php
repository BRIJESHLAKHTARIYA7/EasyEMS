<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

$pdo = Database::getConnection();

// 1. Delete attendance records for inactive/test accounts (brij ID 75, Test Employee ID 76, brijesh ID 81)
$delAttStmt = $pdo->prepare("DELETE FROM attendance WHERE employee_id IN (75, 76, 81) OR id IN (70, 71)");
$delAttStmt->execute();
$deletedAttendance = $delAttStmt->rowCount();

// 2. Delete test users (brij, brijesh, Test Employee)
$delUsersStmt = $pdo->prepare("DELETE FROM users WHERE id IN (75, 76, 81) OR email LIKE 'test.employee%' OR email LIKE '%brij%'");
$delUsersStmt->execute();
$deletedUsers = $delUsersStmt->rowCount();

// 3. Ensure any true duplicate (employee_id, date) pairs are deduplicated, keeping the latest id
$dups = $pdo->query("
    SELECT employee_id, date, COUNT(*) as cnt, MAX(id) as keep_id
    FROM attendance
    GROUP BY employee_id, date
    HAVING cnt > 1
")->fetchAll(PDO::FETCH_ASSOC);

$cleanedDups = 0;
foreach ($dups as $dup) {
    $cleanStmt = $pdo->prepare("DELETE FROM attendance WHERE employee_id = :emp_id AND date = :date AND id != :keep_id");
    $cleanStmt->execute([
        ':emp_id'  => $dup['employee_id'],
        ':date'    => $dup['date'],
        ':keep_id' => $dup['keep_id'],
    ]);
    $cleanedDups += $cleanStmt->rowCount();
}

echo "Deleted Test Attendance Records: $deletedAttendance\n";
echo "Deleted Test Users: $deletedUsers\n";
echo "Cleaned Duplicate (Emp, Date) Attendance Records: $cleanedDups\n";

$remaining = $pdo->query("SELECT COUNT(*) FROM attendance")->fetchColumn();
echo "Remaining Clean Attendance Records: $remaining\n";
