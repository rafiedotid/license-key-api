<?php
// Tes end-to-end: memanggil API sungguhan lewat HTTP.
// Jalankan server dulu, contoh:
//   RATE_LIMIT_MAX=25 DB_PATH=/tmp/license-test.db php -S localhost:8123 -t public public/index.php
// lalu: BASE_URL=http://localhost:8123 php test/e2e.php

$base = getenv('BASE_URL') ?: 'http://localhost:8000';
$pass = 0; $fail = 0;

function req(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($raw ?: '', true) ?? []];
}

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  OK   $name\n"; }
    else { $fail++; echo "  FAIL $name\n"; }
}

$email = 'tes' . time() . '@example.com';

// Auth
[$c, $r] = req('POST', "$base/api/auth/register", ['name' => 'Tester', 'email' => $email, 'password' => 'rahasia123']);
check('register 201 + token + api_key', $c === 201 && !empty($r['token']) && str_starts_with($r['user']['api_key'] ?? '', 'lk_'));
$token = $r['token']; $apiKey = $r['user']['api_key'];
$auth = ["Authorization: Bearer $token"];

[$c] = req('POST', "$base/api/auth/register", ['name' => 'Tester', 'email' => $email, 'password' => 'rahasia123']);
check('register email dobel ditolak 409', $c === 409);

[$c, $r] = req('POST', "$base/api/auth/login", ['email' => $email, 'password' => 'salah']);
check('login password salah 401', $c === 401);

[$c, $r] = req('POST', "$base/api/auth/login", ['email' => $email, 'password' => 'rahasia123']);
check('login benar dapat token', $c === 200 && !empty($r['token']));

[$c, $r] = req('GET', "$base/api/auth/me", null, $auth);
check('GET /me dengan JWT', $c === 200 && $r['user']['email'] === $email);

[$c] = req('GET', "$base/api/auth/me");
check('GET /me tanpa token 401', $c === 401);

// Produk
[$c, $r] = req('POST', "$base/api/products", ['name' => 'Aplikasi Pro', 'description' => 'Produk tes'], $auth);
check('buat produk 201', $c === 201 && $r['product']['name'] === 'Aplikasi Pro');
$productId = $r['product']['id'];

[$c, $r] = req('GET', "$base/api/products", null, $auth);
check('daftar produk', $c === 200 && count($r['products']) === 1);

[$c, $r] = req('PUT', "$base/api/products/$productId", ['name' => 'Aplikasi Pro X'], $auth);
check('update produk', $c === 200 && $r['product']['name'] === 'Aplikasi Pro X');

// Generate lisensi
[$c, $r] = req('POST', "$base/api/licenses",
    ['product_id' => $productId, 'quantity' => 5, 'duration_days' => 365, 'max_devices' => 2, 'note' => 'Order tes'], $auth);
check('generate bulk 5 lisensi', $c === 201 && count($r['licenses']) === 5);
check('format key XXXX-XXXX-XXXX-XXXX tanpa ambigu',
    (bool) preg_match('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}(-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}){3}$/', $r['licenses'][0]['license_key']));
$key = $r['licenses'][0]['license_key'];
$licenseId = $r['licenses'][0]['id'];
check('days_remaining ~365', ($r['licenses'][0]['days_remaining'] ?? 0) >= 364);

[$c, $r] = req('POST', "$base/api/licenses", ['product_id' => $productId, 'duration_days' => null], $auth);
check('generate lifetime (expires_at null)', $c === 201 && $r['licenses'][0]['expires_at'] === null && $r['licenses'][0]['days_remaining'] === null);

// Validasi publik
$pub = ["X-API-Key: $apiKey"];
[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-1', 'device_name' => 'Laptop'], $pub);
check('validasi device 1 valid + teraktivasi', $c === 200 && $r['valid'] === true && $r['devices_used'] === 1);

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-1'], $pub);
check('validasi device sama tidak nambah slot', $r['valid'] === true && $r['devices_used'] === 1);

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-2'], $pub);
check('validasi device 2 valid (slot terakhir)', $r['valid'] === true && $r['devices_used'] === 2);

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-3'], $pub);
check('device 3 kena device_limit', $r['valid'] === false && $r['reason'] === 'device_limit');

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => 'AAAA-BBBB-CCCC-DDDD', 'device_id' => 'dev-1'], $pub);
check('key ngawur not_found', $r['valid'] === false && $r['reason'] === 'not_found');

[$c] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-1'], ['X-API-Key: lk_salah']);
check('API key salah 401', $c === 401);

