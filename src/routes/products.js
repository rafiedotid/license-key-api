const express = require('express');
const db = require('../db');
const { requireAuth } = require('../auth');
const { badRequest } = require('../helpers');

const router = express.Router();
router.use(requireAuth);

function findOwnProduct(req, res) {
  const product = db
    .prepare('SELECT * FROM products WHERE id = ? AND user_id = ?')
    .get(req.params.id, req.user.id);
  if (!product) {
    res.status(404).json({ error: 'Produk tidak ditemukan' });
    return null;
  }
  return product;
}

// POST /api/products { name, description }
router.post('/', (req, res) => {
  const { name, description } = req.body || {};
  if (!name) return badRequest(res, 'name wajib diisi');
  const info = db
    .prepare('INSERT INTO products (user_id, name, description) VALUES (?, ?, ?)')
    .run(req.user.id, String(name), String(description || ''));
  const product = db.prepare('SELECT * FROM products WHERE id = ?').get(info.lastInsertRowid);
  res.status(201).json({ product });
});

// GET /api/products
router.get('/', (req, res) => {
  const products = db
    .prepare(
      `SELECT p.*, COUNT(l.id) AS license_count
       FROM products p LEFT JOIN licenses l ON l.product_id = p.id
       WHERE p.user_id = ?
       GROUP BY p.id ORDER BY p.id DESC`
    )
    .all(req.user.id);
  res.json({ products });
});

// GET /api/products/:id
router.get('/:id', (req, res) => {
  const product = findOwnProduct(req, res);
  if (product) res.json({ product });
});

// PUT /api/products/:id { name, description }
router.put('/:id', (req, res) => {
  const product = findOwnProduct(req, res);
  if (!product) return;
  const name = req.body?.name !== undefined ? String(req.body.name) : product.name;
  const description = req.body?.description !== undefined ? String(req.body.description) : product.description;
  if (!name) return badRequest(res, 'name tidak boleh kosong');
  db.prepare('UPDATE products SET name = ?, description = ? WHERE id = ?').run(name, description, product.id);
  res.json({ product: db.prepare('SELECT * FROM products WHERE id = ?').get(product.id) });
});

// DELETE /api/products/:id — lisensi & aktivasi produk ini ikut terhapus.
router.delete('/:id', (req, res) => {
  const product = findOwnProduct(req, res);
  if (!product) return;
  db.prepare('DELETE FROM products WHERE id = ?').run(product.id);
  res.json({ ok: true });
});

module.exports = router;
