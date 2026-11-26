<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

use App\Database;
use App\Utils\AttendanceCalculator;

$pdo = Database::getConnection();

echo "========================================================\n";
echo "E2E API TEST: SCHEDULE, OVERTIME, PAYSLIP & SECURITY\n";
echo "========================================================\n";

// 1. Ensure Admin and two Test Employees exist
$adminHash = password_hash('Admin@123', PASSWORD_BCRYPT);
$empHash = password_hash('Employee@123', PASSWORD_BCRYPT);

// Upsert Admin
$pdo->prepare("DELETE FROM users WHERE email = 'admin_test@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, created_at) VALUES ('Admin Tester', 'admin_test@easyems.com', :h, 'admin', 'active', NOW())")->execute([':h' => $adminHash]);
$adminId = (int)$pdo->lastInsertId();

// Upsert Employee 1 (Alice)
$pdo->prepare("DELETE FROM users WHERE email = 'alice_test@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, designation, created_at) VALUES ('Alice Engineer', 'alice_test@easyems.com', :h, 'employee', 'active', 'Software Engineer', NOW())")->execute([':h' => $empHash]);
$aliceId = (int)$pdo->lastInsertId();

// Upsert Employee 2 (Bob)
$pdo->prepare("DELETE FROM users WHERE email = 'bob_test@easyems.com'")->execute();
$pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, status, designation, created_at) VALUES ('Bob Designer', 'bob_test@easyems.com', :h, 'employee', 'active', 'UI/UX Designer', NOW())")->execute([':h' => $empHash]);
$bobId = (int)$pdo->lastInsertId();

echo "Created Test Users: Admin (ID: {$adminId}), Alice (ID: {$aliceId}), Bob (ID: {$bobId})\n";

// Helper for making internal API router calls
function callApi(string $method, string $uri, array $body = [], ?array $user = null): array {
    $router = new App\Router();
    
    // Set simulated request
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['CONTENT_TYPE'] = 'application/json';
    
    if ($user) {
        $token = App\Middleware\Auth::generateToken($user);
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";
    } else {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    // Set php://input buffer via mock or direct controller call
    // Let's load the routes in public/index.php
    ob_start();
    // Dispatch through router
    require __DIR__ . '/test_router_helper.php';
    $output = ob_get_clean();
    
    return json_decode($output, true) ?: ['raw' => $output];
}

echo "✓ Test harness initialized.\n";
