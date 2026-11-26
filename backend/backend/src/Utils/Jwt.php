<?php

namespace App\Utils;

use Firebase\JWT\JWT as FirebaseJWT;
use Firebase\JWT\Key;
use Exception;

class Jwt
{
    private static function getSecret(): string
    {
        return $_ENV['JWT_SECRET'] ?? 'easyems_super_secret_jwt_key_2026_x89f_development_secret';
    }

    public static function generateToken(array $payload, ?int $expiresIn = null): string
    {
        $secret = self::getSecret();
        $ttl = $expiresIn ?? (int)($_ENV['JWT_EXPIRES_IN'] ?? 86400);

        $now = time();
        $tokenPayload = array_merge([
            'iss' => 'easyems-api',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
        ], $payload);

        return FirebaseJWT::encode($tokenPayload, $secret, 'HS256');
    }

    public static function verifyToken(string $token): ?array
    {
        try {
            $secret = self::getSecret();
            $decoded = FirebaseJWT::decode($token, new Key($secret, 'HS256'));
            return (array)$decoded;
        } catch (Exception $e) {
            return null;
        }
    }
}
