<?php

namespace App\Controllers;

use App\Database;
use App\Utils\Response;
use App\Utils\Audit;
use App\Utils\Notify;
use App\Middleware\Auth;
use PDO;
use Exception;

class DocumentController
{
    private const ALLOWED_TYPES = ['policy', 'offer-letter', 'contract', 'tax', 'other'];

    /**
     * GET /api/documents
     * Admin: sees all documents (with optional filters: employee_id, type, search)
     * Employee: sees company-wide (employee_id IS NULL) OR own documents (employee_id = currentUserId)
     */
    public function index(): void
    {
        $user = Auth::authenticate();
        $isAdmin = ($user['role'] === 'admin');

        try {
            $pdo = Database::getConnection();

            $type = !empty($_GET['type']) ? trim($_GET['type']) : null;
            $search = !empty($_GET['search']) ? trim($_GET['search']) : null;
            $employeeIdFilter = isset($_GET['employee_id']) ? trim($_GET['employee_id']) : null;

            $sql = "
                SELECT 
                    d.id,
                    d.title,
                    d.file_url,
                    d.type,
                    d.employee_id,
                    d.uploaded_by,
                    d.created_at,
                    d.updated_at,
                    u_emp.full_name AS employee_name,
                    u_emp.email AS employee_email,
                    u_up.full_name AS uploaded_by_name
                FROM documents d
                LEFT JOIN users u_emp ON d.employee_id = u_emp.id
                LEFT JOIN users u_up ON d.uploaded_by = u_up.id
                WHERE 1=1
            ";
            $params = [];

            if ($isAdmin) {
                if ($employeeIdFilter !== null && $employeeIdFilter !== '' && $employeeIdFilter !== 'all') {
                    if ($employeeIdFilter === 'company' || $employeeIdFilter === '0' || $employeeIdFilter === 'null') {
                        $sql .= " AND d.employee_id IS NULL";
                    } else {
                        $sql .= " AND d.employee_id = :emp_filter";
                        $params[':emp_filter'] = (int)$employeeIdFilter;
                    }
                }
            } else {
                // Strict isolation: Employee sees company-wide + own documents only
                $sql .= " AND (d.employee_id IS NULL OR d.employee_id = :current_user_id)";
                $params[':current_user_id'] = (int)$user['id'];
            }

            if ($type !== null && in_array($type, self::ALLOWED_TYPES, true)) {
                $sql .= " AND d.type = :doc_type";
                $params[':doc_type'] = $type;
            }

            if ($search !== null && $search !== '') {
                $sql .= " AND (d.title LIKE :s1 OR d.type LIKE :s2)";
                $params[':s1'] = "%{$search}%";
                $params[':s2'] = "%{$search}%";
            }

            $sql .= " ORDER BY d.created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Format data
            foreach ($docs as &$doc) {
                $doc['id'] = (int)$doc['id'];
                $doc['employee_id'] = $doc['employee_id'] !== null ? (int)$doc['employee_id'] : null;
                $doc['uploaded_by'] = (int)$doc['uploaded_by'];
                $doc['is_company_wide'] = ($doc['employee_id'] === null);
            }

            Response::json(true, $docs, 'Documents retrieved successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to retrieve documents: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/documents (Admin only)
     * Accepts multipart/form-data or JSON payload
     * Fields: title, type (policy|offer-letter|contract|tax|other), employee_id (optional), file
     */
    public function upload(): void
    {
        $user = Auth::requireAdmin();

        $title = '';
        $type = 'other';
        $employeeId = null;
        $fileUrl = null;

        // Check if multipart form or JSON
        $isMultipart = !empty($_FILES);

        if ($isMultipart) {
            $title = trim($_POST['title'] ?? '');
            $type = trim($_POST['type'] ?? 'other');
            $employeeIdInput = $_POST['employee_id'] ?? null;
            if ($employeeIdInput !== null && $employeeIdInput !== '' && $employeeIdInput !== '0' && $employeeIdInput !== 'null') {
                $employeeId = (int)$employeeIdInput;
            }

            if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                Response::json(false, null, 'A valid file upload is required.', 400);
                return;
            }

            $uploadedFile = $_FILES['file'];
            $origName = basename($uploadedFile['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            $allowedExtensions = ['pdf', 'doc', 'docx', 'txt', 'png', 'jpg', 'jpeg', 'xls', 'xlsx', 'zip', 'csv'];
            if (!in_array($ext, $allowedExtensions, true)) {
                Response::json(false, null, "Unsupported file extension '.{$ext}'. Allowed: " . implode(', ', $allowedExtensions), 400);
                return;
            }

            $uploadDir = dirname(__DIR__, 2) . '/uploads/documents';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }

            $safeFilename = 'doc_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destPath = $uploadDir . '/' . $safeFilename;

            if (!move_uploaded_file($uploadedFile['tmp_name'], $destPath)) {
                Response::json(false, null, 'Failed to save uploaded file on server.', 500);
                return;
            }

            $fileUrl = '/uploads/documents/' . $safeFilename;
        } else {
            // Support JSON payload with file_url or file_base64
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $title = trim($body['title'] ?? '');
            $type = trim($body['type'] ?? 'other');
            $employeeIdInput = $body['employee_id'] ?? null;
            if ($employeeIdInput !== null && $employeeIdInput !== '' && $employeeIdInput !== '0' && $employeeIdInput !== 'null') {
                $employeeId = (int)$employeeIdInput;
            }

            if (!empty($body['file_url'])) {
                $fileUrl = trim($body['file_url']);
            } elseif (!empty($body['file_base64'])) {
                $uploadDir = dirname(__DIR__, 2) . '/uploads/documents';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                $filename = !empty($body['filename']) ? basename($body['filename']) : 'document.pdf';
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'pdf';
                $safeFilename = 'doc_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                $destPath = $uploadDir . '/' . $safeFilename;

                $decodedData = base64_decode($body['file_base64']);
                if ($decodedData === false) {
                    Response::json(false, null, 'Invalid base64 encoded file data.', 400);
                    return;
                }

                file_put_contents($destPath, $decodedData);
                $fileUrl = '/uploads/documents/' . $safeFilename;
            } else {
                // If in dev/test, generate a mock document file if not supplied
                $uploadDir = dirname(__DIR__, 2) . '/uploads/documents';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $safeFilename = 'doc_' . time() . '_' . bin2hex(random_bytes(4)) . '.txt';
                file_put_contents($uploadDir . '/' . $safeFilename, "EasyEMS Document: {$title}\nGenerated on " . date('Y-m-d H:i:s'));
                $fileUrl = '/uploads/documents/' . $safeFilename;
            }
        }

        if (empty($title)) {
            Response::json(false, null, 'Document title is required.', 400);
            return;
        }

        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            $type = 'other';
        }

        try {
            $pdo = Database::getConnection();

            // If employee_id is specified, verify employee exists
            if ($employeeId !== null) {
                $stmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = :id");
                $stmt->execute([':id' => $employeeId]);
                $emp = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$emp) {
                    Response::json(false, null, "Target employee ID {$employeeId} does not exist.", 404);
                    return;
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO documents (title, file_url, type, employee_id, uploaded_by, created_at)
                VALUES (:title, :file_url, :type, :employee_id, :uploaded_by, NOW())
            ");
            $stmt->execute([
                ':title'       => $title,
                ':file_url'    => $fileUrl,
                ':type'        => $type,
                ':employee_id' => $employeeId,
                ':uploaded_by' => (int)$user['id'],
            ]);

            $docId = (int)$pdo->lastInsertId();

            // Dispatches notification if attached to a specific employee
            if ($employeeId !== null) {
                Notify::notify(
                    $employeeId,
                    'New Document Available',
                    "A new {$type} document ('{$title}') has been added to your employee files.",
                    'INFO',
                    $fileUrl
                );
            }

            Audit::logAction(
                (int)$user['id'],
                'UPLOAD_DOCUMENT',
                'documents',
                (string)$docId,
                "Uploaded document '{$title}' ({$type})" . ($employeeId ? " for employee ID {$employeeId}" : " (Company-wide)")
            );

            // Return created record
            $stmt = $pdo->prepare("
                SELECT 
                    d.id, d.title, d.file_url, d.type, d.employee_id, d.uploaded_by, d.created_at,
                    u_emp.full_name AS employee_name,
                    u_up.full_name AS uploaded_by_name
                FROM documents d
                LEFT JOIN users u_emp ON d.employee_id = u_emp.id
                LEFT JOIN users u_up ON d.uploaded_by = u_up.id
                WHERE d.id = :id
            ");
            $stmt->execute([':id' => $docId]);
            $created = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($created) {
                $created['id'] = (int)$created['id'];
                $created['employee_id'] = $created['employee_id'] !== null ? (int)$created['employee_id'] : null;
                $created['uploaded_by'] = (int)$created['uploaded_by'];
                $created['is_company_wide'] = ($created['employee_id'] === null);
            }

            Response::json(true, $created, 'Document uploaded successfully.', 201);
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to upload document: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/documents/{id}/download
     * Secure download route validating employee document isolation
     */
    public function download(array $params): void
    {
        $user = Auth::authenticate();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid document ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT * FROM documents WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$doc) {
                Response::json(false, null, 'Document not found.', 404);
                return;
            }

            // Security check: Employee can only download company-wide documents or their own personal documents
            if ($user['role'] !== 'admin' && $doc['employee_id'] !== null && (int)$doc['employee_id'] !== (int)$user['id']) {
                Response::json(false, null, 'Access denied: You do not have permission to view this document.', 403);
                return;
            }

            $filePath = dirname(__DIR__, 2) . $doc['file_url'];
            if (!file_exists($filePath) || !is_file($filePath)) {
                Response::json(false, null, 'Document file not found on disk.', 404);
                return;
            }

            $mime = mime_content_type($filePath) ?: 'application/octet-stream';
            $filename = basename($doc['file_url']);

            header("Content-Type: {$mime}");
            header("Content-Disposition: attachment; filename=\"{$filename}\"");
            header("Content-Length: " . filesize($filePath));
            header("Cache-Control: private, max-age=0, must-revalidate");
            header("Pragma: public");

            readfile($filePath);
            exit;
        } catch (Exception $e) {
            Response::json(false, null, 'Download failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/documents/{id} (Admin only)
     */
    public function delete(array $params): void
    {
        $user = Auth::requireAdmin();
        $id = (int)($params['id'] ?? 0);

        if ($id <= 0) {
            Response::json(false, null, 'Invalid document ID.', 400);
            return;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT id, title, file_url, type, employee_id FROM documents WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$doc) {
                Response::json(false, null, 'Document not found.', 404);
                return;
            }

            // Attempt to remove physical file
            $filePath = dirname(__DIR__, 2) . $doc['file_url'];
            if (file_exists($filePath) && is_file($filePath)) {
                @unlink($filePath);
            }

            $delStmt = $pdo->prepare("DELETE FROM documents WHERE id = :id");
            $delStmt->execute([':id' => $id]);

            Audit::logAction(
                (int)$user['id'],
                'DELETE_DOCUMENT',
                'documents',
                (string)$id,
                "Deleted document '{$doc['title']}' (ID: {$id})"
            );

            Response::json(true, null, 'Document deleted successfully.');
        } catch (Exception $e) {
            Response::json(false, null, 'Failed to delete document: ' . $e->getMessage(), 500);
        }
    }
}
