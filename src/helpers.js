const crypto = require('crypto');

// Charset tanpa karakter ambigu (0/O, 1/I/L) biar gampang dibaca & diketik ulang.
const CHARSET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

function randomGroup(length = 4) {
  let out = '';
  const bytes = crypto.randomBytes(length);
  for (let i = 0; i < length; i++) {
    out += CHARSET[bytes[i] % CHARSET.length];
  }
  return out;
}

// Format: XXXX-XXXX-XXXX-XXXX
function generateLicenseKey() {
  return [randomGroup(), randomGroup(), randomGroup(), randomGroup()].join('-');
}

function generateApiKey() {
  return 'lk_' + crypto.randomBytes(24).toString('hex');
}

// Status turunan: revoked > expired > active.
function licenseStatus(license) {
  if (license.status === 'revoked') return 'revoked';
  if (license.expires_at && new Date(license.expires_at) <= new Date()) return 'expired';
  return 'active';
}

function daysRemaining(license) {
  if (!license.expires_at) return null; // lifetime
  const ms = new Date(license.expires_at) - new Date();
  return Math.max(0, Math.ceil(ms / (24 * 60 * 60 * 1000)));
}

function serializeLicense(db, license) {
  const { count } = db
    .prepare('SELECT COUNT(*) AS count FROM activations WHERE license_id = ?')
    .get(license.id);
  return {
    id: license.id,
    product_id: license.product_id,
    license_key: license.license_key,
    status: licenseStatus(license),
    max_devices: license.max_devices,
    devices_used: count,
    note: license.note,
    expires_at: license.expires_at,
    days_remaining: daysRemaining(license),
    revoked_at: license.revoked_at,
    created_at: license.created_at,
  };
}

function badRequest(res, message) {
  return res.status(400).json({ error: message });
}

module.exports = {
  generateLicenseKey,
  generateApiKey,
  licenseStatus,
  daysRemaining,
  serializeLicense,
  badRequest,
};
