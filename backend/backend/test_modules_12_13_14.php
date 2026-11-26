<?php

// Test suite for Modules 12, 13, and 14: Requests, Notifications, and Audit Logs
// Run via: php test_modules_12_13_14.php

require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$pdo = App\Database::getConnection();

// Clean up previous test artifacts
$pdo->exec("DELETE r FROM requests r JOIN users u ON r.raised_by = u.id WHERE u.email IN ('henry.ford@easyems.com', 'isla.fisher@easyems.com')");
$pdo->exec("DELETE n FROM notifications n JOIN users u ON n.user_id = u.id WHERE u.email IN ('henry.ford@easyems.com', 'isla.fisher@easyems.com')");
$pdo->exec("DELETE FROM users WHERE email IN ('henry.ford@easyems.com', 'isla.fisher@easyems.com')");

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
echo "  Modules 12, 13, 14: Combined Integration Test Suite\n";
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
$adminId = (int)$loginRes['data']['data']['user']['id'];

// Helper: Setup Test Employees Henry and Isla
echo "\n--- [SETUP TEST EMPLOYEES] ---\n";
$engDeptId = (int)$pdo->query("SELECT id FROM departments WHERE name = 'Engineering' LIMIT 1")->fetchColumn() ?: 1;

$hash = password_hash('Pass@123456', PASSWORD_BCRYPT);
// Henry (active)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, phone, joining_date, created_at)
    VALUES ('Henry Ford', 'henry.ford@easyems.com', :hash, 'employee', 'active', :dept, 'Systems Architect', '+1-555-0455', '2025-01-10', NOW())
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$henryId = (int)$pdo->lastInsertId();

// Isla (active)
$pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, department_id, designation, phone, joining_date, created_at)
    VALUES ('Isla Fisher', 'isla.fisher@easyems.com', :hash, 'employee', 'active', :dept, 'Frontend Developer', '+1-555-0677', '2025-02-15', NOW())
")->execute([':hash' => $hash, ':dept' => $engDeptId]);
$islaId = (int)$pdo->lastInsertId();

$henryLogin = makeRequest('POST', '/api/auth/login', ['email' => 'henry.ford@easyems.com', 'password' => 'Pass@123456', 'login_as' => 'employee']);
$henryToken = $henryLogin['data']['data']['token'];

$islaLogin = makeRequest('POST', '/api/auth/login', ['email' => 'isla.fisher@easyems.com', 'password' => 'Pass@123456', 'login_as' => 'employee']);
$islaToken = $islaLogin['data']['data']['token'];

assertSuccess(!empty($henryToken) && !empty($islaToken), "Test employees Henry (ID: {$henryId}) and Isla (ID: {$islaId}) ready.");

// ==========================================
// MODULE 12: REQUESTS / TICKETS
// ==========================================
echo "\n--- [MODULE 12: REQUESTS / TICKETS] ---\n";

// 1. Henry Submits IT Request
echo "1. Henry Submits IT Request...\n";
$createReq = makeRequest('POST', '/api/requests', [
    'type'        => 'it',
    'subject'     => 'Dual 4K Monitor Setup Request',
    'description' => 'Need additional external monitor for architecture diagrams and multi-window debugging.'
], $henryToken);
assertSuccess($createReq['code'] === 201 && $createReq['data']['data']['status'] === 'open', "Ticket created successfully (ID: " . $createReq['data']['data']['id'] . ").");
$ticketId = (int)$createReq['data']['data']['id'];

// 2. Verify Admin Received In-App Notification about New Ticket
echo "2. Verify Admin Received Broadcast Notification...\n";
$adminNotifs = makeRequest('GET', '/api/notifications/me', null, $adminToken);
$adminNotifFound = false;
foreach ($adminNotifs['data']['data']['notifications'] as $n) {
    if (str_contains($n['message'], 'Dual 4K Monitor Setup Request')) {
        $adminNotifFound = true;
        break;
    }
}
assertSuccess($adminNotifs['code'] === 200 && $adminNotifFound, "Admin received in-app notification for newly submitted ticket.");

// 3. Henry Views Own Requests
echo "3. Henry Views Own Requests...\n";
$myReqs = makeRequest('GET', '/api/requests/me', null, $henryToken);
assertSuccess($myReqs['code'] === 200 && $myReqs['data']['data']['counts']['open'] >= 1, "Henry viewed personal requests (Open count: " . $myReqs['data']['data']['counts']['open'] . ").");

// 4. Admin Queries All Requests
echo "4. Admin Queries Company Tickets (Filtered by type=it)...\n";
$allReqs = makeRequest('GET', '/api/requests?type=it', null, $adminToken);
$foundTicket = false;
foreach ($allReqs['data']['data'] as $t) {
    if ((int)$t['id'] === $ticketId) {
        $foundTicket = true;
        break;
    }
}
assertSuccess($allReqs['code'] === 200 && $foundTicket, "Admin located Henry's IT ticket in ticket queue.");

