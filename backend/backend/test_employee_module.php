<?php

// Test suite for Module 02: Employee Management
// Run via: php test_employee_module.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

// Clean test users before running
$pdo = App\Database::getConnection();
$pdo->exec("DELETE FROM users WHERE email IN ('bob.smith@easyems.com', 'charlie.brown@easyems.com')");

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

echo "========================================\n";
echo "  Module 02: Employee Management Tests  \n";
echo "========================================\n\n";

// 1. Admin Login
echo "1. Admin Login...\n";
$adminRes = makeRequest('POST', '/api/auth/login', [
    'email'    => 'admin@easyems.com',
    'password' => 'Admin@123456',
    'login_as' => 'admin'
]);
if ($adminRes['code'] !== 200 || empty($adminRes['body']['data']['token'])) {
    echo "  [FAIL] Admin login failed: " . $adminRes['raw'] . "\n";
    exit(1);
}
$adminToken = $adminRes['body']['data']['token'];
echo "  [PASS] Admin token obtained.\n";

// 2. Register Employee 1 (Bob)
echo "\n2. Registering Employee Bob Smith...\n";
$bobSignup = makeRequest('POST', '/api/auth/signup', [
    'full_name' => 'Bob Smith',
    'email'     => 'bob.smith@easyems.com',
    'password'  => 'BobPassword123'
]);
if ($bobSignup['code'] !== 201) {
    echo "  [FAIL] Bob signup failed: " . $bobSignup['raw'] . "\n";
    exit(1);
}
$bobId = $bobSignup['body']['data']['user']['id'];
echo "  [PASS] Bob registered (ID: {$bobId}, status=pending).\n";

// 3. GET /api/employees/pending
echo "\n3. Admin GET /api/employees/pending...\n";
$pendingRes = makeRequest('GET', '/api/employees/pending', null, $adminToken);
if ($pendingRes['code'] === 200 && is_array($pendingRes['body']['data']['pending_employees'])) {
    $foundBob = false;
    foreach ($pendingRes['body']['data']['pending_employees'] as $p) {
        if ($p['id'] == $bobId) $foundBob = true;
    }
    if ($foundBob) {
        echo "  [PASS] Bob found in pending employee list.\n";
    } else {
        echo "  [FAIL] Bob not found in pending list.\n";
        exit(1);
    }
} else {
    echo "  [FAIL] GET pending failed: " . $pendingRes['raw'] . "\n";
    exit(1);
}

// 4. Approve Signup Validation (Missing department/designation)
echo "\n4. Approving Signup without required fields (Validation check)...\n";
$invalidApprove = makeRequest('PATCH', "/api/employees/{$bobId}/approve", [], $adminToken);
if ($invalidApprove['code'] === 400 && $invalidApprove['body']['success'] === false) {
    echo "  [PASS] Rejection of approve request without department/designation confirmed (400).\n";
} else {
    echo "  [FAIL] Validation did not trigger: " . $invalidApprove['raw'] . "\n";
    exit(1);
}

// 5. Valid Approve Signup
echo "\n5. Valid Employee Approval...\n";
$validApprove = makeRequest('PATCH', "/api/employees/{$bobId}/approve", [
    'department_id' => 1,
    'designation'   => 'QA Automation Engineer',
    'joining_date'  => '2026-03-01'
], $adminToken);
if ($validApprove['code'] === 200 && $validApprove['body']['data']['employee']['status'] === 'active') {
    echo "  [PASS] Bob approved with status=active, department=1, designation='QA Automation Engineer'.\n";
} else {
    echo "  [FAIL] Approve failed: " . $validApprove['raw'] . "\n";
    exit(1);
}

// 6. Test Employee Login after approval
echo "\n6. Bob Login as Active Employee...\n";
$bobLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'bob.smith@easyems.com',
    'password' => 'BobPassword123',
    'login_as' => 'employee'
]);
if ($bobLogin['code'] === 200 && !empty($bobLogin['body']['data']['token'])) {
    $bobToken = $bobLogin['body']['data']['token'];
    echo "  [PASS] Bob logged in successfully.\n";
} else {
    echo "  [FAIL] Bob login failed: " . $bobLogin['raw'] . "\n";
    exit(1);
}

// 7. Register & Reject Employee 2 (Charlie)
echo "\n7. Register and Reject Employee Charlie...\n";
$charlieSignup = makeRequest('POST', '/api/auth/signup', [
    'full_name' => 'Charlie Brown',
    'email'     => 'charlie.brown@easyems.com',
    'password'  => 'CharliePassword123'
]);
$charlieId = $charlieSignup['body']['data']['user']['id'];
$rejectRes = makeRequest('PATCH', "/api/employees/{$charlieId}/reject", [], $adminToken);
if ($rejectRes['code'] === 200 && $rejectRes['body']['data']['status'] === 'rejected') {
    echo "  [PASS] Charlie signup rejected (status=rejected).\n";
} else {
    echo "  [FAIL] Reject failed: " . $rejectRes['raw'] . "\n";
    exit(1);
}

// 8. GET /api/employees (Paginated list with filter)
echo "\n8. Admin GET /api/employees with query filters...\n";
$listRes = makeRequest('GET', '/api/employees?department_id=1&search=Bob&page=1&limit=5', null, $adminToken);
if ($listRes['code'] === 200 && !empty($listRes['body']['data']['employees']) && isset($listRes['body']['data']['pagination']['total'])) {
    echo "  [PASS] Paginated employee list returned " . count($listRes['body']['data']['employees']) . " items (Total: {$listRes['body']['data']['pagination']['total']}).\n";
} else {
    echo "  [FAIL] List employees failed: " . $listRes['raw'] . "\n";
    exit(1);
}

