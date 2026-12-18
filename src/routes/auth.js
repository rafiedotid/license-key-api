const express = require('express');
const bcrypt = require('bcryptjs');
const db = require('../db');
const { signToken, requireAuth } = require('../auth');
const { generateApiKey, badRequest } = require('../helpers');

const router = express.Router();

function publicUser(user) {
  return { id: user.id, name: user.name, email: user.email, api_key: user.api_key, created_at: user.created_at };
}

// POST /api/auth/register { name, email, password }
router.post('/register', async (req, res) => {
  const { name, email, password } = req.body || {};
  if (!name || !email || !password) return badRequest(res, 'name, email, dan password wajib diisi');
  if (String(password).length < 6) return badRequest(res, 'Password minimal 6 karakter');

  const existing = db.prepare('SELECT id FROM users WHERE email = ?').get(String(email).toLowerCase());
  if (existing) return res.status(409).json({ error: 'Email sudah terdaftar' });

  const passwordHash = await bcrypt.hash(String(password), 10);
  const info = db
    .prepare('INSERT INTO users (name, email, password_hash, api_key) VALUES (?, ?, ?, ?)')
    .run(String(name), String(email).toLowerCase(), passwordHash, generateApiKey());
  const user = db.prepare('SELECT * FROM users WHERE id = ?').get(info.lastInsertRowid);
  res.status(201).json({ user: publicUser(user), token: signToken(user) });
});

// POST /api/auth/login { email, password }
router.post('/login', async (req, res) => {
  const { email, password } = req.body || {};
  if (!email || !password) return badRequest(res, 'email dan password wajib diisi');
  const user = db.prepare('SELECT * FROM users WHERE email = ?').get(String(email).toLowerCase());
  if (!user || !(await bcrypt.compare(String(password), user.password_hash))) {
    return res.status(401).json({ error: 'Email atau password salah' });
  }
  res.json({ user: publicUser(user), token: signToken(user) });
});

// GET /api/auth/me
router.get('/me', requireAuth, (req, res) => {
  res.json({ user: publicUser(req.user) });
});

// POST /api/auth/regenerate-api-key — API key lama langsung tidak berlaku.
router.post('/regenerate-api-key', requireAuth, (req, res) => {
  const apiKey = generateApiKey();
  db.prepare('UPDATE users SET api_key = ? WHERE id = ?').run(apiKey, req.user.id);
  res.json({ api_key: apiKey });
});

module.exports = router;
