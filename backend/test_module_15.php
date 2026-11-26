<?php

// Test suite for Module 15: Reports & Analytics
// Run via: php test_module_15.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$pdo = App\Database::getConnection();

// Clean up previous test artifacts for module 15
$pdo->exec("DELETE a FROM attendance a JOIN users u ON a.employee_id = u.id WHERE u.email IN ('julia.roberts@easyems.com', 'kevin.bacon@easyems.com', 'laura.croft@easyems.com')");
$pdo->exec("DELETE p FROM payroll p JOIN users u ON p.employee_id = u.id WHERE u.email IN ('julia.roberts@easyems.com', 'kevin.bacon@easyems.com', 'laura.croft@easyems.com')");
$pdo->exec("DELETE ss FROM salary_structures ss JOIN users u ON ss.employee_id = u.id WHERE u.email IN ('julia.roberts@easyems.com', 'kevin.bacon@easyems.com', 'laura.croft@easyems.com')");
$pdo->exec("DELETE FROM users WHERE email IN ('julia.roberts@easyems.com', 'kevin.bacon@easyems.com', 'laura.croft@easyems.com')");

$baseUrl = 'http://127.0.0.1:8000';

function makeRequest($method, $path, $body = null, $token = null) {
    global $baseUrl;
    $url = $baseUrl . $path;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'code' => $httpCode,
        'data' => json_decode($response, true),
        'raw'  => $response
    ];
}

function assertSuccess($condition, $message) {
    if ($condition) {
        echo "  [PASS] {$message}\n";
    } else {
        echo "  [FAIL] {$message}\n";
        exit(1);
    }
}

echo "========================================================\n";
echo "  Module 15: Reports & Analytics Integration Test Suite\n";
echo "========================================================\n\n";

// 0. Admin Login
echo "0. Admin Login...\n";
$loginRes = makeRequest('POST', '/api/auth/login', [
    'email'    => 'admin@easyems.com',
    'password' => 'Admin@123456',
    'login_as' => 'admin'
]);
assertSuccess($loginRes['code'] === 200 && !empty($loginRes['data']['data']['token']), "Admin token obtained.");
$adminToken = $loginRes['data']['data']['token'];

// Helper: Setup Sample Employees in multiple departments
echo "\n--- [SETUP TEST DATASETS] ---\n";
$engDeptId = (int)$pdo->query("SELECT id FROM departments WHERE name = 'Engineering' LIMIT 1")->fetchColumn() ?: 1;
$mktDeptId = (int)$pdo->query("SELECT id FROM departments WHERE name = 'Marketing' LIMIT 1")->fetchColumn() ?: 4;

$hash = password_hash('Pass@123456', PASSWORD_BCRYPT);

// Active Employee Julia (Engineering)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, created_at)
    VALUES ('Julia Roberts', 'julia.roberts@easyems.com', :hash, 'employee', 'active', :dept, 'Principal Cloud Architect', '2026-01-15 10:00:00')
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$juliaId = (int)$pdo->lastInsertId();

// Active Employee Kevin (Marketing)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, created_at)
    VALUES ('Kevin Bacon', 'kevin.bacon@easyems.com', :hash, 'employee', 'active', :dept, 'Content Marketing Lead', '2026-03-20 11:00:00')
")->execute([':hash' => $hash, ':dept' => $mktDeptId]);
$kevinId = (int)$pdo->lastInsertId();

// Inactive Employee Laura (Departed)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, created_at)
    VALUES ('Laura Croft', 'laura.croft@easyems.com', :hash, 'employee', 'inactive', :dept, 'Security Specialist', '2025-06-10 09:00:00')
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$lauraId = (int)$pdo->lastInsertId();

// Seed sample attendance logs for September 2026
$pdo->prepare("INSERT INTO attendance (employee_id, date, status, check_in) VALUES (?, '2026-09-01', 'present', '2026-09-01 09:00:00') ON DUPLICATE KEY UPDATE status=VALUES(status)")->execute([$juliaId]);
$pdo->prepare("INSERT INTO attendance (employee_id, date, status, check_in) VALUES (?, '2026-09-01', 'present', '2026-09-01 09:15:00') ON DUPLICATE KEY UPDATE status=VALUES(status)")->execute([$kevinId]);
$pdo->prepare("INSERT INTO attendance (employee_id, date, status, check_in) VALUES (?, '2026-09-02', 'half-day', '2026-09-02 13:00:00') ON DUPLICATE KEY UPDATE status=VALUES(status)")->execute([$juliaId]);
$pdo->prepare("INSERT INTO attendance (employee_id, date, status) VALUES (?, '2026-09-02', 'absent') ON DUPLICATE KEY UPDATE status=VALUES(status)")->execute([$kevinId]);

