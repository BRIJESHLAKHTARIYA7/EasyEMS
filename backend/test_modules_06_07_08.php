<?php

// Test suite for Modules 06, 07, and 08: Leave, Payroll, and Announcements
// Run via: php test_modules_06_07_08.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$pdo = App\Database::getConnection();
$pdo->exec("DELETE lr FROM leave_requests lr JOIN users u ON lr.employee_id = u.id WHERE u.email = 'elena.rostova@easyems.com'");
$pdo->exec("DELETE lb FROM leave_balances lb JOIN users u ON lb.employee_id = u.id WHERE u.email = 'elena.rostova@easyems.com'");
$pdo->exec("DELETE p FROM payroll p JOIN users u ON p.employee_id = u.id WHERE u.email = 'elena.rostova@easyems.com'");
$pdo->exec("DELETE ss FROM salary_structures ss JOIN users u ON ss.employee_id = u.id WHERE u.email = 'elena.rostova@easyems.com'");
$pdo->exec("DELETE lb FROM leave_balances lb JOIN leave_types lt ON lb.leave_type_id = lt.id WHERE lt.name = 'Bereavement Leave'");
$pdo->exec("DELETE lr FROM leave_requests lr JOIN leave_types lt ON lr.leave_type_id = lt.id WHERE lt.name = 'Bereavement Leave'");
$pdo->exec("DELETE FROM leave_types WHERE name = 'Bereavement Leave'");
$pdo->exec("DELETE FROM users WHERE email = 'elena.rostova@easyems.com'");
$pdo->exec("DELETE FROM announcements WHERE title LIKE '%All-Hands%'");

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
echo "  Modules 06, 07, 08: Combined Integration Test Suite\n";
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

// Setup Active Test Employee Elena
echo "\n--- [SETUP TEST EMPLOYEE ELENA] ---\n";
$elenaSignup = makeRequest('POST', '/api/auth/signup', [
    'full_name' => 'Elena Rostova',
    'email'     => 'elena.rostova@easyems.com',
    'password'  => 'ElenaPass@123'
]);
$elenaId = $elenaSignup['body']['data']['user']['id'];

makeRequest('PATCH', "/api/employees/{$elenaId}/approve", [
    'department_id' => 1,
    'designation'   => 'Product Designer',
    'joining_date'  => '2026-02-01'
], $adminToken);

$elenaLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'elena.rostova@easyems.com',
    'password' => 'ElenaPass@123',
    'login_as' => 'employee'
]);
$elenaToken = $elenaLogin['body']['data']['token'];
echo "  [PASS] Active employee Elena ready (ID: {$elenaId}).\n";

// -------------------------------------------------------------
// MODULE 06: LEAVE MANAGEMENT TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 06: LEAVE MANAGEMENT] ---\n";

// 1. GET /api/leaves/types
echo "1. List Leave Types...\n";
$typesRes = makeRequest('GET', '/api/leaves/types');
if ($typesRes['code'] === 200 && is_array($typesRes['body']['data']['leave_types']) && count($typesRes['body']['data']['leave_types']) >= 6) {
    echo "  [PASS] Retrieved " . count($typesRes['body']['data']['leave_types']) . " leave types.\n";
} else {
    echo "  [FAIL] List leave types failed: " . $typesRes['raw'] . "\n";
    exit(1);
}

// 2. POST /api/leaves/types (Admin)
echo "2. Create Leave Type 'Bereavement Leave'...\n";
$createTypeRes = makeRequest('POST', '/api/leaves/types', [
    'name'         => 'Bereavement Leave',
    'annual_quota' => 5
], $adminToken);
if ($createTypeRes['code'] === 201 && $createTypeRes['body']['data']['leave_type']['name'] === 'Bereavement Leave') {
    echo "  [PASS] Custom leave type created.\n";
} else {
    echo "  [FAIL] Create leave type failed: " . $createTypeRes['raw'] . "\n";
    exit(1);
}

