<?php

require_once __DIR__ . '/backend/vendor/autoload.php';
require_once __DIR__ . '/backend/src/Database.php';
require_once __DIR__ . '/backend/src/Utils/JWT.php';
require_once __DIR__ . '/backend/src/Utils/PayslipPdf.php';

use App\Database;
use App\Utils\JWT;
use App\Utils\PayslipPdf;

$pdo = Database::getConnection();

echo "=== EasyEMS Verification: Employee Registration -> Approval -> Salary -> Payroll Flow ===\n";

// 1. Get or create Admin token
$adminStmt = $pdo->query("SELECT id, email, role FROM users WHERE role = 'admin' LIMIT 1");
$admin = $adminStmt->fetch(PDO::FETCH_ASSOC);
if (!$admin) {
    echo "[FAIL] No admin account found.\n";
    exit(1);
}
echo "[PASS] Found Admin ID: {$admin['id']} ({$admin['email']})\n";

// 2. Create a test employee signup
$testEmail = 'test_inr_' . time() . '@example.com';
$testName = 'Aarav Sharma';
$testPass = password_hash('password123', PASSWORD_BCRYPT);

$insStmt = $pdo->prepare("
    INSERT INTO users (full_name, email, password_hash, role, status, created_at, updated_at)
    VALUES (:name, :email, :pass, 'employee', 'pending', NOW(), NOW())
");
$insStmt->execute([
    ':name' => $testName,
    ':email' => $testEmail,
    ':pass' => $testPass,
]);
$newEmpId = (int)$pdo->lastInsertId();
echo "[PASS] Created pending employee applicant ID: $newEmpId ($testName)\n";

// 3. Admin approves employee WITH a Basic Salary in INR (e.g. ₹65,000)
$initialSalary = 65000.00;
$deptStmt = $pdo->query("SELECT id FROM departments LIMIT 1");
$deptId = (int)$deptStmt->fetchColumn() ?: 1;

// Simulate EmployeeController::approveSignup() logic
$pdo->beginTransaction();
$updStmt = $pdo->prepare("
    UPDATE users 
    SET status = 'active', department_id = :dept_id, designation = 'Senior Software Engineer', updated_at = NOW()
    WHERE id = :id
");
$updStmt->execute([':dept_id' => $deptId, ':id' => $newEmpId]);

// Insert salary structure
$structStmt = $pdo->prepare("
    INSERT INTO salary_structures (employee_id, basic, effective_from, created_at)
    VALUES (:emp_id, :basic, CURDATE(), NOW())
");
$structStmt->execute([':emp_id' => $newEmpId, ':basic' => $initialSalary]);
$structureId = (int)$pdo->lastInsertId();

// Add line items (HRA: ₹15,000, Travel: ₹3,000, PF: ₹3,500, Tax: ₹200)
$lineStmt = $pdo->prepare("
    INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount)
    VALUES (:s_id, :type, :label, :amount)
");
$lineStmt->execute([':s_id' => $structureId, ':type' => 'allowance', ':label' => 'HRA (House Rent)', ':amount' => 15000.00]);
$lineStmt->execute([':s_id' => $structureId, ':type' => 'allowance', ':label' => 'Travel / Conveyance', ':amount' => 3000.00]);
$lineStmt->execute([':s_id' => $structureId, ':type' => 'deduction', ':label' => 'Provident Fund (PF)', ':amount' => 3500.00]);
$lineStmt->execute([':s_id' => $structureId, ':type' => 'deduction', ':label' => 'Professional Tax', ':amount' => 200.00]);
$pdo->commit();

echo "[PASS] Approved employee and assigned INR salary structure (Basic: ₹65,000, Gross: ₹83,000, Net: ₹79,300)\n";

// 4. Verify /api/salary-structures includes the new employee
$ssStmt = $pdo->prepare("
    SELECT 
        u.id AS employee_id,
        u.full_name,
        COALESCE(ss.basic, 0.00) AS basic,
        COALESCE(sli.total_allowances, 0.00) AS total_allowances,
        COALESCE(sli.total_deductions, 0.00) AS total_deductions,
        (COALESCE(ss.basic, 0.00) + COALESCE(sli.total_allowances, 0.00) - COALESCE(sli.total_deductions, 0.00)) AS net_salary
    FROM users u
    LEFT JOIN (
        SELECT s1.employee_id, s1.id, s1.basic
        FROM salary_structures s1
        INNER JOIN (
            SELECT employee_id, MAX(id) AS max_id FROM salary_structures GROUP BY employee_id
        ) s2 ON s1.id = s2.max_id
    ) ss ON ss.employee_id = u.id
    LEFT JOIN (
        SELECT salary_structure_id,
            COALESCE(SUM(CASE WHEN item_type = 'allowance' THEN amount ELSE 0 END), 0) AS total_allowances,
            COALESCE(SUM(CASE WHEN item_type = 'deduction' THEN amount ELSE 0 END), 0) AS total_deductions
        FROM salary_line_items GROUP BY salary_structure_id
    ) sli ON sli.salary_structure_id = ss.id
    WHERE u.id = :id
");
$ssStmt->execute([':id' => $newEmpId]);
$ssRow = $ssStmt->fetch(PDO::FETCH_ASSOC);

if (!$ssRow || (float)$ssRow['basic'] !== 65000.00 || (float)$ssRow['net_salary'] !== 79300.00) {
    echo "[FAIL] Salary structure retrieval mismatch: " . json_encode($ssRow) . "\n";
    exit(1);
}
echo "[PASS] Salary structure correctly retrieved for employee $newEmpId: Basic = ₹{$ssRow['basic']}, Net = ₹{$ssRow['net_salary']}\n";

// 5. Verify /api/payroll query returns the new employee with matching basic and status
$curMonth = (int)date('m');
$curYear = (int)date('Y');
$periodEnd = sprintf('%04d-%02d-%02d', $curYear, $curMonth, cal_days_in_month(CAL_GREGORIAN, $curMonth, $curYear));

$payStmt = $pdo->prepare("
    SELECT 
        u.id AS employee_id,
        u.full_name,
        COALESCE(p.basic, ss.basic, 0.00) AS basic,
        COALESCE(p.allowances, sli.total_allowances, 0.00) AS allowances,
        COALESCE(p.deductions, sli.total_deductions, 0.00) AS deductions,
        COALESCE(p.net_pay, (COALESCE(ss.basic, 0) + COALESCE(sli.total_allowances, 0) - COALESCE(sli.total_deductions, 0)), 0.00) AS net_pay,
        CASE 
            WHEN p.id IS NOT NULL THEN p.status
            WHEN ss.id IS NOT NULL THEN 'pending'
            ELSE 'unconfigured'
        END AS status
    FROM users u
    LEFT JOIN payroll p ON p.employee_id = u.id AND p.month = {$curMonth} AND p.year = {$curYear}
    LEFT JOIN (
        SELECT s1.employee_id, s1.id, s1.basic
        FROM salary_structures s1
        INNER JOIN (
            SELECT employee_id, MAX(id) AS max_id FROM salary_structures WHERE effective_from <= :period_end GROUP BY employee_id
        ) s2 ON s1.id = s2.max_id
    ) ss ON ss.employee_id = u.id
    LEFT JOIN (
        SELECT salary_structure_id,
            COALESCE(SUM(CASE WHEN item_type = 'allowance' THEN amount ELSE 0 END), 0) AS total_allowances,
            COALESCE(SUM(CASE WHEN item_type = 'deduction' THEN amount ELSE 0 END), 0) AS total_deductions
        FROM salary_line_items GROUP BY salary_structure_id
    ) sli ON sli.salary_structure_id = ss.id
    WHERE u.id = :id
");
$payStmt->execute([':id' => $newEmpId, ':period_end' => $periodEnd]);
$payRow = $payStmt->fetch(PDO::FETCH_ASSOC);

if (!$payRow || (float)$payRow['basic'] !== 65000.00 || (float)$payRow['net_pay'] !== 79300.00) {
    echo "[FAIL] Payroll query mismatch: " . json_encode($payRow) . "\n";
    exit(1);
}
echo "[PASS] Payroll query reflects new employee correctly: Status = '{$payRow['status']}', Basic = ₹{$payRow['basic']}, Net = ₹{$payRow['net_pay']}\n";

// 6. Test Payslip PDF generator with Indian Rupee formatting
$pdfData = [
    'id'              => 99999,
    'employee_id'     => 'EMP-' . str_pad((string)$newEmpId, 4, '0', STR_PAD_LEFT),
    'month_year'      => sprintf('%04d-%02d', $curYear, $curMonth),
    'first_name'      => 'Aarav',
    'last_name'       => 'Sharma',
    'email'           => $testEmail,
    'department_name' => 'Engineering',
    'designation'     => 'Senior Software Engineer',
    'status'          => 'PAID',
    'basic_salary'    => 65000.00,
    'allowances'      => 18000.00,
    'bonuses'         => 0.00,
    'tax'             => 3700.00,
    'insurance'       => 0.00,
    'other_deductions'=> 0.00,
    'gross_salary'    => 83000.00,
    'total_deductions'=> 3700.00,
    'net_salary'      => 79300.00,
    'payment_date'    => date('Y-m-d'),
];

$pdfUrl = PayslipPdf::generate($pdfData);
$fullPdfPath = __DIR__ . '/backend' . $pdfUrl;
if (!file_exists($fullPdfPath) || filesize($fullPdfPath) < 100) {
    echo "[FAIL] PDF generation failed or empty file at $fullPdfPath (url: $pdfUrl).\n";
    exit(1);
}
echo "[PASS] Payslip PDF generated successfully: $fullPdfPath (" . filesize($fullPdfPath) . " bytes)\n";

// 7. Test unconfigured employee scenario
$unconfEmail = 'test_unconf_' . time() . '@example.com';
$insStmt->execute([
    ':name' => 'Priya Patel',
    ':email' => $unconfEmail,
    ':pass' => $testPass,
]);
$unconfId = (int)$pdo->lastInsertId();

// Approve without salary
$updStmt->execute([':dept_id' => $deptId, ':id' => $unconfId]);

$payStmt->execute([':id' => $unconfId, ':period_end' => $periodEnd]);
$unconfRow = $payStmt->fetch(PDO::FETCH_ASSOC);

if (!$unconfRow || $unconfRow['status'] !== 'unconfigured' || (float)$unconfRow['basic'] !== 0.00) {
    echo "[FAIL] Unconfigured employee state mismatch: " . json_encode($unconfRow) . "\n";
    exit(1);
}
echo "[PASS] Unconfigured employee correctly identified with status = 'unconfigured' and basic = ₹0.00\n";

// Cleanup test users
$pdo->exec("DELETE FROM salary_line_items WHERE salary_structure_id = $structureId");
$pdo->exec("DELETE FROM salary_structures WHERE employee_id IN ($newEmpId, $unconfId)");
$pdo->exec("DELETE FROM payroll WHERE employee_id IN ($newEmpId, $unconfId)");
$pdo->exec("DELETE FROM users WHERE id IN ($newEmpId, $unconfId)");

echo "=== ALL VERIFICATION TESTS PASSED SUCCESSFULLY! ===\n";
