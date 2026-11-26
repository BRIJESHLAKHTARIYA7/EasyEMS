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

class AnnouncementController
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
     * GET /api/announcements
     * Public/Authenticated feed ordered by pinned DESC, created_at DESC
     */
    public function index(): void
    {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->query("
                SELECT 
                    a.id, a.title, a.body, a.pinned, a.posted_by, a.created_at, a.updated_at,
                    u.full_name AS author_name, u.email AS author_email, u.avatar_url AS author_avatar
                FROM announcements a
                INNER JOIN users u ON u.id = a.posted_by
                ORDER BY a.pinned DESC, a.created_at DESC
            ");
            $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Normalize boolean pinned field
            foreach ($announcements as &$ann) {
                $ann['pinned'] = (bool)$ann['pinned'];
            }

            Response::jsonSuccess([
                'announcements' => $announcements,
                'total'         => count($announcements),
            ], 'Announcements retrieved successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving announcements: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/announcements
     * Create announcement and notify all active employees individually (Admin only)
     */
    public function create(): void
    {
        $admin = Auth::requireRole('admin');
        $data = $this->getRequestData();

        $title = trim($data['title'] ?? '');
        $body = trim($data['body'] ?? '');
        $pinned = isset($data['pinned']) ? (bool)filter_var($data['pinned'], FILTER_VALIDATE_BOOLEAN) : false;

        $errors = [];
        if (empty($title)) $errors['title'] = 'Announcement title is required.';
        if (empty($body)) $errors['body'] = 'Announcement body is required.';

        if (!empty($errors)) {
            Response::jsonError('Validation failed', 400, $errors);
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                INSERT INTO announcements (title, body, posted_by, pinned, created_at, updated_at)
                VALUES (:title, :body, :posted_by, :pinned, NOW(), NOW())
            ");
            $stmt->execute([
                ':title'     => $title,
                ':body'      => $body,
                ':posted_by' => (int)$admin['id'],
                ':pinned'    => $pinned ? 1 : 0,
            ]);
            $announcementId = (int)$pdo->lastInsertId();

            // Business rule: loop through all active employees and call notify() for each
            $empStmt = $pdo->query("SELECT id FROM users WHERE status = 'active' AND role = 'employee'");
            $activeEmployees = $empStmt->fetchAll(PDO::FETCH_COLUMN);

            $notifType = $pinned ? 'IMPORTANT' : 'ANNOUNCEMENT';
            foreach ($activeEmployees as $empId) {
                Notify::notify(
                    (int)$empId,
                    "Announcement: {$title}",
                    mb_substr($body, 0, 150) . (mb_strlen($body) > 150 ? '...' : ''),
                    $notifType,
                    '/employee-announcements.html'
                );
            }

            // Audit log
            Audit::logAction($admin['id'], 'CREATE_ANNOUNCEMENT', 'announcements', $announcementId, [
                'title'               => $title,
                'pinned'              => $pinned,
                'recipients_notified' => count($activeEmployees),
            ]);

            $fetchStmt = $pdo->prepare("
                SELECT 
                    a.id, a.title, a.body, a.pinned, a.posted_by, a.created_at, a.updated_at,
                    u.full_name AS author_name
                FROM announcements a
                INNER JOIN users u ON u.id = a.posted_by
                WHERE a.id = :id
            ");
            $fetchStmt->execute([':id' => $announcementId]);
            $created = $fetchStmt->fetch(PDO::FETCH_ASSOC);
            $created['pinned'] = (bool)$created['pinned'];

            // Realtime event
            Realtime::emit('announcement:created', [
                'id' => $announcementId,
                'title' => $title,
                'body' => mb_substr($body, 0, 100),
                'pinned' => $pinned,
                'author_name' => $admin['full_name'] ?? 'Admin',
                'action_url' => '/employee-announcements.html'
            ]);

            Response::jsonSuccess([
                'announcement' => $created,
                'notified'     => count($activeEmployees),
            ], 'Announcement created and broadcasted successfully', 201);

        } catch (PDOException $e) {
            Response::jsonError('Database error creating announcement: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/announcements/{id}
     * Update an announcement (Admin only)
     */
    public function update(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid announcement ID.', 400);
        }

        $data = $this->getRequestData();

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, title, body, pinned FROM announcements WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                Response::jsonError('Announcement not found.', 404);
            }

            $updateFields = [];
            $bindParams = [':id' => $id];

            if (isset($data['title'])) {
                $title = trim($data['title']);
                if (empty($title)) {
                    Response::jsonError('Title cannot be empty.', 400);
                }
                $updateFields[] = "`title` = :title";
                $bindParams[':title'] = $title;
            }

            if (isset($data['body'])) {
                $body = trim($data['body']);
                if (empty($body)) {
                    Response::jsonError('Body cannot be empty.', 400);
                }
                $updateFields[] = "`body` = :body";
                $bindParams[':body'] = $body;
            }

            if (array_key_exists('pinned', $data)) {
                $pinned = (bool)filter_var($data['pinned'], FILTER_VALIDATE_BOOLEAN);
                $updateFields[] = "`pinned` = :pinned";
                $bindParams[':pinned'] = $pinned ? 1 : 0;
            }

            if (empty($updateFields)) {
                Response::jsonError('No fields provided to update.', 400);
            }

            $sql = "UPDATE announcements SET " . implode(', ', $updateFields) . ", updated_at = NOW() WHERE id = :id";
            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($bindParams);

            Audit::logAction($admin['id'], 'UPDATE_ANNOUNCEMENT', 'announcements', $id, $data);

            $fetchStmt = $pdo->prepare("
                SELECT 
                    a.id, a.title, a.body, a.pinned, a.posted_by, a.created_at, a.updated_at,
                    u.full_name AS author_name
                FROM announcements a
                INNER JOIN users u ON u.id = a.posted_by
                WHERE a.id = :id
            ");
            $fetchStmt->execute([':id' => $id]);
            $updated = $fetchStmt->fetch(PDO::FETCH_ASSOC);
            $updated['pinned'] = (bool)$updated['pinned'];

            Realtime::emit('announcement:updated', [
                'id' => $id,
                'title' => $updated['title'],
                'pinned' => $updated['pinned']
            ]);

            Response::jsonSuccess([
                'announcement' => $updated,
            ], 'Announcement updated successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error updating announcement: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/announcements/{id}
     * Delete an announcement (Admin only)
     */
    public function delete(array $params): void
    {
        $admin = Auth::requireRole('admin');
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::jsonError('Invalid announcement ID.', 400);
        }

        try {
            $pdo = Database::getConnection();

            $checkStmt = $pdo->prepare("SELECT id, title FROM announcements WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                Response::jsonError('Announcement not found.', 404);
            }

            $delStmt = $pdo->prepare("DELETE FROM announcements WHERE id = :id");
            $delStmt->execute([':id' => $id]);

            Audit::logAction($admin['id'], 'DELETE_ANNOUNCEMENT', 'announcements', $id, "Deleted announcement '{$existing['title']}'");

            Realtime::emit('announcement:deleted', [
                'id' => $id,
                'title' => $existing['title']
            ]);

            Response::jsonSuccess([
                'id' => $id,
            ], 'Announcement deleted successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error deleting announcement: ' . $e->getMessage(), 500);
        }
    }
}
