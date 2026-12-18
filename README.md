# License Key API

Backend lisensi untuk aplikasi dan produk digital. Generate license key, validasi dari aplikasi klien, atur masa aktif dan batas jumlah device, cabut lisensi, dan pantau statistik — semua lewat REST API.

Cocok buat kamu yang jualan aplikasi, script, tools, atau produk digital lain dan butuh sistem lisensi sendiri tanpa bayar layanan pihak ketiga.

## Fitur

- **Auth** — register, login, JWT untuk dashboard, plus API key per user untuk endpoint publik validasi
- **Produk** — CRUD produk milikmu (satu akun bisa punya banyak produk)
- **Generate lisensi** — format rapi `XXXX-XXXX-XXXX-XXXX` (tanpa karakter ambigu), bisa bulk sampai 1000 key sekaligus
- **Masa aktif** — atur dalam hari, atau lifetime (selamanya)
- **Batas device** — satu lisensi bisa dibatasi 1 device, 2 device, dan seterusnya; device baru teraktivasi otomatis saat validasi pertama
- **Validasi publik** — endpoint `POST /api/v1/validate` untuk dipanggil aplikasi klien, dilengkapi rate limit
- **Revoke & perpanjang** — cabut lisensi kapan saja, perpanjang masa aktif tanpa ganti key (termasuk lisensi yang sudah expired)
- **Deaktivasi device** — bebaskan slot device dari dashboard atau dari aplikasi klien
- **Statistik** — total, aktif, expired, dicabut, dan aktivasi per produk

## Teknologi

- PHP >= 8.1 murni, **tanpa framework dan tanpa dependency Composer**
- PDO SQLite untuk database
- JWT HS256 (HMAC) dan `password_hash()` bawaan PHP

## Cara Jalan

```bash
git clone https://github.com/rafiedotid/license-key-api.git
cd license-key-api
cp .env.example .env   # lalu edit APP_SECRET di dalamnya
php -S localhost:8000 -t public public/index.php
```

Server jalan di `http://localhost:8000`. Database SQLite (`data/license.db`) dibuat otomatis saat pertama jalan. Di shared hosting, arahkan document root ke folder `public/`.

Jalankan tes end-to-end (server sungguhan + panggilan API beneran):

```bash
RATE_LIMIT_MAX=25 DB_PATH=/tmp/license-test.db php -S localhost:8123 -t public public/index.php &
BASE_URL=http://localhost:8123 php test/e2e.php
```

## Konfigurasi (.env)

| Variabel | Default | Keterangan |
|---|---|---|
| `APP_SECRET` | — | Secret penandatangan JWT. **Wajib diganti di production** |
| `DB_PATH` | `data/license.db` | Path file database SQLite |
| `RATE_LIMIT_MAX` | `60` | Maks request per menit ke endpoint publik per API key + IP |

## Dokumentasi Endpoint

### Auth

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| POST | `/api/auth/register` | — | Daftar akun baru |
| POST | `/api/auth/login` | — | Login |
| GET | `/api/auth/me` | JWT | Profil user yang sedang login |
| POST | `/api/auth/regenerate-api-key` | JWT | Buat API key baru (yang lama langsung tidak berlaku) |

Register:

```http
POST /api/auth/register
Content-Type: application/json

{ "name": "Rafie", "email": "rafie@example.com", "password": "rahasia123" }
```

Response `201`:

```json
{
  "user": { "id": 1, "name": "Rafie", "email": "rafie@example.com", "api_key": "lk_9f2c..." },
  "token": "eyJhbGciOi..."
}
```

Simpan `api_key` — itu yang dipakai aplikasi klienmu untuk validasi. Token JWT dipakai untuk endpoint dashboard di bawah (`Authorization: Bearer <token>`).

### Produk (JWT)

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/api/products` | Buat produk `{ name, description }` |
| GET | `/api/products` | Daftar produk + jumlah lisensinya |
| GET | `/api/products/:id` | Detail produk |
| PUT | `/api/products/:id` | Update produk |
| DELETE | `/api/products/:id` | Hapus produk (lisensi & aktivasinya ikut terhapus) |

### Lisensi (JWT)

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/api/licenses` | Generate lisensi (bisa bulk) |
| GET | `/api/licenses?product_id=&status=` | Daftar lisensi, filter opsional |
| GET | `/api/licenses/:id` | Detail lisensi + daftar device teraktivasi |
| POST | `/api/licenses/:id/revoke` | Cabut lisensi |
| POST | `/api/licenses/:id/extend` | Perpanjang masa aktif `{ days }` |
| POST | `/api/licenses/:id/activations` | Aktivasi device manual `{ device_id, device_name }` |
| DELETE | `/api/licenses/:id/activations/:activationId` | Deaktivasi device |

