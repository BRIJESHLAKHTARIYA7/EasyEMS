<?php

// Test suite for Modules 09, 10, and 11: Holidays, Employee Directory, and Documents
// Run via: php test_modules_09_10_11.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$pdo = App\Database::getConnection();

// Clean up previous test artifacts
$pdo->exec("DELETE FROM holidays WHERE name LIKE '%Founders Day%'");
$pdo->exec("DELETE d FROM documents d JOIN users u ON d.employee_id = u.id WHERE u.email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com')");
$pdo->exec("DELETE FROM documents WHERE title LIKE '%Test Document%' OR title LIKE '%Handbook%' OR title LIKE '%W-2%'");
$pdo->exec("DELETE lr FROM leave_requests lr JOIN users u ON lr.employee_id = u.id WHERE u.email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com', 'patrick.pending@easyems.com')");
$pdo->exec("DELETE lb FROM leave_balances lb JOIN users u ON lb.employee_id = u.id WHERE u.email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com', 'patrick.pending@easyems.com')");
$pdo->exec("DELETE p FROM payroll p JOIN users u ON p.employee_id = u.id WHERE u.email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com', 'patrick.pending@easyems.com')");
$pdo->exec("DELETE ss FROM salary_structures ss JOIN users u ON ss.employee_id = u.id WHERE u.email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com', 'patrick.pending@easyems.com')");
$pdo->exec("DELETE FROM users WHERE email IN ('frank.miller@easyems.com', 'grace.hopper@easyems.com', 'patrick.pending@easyems.com')");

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
echo "  Modules 09, 10, 11: Combined Integration Test Suite\n";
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

// Helper: Setup Test Employees Frank, Grace, and Patrick
echo "\n--- [SETUP TEST EMPLOYEES] ---\n";
// Engineering Dept
$engDeptId = (int)$pdo->query("SELECT id FROM departments WHERE name = 'Engineering' LIMIT 1")->fetchColumn() ?: 1;
// Finance Dept
$finDeptId = (int)$pdo->query("SELECT id FROM departments WHERE name = 'Finance' LIMIT 1")->fetchColumn() ?: 2;

// Employee Frank (Engineering)
$hash = password_hash('Pass@123456', PASSWORD_BCRYPT);
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, phone, joining_date, created_at)
    VALUES ('Frank Miller', 'frank.miller@easyems.com', :hash, 'employee', 'active', :dept, 'DevOps Specialist', '+1-555-0199', '2025-03-15', NOW())
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$frankId = (int)$pdo->lastInsertId();

// Employee Grace (Finance)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, phone, joining_date, created_at)
    VALUES ('Grace Hopper', 'grace.hopper@easyems.com', :hash, 'employee', 'active', :dept, 'Senior Financial Analyst', '+1-555-0288', '2024-06-01', NOW())
")->execute([':hash' => $hash, ':dept' => $finDeptId]);
$graceId = (int)$pdo->lastInsertId();

// Pending Employee Patrick (Should never appear in directory)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, phone, created_at)
    VALUES ('Patrick Pending', 'patrick.pending@easyems.com', :hash, 'employee', 'pending', :dept, 'Intern Candidate', '+1-555-0377', NOW())
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$patrickId = (int)$pdo->lastInsertId();

// Obtain tokens for Frank & Grace
$frankLogin = makeRequest('POST', '/api/auth/login', ['email' => 'frank.miller@easyems.com', 'password' => 'Pass@123456', 'login_as' => 'employee']);
$frankToken = $frankLogin['data']['data']['token'];

$graceLogin = makeRequest('POST', '/api/auth/login', ['email' => 'grace.hopper@easyems.com', 'password' => 'Pass@123456', 'login_as' => 'employee']);
$graceToken = $graceLogin['data']['data']['token'];

assertSuccess(!empty($frankToken) && !empty($graceToken), "Active test employees Frank (ID: {$frankId}) and Grace (ID: {$graceId}) ready.");

// ==========================================
// MODULE 09: HOLIDAYS
// ==========================================
echo "\n--- [MODULE 09: HOLIDAYS] ---\n";

// 1. List Holidays
echo "1. List Holidays...\n";
$holidaysRes = makeRequest('GET', '/api/holidays', null, $frankToken);
assertSuccess($holidaysRes['code'] === 200 && is_array($holidaysRes['data']['data']), "Retrieved " . count($holidaysRes['data']['data']) . " holidays.");

