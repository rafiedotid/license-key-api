const express = require('express');

const app = express();
app.use(express.json());

app.get('/', (req, res) => {
  res.json({
    name: 'License Key API',
    version: '1.0.0',
    docs: 'Lihat README.md untuk dokumentasi endpoint',
  });
});

app.use('/api/auth', require('./src/routes/auth'));
app.use('/api/products', require('./src/routes/products'));
app.use('/api/licenses', require('./src/routes/licenses'));
app.use('/api/stats', require('./src/routes/stats'));
app.use('/api/v1', require('./src/routes/public'));

app.use((req, res) => res.status(404).json({ error: 'Endpoint tidak ditemukan' }));

// eslint-disable-next-line no-unused-vars
app.use((err, req, res, next) => {
  console.error(err);
  res.status(500).json({ error: 'Terjadi kesalahan di server' });
});

const PORT = process.env.PORT || 3000;
app.listen(PORT, () => {
  console.log(`License Key API berjalan di http://localhost:${PORT}`);
});
