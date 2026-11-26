<?php

namespace App\Controllers;

use App\Database;
use App\Middleware\Auth;
use App\Utils\Jwt;
use App\Utils\Realtime;
use App\Utils\Response;
use PDO;

class RealtimeController
{
    /**
     * GET /api/realtime/events
     * Server-Sent Events (SSE) stream
     */
    public function stream(): void
    {
        // Disable output buffering
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        // Set SSE headers
        header('Content-Type: text/event-stream; charset=UTF-8');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('Access-Control-Allow-Origin: *');

        // Authenticate User from header or query param
        $token = $_GET['token'] ?? null;
        if (!$token) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];
            }
        }

        if (!$token) {
            echo "event: error\n";
            echo "data: " . json_encode(['message' => 'Missing authentication token']) . "\n\n";
            flush();
            exit;
        }

        $payload = Jwt::decode($token);
        if (!$payload || empty($payload['sub'])) {
            echo "event: error\n";
            echo "data: " . json_encode(['message' => 'Invalid or expired token']) . "\n\n";
            flush();
            exit;
        }

        $userId = (int)$payload['sub'];
        $userRole = strtolower($payload['role'] ?? 'employee');

        // Determine starting event ID
        $lastEventId = 0;
        if (isset($_SERVER['HTTP_LAST_EVENT_ID'])) {
            $lastEventId = (int)$_SERVER['HTTP_LAST_EVENT_ID'];
        } elseif (isset($_GET['last_event_id'])) {
            $lastEventId = (int)$_GET['last_event_id'];
        }

        if ($lastEventId === 0) {
            // Default to latest event ID - 1 to catch immediate fresh events
            try {
                $pdo = Database::getConnection();
                $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM system_events")->fetchColumn();
                $lastEventId = max(0, $maxId);
            } catch (\Exception $e) {
                $lastEventId = 0;
            }
        }

        // Send initial connection handshake
        echo "event: connected\n";
        echo "data: " . json_encode([
            'status'        => 'connected',
            'user_id'       => $userId,
            'role'          => $userRole,
            'last_event_id' => $lastEventId,
            'timestamp'     => date('c')
        ]) . "\n\n";
        flush();

        $startTime = time();
        $maxDuration = 25; // Close connection after 25s so PHP threads release cleanly; EventSource reconnects instantly

        while (time() - $startTime < $maxDuration) {
            if (connection_aborted()) {
                break;
            }

            $events = Realtime::getEventsSince($lastEventId, $userRole, $userId, 50);

            if (!empty($events)) {
                foreach ($events as $event) {
                    $eventId = $event['id'];
                    $lastEventId = max($lastEventId, $eventId);

                    echo "id: {$eventId}\n";
                    echo "event: {$event['event_type']}\n";
                    echo "data: " . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                }
                flush();
            } else {
                // Heartbeat keepalive comment
                echo ": keepalive\n\n";
                flush();
            }

            usleep(500000); // Check every 500ms
        }

        exit;
    }

    /**
     * GET /api/realtime/poll
     * Fallback poll endpoint for fast sync
     */
    public function poll(): void
    {
        $user = Auth::authenticate();
        $userId = (int)$user['id'];
        $userRole = strtolower($user['role'] ?? 'employee');

        $lastEventId = max(0, (int)($_GET['last_event_id'] ?? 0));
        $events = Realtime::getEventsSince($lastEventId, $userRole, $userId, 50);

        $newLastId = $lastEventId;
        foreach ($events as $e) {
            if ($e['id'] > $newLastId) {
                $newLastId = $e['id'];
            }
        }

        Response::json(true, [
            'events'        => $events,
            'last_event_id' => $newLastId,
            'count'         => count($events),
        ], 'Real-time events polled successfully');
    }
}
