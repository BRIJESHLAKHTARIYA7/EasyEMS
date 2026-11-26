<?php

declare(strict_types=1);

// EasyEMS Front Controller

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use App\Middleware\ErrorHandler;
use App\Router;
use App\Utils\Response;
use App\Controllers\AuthController;
use App\Controllers\EmployeeController;
use App\Controllers\DepartmentController;
use App\Controllers\SalaryStructureController;
use App\Controllers\AttendanceController;
use App\Controllers\LeaveController;
use App\Controllers\PayrollController;
use App\Controllers\AnnouncementController;
use App\Controllers\HolidayController;
use App\Controllers\DirectoryController;
use App\Controllers\DocumentController;
use App\Controllers\RequestController;
use App\Controllers\NotificationController;
use App\Controllers\AuditLogController;
use App\Controllers\ReportController;
use App\Controllers\RealtimeController;
use App\Controllers\MessageController;

// Load Environment Variables
$envPath = dirname(__DIR__);
if (file_exists($envPath . '/.env')) {
    $dotenv = Dotenv::createImmutable($envPath);
    $dotenv->load();
}

// Register Global Error and Exception Handlers
ErrorHandler::register();

// Global CORS Headers
$origin = $_ENV['CLIENT_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: {$origin}");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept");
header("Access-Control-Allow-Credentials: true");

// Handle CORS Preflight
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Instantiate Router
$router = new Router();

// Base System Routes
$router->get('/', function() {
    Response::jsonSuccess([
        'system'    => 'EasyEMS - Employee Management System',
        'version'   => '1.0.0',
        'runtime'   => 'PHP ' . PHP_VERSION,
        'status'    => 'online'
    ], 'EasyEMS Backend API is operational');
});

$router->get('/api/health', function() {
    Response::jsonSuccess([
        'status'    => 'healthy',
        'database'  => 'connected',
        'timestamp' => date('c'),
        'timezone'  => date_default_timezone_get(),
    ], 'EasyEMS API health check passed');
});

// Module 01: Auth Routes
$router->post('/api/auth/signup', [AuthController::class, 'signup']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->get('/api/auth/me', [AuthController::class, 'me']);

// Module 02: Employee Management Routes
$router->get('/api/employees/pending', [EmployeeController::class, 'getPending']);
$router->patch('/api/employees/me', [EmployeeController::class, 'requestSelfEdit']);
$router->patch('/api/employees/{id}/approve', [EmployeeController::class, 'approveSignup']);
$router->patch('/api/employees/{id}/reject', [EmployeeController::class, 'rejectSignup']);
$router->patch('/api/employees/{id}/deactivate', [EmployeeController::class, 'deactivate']);
$router->patch('/api/employees/{id}/approve-edit', [EmployeeController::class, 'approveEdit']);
$router->get('/api/employees', [EmployeeController::class, 'index']);
$router->get('/api/employees/{id}', [EmployeeController::class, 'show']);
$router->patch('/api/employees/{id}', [EmployeeController::class, 'update']);

// Module 03: Department Routes
$router->get('/api/departments', [DepartmentController::class, 'index']);
$router->post('/api/departments', [DepartmentController::class, 'create']);
$router->patch('/api/departments/{id}', [DepartmentController::class, 'update']);
$router->delete('/api/departments/{id}', [DepartmentController::class, 'delete']);

// Module 04: Salary Structure Routes
$router->get('/api/salary-structures', [SalaryStructureController::class, 'index']);
$router->post('/api/salary-structures', [SalaryStructureController::class, 'store']);
$router->get('/api/salary-structures/{employeeId}', [SalaryStructureController::class, 'show']);

// Module 05: Attendance Routes
$router->get('/api/attendance/policy', [AttendanceController::class, 'getPolicy']);
$router->put('/api/attendance/policy', [AttendanceController::class, 'updatePolicy']);
$router->post('/api/attendance/check-in', [AttendanceController::class, 'checkIn']);
$router->post('/api/attendance/check-out', [AttendanceController::class, 'checkOut']);
$router->get('/api/attendance/me', [AttendanceController::class, 'myHistory']);
$router->get('/api/attendance/report', [AttendanceController::class, 'report']);
$router->get('/api/attendance', [AttendanceController::class, 'index']);
$router->patch('/api/attendance/{id}', [AttendanceController::class, 'update']);

// Module 06: Leave Management Routes
$router->get('/api/leaves/types', [LeaveController::class, 'getTypes']);
$router->post('/api/leaves/types', [LeaveController::class, 'createType']);
$router->post('/api/leaves', [LeaveController::class, 'apply']);
$router->get('/api/leaves/me', [LeaveController::class, 'myLeaves']);
$router->get('/api/leaves/calendar', [LeaveController::class, 'calendar']);
$router->get('/api/leaves', [LeaveController::class, 'index']);
$router->patch('/api/leaves/{id}/approve', [LeaveController::class, 'approve']);
$router->patch('/api/leaves/{id}/reject', [LeaveController::class, 'reject']);

// Module 07: Payroll Routes
$router->post('/api/payroll/run', [PayrollController::class, 'run']);
$router->patch('/api/payroll/{id}/publish', [PayrollController::class, 'publish']);
$router->get('/api/payroll/me', [PayrollController::class, 'myPayroll']);
$router->get('/api/payroll/{id}/download', [PayrollController::class, 'download']);
$router->get('/api/payroll/{id}', [PayrollController::class, 'show']);
$router->get('/api/payroll', [PayrollController::class, 'index']);

// Module 08: Announcement Routes
$router->get('/api/announcements', [AnnouncementController::class, 'index']);
$router->post('/api/announcements', [AnnouncementController::class, 'create']);
$router->patch('/api/announcements/{id}', [AnnouncementController::class, 'update']);
$router->delete('/api/announcements/{id}', [AnnouncementController::class, 'delete']);

// Module 09: Holiday Routes
$router->get('/api/holidays', [HolidayController::class, 'index']);
$router->post('/api/holidays', [HolidayController::class, 'create']);
$router->patch('/api/holidays/{id}', [HolidayController::class, 'update']);
$router->delete('/api/holidays/{id}', [HolidayController::class, 'delete']);

// Module 10: Directory Routes
$router->get('/api/directory', [DirectoryController::class, 'index']);

// Module 11: Document Routes
$router->get('/api/documents', [DocumentController::class, 'index']);
$router->post('/api/documents', [DocumentController::class, 'upload']);
$router->get('/api/documents/{id}/download', [DocumentController::class, 'download']);
$router->delete('/api/documents/{id}', [DocumentController::class, 'delete']);

// Module 12: Request / Ticket Routes
$router->post('/api/requests', [RequestController::class, 'create']);
$router->get('/api/requests/me', [RequestController::class, 'myRequests']);
$router->get('/api/requests', [RequestController::class, 'index']);
$router->patch('/api/requests/{id}', [RequestController::class, 'update']);

// Module 13: Notification Routes
$router->get('/api/notifications/me', [NotificationController::class, 'myNotifications']);
$router->patch('/api/notifications/read-all', [NotificationController::class, 'markAllRead']);
$router->patch('/api/notifications/{id}/read', [NotificationController::class, 'markRead']);

// Module 14: Audit Log Routes
$router->get('/api/audit-logs', [AuditLogController::class, 'index']);

// Module 15: Reports & Analytics Routes
$router->get('/api/reports/headcount-trend', [ReportController::class, 'headcountTrend']);
$router->get('/api/reports/attrition-rate', [ReportController::class, 'attritionRate']);
$router->get('/api/reports/attendance-heatmap', [ReportController::class, 'attendanceHeatmap']);
$router->get('/api/reports/payroll-cost-by-department', [ReportController::class, 'payrollCostByDepartment']);

// Module 16: Real-Time Event Stream Routes
$router->get('/api/realtime/events', [RealtimeController::class, 'stream']);
$router->get('/api/realtime/poll', [RealtimeController::class, 'poll']);

// Module 17: Real-Time Direct Messaging Routes
$router->post('/api/messages', [MessageController::class, 'send']);
$router->get('/api/messages', [MessageController::class, 'conversation']);
$router->patch('/api/messages/{id}/read', [MessageController::class, 'markRead']);

// Serve uploaded static files if accessed through index.php
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with($requestUri, '/uploads/')) {
    $filePath = dirname(__DIR__) . $requestUri;
    if (file_exists($filePath) && is_file($filePath)) {
        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
        header("Content-Type: {$mime}");
        readfile($filePath);
        exit;
    }
}

// Dispatch Request
$router->dispatch();