// 2. Admin Create Holiday
echo "2. Admin Create Holiday 'Company Founders Day'...\n";
$createHolRes = makeRequest('POST', '/api/holidays', [
    'name'        => 'Company Founders Day',
    'date'        => '2026-10-15',
    'description' => 'Annual commemoration of company founding',
    'is_recurring'=> 1
], $adminToken);
assertSuccess($createHolRes['code'] === 201 && $createHolRes['data']['data']['name'] === 'Company Founders Day', "Custom holiday created (ID: " . $createHolRes['data']['data']['id'] . ").");
$holidayId = (int)$createHolRes['data']['data']['id'];

// 3. Query Holidays with Year Filter
echo "3. Query Holidays with Year Filter...\n";
$filterHolRes = makeRequest('GET', '/api/holidays?year=2026', null, $frankToken);
$foundHol = false;
foreach ($filterHolRes['data']['data'] as $h) {
    if ($h['id'] === $holidayId) {
        $foundHol = true;
        break;
    }
}
assertSuccess($filterHolRes['code'] === 200 && $foundHol, "Created holiday returned in 2026 holiday schedule.");

// 4. Admin Update Holiday
echo "4. Admin Update Holiday Details...\n";
$updateHolRes = makeRequest('PATCH', "/api/holidays/{$holidayId}", [
    'name'        => 'Company Founders Jubilee',
    'description' => 'Special 10th anniversary celebration'
], $adminToken);
assertSuccess($updateHolRes['code'] === 200 && $updateHolRes['data']['data']['name'] === 'Company Founders Jubilee', "Holiday updated successfully.");

// 5. Admin Delete Holiday
echo "5. Admin Delete Holiday...\n";
$deleteHolRes = makeRequest('DELETE', "/api/holidays/{$holidayId}", null, $adminToken);
assertSuccess($deleteHolRes['code'] === 200, "Holiday deleted successfully.");

// ==========================================
// MODULE 10: EMPLOYEE DIRECTORY
// ==========================================
echo "\n--- [MODULE 10: EMPLOYEE DIRECTORY] ---\n";

// 6. Employee Query Directory
echo "6. Query Employee Directory...\n";
$dirRes = makeRequest('GET', '/api/directory', null, $frankToken);
assertSuccess($dirRes['code'] === 200 && is_array($dirRes['data']['data']), "Employee directory retrieved (" . count($dirRes['data']['data']) . " active employees).");

// 7. Verify Pending Accounts are Excluded
echo "7. Verify Inactive/Pending Users Excluded...\n";
$pendingFound = false;
$frankFound = false;
$graceFound = false;
foreach ($dirRes['data']['data'] as $userEntry) {
    if ($userEntry['email'] === 'patrick.pending@easyems.com') {
        $pendingFound = true;
    }
    if ($userEntry['email'] === 'frank.miller@easyems.com') {
        $frankFound = true;
    }
    if ($userEntry['email'] === 'grace.hopper@easyems.com') {
        $graceFound = true;
    }
}
assertSuccess(!$pendingFound, "Verified pending employee Patrick is excluded from public directory.");
assertSuccess($frankFound && $graceFound, "Verified active employees Frank and Grace are visible.");

// 8. Strict Security Check: Sensitive Fields Excluded
echo "8. Security Check: Sensitive Columns Pruned...\n";
$sensitiveLeaked = false;
foreach ($dirRes['data']['data'] as $userEntry) {
    if (isset($userEntry['password_hash']) || isset($userEntry['salary']) || isset($userEntry['address']) || isset($userEntry['emergency_contact'])) {
        $sensitiveLeaked = true;
        break;
    }
}
assertSuccess(!$sensitiveLeaked, "Zero sensitive columns exposed in directory response.");

// 9. Search Directory by Name / Keyword
echo "9. Search Directory (Keyword: 'Grace')...\n";
$searchRes = makeRequest('GET', '/api/directory?search=Grace', null, $frankToken);
assertSuccess($searchRes['code'] === 200 && count($searchRes['data']['data']) === 1 && $searchRes['data']['data'][0]['full_name'] === 'Grace Hopper', "Search filtered accurately to Grace Hopper.");

