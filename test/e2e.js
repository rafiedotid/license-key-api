// Tes end-to-end: menjalankan server sungguhan lalu memanggil API-nya.
// Jalankan dengan: npm test
const { spawn } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { DatabaseSync } = require('node:sqlite');

const PORT = 3457;
const BASE = `http://127.0.0.1:${PORT}`;
const DB_PATH = path.join(os.tmpdir(), `license-key-api-test-${process.pid}.db`);

let passed = 0;
let failed = 0;

function check(name, condition, extra = '') {
  if (condition) {
    passed += 1;
    console.log(`  OK  ${name}`);
  } else {
    failed += 1;
    console.log(`  GAGAL  ${name} ${extra}`);
  }
}

async function call(method, url, { token, apiKey, body } = {}) {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (apiKey) headers['X-API-Key'] = apiKey;
  const res = await fetch(BASE + url, {
    method,
    headers,
    body: body ? JSON.stringify(body) : undefined,
  });
  let data = null;
  try {
    data = await res.json();
  } catch {
    /* abaikan */
  }
  return { status: res.status, data };
}

async function waitReady() {
  for (let i = 0; i < 50; i++) {
    try {
      const res = await fetch(BASE + '/');
      if (res.ok) return;
    } catch {
      /* server belum siap */
    }
    await new Promise((r) => setTimeout(r, 200));
  }
  throw new Error('Server tidak kunjung siap');
}

