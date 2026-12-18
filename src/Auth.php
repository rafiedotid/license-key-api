<?php
// JWT HS256 sederhana (HMAC) tanpa library eksternal.
class Auth
{
    private static function secret(): string
    {
        return Env::get('APP_SECRET', 'ganti-secret-ini-di-production');
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function issueToken(int $userId): string
    {
        $header  = self::b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = self::b64url(json_encode([
            'sub' => $userId,
            'iat' => time(),
            'exp' => time() + 7 * 24 * 3600,
        ]));
        $sig = self::b64url(hash_hmac('sha256', "$header.$payload", self::secret(), true));
        return "$header.$payload.$sig";
    }

    public static function verifyToken(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        [$header, $payload, $sig] = $parts;
        $expected = self::b64url(hash_hmac('sha256', "$header.$payload", self::secret(), true));
        if (!hash_equals($expected, $sig)) return null;
        $data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        if (!$data || ($data['exp'] ?? 0) < time()) return null;
        return (int) $data['sub'];
    }

    public static function newApiKey(): string
    {
        return 'lk_' . bin2hex(random_bytes(24));
    }
}