// 9. GET /api/employees/{id} (Access Control Check)
echo "\n9. Access Control on GET /api/employees/{id}...\n";
$selfShow = makeRequest('GET', "/api/employees/{$bobId}", null, $bobToken);
if ($selfShow['code'] === 200 && $selfShow['body']['data']['employee']['email'] === 'bob.smith@easyems.com') {
    echo "  [PASS] Bob can view his own profile.\n";
} else {
    echo "  [FAIL] Bob failed to view own profile: " . $selfShow['raw'] . "\n";
    exit(1);
}

$forbiddenShow = makeRequest('GET', '/api/employees/1', null, $bobToken); // Bob trying to view Admin 1
if ($forbiddenShow['code'] === 403) {
    echo "  [PASS] Bob prevented from viewing other user profile (403 Forbidden).\n";
} else {
    echo "  [FAIL] Bob was not blocked from viewing other user: " . $forbiddenShow['raw'] . "\n";
    exit(1);
}

$adminShow = makeRequest('GET', "/api/employees/{$bobId}", null, $adminToken);
if ($adminShow['code'] === 200) {
    echo "  [PASS] Admin can view Bob's profile.\n";
} else {
    echo "  [FAIL] Admin viewing profile failed: " . $adminShow['raw'] . "\n";
    exit(1);
}

// 10. PATCH /api/employees/{id} (Admin Direct Update)
echo "\n10. Admin Direct Update on Bob...\n";
$adminUpdate = makeRequest('PATCH', "/api/employees/{$bobId}", [
    'phone'   => '+1 555-8888',
    'address' => '100 Innovation Way, Suite 400'
], $adminToken);
if ($adminUpdate['code'] === 200 && $adminUpdate['body']['data']['employee']['phone'] === '+1 555-8888') {
    echo "  [PASS] Admin updated Bob's phone and address directly.\n";
} else {
    echo "  [FAIL] Admin update failed: " . $adminUpdate['raw'] . "\n";
    exit(1);
}

// 11. PATCH /api/employees/me (Employee Self-Edit stored in pending_edits)
echo "\n11. Bob Self-Service Edit Request...\n";
$selfEditRes = makeRequest('PATCH', '/api/employees/me', [
    'phone'                  => '+1 555-9999',
    'address'                => '777 Sunset Blvd, Apt 12',
    'emergency_contact_name' => 'Mary Smith',
    'emergency_contact_phone'=> '+1 555-4321'
], $bobToken);
if ($selfEditRes['code'] === 200 && !empty($selfEditRes['body']['data']['pending_edits'])) {
    echo "  [PASS] Self-edit saved to pending_edits successfully.\n";
} else {
    echo "  [FAIL] Self-edit request failed: " . $selfEditRes['raw'] . "\n";
    exit(1);
}

// Verify that Bob's live address is STILL old until approved
$bobProfileCheck = makeRequest('GET', "/api/employees/{$bobId}", null, $adminToken);
if ($bobProfileCheck['body']['data']['employee']['phone'] === '+1 555-8888') {
    echo "  [PASS] Verified live profile still holds previous data (pending edits not directly applied).\n";
} else {
    echo "  [FAIL] Live profile changed prematurely!\n";
    exit(1);
}

// 12. PATCH /api/employees/{id}/approve-edit (Admin Approval of Self-Edits)
echo "\n12. Admin Approving Bob's Pending Edits...\n";
$approveEditRes = makeRequest('PATCH', "/api/employees/{$bobId}/approve-edit", [
    'approve' => true
], $adminToken);
if ($approveEditRes['code'] === 200) {
    echo "  [PASS] Admin approved pending edits.\n";
} else {
    echo "  [FAIL] Approve edit failed: " . $approveEditRes['raw'] . "\n";
    exit(1);
}

// Verify that Bob's live profile now has new phone + emergency contact and pending_edits is NULL
$bobLiveCheck = makeRequest('GET', "/api/employees/{$bobId}", null, $adminToken);
if ($bobLiveCheck['body']['data']['employee']['phone'] === '+1 555-9999' && empty($bobLiveCheck['body']['data']['employee']['pending_edits'])) {
    echo "  [PASS] Verified live profile now contains applied edits and pending_edits is NULL.\n";
} else {
    echo "  [FAIL] Live profile does not reflect approved edits: " . json_encode($bobLiveCheck['body']) . "\n";
    exit(1);
}

// 13. PATCH /api/employees/{id}/deactivate
echo "\n13. Admin Deactivating Bob...\n";
$deactRes = makeRequest('PATCH', "/api/employees/{$bobId}/deactivate", [], $adminToken);
if ($deactRes['code'] === 200 && $deactRes['body']['data']['status'] === 'inactive') {
    echo "  [PASS] Bob deactivated.\n";
} else {
    echo "  [FAIL] Deactivation failed: " . $deactRes['raw'] . "\n";
    exit(1);
}

// Verify Bob cannot log in
$bobBlockedLogin = makeRequest('POST', '/api/auth/login', [
    'email'    => 'bob.smith@easyems.com',
    'password' => 'BobPassword123',
    'login_as' => 'employee'
]);
if ($bobBlockedLogin['code'] === 403 && str_contains($bobBlockedLogin['body']['message'], 'deactivated')) {
    echo "  [PASS] Deactivated employee blocked from logging in (403 Forbidden).\n";
} else {
    echo "  [FAIL] Deactivated employee was able to log in: " . $bobBlockedLogin['raw'] . "\n";
    exit(1);
}

echo "\n========================================\n";
echo "  All 13 Employee Module Tests PASSED!  \n";
echo "========================================\n";