// 3. POST /api/leaves (Employee Application)
echo "3. Elena Apply for 3 Days of Casual Leave...\n";
$applyRes = makeRequest('POST', '/api/leaves', [
    'leave_type_id' => 1,
    'start_date'    => '2026-09-15',
    'end_date'      => '2026-09-17',
    'reason'        => 'Family wedding attendance'
], $elenaToken);
if ($applyRes['code'] === 201 && $applyRes['body']['data']['leave_request']['status'] === 'pending' && $applyRes['body']['data']['requested_days'] === 3) {
    $leaveReqId = $applyRes['body']['data']['leave_request']['id'];
    echo "  [PASS] Leave application submitted (ID: {$leaveReqId}, 3 days, status=pending).\n";
} else {
    echo "  [FAIL] Leave application failed: " . $applyRes['raw'] . "\n";
    exit(1);
}

// 4. Insufficient Balance Check
echo "4. Insufficient Leave Balance Guard...\n";
$excessRes = makeRequest('POST', '/api/leaves', [
    'leave_type_id' => 1,
    'start_date'    => '2026-10-01',
    'end_date'      => '2026-11-20', // 51 days
    'reason'        => 'Extended holiday'
], $elenaToken);
if ($excessRes['code'] === 400 && str_contains($excessRes['body']['message'], 'Insufficient leave balance')) {
    echo "  [PASS] Excess leave request rejected with 400 Insufficient Balance.\n";
} else {
    echo "  [FAIL] Excess leave was not rejected: " . $excessRes['raw'] . "\n";
    exit(1);
}

// 5. GET /api/leaves/me (Elena)
echo "5. Elena View Own Leaves & Balances...\n";
$myLeavesRes = makeRequest('GET', '/api/leaves/me', null, $elenaToken);
if ($myLeavesRes['code'] === 200 && count($myLeavesRes['body']['data']['requests']) >= 1 && count($myLeavesRes['body']['data']['balances']) >= 1) {
    echo "  [PASS] Elena retrieved own leave requests and balances.\n";
} else {
    echo "  [FAIL] GET /api/leaves/me failed: " . $myLeavesRes['raw'] . "\n";
    exit(1);
}

// 6. Admin Approve Leave Request (Transactional Balance Deduction)
echo "6. Admin Approve Elena's Leave Request...\n";
$approveLeaveRes = makeRequest('PATCH', "/api/leaves/{$leaveReqId}/approve", [
    'admin_comment' => 'Approved, have a great time!'
], $adminToken);
if ($approveLeaveRes['code'] === 200 && $approveLeaveRes['body']['data']['status'] === 'approved' && $approveLeaveRes['body']['data']['deducted_days'] === 3) {
    echo "  [PASS] Leave request approved and 3 days deducted.\n";
} else {
    echo "  [FAIL] Approve leave failed: " . $approveLeaveRes['raw'] . "\n";
    exit(1);
}

// Verify balance updated: remaining should now be 12 - 3 = 9
$myLeavesAfter = makeRequest('GET', '/api/leaves/me', null, $elenaToken);
$casualBal = null;
foreach ($myLeavesAfter['body']['data']['balances'] as $b) {
    if ($b['leave_type_id'] == 1) $casualBal = $b;
}
if ($casualBal && $casualBal['used'] == 3 && $casualBal['remaining'] == 9) {
    echo "  [PASS] Verified leave balance: used=3, remaining=9.\n";
} else {
    echo "  [FAIL] Leave balance mismatch: " . json_encode($casualBal) . "\n";
    exit(1);
}

// 7. Double-Review Guard
echo "7. Double-Review Protection Guard...\n";
$doubleApprove = makeRequest('PATCH', "/api/leaves/{$leaveReqId}/approve", [], $adminToken);
if ($doubleApprove['code'] === 400 && str_contains($doubleApprove['body']['message'], 'Only pending')) {
    echo "  [PASS] Double-approval attempt blocked (400).\n";
} else {
    echo "  [FAIL] Double-approval allowed: " . $doubleApprove['raw'] . "\n";
    exit(1);
}