Generate lisensi:

```http
POST /api/licenses
Authorization: Bearer <token>
Content-Type: application/json

{
  "product_id": 1,
  "quantity": 10,
  "duration_days": 365,
  "max_devices": 2,
  "note": "Order #123 - Budi"
}
```

- `quantity` — jumlah key yang dibuat (1–1000, default 1)
- `duration_days` — masa aktif dalam hari; isi `null` untuk lifetime
- `max_devices` — batas device per lisensi (default 1)
- `note` — catatan bebas, mis. nama pembeli atau nomor order

Response `201`:

```json
{
  "licenses": [
    {
      "id": 1,
      "product_id": 1,
      "license_key": "K7PX-9QMD-4RWT-8HZN",
      "status": "active",
      "max_devices": 2,
      "devices_used": 0,
      "note": "Order #123 - Budi",
      "expires_at": "2027-12-18T00:00:00Z",
      "days_remaining": 365
    }
  ]
}
```

### Statistik (JWT)

```http
GET /api/stats
Authorization: Bearer <token>
```

```json
{
  "stats": {
    "total": 120,
    "active": 100,
    "expired": 15,
    "revoked": 5,
    "total_activations": 87,
    "per_product": [
      { "product_id": 1, "name": "Aplikasi Pro", "total": 120, "active": 100, "expired": 15, "revoked": 5, "activations": 87 }
    ]
  }
}
```

### Validasi Publik (API Key)

Endpoint ini yang dipanggil aplikasi klienmu. Auth memakai header `X-API-Key`, dan dikenai rate limit.

**Validasi lisensi:**

```http
POST /api/v1/validate
X-API-Key: lk_9f2c...
Content-Type: application/json

{
  "license_key": "K7PX-9QMD-4RWT-8HZN",
  "device_id": "mesin-abc123",
  "device_name": "Laptop Budi"
}
```

- `device_id` — identitas unik perangkat, tentukan sendiri dari aplikasi klien (mis. hash hardware ID, UUID instalasi)
- Device yang belum terdaftar akan **teraktivasi otomatis** kalau slot masih ada
- Device yang sudah terdaftar cukup memperbarui `last_seen_at`

Response valid:

```json
{
  "valid": true,
  "status": "active",
  "product": { "id": 1, "name": "Aplikasi Pro" },
  "license_key": "K7PX-9QMD-4RWT-8HZN",
  "note": "Order #123 - Budi",
  "expires_at": "2027-12-18T00:00:00Z",
  "days_remaining": 365,
  "max_devices": 2,
  "devices_used": 1
}
```

Response tidak valid (`valid: false`) dengan `reason` salah satu dari:

| Reason | Arti |
|---|---|
| `not_found` | Key tidak dikenal |
| `revoked` | Lisensi sudah dicabut |
| `expired` | Masa aktif habis |
| `device_limit` | Slot device sudah penuh |

**Deaktivasi device dari klien** (mis. saat user logout atau ganti perangkat):

```http
POST /api/v1/deactivate
X-API-Key: lk_9f2c...
Content-Type: application/json

{ "license_key": "K7PX-9QMD-4RWT-8HZN", "device_id": "mesin-abc123" }
```

## Contoh Integrasi dari Aplikasi Klien

```php
function cekLisensi(string $licenseKey, string $deviceId): bool
{
    $ch = curl_init('https://lisensi.domainmu.com/api/v1/validate');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-API-Key: lk_9f2c...', // API key kamu
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'license_key' => $licenseKey,
            'device_id' => $deviceId,
            'device_name' => gethostname(),
        ]),
    ]);
    $data = json_decode(curl_exec($ch), true);
    curl_close($ch);

    if (!empty($data['valid'])) {
        echo 'Lisensi aktif, sisa ' . ($data['days_remaining'] ?? 'selamanya') . " hari\n";
        return true;
    }
    echo 'Lisensi tidak valid: ' . ($data['reason'] ?? 'unknown') . "\n";
    return false;
}
```

> Catatan keamanan: API key di aplikasi klien yang terdistribusi publik pada dasarnya bisa diekstrak orang. Untuk produk yang dijual bebas, pertimbangkan memvalidasi lewat servermu sendiri (servermu yang memegang API key, aplikasi klien memanggil servermu). Rate limit bawaan membantu meredam penyalahgunaan endpoint validasi.

## Lisensi

MIT — bebas dipakai, diubah, dan didistribusikan. Lihat [LICENSE](LICENSE).

---

Dibuat oleh [rafiedotid](https://github.com/rafiedotid).
