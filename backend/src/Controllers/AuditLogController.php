<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Middleware\Auth;
use PDO;
use Exception;

class AuditLogController
{
    /**
     * GET /api/audit-logs (Admin only)
     * Query params: actor_id?, user_id?, action?, start_date?, end_date?, search?, page?, limit?
     */
    public function index(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $actorId = !empty($_GET['actor_id']) ? (int)$_GET['actor_id'] : (!empty($_GET['user_id']) ? (int)$_GET['user_id'] : null);
            $action = !empty($_GET['action']) ? trim($_GET['action']) : null;
            $startDate = !empty($_GET['start_date']) ? trim($_GET['start_date']) : null;
            $endDate = !empty($_GET['end_date']) ? trim($_GET['end_date']) : null;
            $search = !empty($_GET['search']) ? trim($_GET['search']) : null;

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
            $offset = ($page - 1) * $limit;

            $whereSql = "WHERE 1=1";
            $params = [];

            if ($actorId !== null && $actorId > 0) {
                $whereSql .= " AND a.user_id = :actor_id";
                $params[':actor_id'] = $actorId;
            }

            if ($action !== null && $action !== '') {
                $whereSql .= " AND a.action = :action";
                $params[':action'] = $action;
            }

            if ($startDate !== null && $startDate !== '') {
                $whereSql .= " AND a.created_at >= :start_date";
                $params[':start_date'] = $startDate . ' 00:00:00';
            }

            if ($endDate !== null && $endDate !== '') {
                $whereSql .= " AND a.created_at <= :end_date";
                $params[':end_date'] = $endDate . ' 23:59:59';
            }

            if ($search !== null && $search !== '') {
                $whereSql .= " AND (a.action LIKE :s1 OR a.details LIKE :s2 OR u.full_name LIKE :s3 OR a.target_table LIKE :s4)";
                $params[':s1'] = "%{$search}%";
                $params[':s2'] = "%{$search}%";
                $params[':s3'] = "%{$search}%";
                $params[':s4'] = "%{$search}%";
            }

            // Total count
            $countStmt = $pdo->prepare("
                SELECT COUNT(*) FROM audit_logs a
                LEFT JOIN users u ON a.user_id = u.id
                {$whereSql}
            ");
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();

            // Fetch logs
            $sql = "
                SELECT 
                    a.id,
                    a.user_id AS actor_id,
                    a.user_id,
                    a.action,
                    a.target_table,
                    a.target_id,
                    a.details,
                    a.ip_address,
                    a.user_agent,
                    a.created_at,
                    u.full_name AS actor_name,
                    u.email AS actor_email,
                    u.role AS actor_role,
                    d.name AS department_name
                FROM audit_logs a
                LEFT JOIN users u ON a.user_id = u.id
                LEFT JOIN departments d ON u.department_id = d.id
                {$whereSql}
                ORDER BY a.created_at DESC, a.id DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($sql);
            foreach ($params as $key => $val) {
                $stmt->bindValue($key, $val);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Format data
            foreach ($logs as &$log) {
                $log['id'] = (int)$log['id'];
                $log['actor_id'] = $log['actor_id'] !== null ? (int)$log['actor_id'] : null;
                $log['user_id'] = $log['user_id'] !== null ? (int)$log['user_id'] : null;

                // Attempt to parse details as JSON if valid JSON string
                if (!empty($log['details'])) {
                    $json = json_decode($log['details'], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $log['details_parsed'] = $json;
                    }
                }
            }

            $totalPages = ceil($total / $limit);

            Response::json(true, [
                'logs'       => $logs,
                'pagination' => [
                    'total'        => $total,
                    'page'         => $page,
                    'limit'        => $limit,
                    'total_pages'  => (int)$totalPages,
                ]
            ], 'Audit logs retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve audit logs: ' . $e->getMessage(), 500);
        }
    }
}
