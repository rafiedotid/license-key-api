<?php
function nowIso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function jsonOut($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function fail(string $message, int $status = 400): void
{
    jsonOut(['error' => $message], $status);
}

function bodyJson(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    return is_array($data) ? $data : [];
}

// Key format XXXX-XXXX-XXXX-XXXX tanpa karakter ambigu (tanpa I, L, O, 0, 1).
function generateLicenseKey(): string
{
    $charset = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $groups = [];
    for ($g = 0; $g < 4; $g++) {
        $group = '';
        for ($i = 0; $i < 4; $i++) {
            $group .= $charset[random_int(0, strlen($charset) - 1)];
        }
        $groups[] = $group;
    }
    return implode('-', $groups);
}

// Status efektif: revoked > expired > active.
function effectiveStatus(array $license): string
{
    if ($license['status'] === 'revoked') return 'revoked';
    if ($license['expires_at'] && strtotime($license['expires_at']) <= time()) return 'expired';
    return 'active';
}

function daysRemaining(?string $expiresAt): ?int
{
    if (!$expiresAt) return null;
    return max(0, (int) ceil((strtotime($expiresAt) - time()) / 86400));
}

function formatLicense(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'product_id' => (int) $row['product_id'],
        'license_key' => $row['license_key'],
        'status' => effectiveStatus($row),
        'max_devices' => (int) $row['max_devices'],
        'devices_used' => (int) ($row['devices_used'] ?? 0),
        'note' => $row['note'],
        'expires_at' => $row['expires_at'],
        'days_remaining' => daysRemaining($row['expires_at']),
        'created_at' => $row['created_at'],
    ];
}

// Rate limit sederhana per kunci (API key + IP), jendela 1 menit, disimpan di SQLite.
function rateLimit(string $key): bool
{
    $max = (int) Env::get('RATE_LIMIT_MAX', '60');
    $window = (int) floor(time() / 60);
    $pdo = Database::pdo();
    $stmt = $pdo->prepare('SELECT window_start, hits FROM rate_limits WHERE rl_key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['window_start'] !== $window) {
        $pdo->prepare('INSERT INTO rate_limits (rl_key, window_start, hits) VALUES (?, ?, 1)
                       ON CONFLICT(rl_key) DO UPDATE SET window_start = excluded.window_start, hits = 1')
            ->execute([$key, $window]);
        return true;
    }
    if ((int) $row['hits'] >= $max) return false;
    $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rl_key = ?')->execute([$key]);
    return true;
}
