<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Middleware\Auth;
use PDO;
use Exception;

class ReportController
{
    /**
     * GET /api/reports/headcount-trend (Admin only)
     * Groups employee joins by year and month using native SQL aggregation
     */
    public function headcountTrend(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $sql = "
                SELECT 
                    YEAR(created_at) AS year,
                    MONTH(created_at) AS month,
                    COUNT(*) AS count
                FROM users 
                WHERE role = 'employee'
                GROUP BY YEAR(created_at), MONTH(created_at) 
                ORDER BY year ASC, month ASC
            ";

            $stmt = $pdo->query($sql);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $cumulative = 0;
            $monthNames = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

            foreach ($rows as &$r) {
                $r['year'] = (int)$r['year'];
                $r['month'] = (int)$r['month'];
                $r['count'] = (int)$r['count'];
                $r['period'] = sprintf('%04d-%02d', $r['year'], $r['month']);
                $r['month_name'] = $monthNames[$r['month']] ?? '';
                $r['label'] = $r['month_name'] . ' ' . $r['year'];
                $cumulative += $r['count'];
                $r['total_headcount'] = $cumulative;
            }

            Response::json(true, $rows, 'Headcount trend retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve headcount trend: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/reports/attrition-rate (Admin only)
     * Aggregates active vs inactive counts and computes percentage metrics
     */
    public function attritionRate(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $sql = "
                SELECT 
                    COUNT(*) AS total_employees,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_count,
                    SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_count,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_count
                FROM users
                WHERE role = 'employee'
            ";

            $stmt = $pdo->query($sql);
            $stats = $stmt->fetch(PDO::FETCH_ASSOC);

            $total = (int)($stats['total_employees'] ?? 0);
            $active = (int)($stats['active_count'] ?? 0);
            $inactive = (int)($stats['inactive_count'] ?? 0);
            $pending = (int)($stats['pending_count'] ?? 0);
            $rejected = (int)($stats['rejected_count'] ?? 0);

            $evaluated = $active + $inactive;
            $attritionRate = $evaluated > 0 ? round(($inactive / $evaluated) * 100, 2) : 0.0;
            $retentionRate = $evaluated > 0 ? round(($active / $evaluated) * 100, 2) : 100.0;

            $data = [
                'total_employees'  => $total,
                'active_count'     => $active,
                'inactive_count'   => $inactive,
                'pending_count'    => $pending,
                'rejected_count'   => $rejected,
                'attrition_rate'   => $attritionRate,
                'retention_rate'   => $retentionRate,
                'attrition_label'  => "{$attritionRate}%",
                'retention_label'  => "{$retentionRate}%",
            ];

            Response::json(true, $data, 'Attrition metrics retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve attrition metrics: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/reports/attendance-heatmap (Admin only)
     * Query params: month?, year?, department_id?
     */
    public function attendanceHeatmap(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
            $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
            $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;

            $sql = "
                SELECT 
                    a.date,
                    SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) AS present_count,
                    SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END) AS absent_count,
                    SUM(CASE WHEN a.status = 'half-day' THEN 1 ELSE 0 END) AS half_day_count,
                    SUM(CASE WHEN a.status = 'leave' THEN 1 ELSE 0 END) AS leave_count,
                    COUNT(a.id) AS total_logged
                FROM attendance a
                LEFT JOIN users u ON a.employee_id = u.id
                WHERE YEAR(a.date) = :year AND MONTH(a.date) = :month
            ";
            $params = [
                ':year'  => $year,
                ':month' => $month,
            ];

            if ($departmentId !== null && $departmentId > 0) {
                $sql .= " AND u.department_id = :dept_id";
                $params[':dept_id'] = $departmentId;
            }

            $sql .= " GROUP BY a.date ORDER BY a.date ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $dailyRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalPresent = 0;
            $totalAbsent = 0;
            $totalHalfDay = 0;
            $totalLeave = 0;

            foreach ($dailyRows as &$row) {
                $row['present_count'] = (int)$row['present_count'];
                $row['absent_count'] = (int)$row['absent_count'];
                $row['half_day_count'] = (int)$row['half_day_count'];
                $row['leave_count'] = (int)$row['leave_count'];
                $row['total_logged'] = (int)$row['total_logged'];

                $totalPresent += $row['present_count'];
                $totalAbsent += $row['absent_count'];
                $totalHalfDay += $row['half_day_count'];
                $totalLeave += $row['leave_count'];
            }

            $summary = [
                'total_present'  => $totalPresent,
                'total_absent'   => $totalAbsent,
                'total_half_day' => $totalHalfDay,
                'total_leave'    => $totalLeave,
            ];

            Response::json(true, [
                'year'    => $year,
                'month'   => $month,
                'summary' => $summary,
                'daily'   => $dailyRows,
            ], 'Attendance heatmap data retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve attendance heatmap: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/reports/payroll-cost-by-department (Admin only)
     * Query params: month?, year?
     */
    public function payrollCostByDepartment(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $month = !empty($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
            $year = !empty($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');

            $sql = "
                SELECT 
                    d.id AS department_id,
                    COALESCE(d.name, 'Unassigned') AS department_name,
                    d.code AS department_code,
                    COUNT(p.id) AS employee_count,
                    COALESCE(SUM(p.basic), 0) AS total_basic,
                    COALESCE(SUM(p.allowances), 0) AS total_allowances,
                    COALESCE(SUM(p.deductions), 0) AS total_deductions,
                    COALESCE(SUM(p.net_pay), 0) AS total_net_pay
                FROM payroll p
                JOIN users u ON p.employee_id = u.id
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE p.year = :year AND p.month = :month
                GROUP BY d.id, d.name, d.code
                ORDER BY total_net_pay DESC
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':year'  => $year,
                ':month' => $month,
            ]);
            $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalCompanyNet = 0.0;
            $totalCompanyBasic = 0.0;
            $totalCompanyAllowances = 0.0;
            $totalCompanyDeductions = 0.0;
            $totalEmployees = 0;

            foreach ($departments as &$dept) {
                $dept['department_id'] = $dept['department_id'] !== null ? (int)$dept['department_id'] : null;
                $dept['employee_count'] = (int)$dept['employee_count'];
                $dept['total_basic'] = (float)$dept['total_basic'];
                $dept['total_allowances'] = (float)$dept['total_allowances'];
                $dept['total_deductions'] = (float)$dept['total_deductions'];
                $dept['total_net_pay'] = (float)$dept['total_net_pay'];

                $totalCompanyNet += $dept['total_net_pay'];
                $totalCompanyBasic += $dept['total_basic'];
                $totalCompanyAllowances += $dept['total_allowances'];
                $totalCompanyDeductions += $dept['total_deductions'];
                $totalEmployees += $dept['employee_count'];
            }

            // Calculate percentage shares
            foreach ($departments as &$dept) {
                $dept['cost_share_percentage'] = $totalCompanyNet > 0 
                    ? round(($dept['total_net_pay'] / $totalCompanyNet) * 100, 2) 
                    : 0.0;
            }

            $summary = [
                'total_employees'        => $totalEmployees,
                'total_company_basic'    => $totalCompanyBasic,
                'total_company_allow'    => $totalCompanyAllowances,
                'total_company_deduct'   => $totalCompanyDeductions,
                'total_company_net_pay'  => $totalCompanyNet,
            ];

            Response::json(true, [
                'year'        => $year,
                'month'       => $month,
                'summary'     => $summary,
                'departments' => $departments,
            ], 'Departmental payroll costs retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve payroll cost report: ' . $e->getMessage(), 500);
        }
    }
}
