<?php

namespace App\Utils;

use App\Database;
use App\Utils\Notify;
use PDO;
use PDOException;

class Realtime
{
    /**
     * Emit a real-time event into system_events queue
     *
     * @param string $eventType e.g. 'employee:registered', 'leave:created', 'attendance:checkin', 'message:received'
     * @param array $payload Metadata associated with the event
     * @param string $targetRole 'all' | 'admin' | 'employee'
     * @param int|null $targetUserId Specific recipient user ID, or null for role broadcast
     * @param bool $syncNotification Whether to also insert a record into notifications table
     */
    public static function emit(
        string $eventType,
        array $payload,
        string $targetRole = 'all',
        ?int $targetUserId = null,
        bool $syncNotification = true
    ): int {
        try {
            $pdo = Database::getConnection();

            // Enrich payload with timestamp if missing
            if (!isset($payload['timestamp'])) {
                $payload['timestamp'] = date('c');
            }
            if (!isset($payload['event_type'])) {
                $payload['event_type'] = $eventType;
            }

            $stmt = $pdo->prepare("
                INSERT INTO system_events (event_type, payload, target_role, target_user_id, created_at)
                VALUES (:event_type, :payload, :target_role, :target_user_id, NOW())
            ");
            $stmt->execute([
                ':event_type'      => $eventType,
                ':payload'         => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':target_role'     => $targetRole,
                ':target_user_id'  => $targetUserId,
            ]);

            $eventId = (int)$pdo->lastInsertId();

            // Synchronize into persistent notifications table if appropriate
            if ($syncNotification && !empty($payload['title']) && !empty($payload['message'])) {
                $title = $payload['title'];
                $msg = $payload['message'];
                $type = $payload['type'] ?? 'INFO';
                $link = $payload['link'] ?? null;

                if ($targetUserId) {
                    Notify::notify($targetUserId, $title, $msg, $type, $link);
                } elseif ($targetRole === 'admin') {
                    Notify::notifyAdmins($title, $msg, $type, $link);
                }
            }

            return $eventId;
        } catch (PDOException $e) {
            error_log("Realtime::emit error [{$eventType}]: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Retrieve events after a specific event ID for a given user
     */
    public static function getEventsSince(int $lastEventId, string $userRole, int $userId, int $limit = 50): array
    {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT id, event_type, payload, target_role, target_user_id, created_at
                FROM system_events
                WHERE id > :last_id
                  AND (
                      target_role = 'all' 
                      OR target_role = :role 
                      OR target_user_id = :user_id
                  )
                ORDER BY id ASC
                LIMIT :limit
            ");
            $stmt->bindValue(':last_id', $lastEventId, PDO::PARAM_INT);
            $stmt->bindValue(':role', $userRole, PDO::PARAM_STR);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $events = [];

            foreach ($rows as $row) {
                $payload = json_decode($row['payload'], true) ?: [];
                $events[] = [
                    'id'             => (int)$row['id'],
                    'event_type'     => $row['event_type'],
                    'payload'        => $payload,
                    'target_role'    => $row['target_role'],
                    'target_user_id' => $row['target_user_id'] ? (int)$row['target_user_id'] : null,
                    'created_at'     => $row['created_at'],
                ];
            }

            return $events;
        } catch (PDOException $e) {
            error_log("Realtime::getEventsSince error: " . $e->getMessage());
            return [];
        }
    }
}
