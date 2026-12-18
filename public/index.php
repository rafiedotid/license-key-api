<?php
// License Key API — PHP murni tanpa framework.
// Jalan: php -S localhost:8000 -t public public/index.php

$root = dirname(__DIR__);
require $root . '/src/Env.php';
Env::load($root . '/.env');
require $root . '/src/Database.php';
require $root . '/src/Auth.php';
require $root . '/src/Helpers.php';

$pdo = Database::pdo();
$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';

// ---------- helper auth ----------
function requireUser(PDO $pdo): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) fail('Token tidak ada', 401);
    $userId = Auth::verifyToken(trim($m[1]));
    if (!$userId) fail('Token tidak valid atau kedaluwarsa', 401);
    $stmt = $pdo->prepare('SELECT id, name, email, api_key, created_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) fail('User tidak ditemukan', 401);
    return $user;
}

function publicUser(array $u): array
{
    return ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'api_key' => $u['api_key']];
}

function ownProduct(PDO $pdo, int $userId, int $productId): array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ? AND user_id = ?');
    $stmt->execute([$productId, $userId]);
    $p = $stmt->fetch();
    if (!$p) fail('Produk tidak ditemukan', 404);
    return $p;
}

function ownLicense(PDO $pdo, int $userId, int $licenseId): array
{
    $stmt = $pdo->prepare(
        'SELECT l.*, (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id) AS devices_used
         FROM licenses l JOIN products p ON p.id = l.product_id
         WHERE l.id = ? AND p.user_id = ?'
    );
    $stmt->execute([$licenseId, $userId]);
    $l = $stmt->fetch();
    if (!$l) fail('Lisensi tidak ditemukan', 404);
    return $l;
}

// ---------- routing ----------
try {

if ($path === '/' && $method === 'GET') {
    jsonOut(['service' => 'License Key API', 'status' => 'ok']);
}

// ===== Auth =====
if ($path === '/api/auth/register' && $method === 'POST') {
    $b = bodyJson();
    $name = trim($b['name'] ?? '');
    $email = strtolower(trim($b['email'] ?? ''));
    $password = $b['password'] ?? '';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
        fail('Nama, email valid, dan password minimal 6 karakter wajib diisi');
    }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    if ($stmt->fetch()) fail('Email sudah terdaftar', 409);

    $apiKey = Auth::newApiKey();
    $pdo->prepare('INSERT INTO users (name, email, password_hash, api_key, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $apiKey, nowIso()]);
    $id = (int) $pdo->lastInsertId();
    jsonOut([
        'user' => ['id' => $id, 'name' => $name, 'email' => $email, 'api_key' => $apiKey],
        'token' => Auth::issueToken($id),
    ], 201);
}

if ($path === '/api/auth/login' && $method === 'POST') {
    $b = bodyJson();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([strtolower(trim($b['email'] ?? ''))]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($b['password'] ?? '', $user['password_hash'])) {
        fail('Email atau password salah', 401);
    }
    jsonOut(['user' => publicUser($user), 'token' => Auth::issueToken((int) $user['id'])]);
}

if ($path === '/api/auth/me' && $method === 'GET') {
    jsonOut(['user' => publicUser(requireUser($pdo))]);
}

if ($path === '/api/auth/regenerate-api-key' && $method === 'POST') {
    $user = requireUser($pdo);
    $apiKey = Auth::newApiKey();
    $pdo->prepare('UPDATE users SET api_key = ? WHERE id = ?')->execute([$apiKey, $user['id']]);
    jsonOut(['api_key' => $apiKey]);
}

// ===== Produk =====
if ($path === '/api/products' && $method === 'POST') {
    $user = requireUser($pdo);
    $b = bodyJson();
    $name = trim($b['name'] ?? '');
    if ($name === '') fail('Nama produk wajib diisi');
    $pdo->prepare('INSERT INTO products (user_id, name, description, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$user['id'], $name, $b['description'] ?? null, nowIso()]);
    $id = (int) $pdo->lastInsertId();
    jsonOut(['product' => ['id' => $id, 'name' => $name, 'description' => $b['description'] ?? null, 'license_count' => 0]], 201);
}

if ($path === '/api/products' && $method === 'GET') {
    $user = requireUser($pdo);
    $stmt = $pdo->prepare(
        'SELECT p.*, (SELECT COUNT(*) FROM licenses l WHERE l.product_id = p.id) AS license_count
         FROM products p WHERE p.user_id = ? ORDER BY p.id'
    );
    $stmt->execute([$user['id']]);
    $products = array_map(fn($p) => [
        'id' => (int) $p['id'], 'name' => $p['name'], 'description' => $p['description'],
        'license_count' => (int) $p['license_count'], 'created_at' => $p['created_at'],
    ], $stmt->fetchAll());
    jsonOut(['products' => $products]);
}

if (preg_match('#^/api/products/(\d+)$#', $path, $m)) {
    $user = requireUser($pdo);
    $product = ownProduct($pdo, (int) $user['id'], (int) $m[1]);
    if ($method === 'GET') {
        $stmt = $pdo->prepare('SELECT COUNT(*) c FROM licenses WHERE product_id = ?');
        $stmt->execute([$product['id']]);
        jsonOut(['product' => [
            'id' => (int) $product['id'], 'name' => $product['name'],
            'description' => $product['description'],
            'license_count' => (int) $stmt->fetch()['c'],
            'created_at' => $product['created_at'],
        ]]);
    }
    if ($method === 'PUT') {
        $b = bodyJson();
        $name = trim($b['name'] ?? $product['name']);
        if ($name === '') fail('Nama produk wajib diisi');
        $desc = array_key_exists('description', $b) ? $b['description'] : $product['description'];
        $pdo->prepare('UPDATE products SET name = ?, description = ? WHERE id = ?')
            ->execute([$name, $desc, $product['id']]);
        jsonOut(['product' => ['id' => (int) $product['id'], 'name' => $name, 'description' => $desc]]);
    }
    if ($method === 'DELETE') {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$product['id']]);
        jsonOut(['deleted' => true]);
    }
}

