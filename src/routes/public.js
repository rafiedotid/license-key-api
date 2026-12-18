const express = require('express');
const db = require('../db');
const { requireApiKey, rateLimit } = require('../auth');
const { licenseStatus, daysRemaining, badRequest } = require('../helpers');

const router = express.Router();
router.use(rateLimit, requireApiKey);

function findLicense(req, licenseKey) {
  return db
    .prepare('SELECT * FROM licenses WHERE license_key = ? AND user_id = ?')
    .get(String(licenseKey).trim().toUpperCase(), req.user.id);
}

// POST /api/v1/validate { license_key, device_id, device_name }
// Dipanggil aplikasi klien. Device baru otomatis teraktivasi kalau slot masih ada.
router.post('/validate', (req, res) => {
  const { license_key, device_id, device_name = '' } = req.body || {};
  if (!license_key || !device_id) return badRequest(res, 'license_key dan device_id wajib diisi');

  const license = findLicense(req, license_key);
  if (!license) return res.json({ valid: false, reason: 'not_found' });

  const status = licenseStatus(license);
  if (status !== 'active') return res.json({ valid: false, reason: status });

  let activation = db
    .prepare('SELECT * FROM activations WHERE license_id = ? AND device_id = ?')
    .get(license.id, String(device_id));

  if (!activation) {
    const { count } = db
      .prepare('SELECT COUNT(*) AS count FROM activations WHERE license_id = ?')
      .get(license.id);
    if (count >= license.max_devices) {
      return res.json({ valid: false, reason: 'device_limit', max_devices: license.max_devices, devices_used: count });
    }
    const info = db
      .prepare('INSERT INTO activations (license_id, device_id, device_name) VALUES (?, ?, ?)')
      .run(license.id, String(device_id), String(device_name));
    activation = db.prepare('SELECT * FROM activations WHERE id = ?').get(info.lastInsertRowid);
  } else {
    db.prepare("UPDATE activations SET last_seen_at = datetime('now'), device_name = ? WHERE id = ?")
      .run(String(device_name) || activation.device_name, activation.id);
  }

  const product = db.prepare('SELECT id, name FROM products WHERE id = ?').get(license.product_id);
  const { count } = db
    .prepare('SELECT COUNT(*) AS count FROM activations WHERE license_id = ?')
    .get(license.id);

  res.json({
    valid: true,
    status: 'active',
    product,
    license_key: license.license_key,
    note: license.note,
    expires_at: license.expires_at,
    days_remaining: daysRemaining(license),
    max_devices: license.max_devices,
    devices_used: count,
  });
});

// POST /api/v1/deactivate { license_key, device_id }
// Bebaskan slot device dari aplikasi klien (mis. saat user logout / ganti perangkat).
router.post('/deactivate', (req, res) => {
  const { license_key, device_id } = req.body || {};
  if (!license_key || !device_id) return badRequest(res, 'license_key dan device_id wajib diisi');

  const license = findLicense(req, license_key);
  if (!license) return res.json({ ok: false, reason: 'not_found' });

  const info = db
    .prepare('DELETE FROM activations WHERE license_id = ? AND device_id = ?')
    .run(license.id, String(device_id));
  res.json({ ok: true, removed: info.changes > 0 });
});

module.exports = router;
