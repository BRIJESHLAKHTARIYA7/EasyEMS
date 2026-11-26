<?php

namespace App\Utils;

use App\Database;
use PDOException;

class Notify
{
    public static function notify(
        int $userId,
        string $title,
        string $message,
        string $type = 'INFO',
        ?string $link = null
    ): bool {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                INSERT INTO notifications (user_id, title, message, type, is_read, link, created_at)
                VALUES (:user_id, :title, :message, :type, 0, :link, NOW())
            ");

            return $stmt->execute([
                ':user_id' => $userId,
                ':title'   => $title,
                ':message' => $message,
                ':type'    => $type,
                ':link'    => $link,
            ]);
        } catch (PDOException $e) {
            error_log("Notification failure: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Broadcast notification to all active administrators
     */
    public static function notifyAdmins(
        string $title,
        string $message,
        string $type = 'INFO',
        ?string $link = null
    ): int {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
            $admins = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $count = 0;
            foreach ($admins as $admin) {
                if (self::notify((int)$admin['id'], $title, $message, $type, $link)) {
                    $count++;
                }
            }
            return $count;
        } catch (PDOException $e) {
            error_log("Admin broadcast notification failure: " . $e->getMessage());
            return 0;
        }
    }
}
