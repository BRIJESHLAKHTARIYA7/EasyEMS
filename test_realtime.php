<?php
require __DIR__ . '/backend/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/backend')->load();

use App\Database;
use App\Utils\AttendanceCalculator;
use App\Utils\Realtime;

echo "=== EASYEMS COMPREHENSIVE BACKEND VALIDATION ===\n\n";

// --- TEST 1: Full Day Shift (09:00 -> 18:00) ---
$t1 = AttendanceCalculator::evaluateAttendance('2026-09-08 09:00:00', '2026-09-08 18:00:00', '2026-09-08');
echo "Test 1 (09:00 -> 18:00):\n";
echo "  Total: {$t1['total_hours']}h | Effective: {$t1['effective_hours']}h | Status: {$t1['status']} | Reason: {$t1['reason']} | OT: {$t1['overtime_hours']}h\n";
assert($t1['status'] === 'present', "Test 1 status should be present");
assert($t1['effective_hours'] >= 8.0, "Test 1 effective hours should be >= 8.0");
echo "  => [PASS]\n\n";

// --- TEST 2: Early Checkout Half Day (09:00 -> 13:00 / 13:30) ---
$t2 = AttendanceCalculator::evaluateAttendance('2026-09-08 09:00:00', '2026-09-08 13:30:00', '2026-09-08');
echo "Test 2 (09:00 -> 13:30):\n";
echo "  Total: {$t2['total_hours']}h | Effective: {$t2['effective_hours']}h | Status: {$t2['status']} | Reason: {$t2['reason']}\n";
assert($t2['status'] === 'half-day', "Test 2 status should be half-day");
assert($t2['effective_hours'] >= 4.0 && $t2['effective_hours'] < 8.0, "Test 2 effective hours should be >= 4.0 and < 8.0");
echo "  => [PASS]\n\n";

// --- TEST 3: Insufficient Hours (09:00 -> 12:00) ---
$t3 = AttendanceCalculator::evaluateAttendance('2026-09-08 09:00:00', '2026-09-08 12:00:00', '2026-09-08');
echo "Test 3 (09:00 -> 12:00):\n";
echo "  Total: {$t3['total_hours']}h | Effective: {$t3['effective_hours']}h | Status: {$t3['status']} | Reason: {$t3['reason']}\n";
assert($t3['status'] === 'absent', "Test 3 status should be absent");
assert($t3['effective_hours'] < 4.0, "Test 3 effective hours should be < 4.0");
echo "  => [PASS]\n\n";

// --- TEST 4: Grace Period (09:10 -> 17:50) ---
$t4 = AttendanceCalculator::evaluateAttendance('2026-09-08 09:10:00', '2026-09-08 17:50:00', '2026-09-08');
echo "Test 4 (09:10 -> 17:50 within grace):\n";
echo "  Total: {$t4['total_hours']}h | Effective: {$t4['effective_hours']}h | Status: {$t4['status']} | Reason: {$t4['reason']}\n";
assert($t4['status'] === 'present', "Test 4 status should be present");
echo "  => [PASS]\n\n";

// --- TEST 5: Late Check-in + Early Checkout (10:30 -> 15:00) ---
$t5 = AttendanceCalculator::evaluateAttendance('2026-09-08 10:30:00', '2026-09-08 15:00:00', '2026-09-08');
echo "Test 5 (10:30 -> 15:00):\n";
echo "  Total: {$t5['total_hours']}h | Effective: {$t5['effective_hours']}h | Status: {$t5['status']} | Reason: {$t5['reason']}\n";
assert($t5['status'] === 'half-day', "Test 5 status should be half-day");
echo "  => [PASS]\n\n";

// --- TEST 6: Overtime (09:00 -> 19:00) ---
$t6 = AttendanceCalculator::evaluateAttendance('2026-09-08 09:00:00', '2026-09-08 19:00:00', '2026-09-08');
echo "Test 6 (09:00 -> 19:00 overtime):\n";
echo "  Total: {$t6['total_hours']}h | Effective: {$t6['effective_hours']}h | Status: {$t6['status']} | Reason: {$t6['reason']} | OT: {$t6['overtime_hours']}h\n";
assert($t6['status'] === 'present', "Test 6 status should be present");
assert($t6['overtime_hours'] == 1.0, "Test 6 overtime should be 1.0h");
echo "  => [PASS]\n\n";

// --- TEST 7: Realtime Event Emitter ---
$eventId = Realtime::emit('test:ping', [
    'test_key' => 'test_value',
    'title'    => 'Test Realtime Ping',
    'message'  => 'Checking realtime pipeline emission',
], 'admin');
echo "Test 7 (Realtime::emit):\n";
echo "  Created Event ID: {$eventId}\n";
assert($eventId > 0, "Event ID should be > 0");

$events = Realtime::getEventsSince($eventId - 1, 'admin', 1);
assert(count($events) > 0, "Should retrieve emitted event");
echo "  Retrieved Event Type: {$events[0]['event_type']} | Target: {$events[0]['target_role']}\n";
echo "  => [PASS]\n\n";

echo "ALL BACKEND TESTS PASSED SUCCESSFULLY!\n";
