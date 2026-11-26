<?php

// EasyEMS Database Initialization and Seeder CLI Script
// Run via: php seed.php

require_once __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;

echo "========================================\n";
echo "  EasyEMS Database Initialization & Seed\n";
echo "========================================\n\n";

// Load Environment
if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();
}

$host = $_ENV['DB_HOST'] ?? '127.0.0.1';
$port = $_ENV['DB_PORT'] ?? '3306';
$dbName = $_ENV['DB_NAME'] ?? 'easyems';
$user = $_ENV['DB_USER'] ?? 'root';
$pass = $_ENV['DB_PASS'] ?? '';

// Step 1: Connect to MySQL Server & Create Database
echo "[1/4] Connecting to MySQL server and ensuring database '{$dbName}' exists...\n";
try {
    $rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "  -> Database '{$dbName}' is ready.\n";
} catch (PDOException $e) {
    echo "  [ERROR] Failed to connect/create database: " . $e->getMessage() . "\n";
    exit(1);
}

// Step 2: Connect to the easyems database and execute schema.sql
echo "\n[2/4] Executing SQL schema from sql/schema.sql...\n";
try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Ensure leave_types has annual_quota column and code is nullable if old schema was present
    try {
        $pdo->exec("ALTER TABLE `leave_types` ADD COLUMN `annual_quota` INT NOT NULL DEFAULT 12");
    } catch (Exception $ignored) {}
    try {
        $pdo->exec("ALTER TABLE `leave_types` MODIFY `code` VARCHAR(20) NULL");
    } catch (Exception $ignored) {}

    $schemaFile = __DIR__ . '/sql/schema.sql';
    if (!file_exists($schemaFile)) {
        echo "  [ERROR] Schema file not found at: {$schemaFile}\n";
        exit(1);
    }

    $sql = file_get_contents($schemaFile);
    $pdo->exec($sql);
    echo "  -> Tables created/verified successfully.\n";
} catch (PDOException $e) {
    echo "  [ERROR] Schema execution failed: " . $e->getMessage() . "\n";
    exit(1);
}

// Step 3: Seed Reference Data (Departments, Leave Types, Holidays)
echo "\n[3/4] Seeding initial reference datasets...\n";

// Departments
$departments = [
    ['name' => 'Engineering', 'code' => 'ENG', 'description' => 'Software Development & Systems Engineering'],
    ['name' => 'Human Resources', 'code' => 'HR', 'description' => 'Talent Management, People & Culture'],
    ['name' => 'Finance', 'code' => 'FIN', 'description' => 'Financial Planning, Accounting & Payroll'],
    ['name' => 'Marketing', 'code' => 'MKT', 'description' => 'Brand, Growth & Marketing Operations'],
    ['name' => 'Operations', 'code' => 'OPS', 'description' => 'General Operations, IT Support & Logistics'],
];

