<?php

// Test script for Module 01: Authentication
// Run via: php test_auth_module.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

// Clean up test user
$pdo = App\Database::getConnection();
$pdo->exec("DELETE FROM users WHERE email = 'alice.walker@easyems.com'");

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
echo "  Module 01: Auth Integration Tests\n";
echo "========================================\n\n";

// Test 1: Public Signup
echo "Test 1: Public Employee Signup...\n";
$signupData = [
    'full_name'     => 'Alice Walker',
    'email'         => 'alice.walker@easyems.com',
    'password'      => 'Password@123',
    'phone'         => '+1 555-0101',
    'designation'   => 'Frontend Engineer',
    'department_id' => 1
];
$res = makeRequest('POST', '/api/auth/signup', $signupData);
if ($res['code'] === 201 && $res['body']['success'] === true && $res['body']['data']['user']['status'] === 'pending' && $res['body']['data']['user']['role'] === 'employee') {
    echo "  [PASS] Signup returned 201 Created with role=employee and status=pending.\n";
} else {
    echo "  [FAIL] Signup unexpected response: " . $res['raw'] . "\n";
    exit(1);
}

// Test 2: Duplicate Signup
echo "\nTest 2: Duplicate Email Rejection...\n";
$res = makeRequest('POST', '/api/auth/signup', $signupData);
if ($res['code'] === 400 && $res['body']['success'] === false) {
    echo "  [PASS] Duplicate email rejected with 400 Bad Request.\n";
} else {
    echo "  [FAIL] Duplicate email did not return 400: " . $res['raw'] . "\n";
    exit(1);
}

// Test 3: Login as Pending User
echo "\nTest 3: Login Attempt on Pending Account...\n";
$res = makeRequest('POST', '/api/auth/login', [
    'email'    => 'alice.walker@easyems.com',
    'password' => 'Password@123',
    'login_as' => 'employee'
]);
if ($res['code'] === 403 && str_contains($res['body']['message'], 'awaiting approval')) {
    echo "  [PASS] Pending account rejected with 403 and 'awaiting approval' message.\n";
} else {
    echo "  [FAIL] Pending login unexpected response: " . $res['raw'] . "\n";
    exit(1);
}

// Test 4: Role Mismatch Guard (Admin account trying employee login)
echo "\nTest 4: Role Mismatch Guard (Admin account trying employee login)...\n";
$res = makeRequest('POST', '/api/auth/login', [
    'email'    => 'admin@easyems.com',
    'password' => 'Admin@123456',
    'login_as' => 'employee'
]);
if ($res['code'] === 403 && str_contains($res['body']['message'], 'administrator')) {
    echo "  [PASS] Admin logging in as employee rejected with 403.\n";
} else {
    echo "  [FAIL] Role mismatch not caught: " . $res['raw'] . "\n";
    exit(1);
}

// Test 5: Valid Admin Login
echo "\nTest 5: Valid Admin Login...\n";
$res = makeRequest('POST', '/api/auth/login', [
    'email'    => 'admin@easyems.com',
    'password' => 'Admin@123456',
    'login_as' => 'admin'
]);
if ($res['code'] === 200 && !empty($res['body']['data']['token']) && !isset($res['body']['data']['user']['password_hash'])) {
    $adminToken = $res['body']['data']['token'];
    echo "  [PASS] Admin login returned 200 OK with valid JWT and sanitized user data.\n";
} else {
    echo "  [FAIL] Admin login failed: " . $res['raw'] . "\n";
    exit(1);
}

// Test 6: Protected /api/auth/me
echo "\nTest 6: GET /api/auth/me with Admin Token...\n";
$res = makeRequest('GET', '/api/auth/me', null, $adminToken);
if ($res['code'] === 200 && $res['body']['data']['user']['email'] === 'admin@easyems.com' && !isset($res['body']['data']['user']['password_hash'])) {
    echo "  [PASS] /api/auth/me returned profile with department info: " . ($res['body']['data']['user']['department_name'] ?? 'N/A') . "\n";
} else {
    echo "  [FAIL] /api/auth/me failed: " . $res['raw'] . "\n";
    exit(1);
}

// Test 7: Unauthorized /api/auth/me (No Token)
echo "\nTest 7: GET /api/auth/me without Token...\n";
$res = makeRequest('GET', '/api/auth/me');
if ($res['code'] === 401) {
    echo "  [PASS] Unauthenticated request rejected with 401.\n";
} else {
    echo "  [FAIL] Unauthenticated request did not return 401: " . $res['raw'] . "\n";
    exit(1);
}

// Test 8: Activate employee and test employee login
echo "\nTest 8: Employee Login after activation...\n";
$pdo->exec("UPDATE users SET status = 'active' WHERE email = 'alice.walker@easyems.com'");
$res = makeRequest('POST', '/api/auth/login', [
    'email'    => 'alice.walker@easyems.com',
    'password' => 'Password@123',
    'login_as' => 'employee'
]);
if ($res['code'] === 200 && !empty($res['body']['data']['token'])) {
    $empToken = $res['body']['data']['token'];
    echo "  [PASS] Activated employee logged in successfully with 200 OK.\n";
} else {
    echo "  [FAIL] Employee login failed: " . $res['raw'] . "\n";
    exit(1);
}

// Test 9: Employee profile
echo "\nTest 9: GET /api/auth/me with Employee Token...\n";
$res = makeRequest('GET', '/api/auth/me', null, $empToken);
if ($res['code'] === 200 && $res['body']['data']['user']['email'] === 'alice.walker@easyems.com') {
    echo "  [PASS] Employee profile retrieved: " . $res['body']['data']['user']['full_name'] . " (" . $res['body']['data']['user']['designation'] . ")\n";
} else {
    echo "  [FAIL] Employee profile fetch failed: " . $res['raw'] . "\n";
    exit(1);
}

// Test 10: Invalid Password
echo "\nTest 10: Invalid Password Attempt...\n";
$res = makeRequest('POST', '/api/auth/login', [
    'email'    => 'alice.walker@easyems.com',
    'password' => 'WrongPassword',
    'login_as' => 'employee'
]);
if ($res['code'] === 401) {
    echo "  [PASS] Invalid password rejected with 401 Unauthorized.\n";
} else {
    echo "  [FAIL] Invalid password did not return 401: " . $res['raw'] . "\n";
    exit(1);
}

echo "\n========================================\n";
echo "  All 10 Auth Integration Tests PASSED!\n";
echo "========================================\n";
