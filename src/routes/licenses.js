const express = require('express');
const db = require('../db');
const { requireAuth } = require('../auth');
const { generateLicenseKey, serializeLicense, licenseStatus, badRequest } = require('../helpers');

const router = express.Router();
router.use(requireAuth);

function findOwnLicense(req, res) {
  const license = db
    .prepare('SELECT * FROM licenses WHERE id = ? AND user_id = ?')
    .get(req.params.id, req.user.id);
  if (!license) {
    res.status(404).json({ error: 'Lisensi tidak ditemukan' });
    return null;
  }
  return license;
}

// POST /api/licenses
// { product_id, quantity=1, duration_days=null (lifetime), max_devices=1, note }
router.post('/', (req, res) => {
  const { product_id, quantity = 1, duration_days = null, max_devices = 1, note = '' } = req.body || {};
  if (!product_id) return badRequest(res, 'product_id wajib diisi');

  const product = db
    .prepare('SELECT * FROM products WHERE id = ? AND user_id = ?')
    .get(product_id, req.user.id);
  if (!product) return res.status(404).json({ error: 'Produk tidak ditemukan' });

  const qty = parseInt(quantity, 10);
  if (!Number.isInteger(qty) || qty < 1 || qty > 1000) {
    return badRequest(res, 'quantity harus bilangan bulat 1-1000');
  }
  const maxDevices = parseInt(max_devices, 10);
  if (!Number.isInteger(maxDevices) || maxDevices < 1) {
    return badRequest(res, 'max_devices minimal 1');
  }

  let expiresAt = null;
  if (duration_days !== null && duration_days !== undefined) {
    const days = Number(duration_days);
    if (!Number.isFinite(days) || days <= 0) {
      return badRequest(res, 'duration_days harus lebih dari 0, atau null untuk lifetime');
    }
    expiresAt = new Date(Date.now() + days * 24 * 60 * 60 * 1000).toISOString();
  }

  const insert = db.prepare(
    `INSERT INTO licenses (user_id, product_id, license_key, max_devices, note, expires_at)
     VALUES (?, ?, ?, ?, ?, ?)`
  );
  const created = [];
  db.exec('BEGIN');
  try {
    for (let i = 0; i < qty; i++) {
      // Ulangi kalau key bentrok (sangat jarang).
      for (let attempt = 0; ; attempt++) {
        try {
          const info = insert.run(req.user.id, product.id, generateLicenseKey(), maxDevices, String(note), expiresAt);
          created.push(db.prepare('SELECT * FROM licenses WHERE id = ?').get(info.lastInsertRowid));
          break;
        } catch (err) {
          if (attempt >= 5 || !String(err.message).includes('UNIQUE')) throw err;
        }
      }
    }
    db.exec('COMMIT');
  } catch (err) {
    db.exec('ROLLBACK');
    throw err;
  }

  res.status(201).json({ licenses: created.map((l) => serializeLicense(db, l)) });
});

// GET /api/licenses?product_id=&status=active|expired|revoked
router.get('/', (req, res) => {
  let rows = db
    .prepare('SELECT * FROM licenses WHERE user_id = ? ORDER BY id DESC')
    .all(req.user.id);
  if (req.query.product_id) {
    rows = rows.filter((l) => l.product_id === parseInt(req.query.product_id, 10));
  }
  if (req.query.status) {
    rows = rows.filter((l) => licenseStatus(l) === req.query.status);
  }
  res.json({ licenses: rows.map((l) => serializeLicense(db, l)) });
});

// GET /api/licenses/:id — detail + daftar device teraktivasi.
router.get('/:id', (req, res) => {
  const license = findOwnLicense(req, res);
  if (!license) return;
  const activations = db
    .prepare('SELECT * FROM activations WHERE license_id = ? ORDER BY id')
    .all(license.id);
  res.json({ license: serializeLicense(db, license), activations });
});

// POST /api/licenses/:id/revoke — cabut lisensi, validasi berikutnya ditolak.
router.post('/:id/revoke', (req, res) => {
  const license = findOwnLicense(req, res);
  if (!license) return;
  db.prepare("UPDATE licenses SET status = 'revoked', revoked_at = datetime('now') WHERE id = ?").run(license.id);
  const updated = db.prepare('SELECT * FROM licenses WHERE id = ?').get(license.id);
  res.json({ license: serializeLicense(db, updated) });
});

// POST /api/licenses/:id/extend { days } — perpanjang dari tanggal kedaluwarsa
// (atau dari sekarang kalau sudah expired). Lisensi lifetime tidak bisa diperpanjang.
router.post('/:id/extend', (req, res) => {
  const license = findOwnLicense(req, res);
  if (!license) return;
  const days = Number(req.body?.days);
  if (!Number.isFinite(days) || days <= 0) return badRequest(res, 'days harus lebih dari 0');
  if (!license.expires_at) return badRequest(res, 'Lisensi lifetime tidak perlu diperpanjang');

  const base = Math.max(Date.now(), new Date(license.expires_at).getTime());
  const expiresAt = new Date(base + days * 24 * 60 * 60 * 1000).toISOString();
  db.prepare('UPDATE licenses SET expires_at = ? WHERE id = ?').run(expiresAt, license.id);
  const updated = db.prepare('SELECT * FROM licenses WHERE id = ?').get(license.id);
  res.json({ license: serializeLicense(db, updated) });
});

// POST /api/licenses/:id/activations { device_id, device_name }
// Aktivasi manual dari dashboard (menghormati batas device).
router.post('/:id/activations', (req, res) => {
  const license = findOwnLicense(req, res);
  if (!license) return;
  const { device_id, device_name = '' } = req.body || {};
  if (!device_id) return badRequest(res, 'device_id wajib diisi');

  const existing = db
    .prepare('SELECT * FROM activations WHERE license_id = ? AND device_id = ?')
    .get(license.id, String(device_id));
  if (existing) return res.json({ activation: existing });

  const { count } = db
    .prepare('SELECT COUNT(*) AS count FROM activations WHERE license_id = ?')
    .get(license.id);
  if (count >= license.max_devices) {
    return res.status(409).json({ error: 'Batas jumlah device sudah penuh' });
  }
  const info = db
    .prepare('INSERT INTO activations (license_id, device_id, device_name) VALUES (?, ?, ?)')
    .run(license.id, String(device_id), String(device_name));
  res.status(201).json({
    activation: db.prepare('SELECT * FROM activations WHERE id = ?').get(info.lastInsertRowid),
  });
});

// DELETE /api/licenses/:id/activations/:activationId — bebaskan slot device.
router.delete('/:id/activations/:activationId', (req, res) => {
  const license = findOwnLicense(req, res);
  if (!license) return;
  const info = db
    .prepare('DELETE FROM activations WHERE id = ? AND license_id = ?')
    .run(req.params.activationId, license.id);
  if (info.changes === 0) return res.status(404).json({ error: 'Aktivasi tidak ditemukan' });
  res.json({ ok: true });
});

module.exports = router;
