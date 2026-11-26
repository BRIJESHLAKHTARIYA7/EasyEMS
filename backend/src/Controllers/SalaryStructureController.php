<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
use App\Utils\Notify;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;
use PDOException;

class SalaryStructureController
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
     * POST /api/salary-structures
     * Assign / update salary structure for an employee (Admin only)
     * Always creates a new revision to preserve history
     */
    public function store(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $employeeId = !empty($data['employee_id']) ? (int)$data['employee_id'] : 0;
        $basic = isset($data['basic']) ? (float)$data['basic'] : -1;
        $allowances = is_array($data['allowances'] ?? null) ? $data['allowances'] : [];
        $deductions = is_array($data['deductions'] ?? null) ? $data['deductions'] : [];
        $effectiveFrom = !empty($data['effective_from']) ? trim($data['effective_from']) : date('Y-m-d');

        $errors = [];
        if ($employeeId <= 0) {
            $errors['employee_id'] = 'Valid employee ID is required.';
        }
        if ($basic < 0) {
            $errors['basic'] = 'Basic salary is required and must be non-negative.';
        }

        if (!empty($errors)) {
            Response::jsonError('Validation failed', 400, $errors);
        }

        try {
            $pdo = Database::getConnection();

            // Verify employee exists
            $empStmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = :id LIMIT 1");
            $empStmt->execute([':id' => $employeeId]);
            $employee = $empStmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                Response::jsonError('Employee not found.', 404);
            }

            $pdo->beginTransaction();

            // Insert new salary_structures revision
            $structStmt = $pdo->prepare("
                INSERT INTO salary_structures (employee_id, basic, effective_from, created_at)
                VALUES (:employee_id, :basic, :effective_from, NOW())
            ");
            $structStmt->execute([
                ':employee_id'   => $employeeId,
                ':basic'         => $basic,
                ':effective_from'=> $effectiveFrom,
            ]);
            $structureId = (int)$pdo->lastInsertId();

            $lineStmt = $pdo->prepare("
                INSERT INTO salary_line_items (salary_structure_id, item_type, label, amount)
                VALUES (:struct_id, :item_type, :label, :amount)
            ");

            $totalAllowances = 0.0;
            $savedAllowances = [];
            foreach ($allowances as $allowance) {
                $label = trim($allowance['label'] ?? '');
                $amount = (float)($allowance['amount'] ?? 0);
                if (!empty($label) && $amount >= 0) {
                    $lineStmt->execute([
                        ':struct_id'  => $structureId,
                        ':item_type'  => 'allowance',
                        ':label'      => $label,
                        ':amount'     => $amount,
                    ]);
                    $totalAllowances += $amount;
                    $savedAllowances[] = ['label' => $label, 'amount' => $amount];
                }
            }

            $totalDeductions = 0.0;
            $savedDeductions = [];
            foreach ($deductions as $deduction) {
                $label = trim($deduction['label'] ?? '');
                $amount = (float)($deduction['amount'] ?? 0);
                if (!empty($label) && $amount >= 0) {
                    $lineStmt->execute([
                        ':struct_id'  => $structureId,
                        ':item_type'  => 'deduction',
                        ':label'      => $label,
                        ':amount'     => $amount,
                    ]);
                    $totalDeductions += $amount;
                    $savedDeductions[] = ['label' => $label, 'amount' => $amount];
                }
            }

            $grossSalary = $basic + $totalAllowances;
            $netSalary = $grossSalary - $totalDeductions;

            $pdo->commit();

            // Audit log
            Audit::logAction($admin['id'], 'SET_SALARY_STRUCTURE', 'salary_structures', $structureId, [
                'employee_id'      => $employeeId,
                'basic'            => $basic,
                'total_allowances' => $totalAllowances,
                'total_deductions' => $totalDeductions,
                'net_salary'       => $netSalary,
                'effective_from'   => $effectiveFrom,
            ]);

            // Real-time update & notification
            Realtime::emit('payroll:updated', [
                'employee_id'   => $employeeId,
                'employee_name' => $employee['full_name'],
                'basic'         => $basic,
                'net_salary'    => $netSalary,
                'status'        => 'configured',
            ], 'admin');

            Realtime::emit('salary:updated', [
                'employee_id'   => $employeeId,
                'employee_name' => $employee['full_name'],
                'basic'         => $basic,
                'net_salary'    => $netSalary,
            ], 'all', $employeeId);

            Notify::notify(
                $employeeId,
                'Salary Structure Updated',
                'Your compensation structure has been configured by HR.',
                'INFO',
                '/employee-payroll.html'
            );

            Response::jsonSuccess([
                'salary_structure' => [
                    'id'               => $structureId,
                    'employee_id'      => $employeeId,
                    'basic'            => $basic,
                    'effective_from'   => $effectiveFrom,
                    'allowances'       => $savedAllowances,
                    'deductions'       => $savedDeductions,
                    'total_allowances' => $totalAllowances,
                    'total_deductions' => $totalDeductions,
                    'gross_salary'     => $grossSalary,
                    'net_salary'       => $netSalary,
                ]
            ], 'Salary structure assigned successfully', 201);

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::jsonError('Database error saving salary structure: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/salary-structures
     * List all active employees with their current salary structure status (Admin only)
     */
    public function index(): void
    {
        Auth::requireRole('admin');

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->query("
                SELECT 
                    u.id AS employee_id,
                    u.full_name,
                    u.email,
                    u.designation,
                    d.name AS department_name,
                    COALESCE(ss.basic, 0.00) AS basic,
                    COALESCE(sli.total_allowances, 0.00) AS total_allowances,
                    COALESCE(sli.total_deductions, 0.00) AS total_deductions,
                    (COALESCE(ss.basic, 0.00) + COALESCE(sli.total_allowances, 0.00) - COALESCE(sli.total_deductions, 0.00)) AS net_salary,
                    CASE 
                        WHEN ss.id IS NOT NULL THEN 'configured'
                        ELSE 'unconfigured'
                    END AS status,
                    ss.effective_from,
                    ss.id AS salary_structure_id
                FROM users u
                LEFT JOIN departments d ON d.id = u.department_id
                LEFT JOIN (
                    SELECT s1.employee_id, s1.id, s1.basic, s1.effective_from
                    FROM salary_structures s1
                    INNER JOIN (
                        SELECT employee_id, MAX(id) AS max_id
                        FROM salary_structures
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
                WHERE u.role = 'employee' AND u.status = 'active'
                ORDER BY u.full_name ASC
            ");

            $list = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'salary_structures' => $list,
                'total'             => count($list),
            ], 'Salary structures retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving salary structures: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/salary-structures/{employeeId}
     * Get latest active salary structure for an employee (Self or Admin)
     */
    public function show(array $params): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)($params['employeeId'] ?? 0);

        if ($employeeId <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        // Access check: Admin or Self
        $isAdmin = strtolower($currentUser['role'] ?? '') === 'admin';
        $isSelf = (int)$currentUser['id'] === $employeeId;

        if (!$isAdmin && !$isSelf) {
            Response::jsonError('Access forbidden: you can only view your own salary structure.', 403);
        }

        try {
            $pdo = Database::getConnection();

            // Fetch latest salary structure by effective_from DESC, id DESC
            $stmt = $pdo->prepare("
                SELECT 
                    s.id, s.employee_id, s.basic, s.effective_from, s.created_at,
                    u.full_name, u.email, u.designation, d.name AS department_name
                FROM salary_structures s
                INNER JOIN users u ON u.id = s.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE s.employee_id = :emp_id
                ORDER BY s.effective_from DESC, s.id DESC
                LIMIT 1
            ");
            $stmt->execute([':emp_id' => $employeeId]);
            $structure = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$structure) {
                Response::jsonError('No salary structure found for this employee.', 404);
            }

            // Fetch line items
            $lineStmt = $pdo->prepare("
                SELECT id, item_type, label, amount 
                FROM salary_line_items 
                WHERE salary_structure_id = :struct_id
                ORDER BY id ASC
            ");
            $lineStmt->execute([':struct_id' => $structure['id']]);
            $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);

            $allowances = [];
            $deductions = [];
            $totalAllowances = 0.0;
            $totalDeductions = 0.0;

            foreach ($lines as $line) {
                $amount = (float)$line['amount'];
                if ($line['item_type'] === 'allowance') {
                    $allowances[] = [
                        'id'     => (int)$line['id'],
                        'label'  => $line['label'],
                        'amount' => $amount,
                    ];
                    $totalAllowances += $amount;
                } else {
                    $deductions[] = [
                        'id'     => (int)$line['id'],
                        'label'  => $line['label'],
                        'amount' => $amount,
                    ];
                    $totalDeductions += $amount;
                }
            }

            $basic = (float)$structure['basic'];
            $grossSalary = $basic + $totalAllowances;
            $netSalary = $grossSalary - $totalDeductions;

            $result = [
                'id'               => (int)$structure['id'],
                'employee_id'      => (int)$structure['employee_id'],
                'full_name'        => $structure['full_name'],
                'designation'      => $structure['designation'],
                'department_name'  => $structure['department_name'],
                'basic'            => $basic,
                'effective_from'   => $structure['effective_from'],
                'allowances'       => $allowances,
                'deductions'       => $deductions,
                'total_allowances' => $totalAllowances,
                'total_deductions' => $totalDeductions,
                'gross_salary'     => $grossSalary,
                'net_salary'       => $netSalary,
                'created_at'       => $structure['created_at'],
            ];

            Response::jsonSuccess([
                'salary_structure' => $result,
            ], 'Salary structure retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving salary structure: ' . $e->getMessage(), 500);
        }
    }
}
