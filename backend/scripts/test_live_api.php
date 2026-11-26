<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

use App\Database;

$pdo = Database::getConnection();

$baseUrl = 'http://localhost/easyems/backend/public/api';

function req(string $method, string $path, ?array $body = null, ?string $token = null): array {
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
    
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    $json = json_decode($raw, true);
    return [
        'code' => $httpCode,
        'json' => $json,
        'raw' => $raw,
    ];
}

echo "========================================================\n";
echo "1. PREPARING TEST USERS (ADMIN, ALICE, BOB)\n";
echo "========================================================\n";

$passHash = password_hash('Pass@1234', PASSWORD_BCRYPT);

// Admin
$pdo->prepare("DELETE FROM users WHERE email = 'e2e_admin@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, created_at) VALUES ('E2E Admin', 'e2e_admin@easyems.com', :h, 'admin', 'active', NOW())")->execute([':h' => $passHash]);
$adminId = (int)$pdo->lastInsertId();

// Alice (Employee)
$pdo->prepare("DELETE FROM users WHERE email = 'e2e_alice@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, designation, created_at) VALUES ('Alice Smith', 'e2e_alice@easyems.com', :h, 'employee', 'active', 'Principal Engineer', NOW())")->execute([':h' => $passHash]);
$aliceId = (int)$pdo->lastInsertId();

// Bob (Employee)
$pdo->prepare("DELETE FROM users WHERE email = 'e2e_bob@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, designation, created_at) VALUES ('Bob Jones', 'e2e_bob@easyems.com', :h, 'employee', 'active', 'Senior Designer', NOW())")->execute([':h' => $passHash]);
$bobId = (int)$pdo->lastInsertId();

echo "Users created: Admin (#{$adminId}), Alice (#{$aliceId}), Bob (#{$bobId})\n";

// Login Admin
$adminLogin = req('POST', '/auth/login', ['email' => 'e2e_admin@easyems.com', 'password' => 'Pass@1234']);
assert($adminLogin['code'] === 200, "Admin login failed: {$adminLogin['raw']}");
$adminToken = $adminLogin['json']['data']['token'];
echo "✓ Admin logged in.\n";

// Login Alice
$aliceLogin = req('POST', '/auth/login', ['email' => 'e2e_alice@easyems.com', 'password' => 'Pass@1234']);
assert($aliceLogin['code'] === 200, "Alice login failed: {$aliceLogin['raw']}");
$aliceToken = $aliceLogin['json']['data']['token'];
echo "✓ Alice logged in.\n";

// Login Bob
$bobLogin = req('POST', '/auth/login', ['email' => 'e2e_bob@easyems.com', 'password' => 'Pass@1234']);
assert($bobLogin['code'] === 200, "Bob login failed: {$bobLogin['raw']}");
$bobToken = $bobLogin['json']['data']['token'];
echo "✓ Bob logged in.\n\n";

echo "========================================================\n";
echo "2. CONFIGURING WORK SCHEDULE & WEEKEND ATTENDANCE POLICY\n";
echo "========================================================\n";

$policyPayload = [
    'work_start_time' => '09:00:00',
    'work_end_time' => '18:00:00',
    'break_duration_minutes' => 60,
    'full_day_hours' => 8.0,
    'half_day_hours' => 4.0,
    'late_grace_minutes' => 15,
    'early_checkout_grace_minutes' => 15,
    'saturday_working' => 0,
    'sunday_working' => 0,
    'half_day_deduction_rate' => 0.5,
    'enable_overtime' => 1,
    'overtime_rate_multiplier' => 1.0,
];

$polRes = req('PUT', '/attendance/policy', $policyPayload, $adminToken);
assert($polRes['code'] === 200, "Update policy failed: {$polRes['raw']}");
echo "✓ Policy updated via API: Schedule 9:00-18:00, Saturday/Sunday OFF, Overtime ON.\n";

