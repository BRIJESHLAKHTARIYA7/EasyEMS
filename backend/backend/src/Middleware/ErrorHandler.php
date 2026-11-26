<?php

namespace App\Middleware;

use App\Utils\Response;
use Throwable;

class ErrorHandler
{
    public static function register(): void
    {
        // Custom error handler for standard PHP warnings/errors
        set_error_handler([self::class, 'handleError']);

        // Custom exception handler
        set_exception_handler([self::class, 'handleException']);

        // Custom fatal error shutdown handler
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleError(int $errno, string $errstr, string $errfile, int $errline): bool
    {
        if (!(error_reporting() & $errno)) {
            return false;
        }

        $isDev = ($_ENV['APP_ENV'] ?? 'production') === 'development';
        $message = $isDev ? "PHP Error: [{$errno}] {$errstr} in {$errfile} on line {$errline}" : "An internal server error occurred.";

        error_log("PHP Error: [{$errno}] {$errstr} in {$errfile} on line {$errline}");

        // If error is fatal, respond with JSON
        if (in_array($errno, [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE])) {
            Response::jsonError($message, 500);
        }

        return true;
    }

    public static function handleException(Throwable $e): void
    {
        error_log("Uncaught Exception: " . $e->getMessage() . "\n" . $e->getTraceAsString());

        $isDev = ($_ENV['APP_ENV'] ?? 'development') === 'development';
        $statusCode = ($e->getCode() >= 400 && $e->getCode() <= 599) ? (int)$e->getCode() : 500;

        $message = $isDev ? $e->getMessage() : "An unexpected server error occurred.";
        $errors = $isDev ? ['trace' => explode("\n", $e->getTraceAsString())] : null;

        Response::jsonError($message, $statusCode, $errors);
    }

    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            error_log("Fatal Shutdown Error: {$error['message']} in {$error['file']} on line {$error['line']}");
            Response::jsonError("A fatal server error occurred.", 500);
        }
    }

    public static function handleNotFound(?string $path = null): void
    {
        $route = $path ?? ($_SERVER['REQUEST_URI'] ?? '');
        Response::jsonError("API Route '{$route}' not found.", 404);
    }
}