$deptStmt = $pdo->prepare("
    INSERT INTO departments (name, code, description, created_at)
    VALUES (:name, :code, :description, NOW())
    ON DUPLICATE KEY UPDATE code = VALUES(code), description = VALUES(description)
");
foreach ($departments as $dept) {
    $deptStmt->execute($dept);
}
echo "  -> 5 Departments seeded.\n";

// Leave Types
$leaveTypes = [
    ['name' => 'Casual Leave', 'annual_quota' => 12],
    ['name' => 'Sick Leave', 'annual_quota' => 10],
    ['name' => 'Annual Leave', 'annual_quota' => 15],
    ['name' => 'Maternity Leave', 'annual_quota' => 90],
    ['name' => 'Paternity Leave', 'annual_quota' => 14],
    ['name' => 'Unpaid Leave', 'annual_quota' => 30],
];

$leaveStmt = $pdo->prepare("
    INSERT INTO leave_types (name, annual_quota, created_at)
    VALUES (:name, :annual_quota, NOW())
    ON DUPLICATE KEY UPDATE annual_quota = VALUES(annual_quota)
");
foreach ($leaveTypes as $leave) {
    $leaveStmt->execute($leave);
}
echo "  -> 6 Leave Types seeded.\n";

// Sample Holidays
$holidays = [
    ['name' => "New Year's Day", 'holiday_date' => '2026-01-01', 'is_recurring' => 1, 'description' => 'Celebration of the New Year'],
    ['name' => "Labor Day", 'holiday_date' => '2026-05-01', 'is_recurring' => 1, 'description' => 'International Workers Day'],
    ['name' => "Independence Day", 'holiday_date' => '2026-07-04', 'is_recurring' => 1, 'description' => 'National Independence Day'],
    ['name' => "Thanksgiving Day", 'holiday_date' => '2026-11-26', 'is_recurring' => 0, 'description' => 'Annual Thanksgiving Holiday'],
    ['name' => "Christmas Day", 'holiday_date' => '2026-12-25', 'is_recurring' => 1, 'description' => 'Christmas Holiday'],
];

$holStmt = $pdo->prepare("
    INSERT INTO holidays (name, holiday_date, is_recurring, description, created_at)
    VALUES (:name, :holiday_date, :is_recurring, :description, NOW())
");
$pdo->exec("DELETE FROM holidays");
foreach ($holidays as $hol) {
    $holStmt->execute($hol);
}
echo "  -> 5 Holidays seeded.\n";

// Step 4: Seed Default Admin User
echo "\n[4/4] Creating default Administrator account...\n";
$adminEmail = $_ENV['SEED_ADMIN_EMAIL'] ?? 'admin@easyems.com';
$adminPass = $_ENV['SEED_ADMIN_PASSWORD'] ?? 'Admin@123456';
$hashedPass = password_hash($adminPass, PASSWORD_BCRYPT);

// Find HR department ID for admin
$stmt = $pdo->prepare("SELECT id FROM departments WHERE code = 'HR' LIMIT 1");
$stmt->execute();
$hrDeptId = $stmt->fetchColumn() ?: 1;

$userCheck = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
$userCheck->execute([':email' => $adminEmail]);
$existingAdmin = $userCheck->fetch();

if ($existingAdmin) {
    $updateStmt = $pdo->prepare("
        UPDATE users SET 
            full_name = 'System Administrator',
            password_hash = :hash,
            role = 'admin',
            status = 'active',
            department_id = :dept_id,
            designation = 'Super Administrator'
        WHERE id = :id
    ");
    $updateStmt->execute([
        ':hash'    => $hashedPass,
        ':dept_id' => $hrDeptId,
        ':id'      => $existingAdmin['id'],
    ]);
    $adminId = $existingAdmin['id'];
    echo "  -> Admin account '{$adminEmail}' updated.\n";
} else {
    $insertStmt = $pdo->prepare("
        INSERT INTO users (full_name, email, password_hash, role, status, phone, department_id, designation, joining_date, created_at)
        VALUES ('System Administrator', :email, :hash, 'admin', 'active', '+1 555-0199', :dept_id, 'Super Administrator', '2024-01-01', NOW())
    ");
    $insertStmt->execute([
        ':email'   => $adminEmail,
        ':hash'    => $hashedPass,
        ':dept_id' => $hrDeptId,
    ]);
    $adminId = $pdo->lastInsertId();
    echo "  -> Admin account '{$adminEmail}' created successfully (ID: {$adminId}).\n";
}

// Seed initial salary structure for Admin if not exists
$salCheck = $pdo->prepare("SELECT id FROM salary_structures WHERE employee_id = :emp_id LIMIT 1");
$salCheck->execute([':emp_id' => $adminId]);
if (!$salCheck->fetch()) {
    $structStmt = $pdo->prepare("
        INSERT INTO salary_structures (employee_id, basic, effective_from, created_at)
        VALUES (:emp_id, 8000.00, '2026-01-01', NOW())
    ");
    $structStmt->execute([':emp_id' => $adminId]);
    $adminStructId = (int)$pdo->lastInsertId();

    $lineStmt = $pdo->prepare("
        INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount)
        VALUES (:struct_id, :type, :label, :amount)
    ");
    $lineStmt->execute([':struct_id' => $adminStructId, ':type' => 'allowance', ':label' => 'Housing Allowance', ':amount' => 1500.00]);
    $lineStmt->execute([':struct_id' => $adminStructId, ':type' => 'allowance', ':label' => 'Transport Allowance', ':amount' => 500.00]);
    $lineStmt->execute([':struct_id' => $adminStructId, ':type' => 'deduction', ':label' => 'Income Tax', ':amount' => 1200.00]);
    $lineStmt->execute([':struct_id' => $adminStructId, ':type' => 'deduction', ':label' => 'Health Insurance', ':amount' => 300.00]);
    echo "  -> Initial Salary Structure for Admin seeded.\n";
}

echo "\n========================================\n";
echo "  EasyEMS Seeding Completed Successfully!\n";
echo "  Credentials:\n";
echo "  - Email:    {$adminEmail}\n";
echo "  - Password: {$adminPass}\n";
echo "========================================\n";
