<?php
require_once __DIR__ . '/backend/src/Database.php';
$pdo = App\Database::getConnection();

echo "--- attendance_policies ---\n";
foreach ($pdo->query("DESCRIBE attendance_policies") as $row) {
    echo "{$row['Field']} ({$row['Type']}) Default: {$row['Default']}\n";
}

echo "\n--- attendance ---\n";
foreach ($pdo->query("DESCRIBE attendance") as $row) {
    echo "{$row['Field']} ({$row['Type']}) Default: {$row['Default']}\n";
}

echo "\n--- current policy ---\n";
print_r($pdo->query("SELECT * FROM attendance_policies LIMIT 1")->fetch(PDO::FETCH_ASSOC));
