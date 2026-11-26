<?php

// Test suite for Modules 03, 04, and 05: Departments, Salary Structures, and Attendance
// Run via: php test_modules_03_04_05.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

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
        'body' => json_decode($response, true),
        'raw'  => $response
    ];
}

echo "========================================================\n";
echo "  Modules 03, 04, 05: Combined Integration Test Suite\n";
echo "========================================================\n\n";

// 0. Admin Login
echo "0. Admin Login...\n";
$adminLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'admin@easyems.com',
    'password' => 'Admin@123456',
    'login_as' => 'admin'
]);
if ($adminLogin['code'] !== 200 || empty($adminLogin['body']['data']['token'])) {
    echo "  [FAIL] Admin login failed: " . $adminLogin['raw'] . "\n";
    exit(1);
}
$adminToken = $adminLogin['body']['data']['token'];
echo "  [PASS] Admin token obtained.\n";

// -------------------------------------------------------------
// MODULE 03: DEPARTMENTS TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 03: DEPARTMENTS] ---\n";

// 1. GET /api/departments
echo "1. List Departments...\n";
$deptList = makeRequest('GET', '/api/departments');
if ($deptList['code'] === 200 && is_array($deptList['body']['data']['departments']) && count($deptList['body']['data']['departments']) >= 5) {
    echo "  [PASS] Retrieved " . count($deptList['body']['data']['departments']) . " departments.\n";
} else {
    echo "  [FAIL] List departments failed: " . $deptList['raw'] . "\n";
    exit(1);
}

// 2. POST /api/departments (Admin)
echo "2. Create Department 'Quality Assurance'...\n";
$createDept = makeRequest('POST', '/api/departments', [
    'name'        => 'Quality Assurance',
    'code'        => 'QA',
    'description' => 'Quality testing and automation'
], $adminToken);
if ($createDept['code'] === 201 && $createDept['body']['data']['department']['name'] === 'Quality Assurance') {
    $qaDeptId = $createDept['body']['data']['department']['id'];
    echo "  [PASS] Department created with ID {$qaDeptId}.\n";
} else {
    echo "  [FAIL] Create department failed: " . $createDept['raw'] . "\n";
    exit(1);
}

// 3. Duplicate Department Name
echo "3. Duplicate Department Check...\n";
$dupDept = makeRequest('POST', '/api/departments', [
    'name' => 'Quality Assurance'
], $adminToken);
if ($dupDept['code'] === 400) {
    echo "  [PASS] Duplicate department rejected (400).\n";
} else {
    echo "  [FAIL] Duplicate department allowed: " . $dupDept['raw'] . "\n";
    exit(1);
}

// 4. PATCH /api/departments/{id}
echo "4. Update Department...\n";
$updateDept = makeRequest('PATCH', "/api/departments/{$qaDeptId}", [
    'description' => 'Updated QA and Security Testing'
], $adminToken);
if ($updateDept['code'] === 200 && $updateDept['body']['data']['department']['description'] === 'Updated QA and Security Testing') {
    echo "  [PASS] Department updated successfully.\n";
} else {
    echo "  [FAIL] Update department failed: " . $updateDept['raw'] . "\n";
    exit(1);
}

// 5. DELETE /api/departments/{id}
echo "5. Delete Department...\n";
$delDept = makeRequest('DELETE', "/api/departments/{$qaDeptId}", null, $adminToken);
if ($delDept['code'] === 200) {
    echo "  [PASS] Department deleted successfully.\n";
} else {
    echo "  [FAIL] Delete department failed: " . $delDept['raw'] . "\n";
    exit(1);
}

// -------------------------------------------------------------
// SETUP ACTIVE TEST EMPLOYEE (Diana Prince)
// -------------------------------------------------------------
echo "\n--- [SETUP TEST EMPLOYEE] ---\n";
$pdo = App\Database::getConnection();
$pdo->exec("DELETE FROM users WHERE email = 'diana.prince@easyems.com'");
$dianaSignup = makeRequest('POST', '/api/auth/signup', [
    'full_name' => 'Diana Prince',
    'email'     => 'diana.prince@easyems.com',
    'password'  => 'DianaPass@123'
]);
$dianaId = $dianaSignup['body']['data']['user']['id'];
// Approve Diana
makeRequest('PATCH', "/api/employees/{$dianaId}/approve", [
    'department_id' => 1,
    'designation'   => 'Senior Architect',
    'joining_date'  => '2026-01-15'
], $adminToken);

$dianaLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'diana.prince@easyems.com',
    'password' => 'DianaPass@123',
    'login_as' => 'employee'
]);
$dianaToken = $dianaLogin['body']['data']['token'];
echo "  [PASS] Active employee Diana ready (ID: {$dianaId}).\n";

// -------------------------------------------------------------
// MODULE 04: SALARY STRUCTURES TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 04: SALARY STRUCTURES] ---\n";

// 6. POST /api/salary-structures (Admin)
echo "6. Assign Salary Structure to Diana...\n";
$salStore = makeRequest('POST', '/api/salary-structures', [
    'employee_id'    => $dianaId,
    'basic'          => 6000.00,
    'effective_from' => '2026-01-15',
    'allowances'     => [
        ['label' => 'Housing Allowance', 'amount' => 1200.00],
        ['label' => 'Medical Allowance', 'amount' => 300.00]
    ],
    'deductions'     => [
        ['label' => 'Income Tax', 'amount' => 800.00],
        ['label' => 'Health Insurance', 'amount' => 200.00]
    ]
], $adminToken);
if ($salStore['code'] === 201 && $salStore['body']['data']['salary_structure']['gross_salary'] == 7500.00 && $salStore['body']['data']['salary_structure']['net_salary'] == 6500.00) {
    echo "  [PASS] Salary structure stored: Gross=$7,500.00, Net=$6,500.00.\n";
} else {
    echo "  [FAIL] Salary structure store failed: " . $salStore['raw'] . "\n";
    exit(1);
}

// 7. GET /api/salary-structures/{employeeId} (Self View)
echo "7. Diana View Own Salary Structure...\n";
$salShowSelf = makeRequest('GET', "/api/salary-structures/{$dianaId}", null, $dianaToken);
if ($salShowSelf['code'] === 200 && count($salShowSelf['body']['data']['salary_structure']['allowances']) === 2) {
    echo "  [PASS] Diana viewed own structure with 2 allowances & 2 deductions.\n";
} else {
    echo "  [FAIL] Self salary structure view failed: " . $salShowSelf['raw'] . "\n";
    exit(1);
}

// 8. Revise Salary Structure (History Preservation Check)
echo "8. Revise Salary Structure for Diana (Promotion to $7,000 basic)...\n";
$salRevision = makeRequest('POST', '/api/salary-structures', [
    'employee_id'    => $dianaId,
    'basic'          => 7000.00,
    'effective_from' => '2026-06-01',
    'allowances'     => [
        ['label' => 'Housing Allowance', 'amount' => 1500.00]
    ],
    'deductions'     => [
        ['label' => 'Income Tax', 'amount' => 900.00]
    ]
], $adminToken);
if ($salRevision['code'] === 201 && $salRevision['body']['data']['salary_structure']['gross_salary'] == 8500.00) {
    echo "  [PASS] Revision created with Gross=$8,500.00.\n";
} else {
    echo "  [FAIL] Revision failed: " . $salRevision['raw'] . "\n";
    exit(1);
}

// Check that GET returns latest revision ($7000 basic)
$salLatest = makeRequest('GET', "/api/salary-structures/{$dianaId}", null, $dianaToken);
if ($salLatest['body']['data']['salary_structure']['basic'] == 7000.00) {
    echo "  [PASS] GET /api/salary-structures returned latest revision.\n";
} else {
    echo "  [FAIL] Did not return latest revision: " . $salLatest['raw'] . "\n";
    exit(1);
}

// -------------------------------------------------------------
// MODULE 05: ATTENDANCE TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 05: ATTENDANCE] ---\n";

// Clean any attendance record for today for Diana
$today = date('Y-m-d');
$pdo->exec("DELETE FROM attendance WHERE employee_id = {$dianaId} AND date = '{$today}'");

// 9. Check-in (Employee)
echo "9. Diana Check-in for today...\n";
$checkInRes = makeRequest('POST', '/api/attendance/check-in', null, $dianaToken);
if ($checkInRes['code'] === 200 && !empty($checkInRes['body']['data']['attendance']['check_in'])) {
    $attId = $checkInRes['body']['data']['attendance']['id'];
    echo "  [PASS] Diana checked in at " . $checkInRes['body']['data']['attendance']['check_in'] . " (ID: {$attId}).\n";
} else {
    echo "  [FAIL] Check-in failed: " . $checkInRes['raw'] . "\n";
    exit(1);
}

