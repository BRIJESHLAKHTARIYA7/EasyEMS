<?php

namespace App\Utils;

use App\Database;
use PDOException;

class Audit
{
    public static function logAction(
        mixed $actor,
        string $action,
        ?string $targetTable = null,
        mixed $targetId = null,
        mixed $details = null
    ): bool {
        try {
            $pdo = Database::getConnection();

            $userId = null;
            if (is_numeric($actor)) {
                $userId = (int)$actor;
            } elseif (is_array($actor) && isset($actor['id'])) {
                $userId = (int)$actor['id'];
            } elseif (is_object($actor) && isset($actor->id)) {
                $userId = (int)$actor->id;
            }

            $detailsStr = null;
            if ($details !== null) {
                $detailsStr = is_string($details) ? $details : json_encode($details, JSON_UNESCAPED_UNICODE);
            }

            $ipAddress = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown';

            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (user_id, action, target_table, target_id, details, ip_address, user_agent, created_at)
                VALUES (:user_id, :action, :target_table, :target_id, :details, :ip_address, :user_agent, NOW())
            ");

            return $stmt->execute([
                ':user_id'      => $userId,
                ':action'       => $action,
                ':target_table' => $targetTable,
                ':target_id'    => $targetId !== null ? (string)$targetId : null,
                ':details'      => $detailsStr,
                ':ip_address'   => substr($ipAddress, 0, 45),
                ':user_agent'   => substr($userAgent, 0, 255),
            ]);
        } catch (PDOException $e) {
            // Fail gracefully without breaking main flow
            error_log("Audit log failure: " . $e->getMessage());
            return false;
        }
    }
}
