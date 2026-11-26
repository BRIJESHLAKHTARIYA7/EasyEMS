<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
use App\Utils\Response;
use PDO;
use PDOException;

class DepartmentController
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
     * GET /api/departments
     * List all departments (Public/Authenticated)
     */
    public function index(): void
    {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->query("
                SELECT 
                    d.id, d.name, d.code, d.description, d.created_at,
                    COUNT(u.id) AS employee_count
                FROM departments d
                LEFT JOIN users u ON u.department_id = d.id AND u.status = 'active'
                GROUP BY d.id
                ORDER BY d.name ASC
            ");
            $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::jsonSuccess($departments, 'Departments retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving departments: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/departments
     * Create a new department (Admin only)
     */
    public function create(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $name = trim($data['name'] ?? '');
        $code = !empty($data['code']) ? trim(strtoupper($data['code'])) : null;
        $description = isset($data['description']) ? trim($data['description']) : null;

        if (empty($name)) {
            Response::jsonError('Validation failed: department name is required.', 400, [
                'name' => 'Department name cannot be empty.'
            ]);
        }

        try {
            $pdo = Database::getConnection();

            // Check name uniqueness
            $checkStmt = $pdo->prepare("SELECT id FROM departments WHERE name = :name LIMIT 1");
            $checkStmt->execute([':name' => $name]);
            if ($checkStmt->fetch()) {
                Response::jsonError("Department '{$name}' already exists.", 400, [
                    'name' => 'Department name must be unique.'
                ]);
            }

            $stmt = $pdo->prepare("
                INSERT INTO departments (name, code, description, created_at)
                VALUES (:name, :code, :description, NOW())
            ");
            $stmt->execute([
                ':name'        => $name,
                ':code'        => $code,
                ':description' => $description,
            ]);

            $deptId = (int)$pdo->lastInsertId();

            // Audit Log
            Audit::logAction($admin['id'], 'CREATE_DEPARTMENT', 'departments', $deptId, [
                'name' => $name,
                'code' => $code,
            ]);

            $fetchStmt = $pdo->prepare("SELECT id, name, code, description, created_at FROM departments WHERE id = :id");
            $fetchStmt->execute([':id' => $deptId]);
            $dept = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'department' => $dept,
            ], 'Department created successfully', 201);

        } catch (PDOException $e) {
            Response::jsonError('Database error creating department: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/departments/{id}
     * Update an existing department (Admin only)
     */
    public function update(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid department ID.', 400);
        }

        $data = $this->getRequestData();

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, name, code, description FROM departments WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                Response::jsonError('Department not found.', 404);
            }

            $updateFields = [];
            $bindParams = [':id' => $id];

            if (isset($data['name'])) {
                $name = trim($data['name']);
                if (empty($name)) {
                    Response::jsonError('Department name cannot be empty.', 400);
                }

                // Check uniqueness against other departments
                $dupStmt = $pdo->prepare("SELECT id FROM departments WHERE name = :name AND id != :id LIMIT 1");
                $dupStmt->execute([':name' => $name, ':id' => $id]);
                if ($dupStmt->fetch()) {
                    Response::jsonError("Department name '{$name}' is already taken.", 400);
                }

                $updateFields[] = "`name` = :name";
                $bindParams[':name'] = $name;
            }

            if (isset($data['code'])) {
                $updateFields[] = "`code` = :code";
                $bindParams[':code'] = trim(strtoupper($data['code']));
            }

            if (array_key_exists('description', $data)) {
                $updateFields[] = "`description` = :description";
                $bindParams[':description'] = $data['description'] !== null ? trim($data['description']) : null;
            }

            if (empty($updateFields)) {
                Response::jsonError('No fields to update.', 400);
            }

            $sql = "UPDATE departments SET " . implode(', ', $updateFields) . " WHERE id = :id";
            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($bindParams);

            Audit::logAction($admin['id'], 'UPDATE_DEPARTMENT', 'departments', $id, $data);

            $fetchStmt = $pdo->prepare("SELECT id, name, code, description, created_at FROM departments WHERE id = :id");
            $fetchStmt->execute([':id' => $id]);
            $updatedDept = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'department' => $updatedDept,
            ], 'Department updated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error updating department: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/departments/{id}
     * Delete a department (Admin only)
     */
    public function delete(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid department ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, name FROM departments WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $dept = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$dept) {
                Response::jsonError('Department not found.', 404);
            }

            // Unlink any users assigned to this department
            $unlinkStmt = $pdo->prepare("UPDATE users SET department_id = NULL WHERE department_id = :id");
            $unlinkStmt->execute([':id' => $id]);

            // Delete department
            $delStmt = $pdo->prepare("DELETE FROM departments WHERE id = :id");
            $delStmt->execute([':id' => $id]);

            Audit::logAction($admin['id'], 'DELETE_DEPARTMENT', 'departments', $id, "Deleted department '{$dept['name']}'");

            Response::jsonSuccess([
                'id' => $id,
            ], 'Department deleted successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error deleting department: ' . $e->getMessage(), 500);
        }
    }
}
