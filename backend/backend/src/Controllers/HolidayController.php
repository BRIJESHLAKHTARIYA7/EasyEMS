<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Utils\Audit;
use App\Middleware\Auth;
use PDO;
use Exception;

class HolidayController
{
    /**
     * GET /api/holidays
     * List all holidays ordered by date. Optional query: year, search
     */
    public function index(): void
    {
        try {
            $pdo = Database::getConnection();

            $year = !empty($_GET['year']) ? (int)$_GET['year'] : null;
            $search = !empty($_GET['search']) ? trim($_GET['search']) : null;

            $sql = "SELECT id, name, holiday_date AS date, holiday_date, is_recurring, description, created_at FROM holidays WHERE 1=1";
            $params = [];

            if ($year !== null) {
                $sql .= " AND (YEAR(holiday_date) = :year OR is_recurring = 1)";
                $params[':year'] = $year;
            }

            if ($search !== null && $search !== '') {
                $sql .= " AND (name LIKE :search1 OR description LIKE :search2)";
                $params[':search1'] = "%{$search}%";
                $params[':search2'] = "%{$search}%";
            }

            $sql .= " ORDER BY holiday_date ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $holidays = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Format data
            foreach ($holidays as &$holiday) {
                $holiday['id'] = (int)$holiday['id'];
                $holiday['is_recurring'] = (bool)$holiday['is_recurring'];
            }

            Response::json(true, $holidays, 'Holidays retrieved successfully');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve holidays: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/holidays (Admin only)
     * Body: { name, date, description?, is_recurring? }
     */
    public function create(): void
    {
        $user = Auth::requireAdmin();
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        $name = trim($body['name'] ?? '');
        $date = trim($body['date'] ?? $body['holiday_date'] ?? '');
        $description = !empty($body['description']) ? trim($body['description']) : null;
        $isRecurring = !empty($body['is_recurring']) ? 1 : 0;

        $errors = [];
        if (empty($name)) {
            $errors['name'] = 'Holiday name is required.';
        }
        if (empty($date)) {
            $errors['date'] = 'Holiday date is required (YYYY-MM-DD).';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $errors['date'] = 'Date must be in YYYY-MM-DD format.';
        }

        if (!empty($errors)) {
            Response::json(false, null, 'Validation failed.', 400, $errors);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO holidays (name, holiday_date, is_recurring, description, created_at)
                VALUES (:name, :holiday_date, :is_recurring, :description, NOW())
            ");
            $stmt->execute([
                ':name'         => $name,
                ':holiday_date' => $date,
                ':is_recurring' => $isRecurring,
                ':description'  => $description,
            ]);

            $id = (int)$pdo->lastInsertId();

            Audit::logAction(
                (int)$user['id'],
                'CREATE_HOLIDAY',
                'holidays',
                (string)$id,
                "Created holiday '{$name}' for date '{$date}'"
            );

            $stmt = $pdo->prepare("SELECT id, name, holiday_date AS date, holiday_date, is_recurring, description, created_at FROM holidays WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $created = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($created) {
                $created['id'] = (int)$created['id'];
                $created['is_recurring'] = (bool)$created['is_recurring'];
            }

            Response::json(true, $created, 'Holiday created successfully.', 201);
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to create holiday: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/holidays/{id} (Admin only)
     * Body: { name?, date?, description?, is_recurring? }
     */
    public function update(array $params): void
    {
        $user = Auth::requireAdmin();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid holiday ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT * FROM holidays WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $holiday = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$holiday) {
                Response::json(false, null, 'Holiday not found.', 404);
                return;
            }

            $body = json_decode(file_get_contents('php://input'), true) ?? [];

            $name = isset($body['name']) ? trim($body['name']) : $holiday['name'];
            $date = isset($body['date']) ? trim($body['date']) : (isset($body['holiday_date']) ? trim($body['holiday_date']) : $holiday['holiday_date']);
            $description = array_key_exists('description', $body) ? ($body['description'] !== null ? trim($body['description']) : null) : $holiday['description'];
            $isRecurring = array_key_exists('is_recurring', $body) ? (!empty($body['is_recurring']) ? 1 : 0) : $holiday['is_recurring'];

            if (empty($name)) {
                Response::json(false, null, 'Holiday name cannot be empty.', 400);
                return;
            }

            if (!empty($date) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                Response::json(false, null, 'Date must be in YYYY-MM-DD format.', 400);
                return;
            }

            $updateStmt = $pdo->prepare("
                UPDATE holidays SET
                    name = :name,
                    holiday_date = :holiday_date,
                    is_recurring = :is_recurring,
                    description = :description
                WHERE id = :id
            ");
            $updateStmt->execute([
                ':name'         => $name,
                ':holiday_date' => $date,
                ':is_recurring' => $isRecurring,
                ':description'  => $description,
                ':id'           => $id,
            ]);

            Audit::logAction(
                (int)$user['id'],
                'UPDATE_HOLIDAY',
                'holidays',
                (string)$id,
                "Updated holiday '{$name}' (ID: {$id})"
            );

            $stmt = $pdo->prepare("SELECT id, name, holiday_date AS date, holiday_date, is_recurring, description, created_at FROM holidays WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $updated = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($updated) {
                $updated['id'] = (int)$updated['id'];
                $updated['is_recurring'] = (bool)$updated['is_recurring'];
            }

            Response::json(true, $updated, 'Holiday updated successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to update holiday: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/holidays/{id} (Admin only)
     */
    public function delete(array $params): void
    {
        $user = Auth::requireAdmin();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid holiday ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT id, name FROM holidays WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $holiday = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$holiday) {
                Response::json(false, null, 'Holiday not found.', 404);
                return;
            }

            $delStmt = $pdo->prepare("DELETE FROM holidays WHERE id = :id");
            $delStmt->execute([':id' => $id]);

            Audit::logAction(
                (int)$user['id'],
                'DELETE_HOLIDAY',
                'holidays',
                (string)$id,
                "Deleted holiday '{$holiday['name']}' (ID: {$id})"
            );

            Response::json(true, null, 'Holiday deleted successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to delete holiday: ' . $e->getMessage(), 500);
        }
    }
}
