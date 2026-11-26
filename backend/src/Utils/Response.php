<?php

namespace App\Utils;

class Response
{
    public static function jsonSuccess(mixed $data = null, ?string $message = null, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');

        $response = [
            'success' => true,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        if ($message !== null) {
            $response['message'] = $message;
        }

        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function jsonError(string $message, int $statusCode = 400, ?array $errors = null): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');

        $response = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null && !empty($errors)) {
            $response['errors'] = $errors;
        }

        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function json(bool $success, mixed $data = null, ?string $message = null, int $statusCode = 200, ?array $errors = null): void
    {
        if ($success) {
            self::jsonSuccess($data, $message, $statusCode);
        } else {
            self::jsonError($message ?? 'An error occurred', $statusCode, $errors);
        }
    }
}
