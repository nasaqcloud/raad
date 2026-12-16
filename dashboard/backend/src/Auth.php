<?php

declare(strict_types=1);

namespace Raad;

use Raad\Services\DB;

/**
 * Authentication handler for Raad.
 *
 * Supports two authentication methods:
 * 1. WHM session (REMOTE_USER == root) — for iframe-embedded UI
 * 2. API token (Bearer token in Authorization header) — for REST API calls
 */
class Auth
{
    /** Config key used to store the hashed API token */
    private const TOKEN_CONFIG_KEY = 'api_token_hash';

    /**
     * Verify that the current request is authenticated.
     * Checks WHM session first, then Bearer token.
     */
    public static function verifyWhmSession(): bool
    {
        // Method 1: WHM sets REMOTE_USER environment variable (server-controlled, cannot be forged by client)
        // H1 FIX: أُزيل HTTP_X_CPANEL_AUTH_USER — مصدره هيدر HTTP يُرسله العميل وقابل للتزوير
        // يُعتمد فقط على REMOTE_USER الذي يضبطه Apache/cpsrvd داخلياً
        $remoteUser = $_ENV['REMOTE_USER']
            ?? $_SERVER['REMOTE_USER']
            ?? '';

        if ($remoteUser === 'root') {
            return true;
        }

        // Method 2: Bearer token for standalone REST API calls
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($authHeader, 'Bearer ')) {
            $token = substr($authHeader, 7);
            return self::verifyApiToken($token);
        }

        return false;
    }

    /**
     * Require authentication — sends 401 JSON and exits if not authenticated.
     */
    public static function requireAuth(): void
    {
        if (!self::verifyWhmSession()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success'   => false,
                'data'      => null,
                'error'     => 'Unauthorized. Valid WHM session or API token required.',
                'timestamp' => date('c'),
            ], JSON_THROW_ON_ERROR);
            exit;
        }
    }

    /**
     * Generate a new secure API token and store its hash in config.
     * Returns the plaintext token (shown only once — store it securely).
     */
    public static function generateApiToken(): string
    {
        $token = bin2hex(random_bytes(32)); // 64-char hex token
        $hash  = hash('sha256', $token);

        DB::getInstance()->setConfig(self::TOKEN_CONFIG_KEY, $hash);

        return $token;
    }

    /**
     * Verify an API token against the stored hash.
     */
    public static function verifyApiToken(string $token): bool
    {
        if (strlen($token) < 32) {
            return false;
        }

        $storedHash = DB::getInstance()->getConfig(self::TOKEN_CONFIG_KEY);
        if ($storedHash === null) {
            return false;
        }

        // hash_equals prevents timing attacks
        return hash_equals($storedHash, hash('sha256', $token));
    }
}