// 8. GET /api/leaves/calendar
echo "8. Team Leave Calendar...\n";
$calRes = makeRequest('GET', '/api/leaves/calendar');
if ($calRes['code'] === 200 && is_array($calRes['body']['data']['events']) && count($calRes['body']['data']['events']) >= 1) {
    echo "  [PASS] Team calendar retrieved with approved leaves.\n";
} else {
    echo "  [FAIL] Leave calendar failed: " . $calRes['raw'] . "\n";
    exit(1);
}

// -------------------------------------------------------------
// MODULE 07: PAYROLL TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 07: PAYROLL] ---\n";

// Assign Salary Structure to Elena
echo "Setup: Assign Salary Structure to Elena...\n";
makeRequest('POST', '/api/salary-structures', [
    'employee_id'    => $elenaId,
    'basic'          => 5000.00,
    'effective_from' => '2026-01-01',
    'allowances'     => [['label' => 'Design Allowance', 'amount' => 1000.00]],
    'deductions'     => [['label' => 'Tax Withholding', 'amount' => 500.00]]
], $adminToken);

// 9. Run Payroll (Admin)
echo "9. Admin Run Payroll for Month 9, Year 2026...\n";
$payrollRunRes = makeRequest('POST', '/api/payroll/run', [
    'month' => 9,
    'year'  => 2026
], $adminToken);
if ($payrollRunRes['code'] === 200 && $payrollRunRes['body']['data']['processed_count'] >= 1) {
    echo "  [PASS] Payroll run drafted " . $payrollRunRes['body']['data']['processed_count'] . " records (Total Cost: $" . number_format($payrollRunRes['body']['data']['total_cost'], 2) . ").\n";
} else {
    echo "  [FAIL] Payroll run failed: " . $payrollRunRes['raw'] . "\n";
    exit(1);
}

// 10. GET /api/payroll/me (Draft Payslips Hidden)
echo "10. Verify Draft Payslips Hidden from Employee...\n";
$elenaDraftCheck = makeRequest('GET', '/api/payroll/me', null, $elenaToken);
if ($elenaDraftCheck['code'] === 200 && count($elenaDraftCheck['body']['data']['payslips']) === 0) {
    echo "  [PASS] Elena has 0 visible payslips while status is draft.\n";
} else {
    echo "  [FAIL] Draft payslips were visible to employee: " . $elenaDraftCheck['raw'] . "\n";
    exit(1);
}

// 11. Admin GET /api/payroll to find Elena's payroll ID
echo "11. Admin Query Payroll List...\n";
$adminPayList = makeRequest('GET', '/api/payroll?month=9&year=2026', null, $adminToken);
$elenaPayroll = null;
foreach ($adminPayList['body']['data']['payroll'] as $p) {
    if ($p['employee_id'] == $elenaId) $elenaPayroll = $p;
}
if (!$elenaPayroll) {
    echo "  [FAIL] Elena payroll record not found in admin list: " . $adminPayList['raw'] . "\n";
    exit(1);
}
$payrollId = $elenaPayroll['id'];
echo "  [PASS] Elena's draft payroll record located (ID: {$payrollId}, Net: $" . number_format($elenaPayroll['net_pay'], 2) . ").\n";

// 12. Publish Payroll & PDF Generation (Admin)
echo "12. Admin Publish Elena's Payslip...\n";
$pubRes = makeRequest('PATCH', "/api/payroll/{$payrollId}/publish", [], $adminToken);
if ($pubRes['code'] === 200 && $pubRes['body']['data']['status'] === 'published' && !empty($pubRes['body']['data']['payslip_url'])) {
    $payslipUrl = $pubRes['body']['data']['payslip_url'];
    echo "  [PASS] Payslip published and PDF generated at {$payslipUrl}.\n";
} else {
    echo "  [FAIL] Publish payroll failed: " . $pubRes['raw'] . "\n";
    exit(1);
}

