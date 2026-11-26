<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\AttendanceCalculator;
use App\Utils\Audit;
use App\Utils\Notify;
use App\Utils\PayslipPdf;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;
use PDOException;

class PayrollController
{
    private function getRequestData(): array
    {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);

        if (is_array($json)) {
            return $json;
        }

        return $_POST;
    }

    /**
     * POST /api/payroll/run
     * Calculate and generate draft payroll records for active employees (Admin only)
     */
    public function run(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $month = !empty($data['month']) ? (int)$data['month'] : (int)date('m');
        $year = !empty($data['year']) ? (int)$data['year'] : (int)date('Y');
        $employeeIds = !empty($data['employee_ids']) && is_array($data['employee_ids']) ? array_map('intval', $data['employee_ids']) : null;

        if ($month < 1 || $month > 12) {
            Response::jsonError('Month must be an integer between 1 and 12.', 400);
        }
        if ($year < 2000 || $year > 2100) {
            Response::jsonError('Invalid year provided.', 400);
        }

        $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, cal_days_in_month(CAL_GREGORIAN, $month, $year));

        try {
            $pdo = Database::getConnection();

            // Fetch target active employees
            if ($employeeIds) {
                $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
                $empStmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id IN ($placeholders) AND status = 'active'");
                $empStmt->execute($employeeIds);
            } else {
                $empStmt = $pdo->query("SELECT id, full_name, email FROM users WHERE status = 'active'");
            }
            $employees = $empStmt->fetchAll(PDO::FETCH_ASSOC);

            $processed = [];
            $totalCost = 0.0;

            $upsertStmt = $pdo->prepare("
                INSERT INTO payroll (
                    employee_id, month, year, basic, allowances, deductions,
                    net_pay, status, run_by, created_at, updated_at
                ) VALUES (
                    :employee_id, :month, :year, :basic, :allowances, :deductions,
                    :net_pay, 'draft', :run_by, NOW(), NOW()
                )
                ON DUPLICATE KEY UPDATE
                    basic = VALUES(basic),
                    allowances = VALUES(allowances),
                    deductions = VALUES(deductions),
                    net_pay = VALUES(net_pay),
                    status = 'draft',
                    run_by = VALUES(run_by),
                    updated_at = NOW()
            ");

            foreach ($employees as $emp) {
                $empId = (int)$emp['id'];

                // Query latest active salary structure effective up to period end
                $structStmt = $pdo->prepare("
                    SELECT id, basic, effective_from 
                    FROM salary_structures 
                    WHERE employee_id = :emp_id AND effective_from <= :period_end
                    ORDER BY effective_from DESC, id DESC
                    LIMIT 1
                ");
                $structStmt->execute([':emp_id' => $empId, ':period_end' => $periodEnd]);
                $structure = $structStmt->fetch(PDO::FETCH_ASSOC);

                $basic = 0.0;
                $allowances = 0.0;
                $deductions = 0.0;

                if ($structure) {
                    $basic = (float)$structure['basic'];

                    // Sum allowances and deductions from line items
                    $lineStmt = $pdo->prepare("
                        SELECT 
                            COALESCE(SUM(CASE WHEN item_type = 'allowance' THEN amount ELSE 0 END), 0) AS total_allowances,
                            COALESCE(SUM(CASE WHEN item_type = 'deduction' THEN amount ELSE 0 END), 0) AS total_deductions
                        FROM salary_line_items
                        WHERE salary_structure_id = :struct_id
                    ");
                    $lineStmt->execute([':struct_id' => $structure['id']]);
                    $sums = $lineStmt->fetch(PDO::FETCH_ASSOC);

                    $allowances = (float)($sums['total_allowances'] ?? 0);
                    $deductions = (float)($sums['total_deductions'] ?? 0);
                }

                // Calculate dynamic monthly attendance deductions & overtime earnings
                $attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions($empId, $month, $year, $basic);
                $overtimePay = (float)($attStats['overtime_pay'] ?? 0.0);
                $attendanceDeduction = (float)($attStats['total_attendance_deduction'] ?? 0.0);

                $totalAllowances = $allowances + $overtimePay;
                $totalDeductions = $deductions + $attendanceDeduction;
                $netPay = max(0.00, $basic + $totalAllowances - $totalDeductions);

                $upsertStmt->execute([
                    ':employee_id' => $empId,
                    ':month'       => $month,
                    ':year'        => $year,
                    ':basic'       => $basic,
                    ':allowances'  => $totalAllowances,
                    ':deductions'  => $totalDeductions,
                    ':net_pay'     => $netPay,
                    ':run_by'      => (int)$admin['id'],
                ]);

                $totalCost += $netPay;
                $processed[] = [
                    'employee_id'          => $empId,
                    'name'                 => $emp['full_name'],
                    'basic'                => $basic,
                    'allowances'           => $totalAllowances,
                    'overtime_hours'       => $attStats['total_overtime_hours'],
                    'overtime_pay'         => $overtimePay,
                    'deductions'           => $totalDeductions,
                    'attendance_deduction' => $attendanceDeduction,
                    'half_days'            => $attStats['half_days'],
                    'absent_days'          => $attStats['absent_days'],
                    'net_pay'              => $netPay,
                ];
            }

            Audit::logAction($admin['id'], 'RUN_PAYROLL', 'payroll', null, [
                'month'           => $month,
                'year'            => $year,
                'processed_count' => count($processed),
                'total_cost'      => $totalCost,
            ]);

            Realtime::emit('payroll:drafted', [
                'month'           => $month,
                'year'            => $year,
                'processed_count' => count($processed),
                'total_cost'      => $totalCost,
                'title'           => '⚡ Monthly Payroll Drafted',
                'message'         => "Payroll drafted for {$month}/{$year}: " . count($processed) . " statements generated.",
                'type'            => 'INFO',
            ], 'admin');

            Response::jsonSuccess([
                'period'          => ['month' => $month, 'year' => $year],
                'processed_count' => count($processed),
                'total_cost'      => $totalCost,
                'processed'       => $processed,
            ], "Payroll processed for {$month}/{$year}: " . count($processed) . " records drafted.");

        } catch (PDOException $e) {
            Response::jsonError('Database error running payroll batch: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/payroll/{id}/publish
     * Finalize and publish a payroll statement + generate PDF (Admin only)
     */
    public function publish(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);
        $data = $this->getRequestData();

        $month = !empty($data['month']) ? (int)$data['month'] : (int)date('m');
        $year = !empty($data['year']) ? (int)$data['year'] : (int)date('Y');
        $employeeId = !empty($data['employee_id']) ? (int)$data['employee_id'] : 0;

        try {
            $pdo = Database::getConnection();

            // If $id <= 0, find or generate the draft payroll record first
            if ($id <= 0 && $employeeId > 0) {
                $findStmt = $pdo->prepare("SELECT id FROM payroll WHERE employee_id = :emp_id AND month = :month AND year = :year LIMIT 1");
                $findStmt->execute([':emp_id' => $employeeId, ':month' => $month, ':year' => $year]);
                $existingId = $findStmt->fetchColumn();

                if ($existingId) {
                    $id = (int)$existingId;
                } else {
                    // Fetch salary structure
                    $structStmt = $pdo->prepare("
                        SELECT id, basic FROM salary_structures 
                        WHERE employee_id = :emp_id 
                        ORDER BY effective_from DESC, id DESC LIMIT 1
                    ");
                    $structStmt->execute([':emp_id' => $employeeId]);
                    $structure = $structStmt->fetch(PDO::FETCH_ASSOC);

                    $basic = $structure ? (float)$structure['basic'] : 0.0;
                    $allowances = 0.0;
                    $deductions = 0.0;

                    if ($structure) {
                        $lineStmt = $pdo->prepare("
                            SELECT 
                                COALESCE(SUM(CASE WHEN item_type = 'allowance' THEN amount ELSE 0 END), 0) AS total_allowances,
                                COALESCE(SUM(CASE WHEN item_type = 'deduction' THEN amount ELSE 0 END), 0) AS total_deductions
                            FROM salary_line_items WHERE salary_structure_id = :struct_id
                        ");
                        $lineStmt->execute([':struct_id' => $structure['id']]);
                        $sums = $lineStmt->fetch(PDO::FETCH_ASSOC);
                        $allowances = (float)($sums['total_allowances'] ?? 0);
                        $deductions = (float)($sums['total_deductions'] ?? 0);
                    }

                    $attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions($employeeId, $month, $year, $basic);
                    $overtimePay = (float)($attStats['overtime_pay'] ?? 0.0);
                    $attendanceDeduction = (float)($attStats['total_attendance_deduction'] ?? 0.0);

                    $totalAllowances = $allowances + $overtimePay;
                    $totalDeductions = $deductions + $attendanceDeduction;
                    $netPay = max(0.00, $basic + $totalAllowances - $totalDeductions);

                    $insStmt = $pdo->prepare("
                        INSERT INTO payroll (employee_id, month, year, basic, allowances, deductions, net_pay, status, run_by, created_at, updated_at)
                        VALUES (:emp_id, :month, :year, :basic, :allowances, :deductions, :net_pay, 'draft', :run_by, NOW(), NOW())
                    ");
                    $insStmt->execute([
                        ':emp_id'     => $employeeId,
                        ':month'      => $month,
                        ':year'       => $year,
                        ':basic'      => $basic,
                        ':allowances' => $totalAllowances,
                        ':deductions' => $totalDeductions,
                        ':net_pay'    => $netPay,
                        ':run_by'     => (int)$admin['id'],
                    ]);
                    $id = (int)$pdo->lastInsertId();
                }
            }

            if ($id <= 0) {
                Response::jsonError('Invalid payroll record ID.', 400);
            }

            $stmt = $pdo->prepare("
                SELECT 
                    p.*, u.full_name, u.email, u.designation, d.name AS department_name
                FROM payroll p
                INNER JOIN users u ON u.id = p.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE p.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $id]);
            $payroll = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payroll) {
                Response::jsonError('Payroll record not found.', 404);
            }

            $monthYearStr = sprintf('%04d-%02d', (int)$payroll['year'], (int)$payroll['month']);
            $names = explode(' ', $payroll['full_name'], 2);

            // Fetch attendance breakdown for detailed payslip
            $attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions((int)$payroll['employee_id'], (int)$payroll['month'], (int)$payroll['year'], (float)$payroll['basic']);

            // Generate PDF payslip
            $pdfData = [
                'id'                   => $payroll['id'],
                'employee_id'          => 'EMP-' . str_pad((string)$payroll['employee_id'], 4, '0', STR_PAD_LEFT),
                'month_year'           => $monthYearStr,
                'first_name'           => $names[0] ?? '',
                'last_name'            => $names[1] ?? '',
                'email'                => $payroll['email'],
                'department_name'      => $payroll['department_name'] ?? 'General',
                'designation'          => $payroll['designation'] ?? 'Staff',
                'status'               => 'PAID',
                'basic_salary'         => (float)$payroll['basic'],
                'allowances'           => (float)$payroll['allowances'] - (float)$attStats['overtime_pay'],
                'overtime_hours'       => (float)$attStats['total_overtime_hours'],
                'overtime_pay'         => (float)$attStats['overtime_pay'],
                'bonuses'              => 0.0,
                'tax'                  => max(0.0, (float)$payroll['deductions'] - (float)$attStats['total_attendance_deduction']),
                'insurance'            => 0.0,
                'attendance_deductions'=> (float)$attStats['total_attendance_deduction'],
                'gross_salary'         => (float)$payroll['basic'] + (float)$payroll['allowances'],
                'total_deductions'     => (float)$payroll['deductions'],
                'net_salary'           => (float)$payroll['net_pay'],
                'payment_date'         => date('Y-m-d'),
            ];

            $pdfUrl = PayslipPdf::generate($pdfData);

            // Update record
            $updStmt = $pdo->prepare("
                UPDATE payroll 
                SET status = 'published', payslip_url = :pdf_url, run_by = :admin_id, updated_at = NOW() 
                WHERE id = :id
            ");
            $updStmt->execute([
                ':pdf_url'  => $pdfUrl,
                ':admin_id' => (int)$admin['id'],
                ':id'       => $id,
            ]);

            // Notify Employee
            $periodLabel = date('F Y', mktime(0, 0, 0, (int)$payroll['month'], 1, (int)$payroll['year']));
            Notify::notify(
                (int)$payroll['employee_id'],
                'Payslip Published',
                "Your official salary payslip for {$periodLabel} has been published and is available for download.",
                'SUCCESS',
                '/employee-payroll.html'
            );

            // Real-time notification to Employee
            Realtime::emit('payroll:published', [
                'payroll_id'   => $id,
                'employee_id'  => (int)$payroll['employee_id'],
                'month'        => (int)$payroll['month'],
                'year'         => (int)$payroll['year'],
                'net_pay'      => (float)$payroll['net_pay'],
                'title'        => '💳 Payslip Published',
                'message'      => "Your official salary payslip for {$periodLabel} has been published.",
                'type'         => 'SUCCESS',
                'link'         => '/employee-payroll.html',
                'action'       => 'view_payslip',
            ], 'all', (int)$payroll['employee_id']);

            // Real-time update for Admin payroll list
            Realtime::emit('payroll:updated', [
                'payroll_id'  => $id,
                'status'      => 'published',
            ], 'admin');

            Audit::logAction($admin['id'], 'PUBLISH_PAYROLL', 'payroll', $id, [
                'employee_id' => $payroll['employee_id'],
                'period'      => $monthYearStr,
                'net_pay'     => $payroll['net_pay'],
                'payslip_url' => $pdfUrl,
            ]);

            Response::jsonSuccess([
                'id'          => $id,
                'status'      => 'published',
                'payslip_url' => $pdfUrl,
            ], "Payslip published successfully for {$payroll['full_name']}");

        } catch (PDOException $e) {
            Response::jsonError('Database error publishing payslip: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/payroll/{id}
     * Retrieve detailed itemized payslip breakdown for viewing (Self or Admin)
     */
    public function show(array $params): void
    {
        $currentUser = Auth::requireActiveUser();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid payslip ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    p.*, u.full_name, u.email, u.designation, d.name AS department_name
                FROM payroll p
                INNER JOIN users u ON u.id = p.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE p.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $id]);
            $payroll = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payroll) {
                Response::jsonError('Payslip record not found.', 404);
            }

            // Security check: Admin or Self
            $isAdmin = strtolower($currentUser['role'] ?? '') === 'admin';
            $isSelf = (int)$currentUser['id'] === (int)$payroll['employee_id'];

            if (!$isAdmin && !$isSelf) {
                Response::jsonError('Access forbidden: You can only view your own payslip.', 403);
            }

            $empId = (int)$payroll['employee_id'];
            $month = (int)$payroll['month'];
            $year = (int)$payroll['year'];

            // Fetch salary line items
            $lineStmt = $pdo->prepare("
                SELECT sli.item_type, sli.label, sli.amount
                FROM salary_line_items sli
                INNER JOIN salary_structures ss ON ss.id = sli.salary_structure_id
                WHERE ss.employee_id = :emp_id
                ORDER BY ss.effective_from DESC, ss.id DESC, sli.id ASC
            ");
            $lineStmt->execute([':emp_id' => $empId]);
            $rawLines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);

            $allowances = [];
            $deductions = [];
            foreach ($rawLines as $line) {
                if ($line['item_type'] === 'allowance') {
                    $allowances[] = ['label' => $line['label'], 'amount' => (float)$line['amount']];
                } else {
                    $deductions[] = ['label' => $line['label'], 'amount' => (float)$line['amount']];
                }
            }

            // Fetch attendance breakdown
            $attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions($empId, $month, $year, (float)$payroll['basic']);

            $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            $monthName = $monthNames[$month] ?? 'Month';

            $result = [
                'id'                    => (int)$payroll['id'],
                'reference_no'          => 'PS-' . sprintf('%04d%02d', $year, $month) . '-' . str_pad((string)$empId, 4, '0', STR_PAD_LEFT),
                'employee_id'           => $empId,
                'employee_code'         => 'EMP-' . str_pad((string)$empId, 4, '0', STR_PAD_LEFT),
                'employee_name'         => $payroll['full_name'],
                'employee_email'        => $payroll['email'],
                'designation'           => $payroll['designation'] ?? 'Staff',
                'department_name'       => $payroll['department_name'] ?? 'General',
                'month'                 => $month,
                'year'                  => $year,
                'month_name'            => $monthName,
                'pay_period'            => "01 {$monthName} {$year} to " . date('t', strtotime("{$year}-{$month}-01")) . " {$monthName} {$year}",
                'basic_salary'          => (float)$payroll['basic'],
                'allowances_total'      => (float)$payroll['allowances'],
                'allowances_breakdown'  => $allowances,
                'overtime_hours'        => (float)$attStats['total_overtime_hours'],
                'overtime_pay'          => (float)$attStats['overtime_pay'],
                'deductions_total'      => (float)$payroll['deductions'],
                'deductions_breakdown'  => $deductions,
                'half_day_deductions'   => (float)$attStats['half_day_deduction'],
                'absent_deductions'     => (float)$attStats['absent_deduction'],
                'attendance_deductions' => (float)$attStats['total_attendance_deduction'],
                'gross_salary'          => (float)$payroll['basic'] + (float)$payroll['allowances'],
                'net_salary'            => (float)$payroll['net_pay'],
                'status'                => $payroll['status'],
                'payment_date'          => substr($payroll['updated_at'] ?? $payroll['created_at'], 0, 10),
                'payslip_url'           => $payroll['payslip_url'],
            ];

            Response::jsonSuccess([
                'payslip' => $result,
            ], 'Payslip details retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving payslip details: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/payroll
     * Admin payroll history and total cost overview including all active employees
     */
    public function index(): void
    {
        Auth::requireRole('admin');

        $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
        $search = !empty($_GET['search']) ? trim($_GET['search']) : null;

        $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, cal_days_in_month(CAL_GREGORIAN, $month, $year));

        try {
            $pdo = Database::getConnection();

            $monthInt = (int)$month;
            $yearInt = (int)$year;

            $whereClauses = ["u.role = 'employee'", "u.status = 'active'"];
            $params = [
                ':period_end' => $periodEnd,
            ];

            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }

            if ($search) {
                $whereClauses[] = '(u.full_name LIKE :search1 OR u.email LIKE :search2 OR u.designation LIKE :search3)';
                $params[':search1'] = "%{$search}%";
                $params[':search2'] = "%{$search}%";
                $params[':search3'] = "%{$search}%";
            }

            $whereSql = implode(' AND ', $whereClauses);

            $sql = "
                SELECT 
                    COALESCE(p.id, 0) AS id,
                    u.id AS employee_id,
                    {$monthInt} AS month,
                    {$yearInt} AS year,
                    COALESCE(p.basic, ss.basic, 0.00) AS basic,
                    COALESCE(p.allowances, sli.total_allowances, 0.00) AS allowances,
                    COALESCE(p.deductions, sli.total_deductions, 0.00) AS deductions,
                    COALESCE(p.net_pay, (COALESCE(ss.basic, 0) + COALESCE(sli.total_allowances, 0) - COALESCE(sli.total_deductions, 0)), 0.00) AS net_pay,
                    CASE 
                        WHEN p.id IS NOT NULL THEN p.status
                        WHEN ss.id IS NOT NULL THEN 'pending'
                        ELSE 'unconfigured'
                    END AS status,
                    p.payslip_url,
                    COALESCE(p.created_at, u.created_at) AS created_at,
                    COALESCE(p.updated_at, u.updated_at) AS updated_at,
                    u.full_name AS employee_name,
                    u.email AS employee_email,
                    u.designation,
                    d.name AS department_name,
                    admin.full_name AS run_by_name
                FROM users u
                LEFT JOIN departments d ON d.id = u.department_id
                LEFT JOIN payroll p ON p.employee_id = u.id AND p.month = {$monthInt} AND p.year = {$yearInt}
                LEFT JOIN (
                    SELECT s1.employee_id, s1.id, s1.basic
                    FROM salary_structures s1
                    INNER JOIN (
                        SELECT employee_id, MAX(id) AS max_id
                        FROM salary_structures
                        WHERE effective_from <= :period_end
                        GROUP BY employee_id
                    ) s2 ON s1.id = s2.max_id
                ) ss ON ss.employee_id = u.id
                LEFT JOIN (
                    SELECT 
                        salary_structure_id,
                        COALESCE(SUM(CASE WHEN item_type = 'allowance' THEN amount ELSE 0 END), 0) AS total_allowances,
                        COALESCE(SUM(CASE WHEN item_type = 'deduction' THEN amount ELSE 0 END), 0) AS total_deductions
                    FROM salary_line_items
                    GROUP BY salary_structure_id
                ) sli ON sli.salary_structure_id = ss.id
                LEFT JOIN users admin ON admin.id = p.run_by
                WHERE {$whereSql}
                ORDER BY u.full_name ASC
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $payrollList = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Filter by status if requested
            if ($status) {
                $payrollList = array_values(array_filter($payrollList, function($item) use ($status) {
                    if ($status === 'draft') return $item['status'] === 'draft';
                    if ($status === 'published') return $item['status'] === 'published';
                    if ($status === 'pending') return $item['status'] === 'pending';
                    if ($status === 'unconfigured') return $item['status'] === 'unconfigured';
                    return true;
                }));
            }

            // Compute summary totals
            $totals = [
                'total_count'      => count($payrollList),
                'total_basic'      => 0.0,
                'total_allowances' => 0.0,
                'total_deductions' => 0.0,
                'total_net_pay'    => 0.0,
                'published_count'  => 0,
                'draft_count'      => 0,
                'pending_count'    => 0,
            ];

            foreach ($payrollList as $row) {
                $totals['total_basic']      += (float)$row['basic'];
                $totals['total_allowances'] += (float)$row['allowances'];
                $totals['total_deductions'] += (float)$row['deductions'];
                $totals['total_net_pay']    += (float)$row['net_pay'];
                if ($row['status'] === 'published') $totals['published_count']++;
                elseif ($row['status'] === 'draft') $totals['draft_count']++;
                else $totals['pending_count']++;
            }

            Response::jsonSuccess([
                'payroll' => $payrollList,
                'totals'  => $totals,
            ], 'Payroll list retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching payroll: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/payroll/me
     * Employee view own published payslips only
     */
    public function myPayroll(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    p.id, p.month, p.year, p.basic, p.allowances, p.deductions,
                    p.net_pay, p.status, p.payslip_url, p.created_at, p.updated_at
                FROM payroll p
                WHERE p.employee_id = :emp_id AND p.status = 'published'
                ORDER BY p.year DESC, p.month DESC
            ");
            $stmt->execute([':emp_id' => $employeeId]);
            $payslips = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'payslips' => $payslips,
                'total'    => count($payslips),
            ], 'Published payslips retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching payslips: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/payroll/{id}/download
     * Retrieve/download payslip PDF with direct streaming (Self or Admin)
     */
    public function download(array $params): void
    {
        $currentUser = Auth::requireActiveUser();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid payroll record ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    p.*, u.full_name, u.email, u.designation, d.name AS department_name
                FROM payroll p
                INNER JOIN users u ON u.id = p.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE p.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $id]);
            $payroll = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payroll) {
                Response::jsonError('Payroll record not found.', 404);
            }

            // Access check: Admin or Self
            $isAdmin = strtolower($currentUser['role'] ?? '') === 'admin';
            $isSelf = (int)$currentUser['id'] === (int)$payroll['employee_id'];

            if (!$isAdmin && !$isSelf) {
                Response::jsonError('Access forbidden: You can only download your own payslip.', 403);
            }

            // Status check: Must be published
            if ($payroll['status'] !== 'published') {
                Response::jsonError('Payslip is not available yet.', 400);
            }

            // Ensure PDF exists on disk or generate
            $pdfUrl = $payroll['payslip_url'];
            $fullPath = $pdfUrl ? dirname(__DIR__, 2) . $pdfUrl : null;

            if (!$pdfUrl || !$fullPath || !file_exists($fullPath)) {
                $monthYearStr = sprintf('%04d-%02d', (int)$payroll['year'], (int)$payroll['month']);
                $names = explode(' ', $payroll['full_name'], 2);
                $attStats = AttendanceCalculator::calculateMonthlyAttendanceDeductions((int)$payroll['employee_id'], (int)$payroll['month'], (int)$payroll['year'], (float)$payroll['basic']);

                $pdfData = [
                    'id'                   => $payroll['id'],
                    'employee_id'          => 'EMP-' . str_pad((string)$payroll['employee_id'], 4, '0', STR_PAD_LEFT),
                    'month_year'           => $monthYearStr,
                    'first_name'           => $names[0] ?? '',
                    'last_name'            => $names[1] ?? '',
                    'email'                => $payroll['email'],
                    'department_name'      => $payroll['department_name'] ?? 'General',
                    'designation'          => $payroll['designation'] ?? 'Staff',
                    'status'               => 'PAID',
                    'basic_salary'         => (float)$payroll['basic'],
                    'allowances'           => (float)$payroll['allowances'] - (float)$attStats['overtime_pay'],
                    'overtime_hours'       => (float)$attStats['total_overtime_hours'],
                    'overtime_pay'         => (float)$attStats['overtime_pay'],
                    'bonuses'              => 0.0,
                    'tax'                  => max(0.0, (float)$payroll['deductions'] - (float)$attStats['total_attendance_deduction']),
                    'insurance'            => 0.0,
                    'attendance_deductions'=> (float)$attStats['total_attendance_deduction'],
                    'gross_salary'         => (float)$payroll['basic'] + (float)$payroll['allowances'],
                    'total_deductions'     => (float)$payroll['deductions'],
                    'net_salary'           => (float)$payroll['net_pay'],
                    'payment_date'         => substr($payroll['updated_at'] ?? $payroll['created_at'], 0, 10),
                ];
                $pdfUrl = PayslipPdf::generate($pdfData);

                $upd = $pdo->prepare("UPDATE payroll SET payslip_url = :url WHERE id = :id");
                $upd->execute([':url' => $pdfUrl, ':id' => $id]);
                $fullPath = dirname(__DIR__, 2) . $pdfUrl;
            }

            // Handle direct PDF browser streaming/download if requested
            $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
            $isStream = isset($_GET['stream']) || isset($_GET['download']) || strpos($accept, 'text/html') !== false || strpos($accept, 'application/pdf') !== false;

            if ($isStream && $fullPath && file_exists($fullPath)) {
                $cleanEmpCode = preg_replace('/[^a-zA-Z0-9]/', '', 'EMP-' . str_pad((string)$payroll['employee_id'], 4, '0', STR_PAD_LEFT));
                $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
                $monthName = $monthNames[(int)$payroll['month']] ?? 'Month';
                $downloadFilename = "Payslip_{$cleanEmpCode}_{$monthName}_{$payroll['year']}.pdf";

                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="' . $downloadFilename . '"');
                header('Content-Length: ' . filesize($fullPath));
                header('Cache-Control: private, max-age=0, must-revalidate');
                header('Pragma: public');
                readfile($fullPath);
                exit;
            }

            Response::jsonSuccess([
                'id'          => $id,
                'payslip_url' => $pdfUrl,
                'period'      => sprintf('%04d-%02d', (int)$payroll['year'], (int)$payroll['month']),
            ], 'Payslip is ready for download');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving payslip: ' . $e->getMessage(), 500);
        }
    }
}
