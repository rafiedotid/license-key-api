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
- **Revoke & perpanjang** — cabut lisensi kapan saja, perpanjang masa aktif tanpa ganti key
- **Deaktivasi device** — bebaskan slot device dari dashboard atau dari aplikasi klien
- **Statistik** — total, aktif, expired, dicabut, dan aktivasi per produk

## Teknologi

- Node.js >= 22 (memakai SQLite bawaan `node:sqlite`, tanpa dependency native)
- Express 5
- JWT (`jsonwebtoken`) + bcrypt (`bcryptjs`)

## Cara Install & Jalan

```bash
git clone https://github.com/rafiedotid/license-key-api.git
cd license-key-api
npm install
cp .env.example .env   # lalu edit JWT_SECRET di dalamnya
npm start
```

Server jalan di `http://localhost:3000`. Database SQLite (`data.db`) dibuat otomatis saat pertama jalan.

Jalankan tes end-to-end (server sungguhan + panggilan API beneran):

```bash
npm test
```

## Konfigurasi (.env)

| Variabel | Default | Keterangan |
|---|---|---|
| `PORT` | `3000` | Port server |
| `JWT_SECRET` | — | Secret penandatangan JWT. **Wajib diganti di production** |
| `DB_PATH` | `./data.db` | Path file database SQLite |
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
      "expires_at": "2027-12-18T00:00:00.000Z",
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
  "expires_at": "2027-12-18T00:00:00.000Z",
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

```js
async function cekLisensi(licenseKey, deviceId) {
  const res = await fetch('https://lisensi.domainmu.com/api/v1/validate', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-API-Key': 'lk_9f2c...', // API key kamu
    },
    body: JSON.stringify({
      license_key: licenseKey,
      device_id: deviceId,
      device_name: 'Nama Perangkat',
    }),
  });
  const data = await res.json();
  if (data.valid) {
    console.log(`Lisensi aktif, sisa ${data.days_remaining ?? 'selamanya'} hari`);
    return true;
  }
  console.log('Lisensi tidak valid:', data.reason);
  return false;
}
```

> Catatan keamanan: API key di aplikasi klien yang terdistribusi publik pada dasarnya bisa diekstrak orang. Untuk produk yang dijual bebas, pertimbangkan memvalidasi lewat servermu sendiri (servermu yang memegang API key, aplikasi klien memanggil servermu). Rate limit bawaan membantu meredam penyalahgunaan endpoint validasi.

## Lisensi

MIT — bebas dipakai, diubah, dan didistribusikan. Lihat [LICENSE](LICENSE).

---

Dibuat oleh [rafiedotid](https://github.com/rafiedotid).
