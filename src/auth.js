const jwt = require('jsonwebtoken');
const db = require('./db');

const JWT_SECRET = process.env.JWT_SECRET || 'dev-secret-ganti-di-production';
if (!process.env.JWT_SECRET) {
  console.warn('[peringatan] JWT_SECRET belum diset, memakai secret development. Set JWT_SECRET di production!');
}

function signToken(user) {
  return jwt.sign({ sub: user.id, email: user.email }, JWT_SECRET, { expiresIn: '7d' });
}

// Middleware auth dashboard: Authorization: Bearer <JWT>
function requireAuth(req, res, next) {
  const header = req.headers.authorization || '';
  const token = header.startsWith('Bearer ') ? header.slice(7) : null;
  if (!token) return res.status(401).json({ error: 'Token tidak ditemukan' });
  try {
    const payload = jwt.verify(token, JWT_SECRET);
    const user = db.prepare('SELECT id, name, email, api_key, created_at FROM users WHERE id = ?').get(payload.sub);
    if (!user) return res.status(401).json({ error: 'User tidak ditemukan' });
    req.user = user;
    next();
  } catch {
    return res.status(401).json({ error: 'Token tidak valid atau sudah kedaluwarsa' });
  }
}

// Middleware endpoint publik: header X-API-Key milik user.
function requireApiKey(req, res, next) {
  const apiKey = req.headers['x-api-key'];
  if (!apiKey) return res.status(401).json({ error: 'Header X-API-Key wajib diisi' });
  const user = db.prepare('SELECT id, name, email, api_key, created_at FROM users WHERE api_key = ?').get(apiKey);
  if (!user) return res.status(401).json({ error: 'API key tidak valid' });
  req.user = user;
  next();
}

// Rate limit sederhana fixed-window per API key + IP.
const RATE_LIMIT_MAX = parseInt(process.env.RATE_LIMIT_MAX || '60', 10);
const buckets = new Map();

function rateLimit(req, res, next) {
  const key = `${req.headers['x-api-key'] || 'anon'}:${req.ip}`;
  const now = Date.now();
  const windowMs = 60 * 1000;
  let bucket = buckets.get(key);
  if (!bucket || now - bucket.start >= windowMs) {
    bucket = { start: now, count: 0 };
    buckets.set(key, bucket);
  }
  bucket.count += 1;
  if (bucket.count > RATE_LIMIT_MAX) {
    return res.status(429).json({ error: 'Terlalu banyak request, coba lagi sebentar lagi' });
  }
  next();
}

module.exports = { signToken, requireAuth, requireApiKey, rateLimit };
