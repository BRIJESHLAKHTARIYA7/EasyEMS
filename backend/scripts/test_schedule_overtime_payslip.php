<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

use App\Database;
use App\Utils\AttendanceCalculator;
use App\Utils\PayslipPdf;

$pdo = Database::getConnection();

echo "========================================================\n";
echo "1. VERIFYING ATTENDANCE POLICY CONFIGURATION\n";
echo "========================================================\n";

$policy = AttendanceCalculator::getPolicy();
echo "Current Policy:\n";
echo " - Work Start Time: {$policy['work_start_time']}\n";
echo " - Work End Time: {$policy['work_end_time']}\n";
echo " - Break Duration: {$policy['break_duration_minutes']} mins\n";
echo " - Full Day Hours: {$policy['full_day_hours']} hrs\n";
echo " - Half Day Hours: {$policy['half_day_hours']} hrs\n";
echo " - Saturday Working: " . ($policy['saturday_working'] ? 'YES' : 'NO (Weekend OFF)') . "\n";
echo " - Sunday Working: " . ($policy['sunday_working'] ? 'YES' : 'NO (Weekend OFF)') . "\n";
echo " - Overtime Enabled: " . ($policy['enable_overtime'] ? 'YES' : 'NO') . "\n";
echo " - Overtime Multiplier: {$policy['overtime_rate_multiplier']}x\n";

// Update policy to standard 9:00 - 18:00
AttendanceCalculator::updatePolicy([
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
]);
echo "✓ Policy configured successfully to Standard 9:00-18:00 with Saturday/Sunday OFF.\n\n";

echo "========================================================\n";
echo "2. VERIFYING ATTENDANCE CALCULATIONS & OVERTIME\n";
echo "========================================================\n";

// Test Case A: Monday 09:00 to 18:00 (Standard Shift)
$evalA = AttendanceCalculator::evaluateAttendance('2026-09-07 09:00:00', '2026-09-07 18:00:00', '2026-09-07');
echo "Test A (09:00 to 18:00 on Monday):\n";
echo " - Status: {$evalA['status']}\n";
echo " - Total Hours: {$evalA['total_hours']}h | Effective: {$evalA['effective_hours']}h\n";
echo " - Late Mins: {$evalA['late_minutes']}m | Early Departure: {$evalA['early_checkout_minutes']}m\n";
echo " - Overtime Hours: {$evalA['overtime_hours']}h\n";
assert($evalA['status'] === 'present', "Test A status must be present");
assert($evalA['overtime_hours'] == 0.0, "Test A overtime must be 0");
echo "✓ Test A Passed.\n\n";

// Test Case B: Monday 09:00 to 20:00 (2 Hours Overtime past 18:00)
$evalB = AttendanceCalculator::evaluateAttendance('2026-09-07 09:00:00', '2026-09-07 20:00:00', '2026-09-07');
echo "Test B (09:00 to 20:00 on Monday - Overtime):\n";
echo " - Status: {$evalB['status']}\n";
echo " - Total Hours: {$evalB['total_hours']}h | Effective: {$evalB['effective_hours']}h\n";
echo " - Overtime Hours: {$evalB['overtime_hours']}h\n";
echo " - Reason: {$evalB['reason']}\n";
assert($evalB['status'] === 'present', "Test B status must be present");
assert($evalB['overtime_hours'] == 2.0, "Test B overtime must be 2.0h");
echo "✓ Test B Passed.\n\n";

// Test Case C: Monday 09:35 to 18:00 (Late Check-in by 35 mins, >15m grace)
$evalC = AttendanceCalculator::evaluateAttendance('2026-09-07 09:35:00', '2026-09-07 18:00:00', '2026-09-07');
echo "Test C (09:35 to 18:00 on Monday - Late Check-in):\n";
echo " - Late Mins: {$evalC['late_minutes']}m\n";
echo " - Reason: {$evalC['reason']}\n";
assert($evalC['late_minutes'] == 35, "Test C late minutes must be 35");
echo "✓ Test C Passed.\n\n";

