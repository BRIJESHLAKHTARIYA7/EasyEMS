<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Middleware\Auth;
use PDO;
use Exception;

class NotificationController
{
    /**
     * GET /api/notifications/me
     * Returns top 50 notifications for current user, along with unread_count
     */
    public function myNotifications(): void
    {
        $user = Auth::authenticate();
        $userId = (int)$user['id'];

        try {
            $pdo = Database::getConnection();

            // Fetch recent 50 notifications
            $stmt = $pdo->prepare("
                SELECT id, user_id, title, message, type, is_read, link, created_at
                FROM notifications
                WHERE user_id = :user_id
                ORDER BY created_at DESC
                LIMIT 50
            ");
            $stmt->execute([':user_id' => $userId]);
            $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Fetch unread count
            $countStmt = $pdo->prepare("
                SELECT COUNT(*) FROM notifications
                WHERE user_id = :user_id AND is_read = 0
            ");
            $countStmt->execute([':user_id' => $userId]);
            $unreadCount = (int)$countStmt->fetchColumn();

            // Normalize fields
            foreach ($notifications as &$notif) {
                $notif['id'] = (int)$notif['id'];
                $notif['user_id'] = (int)$notif['user_id'];
                $notif['is_read'] = (bool)$notif['is_read'];
            }

            Response::json(true, [
                'notifications' => $notifications,
                'unread_count'  => $unreadCount,
            ], 'Notifications retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve notifications: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/notifications/{id}/read
     * Mark a single notification as read (scoped to current user)
     */
    public function markRead(array $params): void
    {
        $user = Auth::authenticate();
        $userId = (int)$user['id'];
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid notification ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE id = :id AND user_id = :user_id
            ");
            $stmt->execute([
                ':id'      => $id,
                ':user_id' => $userId,
            ]);

            if ($stmt->rowCount() === 0) {
                // Check if it exists for another user or doesn't exist
                $checkStmt = $pdo->prepare("SELECT id, user_id, is_read FROM notifications WHERE id = :id");
                $checkStmt->execute([':id' => $id]);
                $notif = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$notif) {
                    Response::json(false, null, 'Notification not found.', 404);
                    return;
                }

                if ((int)$notif['user_id'] !== $userId) {
                    Response::json(false, null, 'Access denied: You can only modify your own notifications.', 403);
                    return;
                }
            }

            // Fresh unread count
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0");
            $countStmt->execute([':user_id' => $userId]);
            $unreadCount = (int)$countStmt->fetchColumn();

            Response::json(true, [
                'id'           => $id,
                'is_read'      => true,
                'unread_count' => $unreadCount,
            ], 'Notification marked as read.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to update notification: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/notifications/read-all
     * Mark all unread notifications for current user as read
     */
    public function markAllRead(): void
    {
        $user = Auth::authenticate();
        $userId = (int)$user['id'];

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE user_id = :user_id AND is_read = 0
            ");
            $stmt->execute([':user_id' => $userId]);
            $affected = $stmt->rowCount();

            Response::json(true, [
                'marked_count' => $affected,
                'unread_count' => 0,
            ], 'All notifications marked as read.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to mark all notifications as read: ' . $e->getMessage(), 500);
        }
    }
}
