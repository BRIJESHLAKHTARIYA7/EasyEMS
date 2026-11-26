<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
use App\Utils\Notify;
use App\Utils\PayslipPdf;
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
            $skipped = [];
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

                if (!$structure) {
                    // Skip employee without salary structure as per business rules
                    $skipped[] = [
                        'employee_id' => $empId,
                        'name'        => $emp['full_name'],
                        'reason'      => 'No salary structure defined.',
                    ];
                    continue;
                }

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

                $allowances = (float)$sums['total_allowances'];
                $deductions = (float)$sums['total_deductions'];
                $netPay = $basic + $allowances - $deductions;

                $upsertStmt->execute([
                    ':employee_id' => $empId,
                    ':month'       => $month,
                    ':year'        => $year,
                    ':basic'       => $basic,
                    ':allowances'  => $allowances,
                    ':deductions'  => $deductions,
                    ':net_pay'     => $netPay,
                    ':run_by'      => (int)$admin['id'],
                ]);

                $totalCost += $netPay;
                $processed[] = [
                    'employee_id' => $empId,
                    'name'        => $emp['full_name'],
                    'basic'       => $basic,
                    'allowances'  => $allowances,
                    'deductions'  => $deductions,
                    'net_pay'     => $netPay,
                ];
            }

            Audit::logAction($admin['id'], 'RUN_PAYROLL', 'payroll', null, [
                'month'           => $month,
                'year'            => $year,
                'processed_count' => count($processed),
                'skipped_count'   => count($skipped),
                'total_cost'      => $totalCost,
            ]);

            Response::jsonSuccess([
                'period'          => ['month' => $month, 'year' => $year],
                'processed_count' => count($processed),
                'skipped_count'   => count($skipped),
                'total_cost'      => $totalCost,
                'processed'       => $processed,
                'skipped'         => $skipped,
            ], "Payroll processed for {$month}/{$year}: " . count($processed) . " records drafted, " . count($skipped) . " skipped.");

        } catch (PDOException $e) {
            Response::jsonError('Database error running payroll: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/payroll/{id}/publish
     * Publish draft payroll row, generate PDF payslip, and notify employee (Admin only)
     */
    public function publish(array $params): void
    {
        $admin = Auth::requireRole('admin');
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

            $monthYearStr = sprintf('%04d-%02d', (int)$payroll['year'], (int)$payroll['month']);
            $names = explode(' ', $payroll['full_name'], 2);

            // Generate PDF payslip
            $pdfData = [
                'id'              => $payroll['id'],
                'employee_id'     => 'EMP-' . str_pad((string)$payroll['employee_id'], 4, '0', STR_PAD_LEFT),
                'month_year'      => $monthYearStr,
                'first_name'      => $names[0] ?? '',
                'last_name'       => $names[1] ?? '',
                'email'           => $payroll['email'],
                'department_name' => $payroll['department_name'] ?? 'General',
                'designation'     => $payroll['designation'] ?? 'Staff',
                'status'          => 'PAID',
                'basic_salary'    => (float)$payroll['basic'],
                'allowances'      => (float)$payroll['allowances'],
                'bonuses'         => 0.0,
                'tax'             => (float)$payroll['deductions'],
                'insurance'       => 0.0,
                'other_deductions'=> 0.0,
                'gross_salary'    => (float)$payroll['basic'] + (float)$payroll['allowances'],
                'total_deductions'=> (float)$payroll['deductions'],
                'net_salary'      => (float)$payroll['net_pay'],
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
     * GET /api/payroll
     * Admin payroll history and total cost overview
     */
    public function index(): void
    {
        Auth::requireRole('admin');

        $month = !empty($_GET['month']) ? (int)$_GET['month'] : null;
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : null;
        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;

        try {
            $pdo = Database::getConnection();

            $whereClauses = ['1=1'];
            $params = [];

            if ($month) {
                $whereClauses[] = 'p.month = :month';
                $params[':month'] = $month;
            }
            if ($year) {
                $whereClauses[] = 'p.year = :year';
                $params[':year'] = $year;
            }
            if ($status && in_array($status, ['draft', 'published'], true)) {
                $whereClauses[] = 'p.status = :status';
                $params[':status'] = $status;
            }
            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }

            $whereSql = implode(' AND ', $whereClauses);

            $stmt = $pdo->prepare("
                SELECT 
                    p.id, p.employee_id, p.month, p.year, p.basic, p.allowances,
                    p.deductions, p.net_pay, p.status, p.payslip_url, p.created_at, p.updated_at,
                    u.full_name AS employee_name, u.email AS employee_email, u.designation,
                    d.name AS department_name, admin.full_name AS run_by_name
                FROM payroll p
                INNER JOIN users u ON u.id = p.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                LEFT JOIN users admin ON admin.id = p.run_by
                WHERE {$whereSql}
                ORDER BY p.year DESC, p.month DESC, u.full_name ASC
            ");
            $stmt->execute($params);
            $payrollList = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Compute summary totals
            $totals = [
                'total_count'      => count($payrollList),
                'total_basic'      => 0.0,
                'total_allowances' => 0.0,
                'total_deductions' => 0.0,
                'total_net_pay'    => 0.0,
            ];

            foreach ($payrollList as $row) {
                $totals['total_basic']      += (float)$row['basic'];
                $totals['total_allowances'] += (float)$row['allowances'];
                $totals['total_deductions'] += (float)$row['deductions'];
                $totals['total_net_pay']    += (float)$row['net_pay'];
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
     * Retrieve/download payslip PDF (Self or Admin)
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
                Response::jsonError('Access forbidden: you can only download your own payslip.', 403);
            }

            // Status check: Must be published
            if ($payroll['status'] !== 'published') {
                Response::jsonError('This payslip is still in draft status and cannot be downloaded.', 400);
            }

            // Ensure PDF exists on disk or generate
            $pdfUrl = $payroll['payslip_url'];
            $fullPath = $pdfUrl ? dirname(__DIR__, 2) . $pdfUrl : null;

            if (!$pdfUrl || !$fullPath || !file_exists($fullPath)) {
                $monthYearStr = sprintf('%04d-%02d', (int)$payroll['year'], (int)$payroll['month']);
                $names = explode(' ', $payroll['full_name'], 2);

                $pdfData = [
                    'id'              => $payroll['id'],
                    'employee_id'     => 'EMP-' . str_pad((string)$payroll['employee_id'], 4, '0', STR_PAD_LEFT),
                    'month_year'      => $monthYearStr,
                    'first_name'      => $names[0] ?? '',
                    'last_name'       => $names[1] ?? '',
                    'email'           => $payroll['email'],
                    'department_name' => $payroll['department_name'] ?? 'General',
                    'designation'     => $payroll['designation'] ?? 'Staff',
                    'status'          => 'PAID',
                    'basic_salary'    => (float)$payroll['basic'],
                    'allowances'      => (float)$payroll['allowances'],
                    'bonuses'         => 0.0,
                    'tax'             => (float)$payroll['deductions'],
                    'insurance'       => 0.0,
                    'other_deductions'=> 0.0,
                    'gross_salary'    => (float)$payroll['basic'] + (float)$payroll['allowances'],
                    'total_deductions'=> (float)$payroll['deductions'],
                    'net_salary'      => (float)$payroll['net_pay'],
                ];
                $pdfUrl = PayslipPdf::generate($pdfData);

                $upd = $pdo->prepare("UPDATE payroll SET payslip_url = :url WHERE id = :id");
                $upd->execute([':url' => $pdfUrl, ':id' => $id]);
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
