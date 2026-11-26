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
use DateTime;

class LeaveController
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
     * GET /api/leaves/types
     * List all leave types
     */
    public function getTypes(): void
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("SELECT id, name, annual_quota, created_at FROM leave_types ORDER BY id ASC");
            $types = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'leave_types' => $types,
                'types'       => $types,
                'policies'    => $types,
            ], 'Leave types retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving leave types: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/leaves/types
     * Create a new leave type (Admin only)
     */
    public function createType(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $name = trim($data['name'] ?? '');
        $annualQuota = isset($data['annual_quota']) ? (int)$data['annual_quota'] : 0;

        if (empty($name)) {
            Response::jsonError('Leave type name is required.', 400);
        }
        if ($annualQuota <= 0) {
            Response::jsonError('Annual quota must be a positive integer.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id FROM leave_types WHERE name = :name LIMIT 1");
            $checkStmt->execute([':name' => $name]);
            if ($checkStmt->fetch()) {
                Response::jsonError("Leave type '{$name}' already exists.", 400);
            }

            $stmt = $pdo->prepare("
                INSERT INTO leave_types (name, annual_quota, created_at)
                VALUES (:name, :quota, NOW())
            ");
            $stmt->execute([':name' => $name, ':quota' => $annualQuota]);
            $typeId = (int)$pdo->lastInsertId();

            Audit::logAction($admin['id'], 'CREATE_LEAVE_TYPE', 'leave_types', $typeId, [
                'name'         => $name,
                'annual_quota' => $annualQuota,
            ]);

            Response::jsonSuccess([
                'leave_type' => [
                    'id'           => $typeId,
                    'name'         => $name,
                    'annual_quota' => $annualQuota,
                ]
            ], 'Leave type created successfully', 201);

        } catch (PDOException $e) {
            Response::jsonError('Database error creating leave type: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/leaves
     * Employee apply for leave
     */
    public function apply(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];

        $data = $this->getRequestData();

        $leaveTypeId = !empty($data['leave_type_id']) ? (int)$data['leave_type_id'] : 0;
        $startDateStr = trim($data['start_date'] ?? '');
        $endDateStr = trim($data['end_date'] ?? '');
        $reason = trim($data['reason'] ?? '');

        $errors = [];
        if ($leaveTypeId <= 0) $errors['leave_type_id'] = 'Leave type is required.';
        if (empty($startDateStr)) $errors['start_date'] = 'Start date is required.';
        if (empty($endDateStr)) $errors['end_date'] = 'End date is required.';
        if (empty($reason)) $errors['reason'] = 'Reason for leave is required.';

        if (!empty($errors)) {
            Response::jsonError('Validation failed', 400, $errors);
        }

        try {
            $startDate = new DateTime($startDateStr);
            $endDate = new DateTime($endDateStr);
        } catch (\Exception $e) {
            Response::jsonError('Invalid date format. Use YYYY-MM-DD.', 400);
        }

        if ($startDate > $endDate) {
            Response::jsonError('Start date cannot be after end date.', 400);
        }

        $requestedDays = (int)$startDate->diff($endDate)->days + 1;
        $year = (int)$startDate->format('Y');

        try {
            $pdo = Database::getConnection();

            // Verify leave type exists
            $typeStmt = $pdo->prepare("SELECT id, name, annual_quota FROM leave_types WHERE id = :id LIMIT 1");
            $typeStmt->execute([':id' => $leaveTypeId]);
            $leaveType = $typeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$leaveType) {
                Response::jsonError('Leave type not found.', 404);
            }

            // Check or auto-provision leave balance for this year
            $balStmt = $pdo->prepare("
                SELECT id, used, remaining 
                FROM leave_balances 
                WHERE employee_id = :emp_id AND leave_type_id = :type_id AND year = :year 
                LIMIT 1
            ");
            $balStmt->execute([':emp_id' => $employeeId, ':type_id' => $leaveTypeId, ':year' => $year]);
            $balance = $balStmt->fetch(PDO::FETCH_ASSOC);

            if (!$balance) {
                $quota = (int)$leaveType['annual_quota'];
                $initStmt = $pdo->prepare("
                    INSERT INTO leave_balances (employee_id, leave_type_id, year, used, remaining, created_at, updated_at)
                    VALUES (:emp_id, :type_id, :year, 0, :remaining, NOW(), NOW())
                ");
                $initStmt->execute([
                    ':emp_id'    => $employeeId,
                    ':type_id'   => $leaveTypeId,
                    ':year'      => $year,
                    ':remaining' => $quota,
                ]);
                $balance = [
                    'id'        => (int)$pdo->lastInsertId(),
                    'used'      => 0,
                    'remaining' => $quota,
                ];
            }

            // Check remaining days
            $remaining = (int)$balance['remaining'];
            if ($requestedDays > $remaining) {
                Response::jsonError("Insufficient leave balance. You requested {$requestedDays} day(s) but have only {$remaining} day(s) remaining for {$leaveType['name']} in {$year}.", 400, [
                    'requested_days' => $requestedDays,
                    'remaining_days' => $remaining,
                ]);
            }

            // Handle file attachment if uploaded
            $attachmentUrl = null;
            if (!empty($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
                $uploadDir = dirname(__DIR__, 2) . '/uploads/documents';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                $ext = pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION);
                $filename = 'leave_' . $employeeId . '_' . uniqid() . '.' . $ext;
                $target = $uploadDir . '/' . $filename;

                if (move_uploaded_file($_FILES['attachment']['tmp_name'], $target)) {
                    $attachmentUrl = '/uploads/documents/' . $filename;
                }
            }

            // Insert leave request
            $reqStmt = $pdo->prepare("
                INSERT INTO leave_requests (
                    employee_id, leave_type_id, start_date, end_date,
                    reason, attachment_url, status, created_at
                ) VALUES (
                    :emp_id, :type_id, :start_date, :end_date,
                    :reason, :attachment_url, 'pending', NOW()
                )
            ");

            $reqStmt->execute([
                ':emp_id'         => $employeeId,
                ':type_id'        => $leaveTypeId,
                ':start_date'     => $startDate->format('Y-m-d'),
                ':end_date'       => $endDate->format('Y-m-d'),
                ':reason'         => $reason,
                ':attachment_url' => $attachmentUrl,
            ]);

            $leaveId = (int)$pdo->lastInsertId();

            // Notify all admins
            $this->notifyAdmins(
                'New Leave Application',
                "Employee '{$currentUser['full_name']}' requested {$requestedDays} day(s) of {$leaveType['name']} ({$startDateStr} to {$endDateStr}).",
                'INFO',
                '/admin-leave.html'
            );

            // Real-time notification to Administrators with action details
            Realtime::emit('leave:created', [
                'leave_id'        => $leaveId,
                'employee_id'     => $employeeId,
                'employee_name'   => $currentUser['full_name'],
                'leave_type_name' => $leaveType['name'],
                'requested_days'  => $requestedDays,
                'start_date'      => $startDateStr,
                'end_date'        => $endDateStr,
                'title'           => '🔔 New Leave Request',
                'message'         => "{$currentUser['full_name']} submitted a leave request ({$requestedDays} days: {$startDateStr} to {$endDateStr}).",
                'type'            => 'INFO',
                'link'            => '/admin-leave.html',
                'action'          => 'review_leave',
            ], 'admin');

            // Audit log
            Audit::logAction($employeeId, 'APPLY_LEAVE', 'leave_requests', $leaveId, [
                'leave_type'     => $leaveType['name'],
                'requested_days' => $requestedDays,
                'start_date'     => $startDateStr,
                'end_date'       => $endDateStr,
            ]);

            $fetchStmt = $pdo->prepare("
                SELECT 
                    lr.id, lr.employee_id, lr.leave_type_id, lt.name AS leave_type_name,
                    lr.start_date, lr.end_date, lr.reason, lr.attachment_url, lr.status, lr.created_at
                FROM leave_requests lr
                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                WHERE lr.id = :id
            ");
            $fetchStmt->execute([':id' => $leaveId]);
            $createdLeave = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'leave_request'  => $createdLeave,
                'requested_days' => $requestedDays,
            ], 'Leave request submitted successfully', 201);

        } catch (PDOException $e) {
            Response::jsonError('Database error applying for leave: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/leaves/me
     * Employee's own leave requests and balances
     */
    public function myLeaves(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');

        try {
            $pdo = Database::getConnection();

            // Auto-provision any missing leave balances for all active leave types
            $typesStmt = $pdo->query("SELECT id, name, annual_quota FROM leave_types");
            $allTypes = $typesStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($allTypes as $type) {
                $checkStmt = $pdo->prepare("SELECT id FROM leave_balances WHERE employee_id = :emp_id AND leave_type_id = :type_id AND year = :year LIMIT 1");
                $checkStmt->execute([':emp_id' => $employeeId, ':type_id' => $type['id'], ':year' => $year]);
                if (!$checkStmt->fetch()) {
                    $insBal = $pdo->prepare("
                        INSERT INTO leave_balances (employee_id, leave_type_id, year, used, remaining, created_at, updated_at)
                        VALUES (:emp_id, :type_id, :year, 0, :remaining, NOW(), NOW())
                    ");
                    $insBal->execute([
                        ':emp_id'    => $employeeId,
                        ':type_id'   => $type['id'],
                        ':year'      => $year,
                        ':remaining' => (int)$type['annual_quota'],
                    ]);
                }
            }

            // Fetch balances
            $balStmt = $pdo->prepare("
                SELECT 
                    lb.id, lb.leave_type_id, lt.name AS leave_type_name,
                    lt.annual_quota, lb.used, lb.remaining, lb.year
                FROM leave_balances lb
                INNER JOIN leave_types lt ON lt.id = lb.leave_type_id
                WHERE lb.employee_id = :emp_id AND lb.year = :year
                ORDER BY lt.id ASC
            ");
            $balStmt->execute([':emp_id' => $employeeId, ':year' => $year]);
            $balances = $balStmt->fetchAll(PDO::FETCH_ASSOC);

            // Fetch leave requests
            $reqStmt = $pdo->prepare("
                SELECT 
                    lr.id, lr.leave_type_id, lt.name AS leave_type_name,
                    lr.start_date, lr.end_date, lr.reason, lr.attachment_url,
                    lr.status, lr.admin_comment, lr.created_at,
                    DATEDIFF(lr.end_date, lr.start_date) + 1 AS days_count,
                    admin.full_name AS reviewed_by_name
                FROM leave_requests lr
                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                LEFT JOIN users admin ON admin.id = lr.reviewed_by
                WHERE lr.employee_id = :emp_id
                ORDER BY lr.id DESC
            ");
            $reqStmt->execute([':emp_id' => $employeeId]);
            $requests = $reqStmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'balances' => $balances,
                'requests' => $requests,
                'year'     => $year,
            ], 'Personal leaves retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving leaves: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/leaves
     * Admin leave oversight with filters and pagination
     */
    public function index(): void
    {
        Auth::requireRole('admin');

        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
        $startDate = !empty($_GET['start_date']) ? trim($_GET['start_date']) : null;
        $endDate = !empty($_GET['end_date']) ? trim($_GET['end_date']) : null;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        try {
            $pdo = Database::getConnection();

            $whereClauses = ['1=1'];
            $params = [];

            if ($status && in_array($status, ['pending', 'approved', 'rejected'], true)) {
                $whereClauses[] = 'lr.status = :status';
                $params[':status'] = $status;
            }
            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }
            if ($startDate) {
                $whereClauses[] = 'lr.start_date >= :start_date';
                $params[':start_date'] = $startDate;
            }
            if ($endDate) {
                $whereClauses[] = 'lr.end_date <= :end_date';
                $params[':end_date'] = $endDate;
            }

            $whereSql = implode(' AND ', $whereClauses);

            // Count total
            $countStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM leave_requests lr
                INNER JOIN users u ON u.id = lr.employee_id
                WHERE {$whereSql}
            ");
            foreach ($params as $k => $v) {
                $countStmt->bindValue($k, $v);
            }
            $countStmt->execute();
            $total = (int)$countStmt->fetchColumn();

            // Fetch records
            $query = "
                SELECT 
                    lr.id, lr.employee_id, u.full_name AS employee_name, u.email AS employee_email,
                    u.designation, d.name AS department_name,
                    lr.leave_type_id, lt.name AS leave_type_name,
                    lr.start_date, lr.end_date, lr.reason, lr.attachment_url,
                    lr.status, lr.admin_comment, lr.created_at,
                    DATEDIFF(lr.end_date, lr.start_date) + 1 AS days_count,
                    admin.full_name AS reviewed_by_name
                FROM leave_requests lr
                INNER JOIN users u ON u.id = lr.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                LEFT JOIN users admin ON admin.id = lr.reviewed_by
                WHERE {$whereSql}
                ORDER BY lr.id DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($query);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $leaves = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'leaves'     => $leaves,
                'pagination' => [
                    'total'       => $total,
                    'page'        => $page,
                    'limit'       => $limit,
                    'total_pages' => $total > 0 ? (int)ceil($total / $limit) : 0,
                ]
            ], 'Leave requests retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error fetching leaves: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/leaves/{id}/approve
     * Approve leave request and deduct balance in transaction (Admin only)
     */
    public function approve(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid leave request ID.', 400);
        }

        $data = $this->getRequestData();
        $adminComment = isset($data['admin_comment']) ? trim($data['admin_comment']) : null;

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("
                SELECT lr.*, lt.name AS leave_type_name 
                FROM leave_requests lr
                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                WHERE lr.id = :id 
                LIMIT 1
            ");
            $checkStmt->execute([':id' => $id]);
            $request = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$request) {
                Response::jsonError('Leave request not found.', 404);
            }

            if ($request['status'] !== 'pending') {
                Response::jsonError("Only pending leave requests can be approved. This request is already '{$request['status']}'.", 400);
            }

            $startDate = new DateTime($request['start_date']);
            $endDate = new DateTime($request['end_date']);
            $days = (int)$startDate->diff($endDate)->days + 1;
            $year = (int)$startDate->format('Y');

            $pdo->beginTransaction();

            // Ensure leave balance exists or insert
            $balStmt = $pdo->prepare("
                SELECT id, used, remaining 
                FROM leave_balances 
                WHERE employee_id = :emp_id AND leave_type_id = :type_id AND year = :year
                FOR UPDATE
            ");
            $balStmt->execute([
                ':emp_id'  => $request['employee_id'],
                ':type_id' => $request['leave_type_id'],
                ':year'    => $year
            ]);
            $balance = $balStmt->fetch(PDO::FETCH_ASSOC);

            if (!$balance) {
                $typeStmt = $pdo->prepare("SELECT annual_quota FROM leave_types WHERE id = :id");
                $typeStmt->execute([':id' => $request['leave_type_id']]);
                $quota = (int)$typeStmt->fetchColumn() ?: 12;

                $insBal = $pdo->prepare("
                    INSERT INTO leave_balances (employee_id, leave_type_id, year, used, remaining, created_at, updated_at)
                    VALUES (:emp_id, :type_id, :year, 0, :remaining, NOW(), NOW())
                ");
                $insBal->execute([
                    ':emp_id'    => $request['employee_id'],
                    ':type_id'   => $request['leave_type_id'],
                    ':year'      => $year,
                    ':remaining' => $quota,
                ]);
            }

            // Deduct balance: used += days, remaining -= days (using distinct param names for PDO)
            $deductStmt = $pdo->prepare("
                UPDATE leave_balances 
                SET used = used + :days_used, remaining = remaining - :days_rem, updated_at = NOW()
                WHERE employee_id = :emp_id AND leave_type_id = :type_id AND year = :year
            ");
            $deductStmt->execute([
                ':days_used' => $days,
                ':days_rem'  => $days,
                ':emp_id'    => $request['employee_id'],
                ':type_id'   => $request['leave_type_id'],
                ':year'      => $year,
            ]);

            // Update leave request status
            $updStmt = $pdo->prepare("
                UPDATE leave_requests 
                SET status = 'approved', reviewed_by = :admin_id, admin_comment = :comment 
                WHERE id = :id
            ");
            $updStmt->execute([
                ':admin_id' => (int)$admin['id'],
                ':comment'  => $adminComment,
                ':id'       => $id,
            ]);

            $pdo->commit();

            // Notify employee
            Notify::notify(
                (int)$request['employee_id'],
                'Leave Request Approved',
                "Your leave request for {$days} day(s) ({$request['start_date']} to {$request['end_date']}) has been approved.",
                'SUCCESS',
                '/employee-leave.html'
            );

            // Real-time event to Employee
            Realtime::emit('leave:approved', [
                'leave_id'       => $id,
                'employee_id'    => (int)$request['employee_id'],
                'days'           => $days,
                'start_date'     => $request['start_date'],
                'end_date'       => $request['end_date'],
                'title'          => '🎉 Leave Request Approved',
                'message'        => "Your leave request for {$days} day(s) ({$request['start_date']} to {$request['end_date']}) has been approved.",
                'type'           => 'SUCCESS',
                'link'           => '/employee-leave.html',
            ], 'all', (int)$request['employee_id']);

            // Real-time update for Admin leave queue and dashboard stats
            Realtime::emit('leave:updated', [
                'leave_id' => $id,
                'status'   => 'approved',
            ], 'admin');

            // Audit log
            Audit::logAction($admin['id'], 'APPROVE_LEAVE', 'leave_requests', $id, [
                'employee_id' => $request['employee_id'],
                'days'        => $days,
                'comment'     => $adminComment,
            ]);

            Response::jsonSuccess([
                'id'            => $id,
                'status'        => 'approved',
                'deducted_days' => $days,
            ], 'Leave request approved successfully');

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::jsonError('Database error approving leave: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/leaves/{id}/reject
     * Reject leave request (Admin only)
     */
    public function reject(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid leave request ID.', 400);
        }

        $data = $this->getRequestData();
        $adminComment = isset($data['admin_comment']) ? trim($data['admin_comment']) : null;

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT * FROM leave_requests WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $request = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$request) {
                Response::jsonError('Leave request not found.', 404);
            }

            if ($request['status'] !== 'pending') {
                Response::jsonError("Only pending leave requests can be rejected. This request is already '{$request['status']}'.", 400);
            }

            $updStmt = $pdo->prepare("
                UPDATE leave_requests 
                SET status = 'rejected', reviewed_by = :admin_id, admin_comment = :comment 
                WHERE id = :id
            ");
            $updStmt->execute([
                ':admin_id' => (int)$admin['id'],
                ':comment'  => $adminComment,
                ':id'       => $id,
            ]);

            Notify::notify(
                (int)$request['employee_id'],
                'Leave Request Rejected',
                "Your leave request for {$request['start_date']} to {$request['end_date']} was rejected.",
                'WARNING',
                '/employee-leave.html'
            );

            // Real-time event to Employee
            Realtime::emit('leave:rejected', [
                'leave_id'       => $id,
                'employee_id'    => (int)$request['employee_id'],
                'start_date'     => $request['start_date'],
                'end_date'       => $request['end_date'],
                'title'          => '⚠️ Leave Request Rejected',
                'message'        => "Your leave request for {$request['start_date']} to {$request['end_date']} was rejected.",
                'type'           => 'WARNING',
                'link'           => '/employee-leave.html',
            ], 'all', (int)$request['employee_id']);

            // Real-time update for Admin leave queue and dashboard stats
            Realtime::emit('leave:updated', [
                'leave_id' => $id,
                'status'   => 'rejected',
            ], 'admin');

            Audit::logAction($admin['id'], 'REJECT_LEAVE', 'leave_requests', $id, [
                'employee_id' => $request['employee_id'],
                'comment'     => $adminComment,
            ]);

            Response::jsonSuccess([
                'id'     => $id,
                'status' => 'rejected',
            ], 'Leave request rejected successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error rejecting leave: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/leaves/calendar
     * Team-wide approved leave calendar entries
     */
    public function calendar(): void
    {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->query("
                SELECT 
                    lr.id, lr.employee_id, u.full_name AS employee_name,
                    d.name AS department_name, lt.name AS leave_type_name,
                    lr.start_date, lr.end_date, lr.reason,
                    DATEDIFF(lr.end_date, lr.start_date) + 1 AS days_count
                FROM leave_requests lr
                INNER JOIN users u ON u.id = lr.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                WHERE lr.status = 'approved'
                ORDER BY lr.start_date ASC
            ");
            $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'events' => $events,
                'total'  => count($events),
            ], 'Leave calendar events retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving leave calendar: ' . $e->getMessage(), 500);
        }
    }
}