// Test Case D: Monday 09:00 to 14:00 (5 hours total = 5h effective -> Half Day)
$evalD = AttendanceCalculator::evaluateAttendance('2026-09-07 09:00:00', '2026-09-07 14:00:00', '2026-09-07');
echo "Test D (09:00 to 14:00 on Monday - Half Day):\n";
echo " - Status: {$evalD['status']}\n";
echo " - Effective Hours: {$evalD['effective_hours']}h\n";
echo " - Reason: {$evalD['reason']}\n";
assert($evalD['status'] === 'half-day', "Test D status must be half-day");
echo "✓ Test D Passed.\n\n";

// Test Case E: Saturday / Sunday with no check-in (Weekend OFF)
$evalE = AttendanceCalculator::evaluateAttendance(null, null, '2026-09-05'); // 2026-09-05 is Saturday
echo "Test E (Saturday with no check-in - Weekend OFF):\n";
echo " - Status: {$evalE['status']}\n";
echo " - Reason: {$evalE['reason']}\n";
assert($evalE['status'] === 'weekend', "Test E status must be weekend");
echo "✓ Test E Passed.\n\n";

echo "========================================================\n";
echo "3. VERIFYING MONTHLY PAYROLL & OVERTIME COMPENSATION\n";
echo "========================================================\n";

// Ensure test employee exists
$empStmt = $pdo->prepare("SELECT id, email FROM users WHERE role = 'employee' AND status = 'active' LIMIT 1");
$empStmt->execute();
$testEmp = $empStmt->fetch(PDO::FETCH_ASSOC);

if (!$testEmp) {
    echo "No active employee found. Creating test employee...\n";
    $insEmp = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, designation, created_at) VALUES ('Test Worker', 'worker@example.com', 'hash', 'employee', 'active', 'Software Engineer', NOW())");
    $insEmp->execute();
    $testEmp = ['id' => (int)$pdo->lastInsertId(), 'email' => 'worker@example.com'];
}

$empId = (int)$testEmp['id'];

// Set Salary Structure: Basic ₹60,000
$pdo->prepare("DELETE FROM salary_structures WHERE employee_id = :emp_id")->execute([':emp_id' => $empId]);
$insStruct = $pdo->prepare("INSERT INTO salary_structures (employee_id, basic, effective_from, created_at) VALUES (:emp_id, 60000.00, '2026-01-01', NOW())");
$insStruct->execute([':emp_id' => $empId]);
$structId = (int)$pdo->lastInsertId();

// Add Allowance & Deduction Line Items
$pdo->prepare("DELETE FROM salary_line_items WHERE salary_structure_id = :sid")->execute([':sid' => $structId]);
$pdo->prepare("INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount) VALUES (:sid, 'allowance', 'House Rent Allowance (HRA)', 15000.00)")->execute([':sid' => $structId]);
$pdo->prepare("INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount) VALUES (:sid, 'allowance', 'Special Allowance', 5000.00)")->execute([':sid' => $structId]);
$pdo->prepare("INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount) VALUES (:sid, 'deduction', 'Provident Fund (PF)', 3600.00)")->execute([':sid' => $structId]);
$pdo->prepare("INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount) VALUES (:sid, 'deduction', 'Professional Tax', 200.00)")->execute([':sid' => $structId]);

// Insert Attendance logs for September 2026
$pdo->prepare("DELETE FROM attendance WHERE employee_id = :emp_id AND date LIKE '2026-09-%'")->execute([':emp_id' => $empId]);

// Insert 1 day with 2 hours overtime (09:00 - 20:00)
$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:emp_id, '2026-09-01', '2026-09-01 09:00:00', '2026-09-01 20:00:00', 11.0, 10.0, 2.0, 'present', 'Full day worked with 2.0h overtime past 18:00', NOW())
")->execute([':emp_id' => $empId]);

// Insert 1 day half-day (09:00 - 14:00)
$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:emp_id, '2026-09-02', '2026-09-02 09:00:00', '2026-09-02 14:00:00', 5.0, 5.0, 0.0, 'half-day', 'Early departure at 14:00 (5.0h effective)', NOW())
")->execute([':emp_id' => $empId]);