$getPol = req('GET', '/attendance/policy', null, $adminToken);
$pData = $getPol['json']['data']['policy'];
assert($pData['saturday_working'] == 0, "Saturday working must be 0");
assert($pData['enable_overtime'] == 1, "Enable overtime must be 1");
echo "✓ Verified policy configuration from GET endpoint.\n\n";

echo "========================================================\n";
echo "3. CONFIGURE SALARY & LOG ATTENDANCE WITH OVERTIME\n";
echo "========================================================\n";

// Set Alice's Salary: Basic 50,000 + HRA 10,000 - PF 2,500
$salaryRes = req('POST', '/salary-structures', [
    'employee_id' => $aliceId,
    'basic' => 50000.00,
    'effective_from' => '2026-01-01',
    'allowances' => [
        ['label' => 'House Rent Allowance (HRA)', 'amount' => 10000.00],
    ],
    'deductions' => [
        ['label' => 'Provident Fund (PF)', 'amount' => 2500.00],
    ],
], $adminToken);
assert($salaryRes['code'] === 200 || $salaryRes['code'] === 201, "Salary setup failed: {$salaryRes['raw']}");
echo "✓ Alice salary structure configured (Basic ₹50,000, Allowances ₹10,000, Deductions ₹2,500).\n";

// Attendance records for Alice for September 2026:
// 1. Full Day + 2h Overtime (09:00 - 20:00) on 2026-09-01
// 2. Half Day (09:00 - 14:00) on 2026-09-02
// 3. Weekend OFF on Saturday 2026-09-05
$pdo->prepare("DELETE FROM attendance WHERE employee_id = :id AND date LIKE '2026-09-%'")->execute([':id' => $aliceId]);

$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:id, '2026-09-01', '2026-09-01 09:00:00', '2026-09-01 20:00:00', 11.0, 10.0, 2.0, 'present', 'Full Day + 2.0h Overtime', NOW())
")->execute([':id' => $aliceId]);

$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:id, '2026-09-02', '2026-09-02 09:00:00', '2026-09-02 14:00:00', 5.0, 5.0, 0.0, 'half-day', 'Half Day (Early Checkout)', NOW())
")->execute([':id' => $aliceId]);

$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:id, '2026-09-05', NULL, NULL, 0, 0, 0, 'weekend', 'Weekend / OFF', NOW())
")->execute([':id' => $aliceId]);

echo "✓ Attendance records created: 1 Full Day + 2h Overtime, 1 Half Day, 1 Weekend OFF.\n\n";

echo "========================================================\n";
echo "4. RUN & PUBLISH MONTHLY PAYROLL WITH OVERTIME\n";
echo "========================================================\n";

$pdo->prepare("DELETE FROM payroll WHERE employee_id = :id AND month = 9 AND year = 2026")->execute([':id' => $aliceId]);

$runRes = req('POST', '/payroll/run', ['month' => 9, 'year' => 2026], $adminToken);
assert($runRes['code'] === 200, "Run payroll failed: {$runRes['raw']}");
echo "✓ Payroll batch executed for September 2026.\n";

// Fetch draft record ID
$stmt = $pdo->prepare("SELECT id, basic, allowances, deductions, net_pay, status FROM payroll WHERE employee_id = :id AND month = 9 AND year = 2026");
$stmt->execute([':id' => $aliceId]);
$payrollRec = $stmt->fetch(PDO::FETCH_ASSOC);
assert(!empty($payrollRec), "Payroll record not found for Alice");
$payrollId = (int)$payrollRec['id'];

echo "Draft Payroll for Alice (ID: {$payrollId}):\n";
echo " - Basic: ₹{$payrollRec['basic']}\n";
echo " - Allowances (incl. Overtime Pay): ₹{$payrollRec['allowances']}\n";
echo " - Deductions (incl. Attendance Half-Day): ₹{$payrollRec['deductions']}\n";
echo " - Net Pay: ₹{$payrollRec['net_pay']}\n";