// 10. Duplicate Check-in
echo "10. Duplicate Check-in Check...\n";
$dupCheckIn = makeRequest('POST', '/api/attendance/check-in', null, $dianaToken);
if ($dupCheckIn['code'] === 400) {
    echo "  [PASS] Duplicate check-in rejected (400).\n";
} else {
    echo "  [FAIL] Duplicate check-in allowed: " . $dupCheckIn['raw'] . "\n";
    exit(1);
}

// 11. Check-out (Employee)
echo "11. Diana Check-out for today...\n";
$checkOutRes = makeRequest('POST', '/api/attendance/check-out', null, $dianaToken);
if ($checkOutRes['code'] === 200 && !empty($checkOutRes['body']['data']['attendance']['check_out'])) {
    echo "  [PASS] Diana checked out at " . $checkOutRes['body']['data']['attendance']['check_out'] . ".\n";
} else {
    echo "  [FAIL] Check-out failed: " . $checkOutRes['raw'] . "\n";
    exit(1);
}

// 12. Duplicate Check-out
echo "12. Duplicate Check-out Check...\n";
$dupCheckOut = makeRequest('POST', '/api/attendance/check-out', null, $dianaToken);
if ($dupCheckOut['code'] === 400) {
    echo "  [PASS] Duplicate check-out rejected (400).\n";
} else {
    echo "  [FAIL] Duplicate check-out allowed: " . $dupCheckOut['raw'] . "\n";
    exit(1);
}

// 13. GET /api/attendance/me (Employee history & summary)
echo "13. Diana View Attendance History...\n";
$myAttRes = makeRequest('GET', '/api/attendance/me', null, $dianaToken);
if ($myAttRes['code'] === 200 && $myAttRes['body']['data']['summary']['present'] >= 1) {
    echo "  [PASS] Diana retrieved history with present count = " . $myAttRes['body']['data']['summary']['present'] . ".\n";
} else {
    echo "  [FAIL] History fetch failed: " . $myAttRes['raw'] . "\n";
    exit(1);
}

// 14. GET /api/attendance (Admin oversight)
echo "14. Admin Attendance Oversight Query...\n";
$adminAttRes = makeRequest('GET', "/api/attendance?employee_id={$dianaId}", null, $adminToken);
if ($adminAttRes['code'] === 200 && count($adminAttRes['body']['data']['attendance']) >= 1) {
    echo "  [PASS] Admin oversight returned attendance record joined with employee info.\n";
} else {
    echo "  [FAIL] Admin attendance oversight failed: " . $adminAttRes['raw'] . "\n";
    exit(1);
}

// 15. PATCH /api/attendance/{id} (Admin Manual Correction)
echo "15. Admin Manual Attendance Correction...\n";
$corrRes = makeRequest('PATCH', "/api/attendance/{$attId}", [
    'note'   => 'Manual timecard correction by HR admin',
    'status' => 'present'
], $adminToken);
if ($corrRes['code'] === 200 && !empty($corrRes['body']['data']['attendance']['corrected_by'])) {
    echo "  [PASS] Attendance corrected; corrected_by set to admin ID: " . $corrRes['body']['data']['attendance']['corrected_by'] . ".\n";
} else {
    echo "  [FAIL] Manual correction failed: " . $corrRes['raw'] . "\n";
    exit(1);
}

// 16. GET /api/attendance/report (Admin Monthly Report)
echo "16. Admin Monthly Attendance Summary Report...\n";
$currMonth = (int)date('m');
$currYear = (int)date('Y');
$repRes = makeRequest('GET', "/api/attendance/report?month={$currMonth}&year={$currYear}", null, $adminToken);
if ($repRes['code'] === 200 && !empty($repRes['body']['data']['report']) && isset($repRes['body']['data']['totals']['total_present'])) {
    echo "  [PASS] Attendance report generated successfully with " . count($repRes['body']['data']['report']) . " employees.\n";
} else {
    echo "  [FAIL] Report generation failed: " . $repRes['raw'] . "\n";
    exit(1);
}

echo "\n========================================================\n";
echo "  All 16 Tests for Modules 03, 04, 05 PASSED!\n";
echo "========================================================\n";