// Deaktivasi dari klien, lalu device baru bisa masuk
[$c, $r] = req('POST', "$base/api/v1/deactivate", ['license_key' => $key, 'device_id' => 'dev-2'], $pub);
check('deaktivasi device dari klien', $r['deactivated'] === true);

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-3'], $pub);
check('device 3 bisa masuk setelah slot bebas', $r['valid'] === true);

// Detail + deaktivasi dari dashboard
[$c, $r] = req('GET', "$base/api/licenses/$licenseId", null, $auth);
check('detail lisensi + daftar aktivasi', $c === 200 && count($r['license']['activations']) === 2);
$activationId = $r['license']['activations'][0]['id'];

[$c, $r] = req('DELETE', "$base/api/licenses/$licenseId/activations/$activationId", null, $auth);
check('deaktivasi device dari dashboard', $c === 200 && $r['deleted'] === true);

// Expired lalu perpanjang
[$c, $r] = req('POST', "$base/api/licenses", ['product_id' => $productId, 'duration_days' => 0], $auth);
$expiredKey = $r['licenses'][0]['license_key'];
$expiredId = $r['licenses'][0]['id'];
sleep(1);
[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $expiredKey, 'device_id' => 'dev-9'], $pub);
check('lisensi expired ditolak', $r['valid'] === false && $r['reason'] === 'expired');

[$c, $r] = req('POST', "$base/api/licenses/$expiredId/extend", ['days' => 30], $auth);
check('perpanjang lisensi expired', $c === 200 && $r['license']['status'] === 'active' && $r['license']['days_remaining'] >= 29);

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $expiredKey, 'device_id' => 'dev-9'], $pub);
check('lisensi hasil perpanjang valid lagi', $r['valid'] === true);

// Revoke
[$c, $r] = req('POST', "$base/api/licenses/$licenseId/revoke", [], $auth);
check('revoke lisensi', $c === 200 && $r['license']['status'] === 'revoked');

[$c, $r] = req('POST', "$base/api/v1/validate", ['license_key' => $key, 'device_id' => 'dev-3'], $pub);
check('lisensi revoked ditolak', $r['valid'] === false && $r['reason'] === 'revoked');

// Filter daftar
[$c, $r] = req('GET', "$base/api/licenses?status=revoked", null, $auth);
check('filter lisensi revoked', $c === 200 && count($r['licenses']) === 1);

// Statistik
[$c, $r] = req('GET', "$base/api/stats", null, $auth);
$s = $r['stats'] ?? [];
check('statistik total/aktif/revoked', $c === 200 && $s['total'] === 7 && $s['revoked'] === 1 && $s['active'] === 6);
check('statistik per produk + aktivasi', ($s['per_product'][0]['total'] ?? 0) === 7 && ($s['total_activations'] ?? 0) >= 2);

// Regenerate API key: yang lama mati
[$c, $r] = req('POST', "$base/api/auth/regenerate-api-key", [], $auth);
check('regenerate API key', $c === 200 && str_starts_with($r['api_key'] ?? '', 'lk_') && $r['api_key'] !== $apiKey);
$newApiKey = $r['api_key'];

[$c] = req('POST', "$base/api/v1/validate", ['license_key' => $expiredKey, 'device_id' => 'dev-9'], $pub);
check('API key lama tidak berlaku', $c === 401);

// Hapus produk ikut menghapus lisensi
[$c, $r] = req('POST', "$base/api/products", ['name' => 'Produk Hapus'], $auth);
$delId = $r['product']['id'];
req('POST', "$base/api/licenses", ['product_id' => $delId, 'quantity' => 2], $auth);
[$c, $r] = req('DELETE', "$base/api/products/$delId", null, $auth);
check('hapus produk', $c === 200 && $r['deleted'] === true);
[$c, $r] = req('GET', "$base/api/stats", null, $auth);
check('lisensi produk terhapus ikut hilang dari statistik', $r['stats']['total'] === 7);

// Rate limit: tembak validate sampai 429 (server tes dipasang RATE_LIMIT_MAX kecil)
$got429 = false;
for ($i = 0; $i < 40; $i++) {
    [$c] = req('POST', "$base/api/v1/validate", ['license_key' => $expiredKey, 'device_id' => 'dev-9'],
        ["X-API-Key: $newApiKey"]);
    if ($c === 429) { $got429 = true; break; }
}
check('rate limit endpoint publik (429)', $got429);

echo "\nHasil: $pass lolos, $fail gagal\n";
exit($fail > 0 ? 1 : 0);
