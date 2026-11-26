<?php
require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';

$pdo = App\Database::getConnection();
$indexes = $pdo->query('SHOW INDEXES FROM attendance')->fetchAll(PDO::FETCH_ASSOC);
foreach ($indexes as $idx) {
    echo "Key: {$idx['Key_name']} | Non_unique: {$idx['Non_unique']} | Column: {$idx['Column_name']} | Seq: {$idx['Seq_in_index']}\n";
}