// Publish Payslip
$pubRes = req('PATCH', "/payroll/{$payrollId}/publish", [], $adminToken);
assert($pubRes['code'] === 200, "Publish failed: {$pubRes['raw']}");
echo "✓ Payslip finalized & published by Admin.\n\n";

echo "========================================================\n";
echo "5. VERIFY PAYSLIP DETAILS ENDPOINT (GET /api/payroll/{id})\n";
echo "========================================================\n";

// 5a. Alice views her own payslip
$aliceView = req('GET', "/payroll/{$payrollId}", null, $aliceToken);
assert($aliceView['code'] === 200, "Alice should be able to view her payslip: {$aliceView['raw']}");
$ps = $aliceView['json']['data']['payslip'];

echo "Alice Payslip Statement Data:\n";
echo " - Reference No: {$ps['reference_no']}\n";
echo " - Employee Code: {$ps['employee_code']}\n";
echo " - Employee Name: {$ps['employee_name']}\n";
echo " - Designation: {$ps['designation']}\n";
echo " - Pay Period: {$ps['pay_period']}\n";
echo " - Basic Salary: ₹" . number_format($ps['basic_salary'], 2) . "\n";
echo " - Overtime Hours: {$ps['overtime_hours']}h\n";
echo " - Overtime Pay: ₹" . number_format($ps['overtime_pay'], 2) . "\n";
echo " - Half-Day Deductions: ₹" . number_format($ps['half_day_deductions'], 2) . "\n";
echo " - Gross Salary: ₹" . number_format($ps['gross_salary'], 2) . "\n";
echo " - Net Salary: ₹" . number_format($ps['net_salary'], 2) . "\n";
echo " - Status: {$ps['status']}\n";

assert($ps['overtime_hours'] == 2.0, "Overtime hours must be 2.0");
assert($ps['overtime_pay'] > 0, "Overtime pay must be greater than 0");
assert($ps['half_day_deductions'] > 0, "Half-day deduction must be greater than 0");
assert($ps['status'] === 'published', "Status must be published");
echo "✓ Alice payslip view endpoint verified successfully with all itemized figures.\n\n";

echo "========================================================\n";
echo "6. VERIFY STRICT SECURITY & AUTHORIZATION ACCESS CONTROL\n";
echo "========================================================\n";

// 6a. Bob tries to view Alice's payslip
$bobView = req('GET', "/payroll/{$payrollId}", null, $bobToken);
echo "Bob accessing Alice's payslip -> HTTP Code: {$bobView['code']}\n";
assert($bobView['code'] === 403, "Bob must receive 403 Forbidden when accessing Alice's payslip");
echo "✓ Security verified: Cross-employee access strictly blocked (403 Forbidden).\n";

// 6b. Bob tries to download Alice's payslip
$bobDownload = req('GET', "/payroll/{$payrollId}/download", null, $bobToken);
echo "Bob downloading Alice's payslip -> HTTP Code: {$bobDownload['code']}\n";
assert($bobDownload['code'] === 403, "Bob must receive 403 Forbidden when downloading Alice's payslip");
echo "✓ Security verified: Cross-employee PDF download strictly blocked (403 Forbidden).\n\n";

echo "========================================================\n";
echo "7. VERIFY PDF DOWNLOAD STREAMING (GET /api/payroll/{id}/download)\n";
echo "========================================================\n";

$downloadRes = req('GET', "/payroll/{$payrollId}/download?stream=1", null, $aliceToken);
assert($downloadRes['code'] === 200, "Alice download failed: {$downloadRes['raw']}");
assert(strpos($downloadRes['raw'], '%PDF-') === 0, "Response must be valid PDF binary starting with %PDF-");
echo "✓ Alice downloaded PDF payslip successfully (%PDF- binary stream received).\n\n";

echo "========================================================\n";
echo "ALL E2E LIVE API TESTS PASSED WITH 100% SUCCESS!\n";
echo "========================================================\n";