// 10. Filter Directory by Department
echo "10. Filter Directory by Engineering Department...\n";
$deptDirRes = makeRequest('GET', "/api/directory?department_id={$engDeptId}", null, $graceToken);
$allInDept = true;
foreach ($deptDirRes['data']['data'] as $entry) {
    if ((int)$entry['department_id'] !== $engDeptId) {
        $allInDept = false;
    }
}
assertSuccess($deptDirRes['code'] === 200 && count($deptDirRes['data']['data']) >= 1 && $allInDept, "Department filter returns only Engineering members.");

// ==========================================
// MODULE 11: DOCUMENTS
// ==========================================
echo "\n--- [MODULE 11: DOCUMENTS] ---\n";

// 11. Admin Upload Company-Wide Policy Document
echo "11. Admin Upload Company Policy Document...\n";
$policyRes = makeRequest('POST', '/api/documents', [
    'title'       => 'Employee Code of Conduct Handbook 2026',
    'type'        => 'policy',
    'employee_id' => null,
    'file_base64' => base64_encode("EasyEMS Official Company Policy 2026\nAll employees must follow ethics guidelines."),
    'filename'    => 'Company_Handbook_2026.txt'
], $adminToken);
assertSuccess($policyRes['code'] === 201 && $policyRes['data']['data']['is_company_wide'] === true, "Company-wide policy document uploaded (ID: " . $policyRes['data']['data']['id'] . ").");
$policyDocId = (int)$policyRes['data']['data']['id'];

// 12. Admin Upload Private Tax Document for Frank
echo "12. Admin Upload Private Tax Document for Frank Miller...\n";
$taxDocRes = makeRequest('POST', '/api/documents', [
    'title'       => 'W-2 Annual Tax Statement 2025',
    'type'        => 'tax',
    'employee_id' => $frankId,
    'file_base64' => base64_encode("Private Tax Information for Frank Miller (CONFIDENTIAL)"),
    'filename'    => 'W2_Frank_Miller_2025.txt'
], $adminToken);
assertSuccess($taxDocRes['code'] === 201 && (int)$taxDocRes['data']['data']['employee_id'] === $frankId, "Private tax document uploaded for Frank (ID: " . $taxDocRes['data']['data']['id'] . ").");
$frankDocId = (int)$taxDocRes['data']['data']['id'];

// 13. Frank Miller Queries Documents List (Expects Policy + Own Tax Doc)
echo "13. Frank Miller Queries Documents...\n";
$frankDocs = makeRequest('GET', '/api/documents', null, $frankToken);
$frankDocIds = array_column($frankDocs['data']['data'], 'id');
assertSuccess($frankDocs['code'] === 200 && in_array($policyDocId, $frankDocIds) && in_array($frankDocId, $frankDocIds), "Frank sees Company Policy AND his own private W-2 statement.");

// 14. Grace Hopper Queries Documents List (Expects Policy, BUT NOT Frank's Tax Doc)
echo "14. Strict Isolation Check: Grace Queries Documents...\n";
$graceDocs = makeRequest('GET', '/api/documents', null, $graceToken);
$graceDocIds = array_column($graceDocs['data']['data'], 'id');
assertSuccess($graceDocs['code'] === 200 && in_array($policyDocId, $graceDocIds) && !in_array($frankDocId, $graceDocIds), "Strict Isolation Confirmed: Grace CANNOT see Frank's private document.");

// 15. Grace Direct Download Attempt on Frank's Document (Blocked with 403)
echo "15. Grace Direct Download Attempt on Frank's Document...\n";
$unauthDownload = makeRequest('GET', "/api/documents/{$frankDocId}/download", null, $graceToken);
assertSuccess($unauthDownload['code'] === 403, "Grace blocked from downloading Frank's file (403 Forbidden).");

// 16. Frank Valid Download on Own Document
echo "16. Frank Downloads Own Document...\n";
$authDownload = makeRequest('GET', "/api/documents/{$frankDocId}/download", null, $frankToken);
assertSuccess($authDownload['code'] === 200 && str_contains($authDownload['raw'], 'Private Tax Information for Frank Miller'), "Frank downloaded his confidential tax document successfully.");

// 17. Admin Delete Document
echo "17. Admin Delete Document...\n";
$delDocRes = makeRequest('DELETE', "/api/documents/{$frankDocId}", null, $adminToken);
assertSuccess($delDocRes['code'] === 200, "Document deleted successfully by Admin.");

echo "\n========================================================\n";
echo "  All 17 Tests for Modules 09, 10, 11 PASSED!\n";
echo "========================================================\n";