// 5. Admin Updates Ticket to Resolved with Note
echo "5. Admin Resolves Ticket...\n";
$resolveRes = makeRequest('PATCH', "/api/requests/{$ticketId}", [
    'status'          => 'resolved',
    'resolution_note' => 'Approved: Two 27-inch 4K monitors delivered and installed at workstation.'
], $adminToken);
assertSuccess(
    $resolveRes['code'] === 200 && 
    $resolveRes['data']['data']['status'] === 'resolved' && 
    (int)$resolveRes['data']['data']['resolved_by'] === $adminId, 
    "Ticket resolved by Admin (resolved_by set to Admin ID: {$adminId})."
);

// 6. Verify Henry Received Resolution Notification
echo "6. Verify Henry Received Resolution Notification...\n";
$henryNotifs = makeRequest('GET', '/api/notifications/me', null, $henryToken);
$resolutionNotifFound = false;
$henryNotifId = 0;
foreach ($henryNotifs['data']['data']['notifications'] as $n) {
    if (str_contains($n['message'], 'Dual 4K Monitor Setup Request') || str_contains($n['title'], 'Ticket Status Updated')) {
        $resolutionNotifFound = true;
        $henryNotifId = (int)$n['id'];
        break;
    }
}
assertSuccess($henryNotifs['code'] === 200 && $resolutionNotifFound, "Henry received ticket resolution notification.");

// ==========================================
// MODULE 13: NOTIFICATIONS
// ==========================================
echo "\n--- [MODULE 13: NOTIFICATIONS] ---\n";

// 7. Henry Views Notification Bell Count
echo "7. Henry Checks Unread Notification Count...\n";
assertSuccess($henryNotifs['data']['data']['unread_count'] >= 1, "Henry unread_count is currently " . $henryNotifs['data']['data']['unread_count'] . ".");
$initialUnread = (int)$henryNotifs['data']['data']['unread_count'];

// 8. Henry Marks Single Notification as Read
echo "8. Henry Marks Single Notification as Read...\n";
$markRes = makeRequest('PATCH', "/api/notifications/{$henryNotifId}/read", null, $henryToken);
assertSuccess($markRes['code'] === 200 && (int)$markRes['data']['data']['unread_count'] === ($initialUnread - 1), "Notification marked as read (Unread count updated to " . $markRes['data']['data']['unread_count'] . ").");

// 9. Strict Isolation: Isla Cannot Mark Henry's Notification as Read
echo "9. Strict Isolation: Isla Attempts to Mark Henry's Notification...\n";
$unauthMark = makeRequest('PATCH', "/api/notifications/{$henryNotifId}/read", null, $islaToken);
assertSuccess($unauthMark['code'] === 403 || $unauthMark['code'] === 404, "Isla blocked from marking Henry's notification (HTTP " . $unauthMark['code'] . ").");

// 10. Henry Marks All Notifications Read
echo "10. Henry Marks All Notifications as Read...\n";
$readAllRes = makeRequest('PATCH', '/api/notifications/read-all', null, $henryToken);
assertSuccess($readAllRes['code'] === 200 && (int)$readAllRes['data']['data']['unread_count'] === 0, "All notifications marked as read (Unread count is 0).");

// 11. Verify Fresh Unread Count is 0
echo "11. Verify GET /api/notifications/me returns 0 unread...\n";
$freshNotifs = makeRequest('GET', '/api/notifications/me', null, $henryToken);
assertSuccess($freshNotifs['code'] === 200 && (int)$freshNotifs['data']['data']['unread_count'] === 0, "Confirmed unread_count = 0 in fresh query.");

// ==========================================
// MODULE 14: AUDIT LOGS
// ==========================================
echo "\n--- [MODULE 14: AUDIT LOGS] ---\n";

// 12. Admin Queries Paginated Audit Logs
echo "12. Admin Queries Audit Logs Feed...\n";
$auditRes = makeRequest('GET', '/api/audit-logs?page=1&limit=20', null, $adminToken);
assertSuccess($auditRes['code'] === 200 && isset($auditRes['data']['data']['logs']) && count($auditRes['data']['data']['logs']) > 0, "Audit logs retrieved (" . count($auditRes['data']['data']['logs']) . " entries on page 1).");

// 13. Admin Filters Audit Logs by Action 'UPDATE_REQUEST'
echo "13. Admin Filters Audit Logs by Action 'UPDATE_REQUEST'...\n";
$filterAudit = makeRequest('GET', '/api/audit-logs?action=UPDATE_REQUEST', null, $adminToken);
assertSuccess(
    $filterAudit['code'] === 200 && 
    count($filterAudit['data']['data']['logs']) >= 1 && 
    $filterAudit['data']['data']['logs'][0]['target_table'] === 'requests',
    "Audit log for UPDATE_REQUEST verified with target_table='requests'."
);

// 14. Non-Admin Security Guard on Audit Logs
echo "14. Non-Admin Security Guard on Audit Logs...\n";
$unauthAudit = makeRequest('GET', '/api/audit-logs', null, $henryToken);
assertSuccess($unauthAudit['code'] === 403, "Regular employee Henry blocked from accessing audit logs (403 Forbidden).");

echo "\n========================================================\n";
echo "  All 14 Tests for Modules 12, 13, 14 PASSED!\n";
echo "========================================================\n";
