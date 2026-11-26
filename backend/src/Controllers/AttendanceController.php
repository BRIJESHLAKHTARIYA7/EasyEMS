<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
use App\Utils\AttendanceCalculator;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;
use PDOException;

class AttendanceController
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
     * GET /api/attendance/policy
     * Retrieve active attendance policy
     */
    public function getPolicy(): void
    {
        $policy = AttendanceCalculator::getPolicy();
        Response::jsonSuccess([
            'policy' => $policy,
        ], 'Attendance policy retrieved successfully');
    }

    /**
     * PUT /api/attendance/policy
     * Update attendance policy (Admin only)
     */
    public function updatePolicy(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $success = AttendanceCalculator::updatePolicy($data);

        if (!$success) {
            Response::jsonError('Failed to update attendance policy.', 500);
        }

        $newPolicy = AttendanceCalculator::getPolicy();

        Audit::logAction($admin['id'], 'UPDATE_ATTENDANCE_POLICY', 'attendance_policies', $newPolicy['id'], $data);

        Realtime::emit('policy:updated', [
            'policy' => $newPolicy,
            'title'  => '⚙️ Attendance Policy Updated',
            'message'=> 'Admin updated company working hours and attendance policy rules.',
            'type'   => 'INFO',
        ], 'all');

        Response::jsonSuccess([
            'policy' => $newPolicy,
        ], 'Attendance policy updated successfully');
    }

    /**
     * POST /api/attendance/check-in
     * Employee check-in for today
     */
    public function checkIn(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $today = date('Y-m-d');
        $now = date('Y-m-d H:i:s');

        try {
            $pdo = Database::getConnection();

            // Check if record exists for today
            $stmt = $pdo->prepare("SELECT id, check_in, check_out, status FROM attendance WHERE employee_id = :emp_id AND date = :date LIMIT 1");
            $stmt->execute([':emp_id' => $employeeId, ':date' => $today]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing && !empty($existing['check_in'])) {
                Response::jsonError('You have already checked in today.', 400, [
                    'check_in' => $existing['check_in'],
                ]);
            }

            // Evaluate check-in through AttendanceCalculator
            $eval = AttendanceCalculator::evaluateAttendance($now, null, $today, $existing['status'] ?? null, $employeeId);

            if ($existing) {
                // Record exists without check-in (e.g. absent/leave), update it
                $updateStmt = $pdo->prepare("
                    UPDATE attendance 
                    SET check_in = :check_in,
                        status = :status,
                        late_minutes = :late_minutes,
                        reason = :reason,
                        updated_at = NOW() 
                    WHERE id = :id
                ");
                $updateStmt->execute([
                    ':check_in'     => $now,
                    ':status'       => $eval['status'],
                    ':late_minutes' => $eval['late_minutes'],
                    ':reason'       => $eval['reason'],
                    ':id'           => $existing['id'],
                ]);
                $attendanceId = (int)$existing['id'];
            } else {
                // Insert new record
                $insertStmt = $pdo->prepare("
                    INSERT INTO attendance (
                        employee_id, date, check_in, status, late_minutes, reason, created_at, updated_at
                    ) VALUES (
                        :emp_id, :date, :check_in, :status, :late_minutes, :reason, NOW(), NOW()
                    )
                    ON DUPLICATE KEY UPDATE 
                        check_in = VALUES(check_in),
                        status = VALUES(status),
                        late_minutes = VALUES(late_minutes),
                        reason = VALUES(reason),
                        updated_at = NOW()
                ");
                $insertStmt->execute([
                    ':emp_id'       => $employeeId,
                    ':date'         => $today,
                    ':check_in'     => $now,
                    ':status'       => $eval['status'],
                    ':late_minutes' => $eval['late_minutes'],
                    ':reason'       => $eval['reason'],
                ]);
                $attendanceId = (int)$pdo->lastInsertId();
            }

            $fetchStmt = $pdo->prepare("
                SELECT id, employee_id, date, check_in, check_out, total_hours, effective_hours,
                       late_minutes, early_checkout_minutes, overtime_hours, status, reason, note 
                FROM attendance WHERE id = :id
            ");
            $fetchStmt->execute([':id' => $attendanceId]);
            $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Audit::logAction($employeeId, 'CHECK_IN', 'attendance', $attendanceId, "Employee checked in on {$today}");

            // Emit Real-time check-in event to Admins and update UI live
            $lateInfo = $eval['late_minutes'] > 15 ? " ({$eval['late_minutes']}m late)" : "";
            Realtime::emit('attendance:checkin', [
                'attendance_id' => $attendanceId,
                'employee_id'   => $employeeId,
                'employee_name' => $currentUser['full_name'],
                'check_in'      => $now,
                'status'        => $eval['status'],
                'late_minutes'  => $eval['late_minutes'],
                'reason'        => $eval['reason'],
                'title'         => '⏱️ Employee Checked In',
                'message'       => "{$currentUser['full_name']} checked in at " . date('h:i A', strtotime($now)) . "{$lateInfo}.",
                'type'          => 'INFO',
                'link'          => '/admin-attendance.html',
                'action'        => 'view_attendance',
            ], 'admin');

            Response::jsonSuccess([
                'attendance' => $record,
            ], 'Check-in recorded successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error during check-in: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/attendance/check-out
     * Employee check-out for today with dynamic working-hours & half-day evaluation
     */
    public function checkOut(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $today = date('Y-m-d');
        $now = date('Y-m-d H:i:s');

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("SELECT * FROM attendance WHERE employee_id = :emp_id AND date = :date LIMIT 1");
            $stmt->execute([':emp_id' => $employeeId, ':date' => $today]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing || empty($existing['check_in'])) {
                Response::jsonError('Cannot check out before checking in.', 400);
            }

            if (!empty($existing['check_out'])) {
                Response::jsonError('You have already checked out today.', 400, [
                    'check_out' => $existing['check_out'],
                ]);
            }

            // Central attendance policy calculation
            $eval = AttendanceCalculator::evaluateAttendance(
                $existing['check_in'],
                $now,
                $today,
                $existing['status'],
                $employeeId
            );

            $updateStmt = $pdo->prepare("
                UPDATE attendance SET 
                    check_out = :check_out,
                    total_hours = :total_hours,
                    effective_hours = :effective_hours,
                    late_minutes = :late_minutes,
                    early_checkout_minutes = :early_checkout_minutes,
                    overtime_hours = :overtime_hours,
                    status = :status,
                    reason = :reason,
                    updated_at = NOW() 
                WHERE id = :id
            ");
            $updateStmt->execute([
                ':check_out'               => $now,
                ':total_hours'             => $eval['total_hours'],
                ':effective_hours'         => $eval['effective_hours'],
                ':late_minutes'            => $eval['late_minutes'],
                ':early_checkout_minutes'  => $eval['early_checkout_minutes'],
                ':overtime_hours'          => $eval['overtime_hours'],
                ':status'                  => $eval['status'],
                ':reason'                  => $eval['reason'],
                ':id'                      => $existing['id'],
            ]);

            $fetchStmt = $pdo->prepare("
                SELECT id, employee_id, date, check_in, check_out, total_hours, effective_hours,
                       late_minutes, early_checkout_minutes, overtime_hours, status, reason, note 
                FROM attendance WHERE id = :id
            ");
            $fetchStmt->execute([':id' => $existing['id']]);
            $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Audit::logAction($employeeId, 'CHECK_OUT', 'attendance', $existing['id'], "Employee checked out on {$today}. Status: {$eval['status']}. Effective work: {$eval['effective_hours']}h.");

            // Emit Real-time checkout event to Admins and update UI live
            $statusLabel = strtoupper($eval['status']);
            Realtime::emit('attendance:checkout', [
                'attendance_id'          => (int)$existing['id'],
                'employee_id'            => $employeeId,
                'employee_name'          => $currentUser['full_name'],
                'check_out'              => $now,
                'total_hours'            => $eval['total_hours'],
                'effective_hours'        => $eval['effective_hours'],
                'overtime_hours'         => $eval['overtime_hours'],
                'status'                 => $eval['status'],
                'reason'                 => $eval['reason'],
                'title'                  => '🚪 Employee Checked Out',
                'message'                => "{$currentUser['full_name']} checked out. Work: {$eval['effective_hours']}h ({$statusLabel}) - {$eval['reason']}.",
                'type'                   => 'INFO',
                'link'                   => '/admin-attendance.html',
                'action'                 => 'view_attendance',
            ], 'admin');

            Response::jsonSuccess([
                'attendance' => $record,
            ], 'Check-out recorded successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error during check-out: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/attendance/me
     * Employee's own attendance history with stats
     */
    public function myHistory(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $policy = AttendanceCalculator::getPolicy();

        $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
        $monthPrefix = sprintf('%04d-%02d%%', $year, $month);

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT id, date, check_in, check_out, total_hours, effective_hours,
                       late_minutes, early_checkout_minutes, overtime_hours, status, reason, note, created_at, updated_at
                FROM attendance
                WHERE employee_id = :emp_id AND date LIKE :prefix
                ORDER BY date DESC
            ");
            $stmt->execute([':emp_id' => $employeeId, ':prefix' => $monthPrefix]);
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Compute summary
            $stats = [
                'present'        => 0,
                'absent'         => 0,
                'half_day'       => 0,
                'leave'          => 0,
                'total_overtime' => 0.0,
                'total'          => count($records),
            ];

            foreach ($records as &$rec) {
                $status = strtolower($rec['status']);
                if ($status === 'present') $stats['present']++;
                elseif ($status === 'absent') $stats['absent']++;
                elseif ($status === 'half-day') $stats['half_day']++;
                elseif ($status === 'leave') $stats['leave']++;
                $stats['total_overtime'] += (float)($rec['overtime_hours'] ?? 0);

                $rec['scheduled_hours'] = (float)$policy['full_day_hours'];
            }

            Response::jsonSuccess([
                'records' => $records,
                'history' => $records,
                'summary' => $stats,
                'policy'  => $policy,
                'period'  => [
                    'month' => $month,
                    'year'  => $year,
                ]
            ], 'Personal attendance history retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving attendance history: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/attendance
     * Admin attendance oversight with filters and pagination
     */
    public function index(): void
    {
        Auth::requireRole('admin');
        $policy = AttendanceCalculator::getPolicy();

        $employeeId = !empty($_GET['employee_id']) ? (int)$_GET['employee_id'] : null;
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
        $date = !empty($_GET['date']) ? trim($_GET['date']) : null;
        $startDate = !empty($_GET['start_date']) ? trim($_GET['start_date']) : null;
        $endDate = !empty($_GET['end_date']) ? trim($_GET['end_date']) : null;
        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
        $offset = ($page - 1) * $limit;

        try {
            $pdo = Database::getConnection();

            $whereClauses = ['1=1'];
            $params = [];

            if ($employeeId) {
                $whereClauses[] = 'a.employee_id = :emp_id';
                $params[':emp_id'] = $employeeId;
            }
            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }
            if ($date) {
                $whereClauses[] = 'a.date = :single_date';
                $params[':single_date'] = $date;
            } else {
                if ($startDate) {
                    $whereClauses[] = 'a.date >= :start_date';
                    $params[':start_date'] = $startDate;
                }
                if ($endDate) {
                    $whereClauses[] = 'a.date <= :end_date';
                    $params[':end_date'] = $endDate;
                }
            }
            if ($status && in_array($status, ['present', 'absent', 'half-day', 'leave'], true)) {
                $whereClauses[] = 'a.status = :status';
                $params[':status'] = $status;
            }

            $whereSql = implode(' AND ', $whereClauses);

            // Count total
            $countStmt = $pdo->prepare("
                SELECT COUNT(*) 
                FROM attendance a
                INNER JOIN users u ON u.id = a.employee_id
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
                    a.id, a.employee_id, a.date, a.check_in, a.check_out,
                    a.total_hours, a.effective_hours, a.late_minutes, a.early_checkout_minutes,
                    a.overtime_hours, a.status, a.reason, a.note,
                    a.corrected_by, a.created_at, a.updated_at,
                    u.full_name AS employee_name, u.email AS employee_email, u.designation,
                    d.name AS department_name,
                    admin.full_name AS corrected_by_name
                FROM attendance a
                INNER JOIN users u ON u.id = a.employee_id
                LEFT JOIN departments d ON d.id = u.department_id
                LEFT JOIN users admin ON admin.id = a.corrected_by
                WHERE {$whereSql}
                ORDER BY a.date DESC, a.id DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($query);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($records as &$rec) {
                $rec['scheduled_hours'] = (float)$policy['full_day_hours'];
            }

            Response::jsonSuccess([
                'attendance' => $records,
                'policy'     => $policy,
                'pagination' => [
                    'total'       => $total,
                    'page'        => $page,
                    'limit'       => $limit,
                    'total_pages' => $total > 0 ? (int)ceil($total / $limit) : 0,
                ]
            ], 'Attendance records retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving attendance: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/attendance/{id}
     * Admin manual correction of an attendance entry
     */
    public function update(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid attendance record ID.', 400);
        }

        $data = $this->getRequestData();

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT * FROM attendance WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                Response::jsonError('Attendance record not found.', 404);
            }

            $checkIn = array_key_exists('check_in', $data) ? (!empty($data['check_in']) ? trim($data['check_in']) : null) : $existing['check_in'];
            $checkOut = array_key_exists('check_out', $data) ? (!empty($data['check_out']) ? trim($data['check_out']) : null) : $existing['check_out'];
            $status = isset($data['status']) ? strtolower(trim($data['status'])) : null;
            $note = array_key_exists('note', $data) ? trim($data['note']) : $existing['note'];

            // Calculate metrics if timestamps provided
            $eval = AttendanceCalculator::evaluateAttendance($checkIn, $checkOut, $existing['date'], $status, (int)$existing['employee_id']);

            $finalStatus = $status ?: $eval['status'];
            $reason = !empty($data['reason']) ? trim($data['reason']) : $eval['reason'];

            $updateStmt = $pdo->prepare("
                UPDATE attendance SET 
                    check_in = :check_in,
                    check_out = :check_out,
                    total_hours = :total_hours,
                    effective_hours = :effective_hours,
                    late_minutes = :late_minutes,
                    early_checkout_minutes = :early_checkout_minutes,
                    overtime_hours = :overtime_hours,
                    status = :status,
                    reason = :reason,
                    note = :note,
                    corrected_by = :admin_id,
                    updated_at = NOW() 
                WHERE id = :id
            ");
            $updateStmt->execute([
                ':check_in'               => $checkIn,
                ':check_out'              => $checkOut,
                ':total_hours'            => $eval['total_hours'],
                ':effective_hours'        => $eval['effective_hours'],
                ':late_minutes'            => $eval['late_minutes'],
                ':early_checkout_minutes' => $eval['early_checkout_minutes'],
                ':overtime_hours'         => $eval['overtime_hours'],
                ':status'                 => $finalStatus,
                ':reason'                 => $reason,
                ':note'                   => $note,
                ':admin_id'               => (int)$admin['id'],
                ':id'                     => $id,
            ]);

            Audit::logAction($admin['id'], 'CORRECT_ATTENDANCE', 'attendance', $id, $data);

            Realtime::emit('attendance:updated', [
                'attendance_id' => $id,
                'employee_id'   => $existing['employee_id'],
                'status'        => $finalStatus,
            ], 'admin');

            $fetchStmt = $pdo->prepare("
                SELECT 
                    a.id, a.employee_id, a.date, a.check_in, a.check_out,
                    a.total_hours, a.effective_hours, a.late_minutes, a.early_checkout_minutes,
                    a.overtime_hours, a.status, a.reason, a.note,
                    a.corrected_by, admin.full_name AS corrected_by_name, a.updated_at
                FROM attendance a
                LEFT JOIN users admin ON admin.id = a.corrected_by
                WHERE a.id = :id
            ");
            $fetchStmt->execute([':id' => $id]);
            $updated = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'attendance' => $updated,
            ], 'Attendance record updated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error updating attendance: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/attendance/report
     * Aggregated monthly summary report (Admin only)
     */
    public function report(): void
    {
        Auth::requireRole('admin');

        $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;

        $monthPrefix = sprintf('%04d-%02d%%', $year, $month);

        try {
            $pdo = Database::getConnection();

            $whereClauses = ["u.status = 'active'"];
            $params = [':month_prefix' => $monthPrefix];

            if ($departmentId) {
                $whereClauses[] = 'u.department_id = :dept_id';
                $params[':dept_id'] = $departmentId;
            }

            $whereSql = implode(' AND ', $whereClauses);

            $query = "
                SELECT 
                    u.id AS employee_id,
                    u.full_name,
                    u.email,
                    u.designation,
                    d.name AS department_name,
                    COUNT(a.id) AS total_logged_days,
                    CAST(COALESCE(SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END), 0) AS UNSIGNED) AS present_count,
                    CAST(COALESCE(SUM(CASE WHEN a.status = 'half-day' THEN 1 ELSE 0 END), 0) AS UNSIGNED) AS half_day_count,
                    CAST(COALESCE(SUM(CASE WHEN a.status = 'leave' THEN 1 ELSE 0 END), 0) AS UNSIGNED) AS leave_count,
                    CAST(COALESCE(SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END), 0) AS UNSIGNED) AS absent_count,
                    COALESCE(SUM(a.overtime_hours), 0.00) AS total_overtime_hours
                FROM users u
                LEFT JOIN departments d ON d.id = u.department_id
                LEFT JOIN attendance a ON a.employee_id = u.id AND a.date LIKE :month_prefix
                WHERE {$whereSql}
                GROUP BY u.id
                ORDER BY u.full_name ASC
            ";

            $stmt = $pdo->prepare($query);
            $stmt->execute($params);
            $report = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Compute overall totals
            $totals = [
                'total_employees' => count($report),
                'total_present'   => 0,
                'total_half_day'  => 0,
                'total_leave'     => 0,
                'total_absent'    => 0,
            ];

            foreach ($report as $r) {
                $totals['total_present']  += (int)$r['present_count'];
                $totals['total_half_day'] += (int)$r['half_day_count'];
                $totals['total_leave']    += (int)$r['leave_count'];
                $totals['total_absent']   += (int)$r['absent_count'];
            }

            Response::jsonSuccess([
                'report' => $report,
                'totals' => $totals,
                'period' => [
                    'month' => $month,
                    'year'  => $year,
                ]
            ], 'Monthly attendance report generated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error generating attendance report: ' . $e->getMessage(), 500);
        }
    }
}
