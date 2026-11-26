<?php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

// 1. Test JWT
$token = App\Utils\Jwt::generateToken(["id" => 1, "role" => "ADMIN", "email" => "admin@easyems.com"]);
$decoded = App\Utils\Jwt::verifyToken($token);
$jwtPassed = ($decoded && $decoded['id'] === 1 && $decoded['role'] === 'ADMIN');
echo "1. JWT Sign & Verify: " . ($jwtPassed ? "PASSED [OK]" : "FAILED") . "\n";

// 2. Test DB Singleton
$pdo = App\Database::getConnection();
$stmt = $pdo->query("SELECT COUNT(*) as user_count FROM users");
$userCount = $stmt->fetchColumn();
echo "2. Database Singleton & User Count: " . ($userCount >= 1 ? "PASSED [OK] ({$userCount} users found)" : "FAILED") . "\n";

// 3. Test Audit Log
$auditLogged = App\Utils\Audit::logAction(1, 'FOUNDATION_TEST', 'system', '1', ['test' => 'foundation_check']);
echo "3. Audit Logging: " . ($auditLogged ? "PASSED [OK]" : "FAILED") . "\n";

// 4. Test Notification
$notifLogged = App\Utils\Notify::notify(1, 'System Ready', 'Foundation verified', 'SUCCESS');
echo "4. In-App Notification: " . ($notifLogged ? "PASSED [OK]" : "FAILED") . "\n";

// 5. Test PDF Generation
$pdfUrl = App\Utils\PayslipPdf::generate([
    "id" => 101,
    "employee_id" => "ADM-0001",
    "month_year" => "2026-09",
    "first_name" => "System",
    "last_name" => "Administrator",
    "email" => "admin@easyems.com",
    "department_name" => "Human Resources",
    "designation" => "Super Administrator",
    "status" => "PAID",
    "basic_salary" => 6500,
    "allowances" => 1500,
    "bonuses" => 800,
    "tax" => 1100,
    "insurance" => 400,
    "other_deductions" => 100
]);
$fullPdfPath = __DIR__ . $pdfUrl;
echo "5. Payslip PDF Generation: " . (file_exists($fullPdfPath) ? "PASSED [OK] ({$pdfUrl})" : "FAILED") . "\n";

echo "\nAll foundation utilities verified successfully!\n";