// ===== Lisensi =====
if ($path === '/api/licenses' && $method === 'POST') {
    $user = requireUser($pdo);
    $b = bodyJson();
    $product = ownProduct($pdo, (int) $user['id'], (int) ($b['product_id'] ?? 0));
    $quantity = max(1, min(1000, (int) ($b['quantity'] ?? 1)));
    $maxDevices = max(1, (int) ($b['max_devices'] ?? 1));
    $note = $b['note'] ?? null;
    $expiresAt = null;
    if (array_key_exists('duration_days', $b) && $b['duration_days'] !== null) {
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + (int) $b['duration_days'] * 86400);
    }

    $licenses = [];
    $insert = $pdo->prepare(
        'INSERT INTO licenses (product_id, license_key, max_devices, note, expires_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $pdo->beginTransaction();
    for ($i = 0; $i < $quantity; $i++) {
        do {
            $key = generateLicenseKey();
            $stmt = $pdo->prepare('SELECT id FROM licenses WHERE license_key = ?');
            $stmt->execute([$key]);
        } while ($stmt->fetch());
        $insert->execute([$product['id'], $key, $maxDevices, $note, $expiresAt, nowIso()]);
        $licenses[] = formatLicense([
            'id' => $pdo->lastInsertId(), 'product_id' => $product['id'], 'license_key' => $key,
            'status' => 'active', 'max_devices' => $maxDevices, 'devices_used' => 0,
            'note' => $note, 'expires_at' => $expiresAt, 'created_at' => nowIso(),
        ]);
    }
    $pdo->commit();
    jsonOut(['licenses' => $licenses], 201);
}

if ($path === '/api/licenses' && $method === 'GET') {
    $user = requireUser($pdo);
    $sql = 'SELECT l.*, (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id) AS devices_used
            FROM licenses l JOIN products p ON p.id = l.product_id WHERE p.user_id = ?';
    $params = [$user['id']];
    if (!empty($_GET['product_id'])) {
        $sql .= ' AND l.product_id = ?';
        $params[] = (int) $_GET['product_id'];
    }
    $sql .= ' ORDER BY l.id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $licenses = array_map('formatLicense', $stmt->fetchAll());
    if (!empty($_GET['status'])) {
        $licenses = array_values(array_filter($licenses, fn($l) => $l['status'] === $_GET['status']));
    }
    jsonOut(['licenses' => $licenses]);
}

