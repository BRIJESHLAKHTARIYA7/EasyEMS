<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Middleware\Auth;
use PDO;
use Exception;

class DirectoryController
{
    /**
     * GET /api/directory
     * Query params: search?, department_id?
     * Returns list of active employees for coworker directory with sanitized public fields.
     */
    public function index(): void
    {
        Auth::authenticate();

        try {
            $pdo = Database::getConnection();

            $search = !empty($_GET['search']) ? trim($_GET['search']) : null;
            $departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;

            // Strictly active users only, strictly non-sensitive fields
            $sql = "
                SELECT 
                    u.id,
                    u.full_name,
                    u.email,
                    u.phone,
                    u.designation,
                    u.avatar_url,
                    u.joining_date,
                    u.department_id,
                    d.name AS department_name
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE u.status = 'active'
            ";
            $params = [];

            if ($departmentId !== null && $departmentId > 0) {
                $sql .= " AND u.department_id = :dept_id";
                $params[':dept_id'] = $departmentId;
            }

            if ($search !== null && $search !== '') {
                $sql .= " AND (u.full_name LIKE :s1 OR u.email LIKE :s2 OR u.designation LIKE :s3 OR d.name LIKE :s4)";
                $params[':s1'] = "%{$search}%";
                $params[':s2'] = "%{$search}%";
                $params[':s3'] = "%{$search}%";
                $params[':s4'] = "%{$search}%";
            }

            $sql .= " ORDER BY u.full_name ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $coworkers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Format data
            foreach ($coworkers as &$coworker) {
                $coworker['id'] = (int)$coworker['id'];
                $coworker['department_id'] = $coworker['department_id'] !== null ? (int)$coworker['department_id'] : null;
            }

            Response::json(true, $coworkers, 'Employee directory retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve directory: ' . $e->getMessage(), 500);
        }
    }
}
