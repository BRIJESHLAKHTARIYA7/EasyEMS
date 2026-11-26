<?php

namespace App\Middleware;

use App\Database;
use App\Utils\Jwt;
use App\Utils\Response;
use PDO;

class Auth
{
    private static ?array $authenticatedUser = null;

    /**
     * Retrieve Bearer token from HTTP headers
     */
    public static function getBearerToken(): ?string
    {
        $headers = null;
        if (isset($_SERVER['Authorization'])) {
            $headers = trim($_SERVER['Authorization']);
        } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            if (isset($requestHeaders['Authorization'])) {
                $headers = trim($requestHeaders['Authorization']);
            } elseif (isset($requestHeaders['authorization'])) {
                $headers = trim($requestHeaders['authorization']);
            }
        }

        if (!empty($headers)) {
            if (preg_match('/Bearer\s(\S+)/i', $headers, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * Require a valid JWT token
     * @return array Decoded JWT payload
     */
    public static function requireAuth(): array
    {
        $token = self::getBearerToken();
        if (!$token) {
            Response::jsonError("Authentication token is missing or malformed.", 401);
        }

        $payload = Jwt::verifyToken($token);
        if (!$payload) {
            Response::jsonError("Invalid, expired, or tampered authentication token.", 401);
        }

        self::$authenticatedUser = $payload;
        return $payload;
    }

    /**
     * Require one of the specified roles
     * @param array|string $roles
     * @return array
     */
    public static function requireRole(array|string $roles): array
    {
        $user = self::$authenticatedUser ?? self::requireAuth();
        $allowedRoles = is_array($roles) ? $roles : [$roles];

        $userRole = strtolower($user['role'] ?? '');
        $normalizedAllowed = array_map('strtolower', $allowedRoles);

        if (!in_array($userRole, $normalizedAllowed, true)) {
            Response::jsonError("Access forbidden: insufficient permissions.", 403);
        }

        return $user;
    }

    /**
     * Ensure the user is still active in the database
     */
    public static function requireActiveUser(): array
    {
        $user = self::$authenticatedUser ?? self::requireAuth();
        $userId = $user['id'] ?? null;

        if (!$userId) {
            Response::jsonError("Invalid user session context.", 401);
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT id, email, role, status FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $dbUser = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$dbUser) {
                Response::jsonError("User account not found.", 401);
            }

            if (strtolower($dbUser['status']) !== 'active') {
                Response::jsonError("User account is inactive, suspended, or awaiting approval.", 403);
            }

            return array_merge($user, $dbUser);
        } catch (\PDOException $e) {
            Response::jsonError("Database verification error: " . $e->getMessage(), 500);
        }

        return $user;
    }

    public static function requireAdmin(): array
    {
        return self::requireRole('admin');
    }

    public static function authenticate(): array
    {
        return self::requireAuth();
    }

    public static function getUser(): ?array
    {
        return self::$authenticatedUser;
    }
}
