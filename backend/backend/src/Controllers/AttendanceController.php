<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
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
     * POST /api/attendance/check-in
     * Employee check-in for today
     */
    public function checkIn(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $today = date('Y-m-d');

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

            if ($existing) {
                // Record exists without check-in (e.g. absent/leave), update it
                $updateStmt = $pdo->prepare("
                    UPDATE attendance 
                    SET check_in = NOW(), status = 'present', updated_at = NOW() 
                    WHERE id = :id
                ");
                $updateStmt->execute([':id' => $existing['id']]);
                $attendanceId = (int)$existing['id'];
            } else {
                // Insert new record
                $insertStmt = $pdo->prepare("
                    INSERT INTO attendance (employee_id, date, check_in, status, created_at, updated_at)
                    VALUES (:emp_id, :date, NOW(), 'present', NOW(), NOW())
                    ON DUPLICATE KEY UPDATE check_in = VALUES(check_in), status = 'present', updated_at = NOW()
                ");
                $insertStmt->execute([
                    ':emp_id' => $employeeId,
                    ':date'   => $today,
                ]);
                $attendanceId = (int)$pdo->lastInsertId();
            }

            $fetchStmt = $pdo->prepare("SELECT id, employee_id, date, check_in, check_out, status, note FROM attendance WHERE id = :id");
            $fetchStmt->execute([':id' => $attendanceId]);
            $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Audit::logAction($employeeId, 'CHECK_IN', 'attendance', $attendanceId, "Employee checked in on {$today}");

            Response::jsonSuccess([
                'attendance' => $record,
            ], 'Check-in recorded successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error during check-in: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/attendance/check-out
     * Employee check-out for today
     */
    public function checkOut(): void
    {
        $currentUser = Auth::requireActiveUser();
        $employeeId = (int)$currentUser['id'];
        $today = date('Y-m-d');

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("SELECT id, check_in, check_out, status FROM attendance WHERE employee_id = :emp_id AND date = :date LIMIT 1");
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

            $updateStmt = $pdo->prepare("
                UPDATE attendance 
                SET check_out = NOW(), updated_at = NOW() 
                WHERE id = :id
            ");
            $updateStmt->execute([':id' => $existing['id']]);

            $fetchStmt = $pdo->prepare("SELECT id, employee_id, date, check_in, check_out, status, note FROM attendance WHERE id = :id");
            $fetchStmt->execute([':id' => $existing['id']]);
            $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Audit::logAction($employeeId, 'CHECK_OUT', 'attendance', $existing['id'], "Employee checked out on {$today}");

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

        $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
        $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
        $monthPrefix = sprintf('%04d-%02d%%', $year, $month);

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT id, date, check_in, check_out, status, note, created_at, updated_at
                FROM attendance
                WHERE employee_id = :emp_id AND date LIKE :prefix
                ORDER BY date DESC
            ");
            $stmt->execute([':emp_id' => $employeeId, ':prefix' => $monthPrefix]);
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Compute summary
            $stats = [
                'present'  => 0,
                'absent'   => 0,
                'half_day' => 0,
                'leave'    => 0,
                'total'    => count($records),
            ];

            foreach ($records as $rec) {
                $status = strtolower($rec['status']);
                if ($status === 'present') $stats['present']++;
                elseif ($status === 'absent') $stats['absent']++;
                elseif ($status === 'half-day') $stats['half_day']++;
                elseif ($status === 'leave') $stats['leave']++;
            }

            Response::jsonSuccess([
                'records' => $records,
                'summary' => $stats,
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

        $employeeId = !empty($_GET['employee_id']) ? (int)$_GET['employee_id'] : null;
        $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;
        $startDate = !empty($_GET['start_date']) ? trim($_GET['start_date']) : null;
        $endDate = !empty($_GET['end_date']) ? trim($_GET['end_date']) : null;
        $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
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
            if ($startDate) {
                $whereClauses[] = 'a.date >= :start_date';
                $params[':start_date'] = $startDate;
            }
            if ($endDate) {
                $whereClauses[] = 'a.date <= :end_date';
                $params[':end_date'] = $endDate;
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
                    a.id, a.employee_id, a.date, a.check_in, a.check_out, a.status, a.note,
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

            Response::jsonSuccess([
                'attendance' => $records,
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

            $checkStmt = $pdo->prepare("SELECT id, employee_id, date, status, check_in, check_out FROM attendance WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                Response::jsonError('Attendance record not found.', 404);
            }

            $updateFields = ["`corrected_by` = :admin_id"];
            $bindParams = [
                ':id'       => $id,
                ':admin_id' => (int)$admin['id'],
            ];

            if (isset($data['status'])) {
                $status = strtolower(trim($data['status']));
                if (!in_array($status, ['present', 'absent', 'half-day', 'leave'], true)) {
                    Response::jsonError("Invalid attendance status '{$status}'.", 400);
                }
                $updateFields[] = "`status` = :status";
                $bindParams[':status'] = $status;
            }

            if (array_key_exists('check_in', $data)) {
                $updateFields[] = "`check_in` = :check_in";
                $bindParams[':check_in'] = !empty($data['check_in']) ? trim($data['check_in']) : null;
            }

            if (array_key_exists('check_out', $data)) {
                $updateFields[] = "`check_out` = :check_out";
                $bindParams[':check_out'] = !empty($data['check_out']) ? trim($data['check_out']) : null;
            }

            if (array_key_exists('note', $data)) {
                $updateFields[] = "`note` = :note";
                $bindParams[':note'] = !empty($data['note']) ? trim($data['note']) : null;
            }

            $sql = "UPDATE attendance SET " . implode(', ', $updateFields) . ", updated_at = NOW() WHERE id = :id";
            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($bindParams);

            Audit::logAction($admin['id'], 'CORRECT_ATTENDANCE', 'attendance', $id, $data);

            $fetchStmt = $pdo->prepare("
                SELECT 
                    a.id, a.employee_id, a.date, a.check_in, a.check_out, a.status, a.note,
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
                    CAST(COALESCE(SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END), 0) AS UNSIGNED) AS absent_count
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
