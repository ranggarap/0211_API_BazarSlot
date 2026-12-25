# Changelog — 0211_BazarSlot_API

Semua perubahan penting pada backend BazarSlot API dicatat di berkas ini.

## [v2.1] — 3 Desember 2026 (SRS BazarSlot v2.1)

### Ditambahkan
- Tabel `qris` dan endpoint `GET/POST /v1/qris` untuk mengelola gambar QRIS aktif (REQ-48); tagihan baru menyalin kode QRIS aktif.
- Kolom `pembayaran.verified_at` untuk mencatat waktu verifikasi pembayaran.
- Kolom `pendaftaran.deskripsi` untuk catatan/kebutuhan tenant pada formulir pendaftaran.
- Helper `pastikan_kolom()` agar database lama otomatis mendapatkan kolom baru tanpa impor ulang.
- Koleksi Postman `docs/BazarSlot_API.postman_collection.json` (63 request).
- Suite uji end-to-end `tests/test_api.mjs` (150 pemeriksaan).

### Diubah
- Respons error dan validasi diseragamkan (`{success, message, errors}`).
- Aturan status: verifikasi `LUNAS` → lapak `DIBAYAR`; `DITOLAK` → lapak tetap `DIPESAN`; terbit ulang dokumen tanpa perubahan data → 409.
- Pencabutan sesi otomatis saat peran/status pengguna berubah atau akun dinonaktifkan.

## [v2.0] — 26 November 2026 (SRS BazarSlot v2.0)

### Ditambahkan
- Skema 9 tabel (`users`, `refresh_tokens`, `events`, `lapak`, `pendaftaran`, `pembayaran`, `produk`, `dokumen`, `qris`) beserta relasi foreign key.
- Endpoint REST v1 untuk autentikasi JWT + refresh token, event, lapak (grid per blok), pendaftaran, pembayaran QRIS, produk, dokumen PDF gabungan, dashboard, laporan, dan kelola akun.
- Penyimpanan berkas unggahan di `uploads/` serta unduhan bukti pembayaran dan PDF dokumen.

## [v1.0] — 20 November 2026

### Ditambahkan
- Kerangka awal backend PHP native + `mysqli` (`koneks.php`, `helpers.php`, `index.php`, routing `.htaccess`).