if (preg_match('#^/api/licenses/(\d+)$#', $path, $m) && $method === 'GET') {
    $user = requireUser($pdo);
    $license = ownLicense($pdo, (int) $user['id'], (int) $m[1]);
    $stmt = $pdo->prepare('SELECT id, device_id, device_name, created_at, last_seen_at FROM activations WHERE license_id = ? ORDER BY id');
    $stmt->execute([$license['id']]);
    $out = formatLicense($license);
    $out['activations'] = array_map(fn($a) => [
        'id' => (int) $a['id'], 'device_id' => $a['device_id'], 'device_name' => $a['device_name'],
        'created_at' => $a['created_at'], 'last_seen_at' => $a['last_seen_at'],
    ], $stmt->fetchAll());
    jsonOut(['license' => $out]);
}

if (preg_match('#^/api/licenses/(\d+)/revoke$#', $path, $m) && $method === 'POST') {
    $user = requireUser($pdo);
    $license = ownLicense($pdo, (int) $user['id'], (int) $m[1]);
    $pdo->prepare("UPDATE licenses SET status = 'revoked' WHERE id = ?")->execute([$license['id']]);
    $license['status'] = 'revoked';
    jsonOut(['license' => formatLicense($license)]);
}

if (preg_match('#^/api/licenses/(\d+)/extend$#', $path, $m) && $method === 'POST') {
    $user = requireUser($pdo);
    $license = ownLicense($pdo, (int) $user['id'], (int) $m[1]);
    $days = (int) (bodyJson()['days'] ?? 0);
    if ($days <= 0) fail('days harus lebih dari 0');
    if ($license['expires_at'] === null) fail('Lisensi lifetime tidak perlu diperpanjang');
    // Perpanjang dari tanggal kedaluwarsa, atau dari sekarang kalau sudah expired.
    $base = max(time(), strtotime($license['expires_at']));
    $newExpiry = gmdate('Y-m-d\TH:i:s\Z', $base + $days * 86400);
    $pdo->prepare('UPDATE licenses SET expires_at = ? WHERE id = ?')->execute([$newExpiry, $license['id']]);
    $license['expires_at'] = $newExpiry;
    jsonOut(['license' => formatLicense($license)]);
}

if (preg_match('#^/api/licenses/(\d+)/activations$#', $path, $m) && $method === 'POST') {
    $user = requireUser($pdo);
    $license = ownLicense($pdo, (int) $user['id'], (int) $m[1]);
    $b = bodyJson();
    $deviceId = trim($b['device_id'] ?? '');
    if ($deviceId === '') fail('device_id wajib diisi');
    $stmt = $pdo->prepare('SELECT id FROM activations WHERE license_id = ? AND device_id = ?');
    $stmt->execute([$license['id'], $deviceId]);
    if (!$stmt->fetch() && (int) $license['devices_used'] >= (int) $license['max_devices']) {
        fail('Slot device sudah penuh', 409);
    }
    $pdo->prepare(
        'INSERT INTO activations (license_id, device_id, device_name, created_at, last_seen_at)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(license_id, device_id) DO UPDATE SET last_seen_at = excluded.last_seen_at,
             device_name = COALESCE(excluded.device_name, activations.device_name)'
    )->execute([$license['id'], $deviceId, $b['device_name'] ?? null, nowIso(), nowIso()]);
    jsonOut(['activated' => true, 'device_id' => $deviceId], 201);
}

if (preg_match('#^/api/licenses/(\d+)/activations/(\d+)$#', $path, $m) && $method === 'DELETE') {
    $user = requireUser($pdo);
    $license = ownLicense($pdo, (int) $user['id'], (int) $m[1]);
    $stmt = $pdo->prepare('DELETE FROM activations WHERE id = ? AND license_id = ?');
    $stmt->execute([(int) $m[2], $license['id']]);
    if ($stmt->rowCount() === 0) fail('Aktivasi tidak ditemukan', 404);
    jsonOut(['deleted' => true]);
}

