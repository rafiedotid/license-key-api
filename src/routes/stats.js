const express = require('express');
const db = require('../db');
const { requireAuth } = require('../auth');
const { licenseStatus } = require('../helpers');

const router = express.Router();
router.use(requireAuth);

// GET /api/stats
router.get('/', (req, res) => {
  const licenses = db.prepare('SELECT * FROM licenses WHERE user_id = ?').all(req.user.id);
  const stats = { total: licenses.length, active: 0, expired: 0, revoked: 0, total_activations: 0 };
  for (const license of licenses) stats[licenseStatus(license)] += 1;

  const { count } = db
    .prepare(
      `SELECT COUNT(*) AS count FROM activations a
       JOIN licenses l ON l.id = a.license_id WHERE l.user_id = ?`
    )
    .get(req.user.id);
  stats.total_activations = count;

  const products = db.prepare('SELECT * FROM products WHERE user_id = ? ORDER BY id').all(req.user.id);
  stats.per_product = products.map((product) => {
    const own = licenses.filter((l) => l.product_id === product.id);
    const entry = {
      product_id: product.id,
      name: product.name,
      total: own.length,
      active: 0,
      expired: 0,
      revoked: 0,
      activations: 0,
    };
    for (const license of own) entry[licenseStatus(license)] += 1;
    entry.activations = db
      .prepare(
        `SELECT COUNT(*) AS count FROM activations a
         JOIN licenses l ON l.id = a.license_id WHERE l.product_id = ?`
      )
      .get(product.id).count;
    return entry;
  });

  res.json({ stats });
});

module.exports = router;
