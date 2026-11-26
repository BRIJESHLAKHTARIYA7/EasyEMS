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

class EmployeeController
{
    /**
     * Parse and sanitize JSON or form input
     */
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
     * Helper to notify all admin users
     */
    private function notifyAdmins(string $title, string $message, string $type = 'INFO', ?string $link = null): void
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
            $admins = $stmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($admins as $adminId) {
                Notify::notify((int)$adminId, $title, $message, $type, $link);
            }
        } catch (PDOException $e) {
            error_log("Failed to notify admins: " . $e->getMessage());
        }
    }

    /**
     * GET /api/employees/pending
     * List all pending employee signups (Admin only)
     */
    public function getPending(): void
    {
        Auth::requireRole('admin');

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name, d.code AS department_code,
                    u.designation, u.created_at, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE u.status = 'pending'
                ORDER BY u.created_at DESC
            ");
            $stmt->execute();
            $pendingEmployees = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'pending_employees' => $pendingEmployees,
                'total'             => count($pendingEmployees),
            ], 'Pending employee signups retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching pending signups: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/{id}/approve
     * Approve a pending employee signup (Admin only)
     * Requires assigning at least department_id and designation
     */
    public function approveSignup(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        $data = $this->getRequestData();
        $departmentId = !empty($data['department_id']) ? (int)$data['department_id'] : null;
        $designation = !empty($data['designation']) ? trim($data['designation']) : null;
        $managerId = !empty($data['manager_id']) ? (int)$data['manager_id'] : null;
        $joiningDate = !empty($data['joining_date']) ? trim($data['joining_date']) : date('Y-m-d');

        $errors = [];
        if (!$departmentId) {
            $errors['department_id'] = 'Department is required to approve signup.';
        }
        if (empty($designation)) {
            $errors['designation'] = 'Designation is required to approve signup.';
        }

        if (!empty($errors)) {
            Response::jsonError('Validation failed: department and designation are required.', 400, $errors);
        }

        try {
            $pdo = Database::getConnection();

            // Verify user exists and is pending
            $checkStmt = $pdo->prepare("SELECT id, full_name, email, status FROM users WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $user = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                Response::jsonError('Employee not found.', 404);
            }

            if ($user['status'] !== 'pending') {
                Response::jsonError("User is not in pending status (current status: {$user['status']}).", 400);
            }

            // Verify department exists
            $deptCheck = $pdo->prepare("SELECT id FROM departments WHERE id = :id LIMIT 1");
            $deptCheck->execute([':id' => $departmentId]);
            if (!$deptCheck->fetch()) {
                Response::jsonError('Specified department does not exist.', 400, [
                    'department_id' => 'Invalid department ID.'
                ]);
            }

            // Update user to active
            $updateStmt = $pdo->prepare("
                UPDATE users SET 
                    status = 'active',
                    department_id = :dept_id,
                    designation = :designation,
                    manager_id = :manager_id,
                    joining_date = :joining_date,
                    updated_at = NOW()
                WHERE id = :id
            ");

            $updateStmt->execute([
                ':dept_id'      => $departmentId,
                ':designation'  => $designation,
                ':manager_id'   => $managerId,
                ':joining_date' => $joiningDate,
                ':id'           => $id,
            ]);

            $basicSalary = isset($data['basic_salary']) && is_numeric($data['basic_salary']) ? (float)$data['basic_salary'] : null;

            // Automatically initialize salary structure if basic salary is provided
            if ($basicSalary !== null && $basicSalary >= 0) {
                $salCheck = $pdo->prepare("SELECT id FROM salary_structures WHERE employee_id = :emp_id LIMIT 1");
                $salCheck->execute([':emp_id' => $id]);
                if (!$salCheck->fetch()) {
                    $structStmt = $pdo->prepare("
                        INSERT INTO salary_structures (employee_id, basic, effective_from, created_at)
                        VALUES (:employee_id, :basic, :effective_from, NOW())
                    ");
                    $structStmt->execute([
                        ':employee_id'    => $id,
                        ':basic'          => $basicSalary,
                        ':effective_from' => $joiningDate,
                    ]);
                }
            }

            // Audit Log
            Audit::logAction(
                $admin['id'],
                'APPROVE_EMPLOYEE_SIGNUP',
                'users',
                $id,
                "Approved registration for {$user['full_name']} ({$user['email']}) into department {$departmentId} as {$designation}" . ($basicSalary !== null ? " with basic salary {$basicSalary}" : "")
            );

            // Notify Employee
            Notify::notify(
                $id,
                'Account Approved',
                'Your EasyEMS account registration has been approved. You may now log in to the employee portal.',
                'SUCCESS',
                '/login.html'
            );

            // Real-time notification to Employee
            Realtime::emit('employee:approved', [
                'employee_id'   => $id,
                'employee_name' => $user['full_name'],
                'title'         => '🎉 Account Approved',
                'message'       => 'Your account registration has been approved. Welcome to EasyEMS!',
                'type'          => 'SUCCESS',
                'link'          => '/login.html',
            ], 'all', $id);

            // Real-time update to Admins for dashboard and employee list
            Realtime::emit('employee:updated', [
                'employee_id'   => $id,
                'employee_name' => $user['full_name'],
                'status'        => 'active',
            ], 'admin');

            // Real-time update for Payroll & Salary section
            Realtime::emit('payroll:updated', [
                'employee_id'   => $id,
                'employee_name' => $user['full_name'],
                'status'        => $basicSalary !== null ? 'configured' : 'unconfigured',
            ], 'admin');

            // Return updated user record
            $fetchStmt = $pdo->prepare("
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name,
                    u.designation, u.manager_id, u.joining_date, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE u.id = :id LIMIT 1
            ");
            $fetchStmt->execute([':id' => $id]);
            $updatedUser = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'employee' => $updatedUser,
            ], 'Employee signup approved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error approving signup: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/{id}/reject
     * Reject a pending employee signup (Admin only)
     */
    public function rejectSignup(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, full_name, email, status FROM users WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $user = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                Response::jsonError('Employee not found.', 404);
            }

            $updateStmt = $pdo->prepare("UPDATE users SET status = 'rejected', updated_at = NOW() WHERE id = :id");
            $updateStmt->execute([':id' => $id]);

            Audit::logAction($admin['id'], 'REJECT_EMPLOYEE_SIGNUP', 'users', $id, "Rejected registration for {$user['full_name']} ({$user['email']})");

            Notify::notify(
                $id,
                'Registration Rejected',
                'Your EasyEMS registration request was reviewed and rejected by an administrator.',
                'WARNING'
            );

            Realtime::emit('employee:rejected', [
                'employee_id'   => $id,
                'employee_name' => $user['full_name'],
                'title'         => '⚠️ Registration Update',
                'message'       => 'Your registration request was reviewed and rejected by an administrator.',
                'type'          => 'WARNING',
            ], 'all', $id);

            Realtime::emit('employee:updated', [
                'employee_id'   => $id,
                'status'        => 'rejected',
            ], 'admin');

            Response::jsonSuccess([
                'id'     => $id,
                'status' => 'rejected',
            ], 'Employee registration rejected successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error rejecting signup: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/employees
     * Paginated list of employees with search & filters (Admin only)
     */
    public function index(): void
    {
        Auth::requireRole('admin');

        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $search = !empty($_GET['search']) ? trim($_GET['search']) : null;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 10)));
        $offset = ($page - 1) * $limit;

        try {
            $pdo = Database::getConnection();

            $whereClauses = ['1=1'];
            $params = [];

            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }

            if ($status && in_array($status, ['pending', 'active', 'inactive', 'rejected'], true)) {
                $whereClauses[] = 'u.status = :status';
                $params[':status'] = $status;
            }

            if ($search) {
                $whereClauses[] = '(u.full_name LIKE :search1 OR u.email LIKE :search2 OR u.phone LIKE :search3 OR u.designation LIKE :search4)';
                $params[':search1'] = "%{$search}%";
                $params[':search2'] = "%{$search}%";
                $params[':search3'] = "%{$search}%";
                $params[':search4'] = "%{$search}%";
            }

            $whereSql = implode(' AND ', $whereClauses);

            // Count total matching records
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE {$whereSql}");
            foreach ($params as $key => $val) {
                $countStmt->bindValue($key, $val);
            }
            $countStmt->execute();
            $total = (int)$countStmt->fetchColumn();

            // Fetch paginated records
            $query = "
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name, d.code AS department_code,
                    u.designation, u.manager_id, m.full_name AS manager_name,
                    u.joining_date, u.avatar_url, u.address,
                    u.emergency_contact_name, u.emergency_contact_phone, u.emergency_contact_relation,
                    u.pending_edits, u.created_at, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                LEFT JOIN users m ON u.manager_id = m.id
                WHERE {$whereSql}
                ORDER BY u.id DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($query);
            foreach ($params as $key => $val) {
                $stmt->bindValue($key, $val);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Parse pending_edits if any
            foreach ($employees as &$emp) {
                unset($emp['password_hash']);
                if (!empty($emp['pending_edits']) && is_string($emp['pending_edits'])) {
                    $emp['pending_edits'] = json_decode($emp['pending_edits'], true);
                }
            }

            Response::jsonSuccess([
                'employees'  => $employees,
                'pagination' => [
                    'total'       => $total,
                    'page'        => $page,
                    'limit'       => $limit,
                    'total_pages' => $total > 0 ? (int)ceil($total / $limit) : 0,
                ],
            ], 'Employees list retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching employees: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/employees/{id}
     * Single employee profile view (Self or Admin)
     */
    public function show(array $params): void
    {
        $currentUser = Auth::requireActiveUser();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        // Access check: Admin or Self
        $isAdmin = strtolower($currentUser['role'] ?? '') === 'admin';
        $isSelf = (int)$currentUser['id'] === $id;

        if (!$isAdmin && !$isSelf) {
            Response::jsonError('Access forbidden: you can only view your own profile.', 403);
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name, d.code AS department_code,
                    u.designation, u.manager_id, m.full_name AS manager_name,
                    u.joining_date, u.avatar_url, u.address,
                    u.emergency_contact_name, u.emergency_contact_phone, u.emergency_contact_relation,
                    u.pending_edits, u.created_at, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                LEFT JOIN users m ON u.manager_id = m.id
                WHERE u.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $id]);
            $employee = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                Response::jsonError('Employee profile not found.', 404);
            }

            unset($employee['password_hash']);

            if (!empty($employee['pending_edits']) && is_string($employee['pending_edits'])) {
                $employee['pending_edits'] = json_decode($employee['pending_edits'], true);
            }

            Response::jsonSuccess([
                'employee' => $employee,
            ], 'Employee profile retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching employee profile: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/{id}
     * Admin direct update of employee details
     */
    public function update(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        $data = $this->getRequestData();

        try {
            $pdo = Database::getConnection();

            // Verify user exists
            $checkStmt = $pdo->prepare("SELECT id, email, full_name FROM users WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existingUser = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existingUser) {
                Response::jsonError('Employee not found.', 404);
            }

            $allowedFields = [
                'full_name', 'phone', 'department_id', 'designation',
                'manager_id', 'role', 'joining_date', 'address',
                'emergency_contact_name', 'emergency_contact_phone',
                'emergency_contact_relation', 'status', 'avatar_url'
            ];

            $updateFields = [];
            $bindParams = [':id' => $id];

            foreach ($allowedFields as $field) {
                if (array_key_exists($field, $data)) {
                    $val = $data[$field];

                    if ($field === 'role' && !in_array(strtolower((string)$val), ['admin', 'employee'], true)) {
                        Response::jsonError("Invalid role '{$val}'. Must be 'admin' or 'employee'.", 400);
                    }
                    if ($field === 'status' && !in_array(strtolower((string)$val), ['pending', 'active', 'inactive', 'rejected'], true)) {
                        Response::jsonError("Invalid status '{$val}'.", 400);
                    }
                    if (($field === 'department_id' || $field === 'manager_id') && $val !== null && $val !== '') {
                        $val = (int)$val;
                    } elseif (($field === 'department_id' || $field === 'manager_id') && ($val === null || $val === '')) {
                        $val = null;
                    }

                    $updateFields[] = "`{$field}` = :{$field}";
                    $bindParams[":{$field}"] = $val;
                }
            }

            if (empty($updateFields)) {
                Response::jsonError('No valid update fields provided.', 400);
            }

            $sql = "UPDATE users SET " . implode(', ', $updateFields) . ", updated_at = NOW() WHERE id = :id";
            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($bindParams);

            // Audit log
            Audit::logAction($admin['id'], 'UPDATE_EMPLOYEE', 'users', $id, $data);

            // Return updated user
            $fetchStmt = $pdo->prepare("
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name, d.code AS department_code,
                    u.designation, u.manager_id, m.full_name AS manager_name,
                    u.joining_date, u.avatar_url, u.address,
                    u.emergency_contact_name, u.emergency_contact_phone, u.emergency_contact_relation,
                    u.pending_edits, u.created_at, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                LEFT JOIN users m ON u.manager_id = m.id
                WHERE u.id = :id LIMIT 1
            ");
            $fetchStmt->execute([':id' => $id]);
            $updatedEmployee = $fetchStmt->fetch(PDO::FETCH_ASSOC);
            unset($updatedEmployee['password_hash']);

            Response::jsonSuccess([
                'employee' => $updatedEmployee,
            ], 'Employee updated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error updating employee: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/{id}/deactivate
     * Deactivate employee account (Admin only)
     */
    public function deactivate(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $user = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                Response::jsonError('Employee not found.', 404);
            }

            $updateStmt = $pdo->prepare("UPDATE users SET status = 'inactive', updated_at = NOW() WHERE id = :id");
            $updateStmt->execute([':id' => $id]);

            Audit::logAction($admin['id'], 'DEACTIVATE_EMPLOYEE', 'users', $id, "Deactivated employee {$user['full_name']} ({$user['email']})");

            Notify::notify(
                $id,
                'Account Deactivated',
                'Your employee account has been deactivated by an administrator.',
                'WARNING'
            );

            Response::jsonSuccess([
                'id'     => $id,
                'status' => 'inactive',
            ], 'Employee deactivated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error deactivating employee: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/me
     * Employee self-service edit request (stored in pending_edits column)
     */
    public function requestSelfEdit(): void
    {
        $currentUser = Auth::requireActiveUser();
        $userId = (int)$currentUser['id'];

        $data = $this->getRequestData();

        $allowedKeys = [
            'phone', 'address', 'avatar_url',
            'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation'
        ];

        $pendingEdits = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $data)) {
                $pendingEdits[$key] = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
            }
        }

        if (empty($pendingEdits)) {
            Response::jsonError('No valid editable fields provided (allowed: phone, address, avatar_url, emergency contacts).', 400);
        }

        try {
            $pdo = Database::getConnection();

            $updateStmt = $pdo->prepare("
                UPDATE users 
                SET pending_edits = :pending_edits, updated_at = NOW() 
                WHERE id = :id
            ");

            $jsonEdits = json_encode($pendingEdits, JSON_UNESCAPED_UNICODE);
            $updateStmt->execute([
                ':pending_edits' => $jsonEdits,
                ':id'            => $userId,
            ]);

            // Notify all admins
            $this->notifyAdmins(
                'Profile Edit Request',
                "Employee '{$currentUser['full_name']}' submitted profile edits for review.",
                'INFO',
                '/admin-employees.html'
            );

            // Audit log
            Audit::logAction($userId, 'REQUEST_SELF_EDIT', 'users', $userId, $pendingEdits);

            Response::jsonSuccess([
                'pending_edits' => $pendingEdits,
            ], 'Profile update request submitted for administrator review.');

        } catch (PDOException $e) {
            Response::jsonError('Database error submitting profile edit request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/employees/{id}/approve-edit
     * Admin approves or rejects employee self-service edits
     */
    public function approveEdit(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid employee ID.', 400);
        }

        $data = $this->getRequestData();
        // approve defaults to true if not specified or boolean true
        $approve = true;
        if (array_key_exists('approve', $data)) {
            $approve = filter_var($data['approve'], FILTER_VALIDATE_BOOLEAN);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, full_name, email, pending_edits FROM users WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $employee = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                Response::jsonError('Employee not found.', 404);
            }

            if (empty($employee['pending_edits'])) {
                Response::jsonError('No pending profile edits found for this employee.', 400);
            }

            $pendingEdits = json_decode($employee['pending_edits'], true);
            if (!is_array($pendingEdits)) {
                $pendingEdits = [];
            }

            if ($approve) {
                // Apply the pending edits
                $allowedKeys = [
                    'phone', 'address', 'avatar_url',
                    'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation'
                ];

                $updateFields = [];
                $bindParams = [':id' => $id];

                foreach ($allowedKeys as $key) {
                    if (array_key_exists($key, $pendingEdits)) {
                        $updateFields[] = "`{$key}` = :{$key}";
                        $bindParams[":{$key}"] = $pendingEdits[$key];
                    }
                }

                $updateFields[] = "`pending_edits` = NULL";
                $sql = "UPDATE users SET " . implode(', ', $updateFields) . ", updated_at = NOW() WHERE id = :id";

                $applyStmt = $pdo->prepare($sql);
                $applyStmt->execute($bindParams);

                Audit::logAction($admin['id'], 'APPROVE_PROFILE_EDIT', 'users', $id, $pendingEdits);

                Notify::notify(
                    $id,
                    'Profile Updates Approved',
                    'Your profile update request has been approved and applied.',
                    'SUCCESS'
                );

                Response::jsonSuccess([
                    'id'            => $id,
                    'applied_edits' => $pendingEdits,
                ], 'Employee profile edits approved and applied successfully');

            } else {
                // Discard the pending edits
                $discardStmt = $pdo->prepare("UPDATE users SET pending_edits = NULL, updated_at = NOW() WHERE id = :id");
                $discardStmt->execute([':id' => $id]);

                Audit::logAction($admin['id'], 'REJECT_PROFILE_EDIT', 'users', $id, "Rejected pending profile edits for user {$id}");

                Notify::notify(
                    $id,
                    'Profile Updates Rejected',
                    'Your profile update request was reviewed and rejected by an administrator.',
                    'WARNING'
                );

                Response::jsonSuccess([
                    'id'            => $id,
                    'pending_edits' => null,
                ], 'Employee profile edits rejected and cleared');
            }

        } catch (PDOException $e) {
            Response::jsonError('Database error processing profile edits: ' . $e->getMessage(), 500);
        }
    }
}