// ===== Statistik =====
if ($path === '/api/stats' && $method === 'GET') {
    $user = requireUser($pdo);
    $stmt = $pdo->prepare(
        'SELECT p.id, p.name, l.status, l.expires_at,
                (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id) AS acts
         FROM products p LEFT JOIN licenses l ON l.product_id = p.id
         WHERE p.user_id = ?'
    );
    $stmt->execute([$user['id']]);
    $stats = ['total' => 0, 'active' => 0, 'expired' => 0, 'revoked' => 0, 'total_activations' => 0];
    $perProduct = [];
    foreach ($stmt->fetchAll() as $row) {
        $pid = (int) $row['id'];
        $perProduct[$pid] ??= ['product_id' => $pid, 'name' => $row['name'], 'total' => 0,
                                'active' => 0, 'expired' => 0, 'revoked' => 0, 'activations' => 0];
        if ($row['status'] === null) continue;
        $status = effectiveStatus($row);
        $stats['total']++; $stats[$status]++;
        $stats['total_activations'] += (int) $row['acts'];
        $perProduct[$pid]['total']++; $perProduct[$pid][$status]++;
        $perProduct[$pid]['activations'] += (int) $row['acts'];
    }
    $stats['per_product'] = array_values($perProduct);
    jsonOut(['stats' => $stats]);
}

// ===== Endpoint publik (API key) =====
if (($path === '/api/v1/validate' || $path === '/api/v1/deactivate') && $method === 'POST') {
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
    $stmt = $pdo->prepare('SELECT id FROM users WHERE api_key = ?');
    $stmt->execute([$apiKey]);
    $owner = $stmt->fetch();
    if (!$owner) fail('API key tidak valid', 401);

    if (!rateLimit($apiKey . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''))) {
        fail('Terlalu banyak request, coba lagi sebentar lagi', 429);
    }

    $b = bodyJson();
    $key = strtoupper(trim($b['license_key'] ?? ''));
    $deviceId = trim($b['device_id'] ?? '');
    if ($key === '' || $deviceId === '') fail('license_key dan device_id wajib diisi');

    $stmt = $pdo->prepare(
        'SELECT l.*, p.name AS product_name,
                (SELECT COUNT(*) FROM activations a WHERE a.license_id = l.id) AS devices_used
         FROM licenses l JOIN products p ON p.id = l.product_id
         WHERE l.license_key = ? AND p.user_id = ?'
    );
    $stmt->execute([$key, $owner['id']]);
    $license = $stmt->fetch();

    if ($path === '/api/v1/deactivate') {
        if (!$license) jsonOut(['deactivated' => false, 'reason' => 'not_found']);
        $stmt = $pdo->prepare('DELETE FROM activations WHERE license_id = ? AND device_id = ?');
        $stmt->execute([$license['id'], $deviceId]);
        jsonOut(['deactivated' => $stmt->rowCount() > 0]);
    }

    // validate
    if (!$license) jsonOut(['valid' => false, 'reason' => 'not_found']);
    $status = effectiveStatus($license);
    if ($status !== 'active') jsonOut(['valid' => false, 'reason' => $status, 'status' => $status]);

    $stmt = $pdo->prepare('SELECT id FROM activations WHERE license_id = ? AND device_id = ?');
    $stmt->execute([$license['id'], $deviceId]);
    $existing = $stmt->fetch();
    if (!$existing && (int) $license['devices_used'] >= (int) $license['max_devices']) {
        jsonOut(['valid' => false, 'reason' => 'device_limit',
                 'max_devices' => (int) $license['max_devices'],
                 'devices_used' => (int) $license['devices_used']]);
    }
    $pdo->prepare(
        'INSERT INTO activations (license_id, device_id, device_name, created_at, last_seen_at)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(license_id, device_id) DO UPDATE SET last_seen_at = excluded.last_seen_at,
             device_name = COALESCE(excluded.device_name, activations.device_name)'
    )->execute([$license['id'], $deviceId, $b['device_name'] ?? null, nowIso(), nowIso()]);

    jsonOut([
        'valid' => true,
        'status' => 'active',
        'product' => ['id' => (int) $license['product_id'], 'name' => $license['product_name']],
        'license_key' => $license['license_key'],
        'note' => $license['note'],
        'expires_at' => $license['expires_at'],
        'days_remaining' => daysRemaining($license['expires_at']),
        'max_devices' => (int) $license['max_devices'],
        'devices_used' => (int) $license['devices_used'] + ($existing ? 0 : 1),
    ]);
}

fail('Endpoint tidak ditemukan', 404);

} catch (Throwable $e) {
    jsonOut(['error' => 'Server error: ' . $e->getMessage()], 500);
}
