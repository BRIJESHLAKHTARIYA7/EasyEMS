<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;
use Exception;

class MessageController
{
    private function getRequestData(): array
    {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    /**
     * POST /api/messages
     * Send direct message to a user
     */
    public function send(): void
    {
        $currentUser = Auth::authenticate();
        $senderId = (int)$currentUser['id'];
        $data = $this->getRequestData();

        $recipientId = !empty($data['recipient_id']) ? (int)$data['recipient_id'] : 0;
        $messageText = trim($data['message'] ?? '');

        if ($recipientId <= 0) {
            Response::json(false, null, 'Valid recipient ID is required.', 400);
            return;
        }

        if (empty($messageText)) {
            Response::json(false, null, 'Message text cannot be empty.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();

            // Verify recipient exists
            $recipStmt = $pdo->prepare("SELECT id, full_name, email, role FROM users WHERE id = :id AND status = 'active' LIMIT 1");
            $recipStmt->execute([':id' => $recipientId]);
            $recipient = $recipStmt->fetch(PDO::FETCH_ASSOC);

            if (!$recipient) {
                Response::json(false, null, 'Recipient not found or inactive.', 404);
                return;
            }

            // Insert message
            $stmt = $pdo->prepare("
                INSERT INTO messages (sender_id, recipient_id, message, is_read, created_at)
                VALUES (:sender_id, :recipient_id, :message, 0, NOW())
            ");
            $stmt->execute([
                ':sender_id'    => $senderId,
                ':recipient_id' => $recipientId,
                ':message'      => $messageText,
            ]);

            $messageId = (int)$pdo->lastInsertId();

            $msgRecord = [
                'id'           => $messageId,
                'sender_id'    => $senderId,
                'sender_name'  => $currentUser['full_name'],
                'recipient_id' => $recipientId,
                'recipient_name'=> $recipient['full_name'],
                'message'      => $messageText,
                'is_read'      => false,
                'created_at'   => date('c'),
            ];

            // Emit real-time event targeted directly to recipient
            $preview = strlen($messageText) > 60 ? substr($messageText, 0, 57) . '...' : $messageText;
            Realtime::emit('message:received', [
                'id'           => $messageId,
                'sender_id'    => $senderId,
                'sender_name'  => $currentUser['full_name'],
                'recipient_id' => $recipientId,
                'message_text' => $messageText,
                'title'        => '🔔 New Message',
                'message'      => "{$currentUser['full_name']}: \"{$preview}\"",
                'type'         => 'INFO',
                'link'         => '#quick-message',
                'action'       => 'open_message',
            ], 'all', $recipientId);

            Response::json(true, [
                'message' => $msgRecord,
            ], 'Message sent successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Database error sending message: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/messages
     * Fetch conversation thread with a specific user
     */
    public function conversation(): void
    {
        $currentUser = Auth::authenticate();
        $myId = (int)$currentUser['id'];
        $partnerId = !empty($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

        if ($partnerId <= 0) {
            // Return recent conversations list if no partner specified
            $this->recentConversations($myId);
            return;
        }

        try {
            $pdo = Database::getConnection();

            // Fetch conversation messages
            $stmt = $pdo->prepare("
                SELECT 
                    m.id, m.sender_id, m.recipient_id, m.message, m.is_read, m.created_at,
                    s.full_name AS sender_name,
                    r.full_name AS recipient_name
                FROM messages m
                INNER JOIN users s ON s.id = m.sender_id
                INNER JOIN users r ON r.id = m.recipient_id
                WHERE (m.sender_id = :my_id1 AND m.recipient_id = :partner_id1)
                   OR (m.sender_id = :partner_id2 AND m.recipient_id = :my_id2)
                ORDER BY m.created_at ASC, m.id ASC
                LIMIT 100
            ");
            $stmt->execute([
                ':my_id1'      => $myId,
                ':partner_id1' => $partnerId,
                ':partner_id2' => $partnerId,
                ':my_id2'      => $myId,
            ]);
            $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Mark unread messages from partner as read
            $readStmt = $pdo->prepare("
                UPDATE messages 
                SET is_read = 1 
                WHERE sender_id = :partner_id AND recipient_id = :my_id AND is_read = 0
            ");
            $readStmt->execute([':partner_id' => $partnerId, ':my_id' => $myId]);

            Response::json(true, [
                'messages'   => $messages,
                'partner_id' => $partnerId,
            ], 'Conversation retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to fetch conversation: ' . $e->getMessage(), 500);
        }
    }

    private function recentConversations(int $myId): void
    {
        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    u.id AS user_id,
                    u.full_name,
                    u.email,
                    u.role,
                    u.designation,
                    COALESCE(SUM(CASE WHEN m.recipient_id = :my_id1 AND m.is_read = 0 THEN 1 ELSE 0 END), 0) AS unread_count
                FROM users u
                LEFT JOIN messages m ON (m.sender_id = u.id AND m.recipient_id = :my_id2) OR (m.sender_id = :my_id3 AND m.recipient_id = u.id)
                WHERE u.id != :my_id4 AND u.status = 'active'
                GROUP BY u.id
                ORDER BY unread_count DESC, u.full_name ASC
            ");
            $stmt->execute([
                ':my_id1' => $myId,
                ':my_id2' => $myId,
                ':my_id3' => $myId,
                ':my_id4' => $myId,
            ]);
            $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::json(true, [
                'contacts' => $contacts,
            ], 'Contacts and conversations retrieved.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to fetch contacts: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/messages/{id}/read
     */
    public function markRead(array $params): void
    {
        $currentUser = Auth::authenticate();
        $myId = (int)$currentUser['id'];
        $id = (int)($params['id'] ?? 0);

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE id = :id AND recipient_id = :my_id");
            $stmt->execute([':id' => $id, ':my_id' => $myId]);

            Response::json(true, ['id' => $id, 'is_read' => true], 'Message marked as read.');
        } catch (Exception $e) {
            Response::json(false, null, 'Error: ' . $e->getMessage(), 500);
        }
    }
}