async function main() {
  const server = spawn('node', ['server.js'], {
    cwd: path.join(__dirname, '..'),
    env: { ...process.env, PORT: String(PORT), DB_PATH, JWT_SECRET: 'test-secret', RATE_LIMIT_MAX: '15' },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  server.stderr.on('data', (d) => process.stderr.write(`[server] ${d}`));

  try {
    await waitReady();
    console.log('Server siap, mulai tes...\n');

    // --- Auth ---
    let r = await call('POST', '/api/auth/register', {
      body: { name: 'Tester', email: 'tester@example.com', password: 'rahasia123' },
    });
    check('register berhasil (201 + token + api_key)', r.status === 201 && r.data.token && r.data.user.api_key.startsWith('lk_'));
    const token = r.data.token;
    const apiKey = r.data.user.api_key;

    r = await call('POST', '/api/auth/register', {
      body: { name: 'Tester', email: 'tester@example.com', password: 'rahasia123' },
    });
    check('register email duplikat ditolak (409)', r.status === 409);

    r = await call('POST', '/api/auth/login', { body: { email: 'tester@example.com', password: 'salah' } });
    check('login password salah ditolak (401)', r.status === 401);

    r = await call('POST', '/api/auth/login', { body: { email: 'tester@example.com', password: 'rahasia123' } });
    check('login berhasil', r.status === 200 && r.data.token);

    r = await call('GET', '/api/auth/me', { token });
    check('GET /me dengan JWT', r.status === 200 && r.data.user.email === 'tester@example.com');

    r = await call('GET', '/api/products');
    check('akses tanpa JWT ditolak (401)', r.status === 401);

    // --- Produk ---
    r = await call('POST', '/api/products', { token, body: { name: 'Aplikasi Pro', description: 'Versi premium' } });
    check('buat produk', r.status === 201 && r.data.product.name === 'Aplikasi Pro');
    const productId = r.data.product.id;

    r = await call('PUT', `/api/products/${productId}`, { token, body: { description: 'Versi premium v2' } });
    check('update produk', r.status === 200 && r.data.product.description === 'Versi premium v2');

    // --- Generate lisensi ---
    r = await call('POST', '/api/licenses', {
      token,
      body: { product_id: productId, quantity: 3, duration_days: 30, max_devices: 1, note: 'Pembeli A' },
    });
    check('generate bulk 3 lisensi', r.status === 201 && r.data.licenses.length === 3);
    check(
      'format key XXXX-XXXX-XXXX-XXXX',
      /^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/.test(r.data.licenses[0].license_key),
      r.data.licenses[0].license_key
    );
    check('masa aktif 30 hari terhitung', r.data.licenses[0].days_remaining === 30);
    const key1 = r.data.licenses[0].license_key;
    const license1Id = r.data.licenses[0].id;
    const key2 = r.data.licenses[1].license_key;
    const license2Id = r.data.licenses[1].id;

    r = await call('POST', '/api/licenses', {
      token,
      body: { product_id: productId, duration_days: null, max_devices: 2, note: 'Lifetime' },
    });
    check('generate lisensi lifetime', r.status === 201 && r.data.licenses[0].expires_at === null && r.data.licenses[0].days_remaining === null);
    const lifetimeKey = r.data.licenses[0].license_key;

    // --- Validasi publik ---
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key1, device_id: 'device-1', device_name: 'Laptop' } });
    check('validasi device pertama sukses + aktivasi otomatis', r.data.valid === true && r.data.devices_used === 1 && r.data.product.name === 'Aplikasi Pro');

    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key1, device_id: 'device-1' } });
    check('validasi device yang sama tidak dobel hitung', r.data.valid === true && r.data.devices_used === 1);

    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key1, device_id: 'device-2' } });
    check('device kedua melewati batas ditolak (device_limit)', r.data.valid === false && r.data.reason === 'device_limit');

    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: 'XXXX-XXXX-XXXX-XXXX', device_id: 'device-1' } });
    check('key tidak dikenal ditolak (not_found)', r.data.valid === false && r.data.reason === 'not_found');

    r = await call('POST', '/api/v1/validate', { apiKey: 'lk_salah', body: { license_key: key1, device_id: 'device-1' } });
    check('API key salah ditolak (401)', r.status === 401);

    // Deaktivasi dari klien, lalu device lain bisa masuk.
    r = await call('POST', '/api/v1/deactivate', { apiKey, body: { license_key: key1, device_id: 'device-1' } });
    check('deaktivasi device dari klien', r.data.ok === true && r.data.removed === true);

    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key1, device_id: 'device-2' } });
    check('device baru bisa aktivasi setelah slot bebas', r.data.valid === true && r.data.devices_used === 1);

    // Lisensi lifetime 2 device.
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: lifetimeKey, device_id: 'hp-1' } });
    check('validasi lisensi lifetime', r.data.valid === true && r.data.days_remaining === null);
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: lifetimeKey, device_id: 'hp-2' } });
    check('lisensi 2 device: device kedua diterima', r.data.valid === true && r.data.devices_used === 2);

    // --- Revoke ---
    r = await call('POST', `/api/licenses/${license1Id}/revoke`, { token });
    check('revoke lisensi', r.status === 200 && r.data.license.status === 'revoked');
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key1, device_id: 'device-2' } });
    check('validasi lisensi dicabut ditolak (revoked)', r.data.valid === false && r.data.reason === 'revoked');

    // --- Expired (mundurkan expires_at langsung di DB) ---
    const db = new DatabaseSync(DB_PATH);
    db.prepare("UPDATE licenses SET expires_at = datetime('now', '-1 day') WHERE id = ?").run(license2Id);
    db.close();
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key2, device_id: 'device-9' } });
    check('validasi lisensi expired ditolak (expired)', r.data.valid === false && r.data.reason === 'expired');

    // Perpanjang lisensi expired -> aktif lagi.
    r = await call('POST', `/api/licenses/${license2Id}/extend`, { token, body: { days: 30 } });
    check('perpanjang lisensi expired jadi aktif lagi', r.status === 200 && r.data.license.status === 'active' && r.data.license.days_remaining >= 29);
    r = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key2, device_id: 'device-9' } });
    check('validasi setelah diperpanjang sukses', r.data.valid === true);

    // --- Detail & deaktivasi dari dashboard ---
    r = await call('GET', `/api/licenses/${license2Id}`, { token });
    check('detail lisensi berisi daftar aktivasi', r.status === 200 && r.data.activations.length === 1);
    const activationId = r.data.activations[0].id;
    r = await call('DELETE', `/api/licenses/${license2Id}/activations/${activationId}`, { token });
    check('deaktivasi device dari dashboard', r.status === 200 && r.data.ok === true);

    // --- Statistik ---
    r = await call('GET', '/api/stats', { token });
    const s = r.data.stats;
    check(
      'statistik total/aktif/dicabut benar',
      s.total === 4 && s.active === 3 && s.revoked === 1 && s.expired === 0,
      JSON.stringify(s)
    );
    check('statistik per produk + aktivasi', s.per_product.length === 1 && s.per_product[0].total === 4 && s.total_activations === 3);

    // --- Hapus produk (cascade) ---
    r = await call('POST', '/api/products', { token, body: { name: 'Produk Sementara' } });
    const tempProductId = r.data.product.id;
    await call('POST', '/api/licenses', { token, body: { product_id: tempProductId, quantity: 2 } });
    r = await call('DELETE', `/api/products/${tempProductId}`, { token });
    check('hapus produk', r.status === 200 && r.data.ok === true);
    r = await call('GET', `/api/licenses?product_id=${tempProductId}`, { token });
    check('lisensi produk terhapus ikut hilang (cascade)', r.data.licenses.length === 0);

    // --- Rate limit endpoint publik (limit 15/menit di tes ini) ---
    let got429 = false;
    for (let i = 0; i < 30; i++) {
      const res = await call('POST', '/api/v1/validate', { apiKey, body: { license_key: key2, device_id: 'device-9' } });
      if (res.status === 429) {
        got429 = true;
        break;
      }
    }
    check('rate limit endpoint publik bekerja (429)', got429);

    console.log(`\nHasil: ${passed} lolos, ${failed} gagal, total ${passed + failed} cek.`);
    if (failed > 0) process.exitCode = 1;
  } finally {
    server.kill();
    for (const suffix of ['', '-wal', '-shm']) {
      try {
        fs.unlinkSync(DB_PATH + suffix);
      } catch {
        /* abaikan */
      }
    }
  }
}

main().catch((err) => {
  console.error(err);
  process.exitCode = 1;
});
