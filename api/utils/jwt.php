<?php

require_once dirname(__DIR__) . '/config/env.php';

class JWTHandler
{
    public static function signingEnabled(): bool
    {
        return strlen((string)getenv('CRM_TOKEN_SIGNING_KEY')) >= 32;
    }

    public function generateToken($user)
    {
        $payload = base64_encode(json_encode([
            'id' => $user['id'],
            'role' => $user['role'],
            'exp' => time() + 60 * 60 * 8,
        ]));
        return self::signingEnabled() ? $payload . '.' . $this->signature($payload) : $payload;
    }

    public function validateToken($token)
    {
        $parts = explode('.', $token);
        if (self::signingEnabled()) {
            if (count($parts) !== 2 || !hash_equals($this->signature($parts[0]), $parts[1])) return false;
        } elseif (count($parts) !== 1) {
            return false;
        }
        $decoded = base64_decode($parts[0], true);
        $data = $decoded === false ? null : json_decode($decoded, true);
        if (!is_array($data) || !isset($data['exp'], $data['id'], $data['role']) || $data['exp'] < time()) return false;
        return $data;
    }

    private function signature(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string)getenv('CRM_TOKEN_SIGNING_KEY'));
    }
}