// 13. Elena GET /api/payroll/me & Download
echo "13. Elena View Published Payslip & Download...\n";
$elenaPublishedCheck = makeRequest('GET', '/api/payroll/me', null, $elenaToken);
if ($elenaPublishedCheck['code'] === 200 && count($elenaPublishedCheck['body']['data']['payslips']) === 1) {
    echo "  [PASS] Published payslip is now visible to Elena.\n";
} else {
    echo "  [FAIL] Published payslip not returned: " . $elenaPublishedCheck['raw'] . "\n";
    exit(1);
}

$dlRes = makeRequest('GET', "/api/payroll/{$payrollId}/download", null, $elenaToken);
if ($dlRes['code'] === 200 && !empty($dlRes['body']['data']['payslip_url'])) {
    echo "  [PASS] Payslip download URL verified.\n";
} else {
    echo "  [FAIL] Download endpoint failed: " . $dlRes['raw'] . "\n";
    exit(1);
}

// -------------------------------------------------------------
// MODULE 08: ANNOUNCEMENTS TESTS
// -------------------------------------------------------------
echo "\n--- [MODULE 08: ANNOUNCEMENTS] ---\n";

// 14. POST /api/announcements (Admin)
echo "14. Admin Create Pinned Announcement...\n";
$annCreateRes = makeRequest('POST', '/api/announcements', [
    'title'  => 'Q3 All-Hands Company Meeting',
    'body'   => 'Please join us this Thursday at 3 PM UTC for the quarterly company all-hands roadmap session.',
    'pinned' => true
], $adminToken);
if ($annCreateRes['code'] === 201 && $annCreateRes['body']['data']['announcement']['pinned'] === true && $annCreateRes['body']['data']['notified'] >= 1) {
    $annId = $annCreateRes['body']['data']['announcement']['id'];
    echo "  [PASS] Announcement created (ID: {$annId}) and broadcasted to " . $annCreateRes['body']['data']['notified'] . " active employees.\n";
} else {
    echo "  [FAIL] Announcement creation failed: " . $annCreateRes['raw'] . "\n";
    exit(1);
}

// 15. GET /api/announcements (Feed order check)
echo "15. Query Announcements Feed...\n";
$annFeedRes = makeRequest('GET', '/api/announcements');
if ($annFeedRes['code'] === 200 && count($annFeedRes['body']['data']['announcements']) >= 1 && $annFeedRes['body']['data']['announcements'][0]['pinned'] === true) {
    echo "  [PASS] Announcements feed retrieved in pinned order.\n";
} else {
    echo "  [FAIL] Announcements feed failed: " . $annFeedRes['raw'] . "\n";
    exit(1);
}

// 16. PATCH /api/announcements/{id} & DELETE
echo "16. Update and Delete Announcement...\n";
$annUpd = makeRequest('PATCH', "/api/announcements/{$annId}", [
    'title' => 'Q3 All-Hands Company Meeting (Updated Link)'
], $adminToken);
if ($annUpd['code'] === 200 && $annUpd['body']['data']['announcement']['title'] === 'Q3 All-Hands Company Meeting (Updated Link)') {
    echo "  [PASS] Announcement updated.\n";
} else {
    echo "  [FAIL] Update announcement failed: " . $annUpd['raw'] . "\n";
    exit(1);
}

$annDel = makeRequest('DELETE', "/api/announcements/{$annId}", null, $adminToken);
if ($annDel['code'] === 200) {
    echo "  [PASS] Announcement deleted.\n";
} else {
    echo "  [FAIL] Delete announcement failed: " . $annDel['raw'] . "\n";
    exit(1);
}

echo "\n========================================================\n";
echo "  All 16 Tests for Modules 06, 07, 08 PASSED!\n";
echo "========================================================\n";
