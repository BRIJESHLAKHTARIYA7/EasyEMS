<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Audit;
use App\Utils\Jwt;
use App\Utils\Notify;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;
use PDOException;

class AuthController
{
    /**
     * Parse and sanitize JSON or form input
     */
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
     * POST /api/auth/signup
     * Public employee registration
     */
    public function signup(): void
    {
        $data = $this->getRequestData();

        $fullName = trim($data['full_name'] ?? '');
        $email = trim(strtolower($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $phone = isset($data['phone']) ? trim($data['phone']) : null;
        $departmentId = !empty($data['department_id']) ? (int)$data['department_id'] : null;
        $designation = isset($data['designation']) ? trim($data['designation']) : null;

        $errors = [];

        if (empty($fullName) || strlen($fullName) < 2) {
            $errors['full_name'] = 'Full name is required (minimum 2 characters).';
        }

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'A valid email address is required.';
        }

        if (empty($password) || strlen($password) < 6) {
            $errors['password'] = 'Password is required (minimum 6 characters).';
        }

        if (!empty($errors)) {
            Response::jsonError('Validation failed', 400, $errors);
        }

        try {
            $pdo = Database::getConnection();

            // Check if email already exists
            $checkStmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $checkStmt->execute([':email' => $email]);
            if ($checkStmt->fetch()) {
                Response::jsonError('Email address is already in use.', 400, [
                    'email' => 'This email address is already registered.'
                ]);
            }

            // Public signup always creates role=employee, status=pending
            $passwordHash = password_hash($password, PASSWORD_BCRYPT);

            $insertStmt = $pdo->prepare("
                INSERT INTO users (
                    full_name, email, password_hash, phone, role, status,
                    department_id, designation, created_at, updated_at
                ) VALUES (
                    :full_name, :email, :password_hash, :phone, 'employee', 'pending',
                    :department_id, :designation, NOW(), NOW()
                )
            ");

            $insertStmt->execute([
                ':full_name'     => $fullName,
                ':email'         => $email,
                ':password_hash' => $passwordHash,
                ':phone'         => $phone,
                ':department_id' => $departmentId,
                ':designation'   => $designation,
            ]);

            $newUserId = (int)$pdo->lastInsertId();

            // Audit Log
            Audit::logAction($newUserId, 'USER_SIGNUP', 'users', $newUserId, "Public employee signup: {$email}");

            // In-app Notification for user
            Notify::notify(
                $newUserId,
                'Registration Submitted',
                'Your account has been submitted and is pending administrator approval.',
                'INFO'
            );

            // Real-time event & notification to Administrators
            Realtime::emit('employee:registered', [
                'employee_id'   => $newUserId,
                'employee_name' => $fullName,
                'email'         => $email,
                'designation'   => $designation,
                'title'         => '🔔 New Employee Registered',
                'message'       => "{$fullName} has registered and is pending approval.",
                'type'          => 'INFO',
                'link'          => '/admin-employees.html',
                'action'        => 'view_employee',
            ], 'admin');

            // Fetch newly created user object (excluding password_hash)
            $fetchStmt = $pdo->prepare("
                SELECT id, full_name, email, phone, role, status, department_id, designation, created_at
                FROM users WHERE id = :id LIMIT 1
            ");
            $fetchStmt->execute([':id' => $newUserId]);
            $newUser = $fetchStmt->fetch(PDO::FETCH_ASSOC);

            Response::jsonSuccess([
                'user' => $newUser,
            ], 'Account created successfully. Your account is pending administrator approval before you can log in.', 201);

        } catch (PDOException $e) {
            Response::jsonError('Database error during signup: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST /api/auth/login
     * Public user authentication (Admin or Employee)
     */
    public function login(): void
    {
        $data = $this->getRequestData();

        $email = trim(strtolower($data['email'] ?? ''));
        $password = $data['password'] ?? '';
        $loginAs = trim(strtolower($data['login_as'] ?? 'employee'));

        $errors = [];
        if (empty($email)) {
            $errors['email'] = 'Email is required.';
        }
        if (empty($password)) {
            $errors['password'] = 'Password is required.';
        }
        if (!in_array($loginAs, ['admin', 'employee'], true)) {
            $errors['login_as'] = 'Login type must be either "admin" or "employee".';
        }

        if (!empty($errors)) {
            Response::jsonError('Validation failed', 400, $errors);
        }

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    id, full_name, email, password_hash, phone, role, status,
                    department_id, designation, manager_id, joining_date,
                    avatar_url, address, emergency_contact_name,
                    emergency_contact_phone, emergency_contact_relation,
                    created_at, updated_at
                FROM users 
                WHERE email = :email 
                LIMIT 1
            ");
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !password_verify($password, $user['password_hash'])) {
                Response::jsonError('Invalid email or password.', 401);
            }

            // Role Guard: check login_as against user's actual role if explicitly requested
            $userRole = strtolower($user['role']);
            if (!empty($data['login_as']) && $userRole !== $loginAs) {
                if ($loginAs === 'admin') {
                    Response::jsonError('This account does not have admin access. Please use the employee login instead.', 403);
                } else {
                    Response::jsonError('This is an administrator account. Please use the admin login instead.', 403);
                }
            }

            // Status Guard: check user account status
            $userStatus = strtolower($user['status']);
            if ($userStatus === 'pending') {
                Response::jsonError('Your account is awaiting approval by an administrator. Please check back later.', 403);
            } elseif ($userStatus === 'inactive') {
                Response::jsonError('Your account has been deactivated. Please contact your HR administrator.', 403);
            } elseif ($userStatus === 'rejected') {
                Response::jsonError('Your account registration was rejected. Please contact your HR administrator.', 403);
            } elseif ($userStatus !== 'active') {
                Response::jsonError('Your account is not active.', 403);
            }

            // Generate JWT
            $tokenPayload = [
                'id'        => (int)$user['id'],
                'email'     => $user['email'],
                'role'      => $user['role'],
                'full_name' => $user['full_name'],
            ];
            $token = Jwt::generateToken($tokenPayload);

            // Log action
            Audit::logAction($user['id'], 'USER_LOGIN', 'users', $user['id'], "User logged in as {$loginAs}");

            // Explicitly unset password_hash
            unset($user['password_hash']);

            Response::jsonSuccess([
                'token' => $token,
                'user'  => $user,
            ], 'Login successful');

        } catch (PDOException $e) {
            Response::jsonError('Database error during login: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/auth/me
     * Protected profile endpoint for currently authenticated user
     */
    public function me(): void
    {
        $authUser = Auth::requireActiveUser();
        $userId = (int)$authUser['id'];

        try {
            $pdo = Database::getConnection();

            $stmt = $pdo->prepare("
                SELECT 
                    u.id, u.full_name, u.email, u.phone, u.role, u.status,
                    u.department_id, d.name AS department_name, d.code AS department_code,
                    u.designation, u.manager_id, m.full_name AS manager_name,
                    u.joining_date, u.avatar_url, u.address,
                    u.emergency_contact_name, u.emergency_contact_phone, u.emergency_contact_relation,
                    u.pending_edits, u.created_at, u.updated_at
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                LEFT JOIN users m ON u.manager_id = m.id
                WHERE u.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $userId]);
            $userProfile = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userProfile) {
                Response::jsonError('User profile not found.', 404);
            }

            // Ensure password_hash is omitted
            unset($userProfile['password_hash']);

            // Parse pending_edits if present
            if (isset($userProfile['pending_edits']) && is_string($userProfile['pending_edits'])) {
                $userProfile['pending_edits'] = json_decode($userProfile['pending_edits'], true);
            }

            Response::jsonSuccess([
                'user' => $userProfile,
            ], 'User profile fetched successfully');

        } catch (PDOException $e) {
            Response::jsonError('Database error retrieving user profile: ' . $e->getMessage(), 500);
        }
    }
}