// Seed sample payroll records for September 2026
$pdo->prepare("
    INSERT INTO payroll (employee_id, month, year, basic, allowances, deductions, net_pay, status)
    VALUES (?, 9, 2026, 8000.00, 2000.00, 1000.00, 9000.00, 'published')
    ON DUPLICATE KEY UPDATE net_pay=VALUES(net_pay)
")->execute([$juliaId]);

$pdo->prepare("
    INSERT INTO payroll (employee_id, month, year, basic, allowances, deductions, net_pay, status)
    VALUES (?, 9, 2026, 6000.00, 1000.00, 500.00, 6500.00, 'published')
    ON DUPLICATE KEY UPDATE net_pay=VALUES(net_pay)
")->execute([$kevinId]);

// Token for regular employee Julia
$juliaLogin = makeRequest('POST', '/api/auth/login', ['email' => 'julia.roberts@easyems.com', 'password' => 'Pass@123456', 'login_as' => 'employee']);
$juliaToken = $juliaLogin['data']['data']['token'];

assertSuccess(!empty($juliaToken), "Test datasets initialized (Julia ID: {$juliaId}, Kevin ID: {$kevinId}, Laura ID: {$lauraId}).");

// ==========================================
// TEST 1: HEADCOUNT TREND REPORT
// ==========================================
echo "\n1. Query Headcount Trend Report...\n";
$trendRes = makeRequest('GET', '/api/reports/headcount-trend', null, $adminToken);
assertSuccess(
    $trendRes['code'] === 200 && 
    is_array($trendRes['data']['data']) && 
    count($trendRes['data']['data']) > 0 &&
    isset($trendRes['data']['data'][0]['total_headcount']),
    "Headcount trend retrieved with " . count($trendRes['data']['data']) . " historical monthly periods."
);

// ==========================================
// TEST 2: ATTRITION RATE REPORT
// ==========================================
echo "2. Query Attrition & Retention Rates...\n";
$attrRes = makeRequest('GET', '/api/reports/attrition-rate', null, $adminToken);
$attrData = $attrRes['data']['data'];
assertSuccess(
    $attrRes['code'] === 200 && 
    $attrData['total_employees'] >= 3 &&
    $attrData['inactive_count'] >= 1 &&
    isset($attrData['attrition_rate']) &&
    isset($attrData['retention_rate']),
    "Attrition rate metrics calculated: Total={$attrData['total_employees']}, Inactive={$attrData['inactive_count']}, Attrition={$attrData['attrition_label']}, Retention={$attrData['retention_label']}."
);

// ==========================================
// TEST 3: ATTENDANCE HEATMAP
// ==========================================
echo "3. Query Attendance Heatmap for 2026-09...\n";
$heatRes = makeRequest('GET', '/api/reports/attendance-heatmap?month=9&year=2026', null, $adminToken);
$heatData = $heatRes['data']['data'];
assertSuccess(
    $heatRes['code'] === 200 && 
    count($heatData['daily']) >= 2 &&
    $heatData['summary']['total_present'] >= 2 &&
    $heatData['summary']['total_half_day'] >= 1,
    "Attendance heatmap retrieved for Sep 2026 (Daily logged records: " . count($heatData['daily']) . ", Present: " . $heatData['summary']['total_present'] . ")."
);

// ==========================================
// TEST 4: PAYROLL COST BY DEPARTMENT
// ==========================================
echo "4. Query Payroll Cost by Department for 2026-09...\n";
$payDeptRes = makeRequest('GET', '/api/reports/payroll-cost-by-department?month=9&year=2026', null, $adminToken);
$payDeptData = $payDeptRes['data']['data'];
assertSuccess(
    $payDeptRes['code'] === 200 && 
    count($payDeptData['departments']) >= 2 &&
    $payDeptData['summary']['total_company_net_pay'] >= 15500.00,
    "Payroll cost by department aggregated (Total Company Net: $" . number_format($payDeptData['summary']['total_company_net_pay'], 2) . " across " . count($payDeptData['departments']) . " departments)."
);

// ==========================================
// TEST 5: ROLE-BASED ACCESS CONTROL GUARDS
// ==========================================
echo "5. Role Security Guards on Reports...\n";
$unauth1 = makeRequest('GET', '/api/reports/headcount-trend', null, $juliaToken);
$unauth2 = makeRequest('GET', '/api/reports/attrition-rate', null, $juliaToken);
$unauth3 = makeRequest('GET', '/api/reports/attendance-heatmap', null, $juliaToken);
$unauth4 = makeRequest('GET', '/api/reports/payroll-cost-by-department', null, $juliaToken);

assertSuccess(
    $unauth1['code'] === 403 && 
    $unauth2['code'] === 403 && 
    $unauth3['code'] === 403 && 
    $unauth4['code'] === 403,
    "All 4 reporting endpoints strictly blocked regular employee access (403 Forbidden)."
);

echo "\n========================================================\n";
echo "  All 5 Tests for Module 15 PASSED!\n";
echo "========================================================\n";
