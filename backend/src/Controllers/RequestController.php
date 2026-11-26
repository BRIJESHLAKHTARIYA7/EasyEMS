<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Utils\Audit;
use App\Utils\Notify;
use App\Utils\Realtime;
use App\Middleware\Auth;
use PDO;
use Exception;

class RequestController
{
    private const ALLOWED_TYPES = ['hr', 'it', 'asset', 'other'];
    private const ALLOWED_STATUSES = ['open', 'in-progress', 'resolved', 'closed'];

    /**
     * POST /api/requests (Employee)
     * Body: { type, subject, description }
     */
    public function create(): void
    {
        $user = Auth::authenticate();
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        $type = trim(strtolower($body['type'] ?? 'other'));
        $subject = trim($body['subject'] ?? '');
        $description = trim($body['description'] ?? '');

        $errors = [];
        if (empty($subject)) {
            $errors['subject'] = 'Subject is required.';
        }
        if (empty($description)) {
            $errors['description'] = 'Description is required.';
        }
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            $type = 'other';
        }

        if (!empty($errors)) {
            Response::json(false, null, 'Validation failed.', 400, $errors);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO requests (raised_by, type, subject, description, status, created_at)
                VALUES (:raised_by, :type, :subject, :description, 'open', NOW())
            ");
            $stmt->execute([
                ':raised_by'    => (int)$user['id'],
                ':type'         => $type,
                ':subject'      => $subject,
                ':description'  => $description,
            ]);

            $id = (int)$pdo->lastInsertId();

            // Notify all active admins
            $userName = $user['full_name'] ?? 'An employee';
            Notify::notifyAdmins(
                'New Support Ticket',
                "{$userName} raised a {$type} ticket: '{$subject}'",
                'INFO',
                '/admin-requests.html'
            );

            Realtime::emit('ticket:created', [
                'ticket_id'     => $id,
                'raised_by'     => (int)$user['id'],
                'raised_by_name'=> $userName,
                'type'          => $type,
                'subject'       => $subject,
                'title'         => '🎫 New Support Ticket',
                'message'       => "{$userName} raised {$type} ticket: '{$subject}'",
                'link'          => '/admin-requests.html',
                'action'        => 'view_ticket',
            ], 'admin');

            // Audit log
            Audit::logAction(
                (int)$user['id'],
                'CREATE_REQUEST',
                'requests',
                (string)$id,
                "Raised {$type} ticket '{$subject}'"
            );

            $stmt = $pdo->prepare("
                SELECT r.*, u.full_name AS raised_by_name, u.email AS raised_by_email
                FROM requests r
                LEFT JOIN users u ON r.raised_by = u.id
                WHERE r.id = :id
            ");
            $stmt->execute([':id' => $id]);
            $created = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($created) {
                $created['id'] = (int)$created['id'];
                $created['raised_by'] = (int)$created['raised_by'];
                $created['resolved_by'] = $created['resolved_by'] !== null ? (int)$created['resolved_by'] : null;
            }

            Response::json(true, $created, 'Support ticket created successfully.', 201);
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to create support ticket: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/requests/me (Employee)
     * Returns personal submitted tickets with resolution details & counts
     */
    public function myRequests(): void
    {
        $user = Auth::authenticate();

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    r.id,
                    r.raised_by,
                    r.type,
                    r.subject,
                    r.description,
                    r.status,
                    r.resolved_by,
                    r.resolution_note,
                    r.created_at,
                    r.updated_at,
                    u_res.full_name AS resolver_name
                FROM requests r
                LEFT JOIN users u_res ON r.resolved_by = u_res.id
                WHERE r.raised_by = :raised_by
                ORDER BY r.created_at DESC
            ");
            $stmt->execute([':raised_by' => (int)$user['id']]);
            $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $counts = [
                'total'       => count($requests),
                'open'        => 0,
                'in_progress' => 0,
                'resolved'    => 0,
                'closed'      => 0,
            ];

            foreach ($requests as &$req) {
                $req['id'] = (int)$req['id'];
                $req['raised_by'] = (int)$req['raised_by'];
                $req['resolved_by'] = $req['resolved_by'] !== null ? (int)$req['resolved_by'] : null;

                $st = str_replace('-', '_', strtolower($req['status']));
                if (isset($counts[$st])) {
                    $counts[$st]++;
                }
            }

            Response::json(true, [
                'requests' => $requests,
                'counts'   => $counts,
            ], 'Personal requests retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve personal requests: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/requests (Admin only)
     * Query params: type?, status?, search?, raised_by?
     */
    public function index(): void
    {
        Auth::requireAdmin();

        try {
            $pdo = Database::getConnection();

            $type = !empty($_GET['type']) ? trim(strtolower($_GET['type'])) : null;
            $status = !empty($_GET['status']) ? trim(strtolower($_GET['status'])) : null;
            $search = !empty($_GET['search']) ? trim($_GET['search']) : null;
            $raisedBy = !empty($_GET['raised_by']) ? (int)$_GET['raised_by'] : null;

            $sql = "
                SELECT 
                    r.id,
                    r.raised_by,
                    r.type,
                    r.subject,
                    r.description,
                    r.status,
                    r.resolved_by,
                    r.resolution_note,
                    r.created_at,
                    r.updated_at,
                    u_raise.full_name AS raised_by_name,
                    u_raise.email AS raised_by_email,
                    d.name AS department_name,
                    u_res.full_name AS resolver_name
                FROM requests r
                LEFT JOIN users u_raise ON r.raised_by = u_raise.id
                LEFT JOIN departments d ON u_raise.department_id = d.id
                LEFT JOIN users u_res ON r.resolved_by = u_res.id
                WHERE 1=1
            ";
            $params = [];

            if ($type !== null && in_array($type, self::ALLOWED_TYPES, true)) {
                $sql .= " AND r.type = :req_type";
                $params[':req_type'] = $type;
            }

            if ($status !== null && in_array($status, self::ALLOWED_STATUSES, true)) {
                $sql .= " AND r.status = :req_status";
                $params[':req_status'] = $status;
            }

            if ($raisedBy !== null && $raisedBy > 0) {
                $sql .= " AND r.raised_by = :raised_by";
                $params[':raised_by'] = $raisedBy;
            }

            if ($search !== null && $search !== '') {
                $sql .= " AND (r.subject LIKE :s1 OR r.description LIKE :s2 OR u_raise.full_name LIKE :s3)";
                $params[':s1'] = "%{$search}%";
                $params[':s2'] = "%{$search}%";
                $params[':s3'] = "%{$search}%";
            }

            $sql .= " ORDER BY r.created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($requests as &$req) {
                $req['id'] = (int)$req['id'];
                $req['raised_by'] = (int)$req['raised_by'];
                $req['resolved_by'] = $req['resolved_by'] !== null ? (int)$req['resolved_by'] : null;
            }

            Response::json(true, $requests, 'Requests retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve requests: ' . $e->getMessage(), 500);
        }
    }

    /**
     * PATCH /api/requests/{id} (Admin only)
     * Body: { status?, resolution_note? }
     */
    public function update(array $params): void
    {
        $admin = Auth::requireAdmin();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid request ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT * FROM requests WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$ticket) {
                Response::json(false, null, 'Ticket not found.', 404);
                return;
            }

            $body = json_decode(file_get_contents('php://input'), true) ?? [];

            $status = isset($body['status']) ? trim(strtolower($body['status'])) : $ticket['status'];
            if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                $status = $ticket['status'];
            }

            $resolutionNote = array_key_exists('resolution_note', $body)
                ? ($body['resolution_note'] !== null ? trim($body['resolution_note']) : null)
                : $ticket['resolution_note'];

            // Business rule: If status is resolved or closed, set resolved_by to admin id
            $resolvedBy = $ticket['resolved_by'];
            if ($status === 'resolved' || $status === 'closed') {
                $resolvedBy = (int)$admin['id'];
            }

            $updateStmt = $pdo->prepare("
                UPDATE requests SET
                    status = :status,
                    resolved_by = :resolved_by,
                    resolution_note = :resolution_note
                WHERE id = :id
            ");
            $updateStmt->execute([
                ':status'          => $status,
                ':resolved_by'     => $resolvedBy,
                ':resolution_note' => $resolutionNote,
                ':id'              => $id,
            ]);

            // Notify the employee who raised the ticket
            Notify::notify(
                (int)$ticket['raised_by'],
                'Ticket Status Updated',
                "Your {$ticket['type']} ticket '{$ticket['subject']}' status changed to '{$status}'.",
                'INFO',
                '/employee-requests.html'
            );

            Realtime::emit('ticket:updated', [
                'ticket_id' => $id,
                'status'    => $status,
                'title'     => '🎫 Ticket Status Updated',
                'message'   => "Your {$ticket['type']} ticket '{$ticket['subject']}' is now '{$status}'.",
                'type'      => 'INFO',
                'link'      => '/employee-requests.html',
            ], 'all', (int)$ticket['raised_by']);

            Realtime::emit('ticket:updated', [
                'ticket_id' => $id,
                'status'    => $status,
            ], 'admin');

            // Audit log
            Audit::logAction(
                (int)$admin['id'],
                'UPDATE_REQUEST',
                'requests',
                (string)$id,
                "Updated ticket #{$id} status to '{$status}'" . ($resolutionNote ? " (Note: {$resolutionNote})" : "")
            );

            $fetchStmt = $pdo->prepare("
                SELECT 
                    r.id, r.raised_by, r.type, r.subject, r.description, r.status,
                    r.resolved_by, r.resolution_note, r.created_at, r.updated_at,
                    u_raise.full_name AS raised_by_name,
                    u_res.full_name AS resolver_name
                FROM requests r
                LEFT JOIN users u_raise ON r.raised_by = u_raise.id
                LEFT JOIN users u_res ON r.resolved_by = u_res.id
                WHERE r.id = :id
            ");
            $fetchStmt->execute([':id' => $id]);
            $updated = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            if ($updated) {
                $updated['id'] = (int)$updated['id'];
                $updated['raised_by'] = (int)$updated['raised_by'];
                $updated['resolved_by'] = $updated['resolved_by'] !== null ? (int)$updated['resolved_by'] : null;
            }

            Response::json(true, $updated, 'Ticket updated successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to update ticket: ' . $e->getMessage(), 500);
        }
    }
}