// Insert 1 day weekend (Saturday)
$pdo->prepare("
    INSERT INTO attendance (employee_id, date, check_in, check_out, total_hours, effective_hours, overtime_hours, status, reason, created_at)
    VALUES (:emp_id, '2026-09-05', NULL, NULL, 0, 0, 0, 'weekend', 'Weekend / OFF', NOW())
")->execute([':emp_id' => $empId]);

// Calculate Monthly Attendance Stats
$attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions($empId, 9, 2026, 60000.00);
echo "September 2026 Attendance Calculation for Employee #{$empId}:\n";
echo " - Working Days: {$attStats['payable_working_days']}\n";
echo " - Overtime Hours: {$attStats['total_overtime_hours']}h\n";
echo " - Hourly Rate: ₹" . number_format($attStats['hourly_rate'], 2) . "\n";
echo " - Overtime Pay: ₹" . number_format($attStats['overtime_pay'], 2) . "\n";
echo " - Half-Day Deductions: ₹" . number_format($attStats['half_day_deduction'], 2) . "\n";
echo " - Total Attendance Deductions: ₹" . number_format($attStats['total_attendance_deduction'], 2) . "\n";

assert($attStats['total_overtime_hours'] == 2.0, "Overtime hours must be 2.0");
assert($attStats['overtime_pay'] > 0, "Overtime pay must be calculated");
echo "✓ Attendance calculations and Overtime Pay verified.\n\n";

echo "========================================================\n";
echo "4. VERIFYING PDF PAYSLIP GENERATION & INDIAN NUMBERING\n";
echo "========================================================\n";

$payslipData = [
    'id' => 999,
    'employee_id' => $empId,
    'employee_code' => 'EMP-' . str_pad((string)$empId, 4, '0', STR_PAD_LEFT),
    'full_name' => 'John Developer',
    'designation' => 'Senior Full Stack Engineer',
    'department_name' => 'Technology',
    'month' => 9,
    'year' => 2026,
    'basic' => 60000.00,
    'allowances' => 20000.00 + $attStats['overtime_pay'],
    'allowance_items' => [
        ['label' => 'House Rent Allowance (HRA)', 'amount' => 15000.00],
        ['label' => 'Special Allowance', 'amount' => 5000.00],
    ],
    'deductions' => 3800.00 + $attStats['total_attendance_deduction'],
    'deduction_items' => [
        ['label' => 'Provident Fund (PF)', 'amount' => 3600.00],
        ['label' => 'Professional Tax', 'amount' => 200.00],
    ],
    'net_pay' => 60000.00 + 20000.00 + $attStats['overtime_pay'] - (3800.00 + $attStats['total_attendance_deduction']),
    'overtime_hours' => $attStats['total_overtime_hours'],
    'overtime_pay' => $attStats['overtime_pay'],
    'attendance_deduction' => $attStats['total_attendance_deduction'],
    'half_day_deduction' => $attStats['half_day_deduction'],
];

$pdfUrl = PayslipPdf::generate($payslipData);
echo "Generated Payslip PDF:\n";
echo " - Public URL: {$pdfUrl}\n";

$expectedFileName = PayslipPdf::getPayslipFilename($payslipData['employee_code'], 9, 2026);
echo " - Standardized Filename: {$expectedFileName}\n";
assert(strpos($expectedFileName, 'Payslip_') === 0, "Filename must start with Payslip_");
assert(strpos($expectedFileName, 'September_2026.pdf') !== false, "Filename must contain September_2026.pdf");

$pdfPath = dirname(__DIR__) . $pdfUrl;
assert(file_exists($pdfPath), "PDF file must exist at {$pdfPath}");
$pdfSize = filesize($pdfPath);
echo " - File size: {$pdfSize} bytes\n";
assert($pdfSize > 1000, "PDF file must be valid size");
echo "✓ PDF payslip generated and verified.\n\n";

echo "========================================================\n";
echo "ALL ATTENDANCE POLICY, OVERTIME & PAYSLIP TESTS PASSED!\n";
echo "========================================================\n";
