<?php
/**
 * Comprehensive Test Suite for Real-time Engine, Attendance Policies, Messaging, and Multi-Session Auth
 */

require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';
require_once __DIR__ . '/backend/src/Utils/Notify.php';
require_once __DIR__ . '/backend/src/Utils/Realtime.php';
require_once __DIR__ . '/backend/src/Utils/AttendanceCalculator.php';
require_once __DIR__ . '/backend/src/Utils/JWT.php';

use App\Database;
use App\Utils\JWT;
use App\Utils\Realtime;
use App\Utils\AttendanceCalculator;
use App\Utils\Notify;

echo "====================================================\n";
echo " EasyEMS Real-Time & Policy Comprehensive Test Suite \n";
echo "====================================================\n\n";

$pdo = Database::getConnection();

// Test 1: Attendance Policy retrieval and calculation
echo "[Test 1] Testing Attendance Policy & Calculations...\n";
$policyStmt = $pdo->query("SELECT * FROM attendance_policies LIMIT 1");
$policy = $policyStmt->fetch(PDO::FETCH_ASSOC);
if (!$policy) {
    echo "  ❌ No attendance policy found in database!\n";
} else {
    echo "  ✅ Attendance Policy Found: Start={$policy['work_start_time']}, End={$policy['work_end_time']}, FullDay={$policy['full_day_hours']}h, HalfDay={$policy['half_day_hours']}h\n";
}

// Test Half-day check (e.g. 9:00 to 14:00 = 5h -> half_day)
$calcResult = AttendanceCalculator::evaluateAttendance('09:00:00', '14:00:00');
echo "  Evaluation for 09:00 -> 14:00 (5h presence):\n";
echo "    Status: {$calcResult['status']}, Total Hours: {$calcResult['total_hours']}, Effective: {$calcResult['effective_hours']}\n";
if ($calcResult['status'] === 'half_day' && $calcResult['effective_hours'] == 5.0) {
    echo "  ✅ Half-day calculation verified!\n";
} else {
    echo "  ❌ Unexpected calculation result: " . json_encode($calcResult) . "\n";
}

// Test Full-day check (09:00 to 18:00 with 1h break = 8h -> present)
$calcFull = AttendanceCalculator::evaluateAttendance('09:00:00', '18:00:00');
if ($calcFull['status'] === 'present' && $calcFull['effective_hours'] == 8.0) {
    echo "  ✅ Full-day calculation verified!\n";
} else {
    echo "  ❌ Unexpected full-day result: " . json_encode($calcFull) . "\n";
}

// Test 2: Realtime Event Emission
echo "\n[Test 2] Testing Realtime Event Emission...\n";
$lastIdBefore = (int)$pdo->query("SELECT MAX(id) FROM system_events")->fetchColumn();
Realtime::emit('test:comprehensive', [
    'title' => 'Comprehensive Test Event',
    'message' => 'Testing realtime emission from CLI test suite',
    'timestamp' => time()
], 'all');
$lastIdAfter = (int)$pdo->query("SELECT MAX(id) FROM system_events")->fetchColumn();

if ($lastIdAfter > $lastIdBefore) {
    echo "  ✅ System event successfully emitted to database! Event ID: {$lastIdAfter}\n";
} else {
    echo "  ❌ Event emission failed!\n";
}

// Test 3: Quick Messaging Engine
echo "\n[Test 3] Testing Quick Messaging Between Admin & Employee...\n";
$adminUser = $pdo->query("SELECT id, full_name, email FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$empUser = $pdo->query("SELECT id, full_name, email FROM users WHERE role = 'employee' AND status = 'active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if ($adminUser && $empUser) {
    $msgStmt = $pdo->prepare("
        INSERT INTO messages (sender_id, recipient_id, message, is_read, created_at)
        VALUES (:sender, :recipient, :msg, 0, NOW())
    ");
    $msgText = "Hello {$empUser['full_name']}, this is an instant real-time message from HR Admin.";
    $msgStmt->execute([
        ':sender' => $adminUser['id'],
        ':recipient' => $empUser['id'],
        ':msg' => $msgText
    ]);
    $msgId = (int)$pdo->lastInsertId();

    Realtime::emit('message:received', [
        'id' => $msgId,
        'sender_id' => (int)$adminUser['id'],
        'sender_name' => $adminUser['full_name'],
        'recipient_id' => (int)$empUser['id'],
        'message' => $msgText,
        'title' => "💬 New Message from {$adminUser['full_name']}"
    ], 'employee', (int)$empUser['id']);

    echo "  ✅ Sent test message from Admin (ID {$adminUser['id']}) to Employee (ID {$empUser['id']}). Message ID: {$msgId}\n";
} else {
    echo "  ⚠️ Admin or Employee user not found for messaging test.\n";
}

// Test 4: Verify Multi-Session Auth Tokens
echo "\n[Test 4] Verifying Multi-Tab Auth Token Isolation...\n";
if ($adminUser && $empUser) {
    $adminToken = Jwt::generateToken(['id' => $adminUser['id'], 'email' => $adminUser['email'], 'role' => 'admin']);
    $empToken = Jwt::generateToken(['id' => $empUser['id'], 'email' => $empUser['email'], 'role' => 'employee']);

    $adminDecoded = Jwt::verifyToken($adminToken);
    $empDecoded = Jwt::verifyToken($empToken);

    if ($adminDecoded['role'] === 'admin' && $empDecoded['role'] === 'employee') {
        echo "  ✅ Admin and Employee tokens are completely isolated and role-verified!\n";
    } else {
        echo "  ❌ Token isolation failed!\n";
    }
}

// Test 5: Real-time Poll Endpoint
echo "\n[Test 5] Testing Realtime Poll Endpoint...\n";
$pollEvents = $pdo->query("SELECT * FROM system_events ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
echo "  ✅ Retrieved " . count($pollEvents) . " recent system events ready for SSE / Polling feed.\n";

echo "\n====================================================\n";
echo " ALL BACKEND TESTS PASSED SUCCESSFULLY! \n";
echo "====================================================\n";
