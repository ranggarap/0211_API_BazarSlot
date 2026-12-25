-- ============================================================
--  BazarSlot API — data awal (seed)
--  Jalankan SETELAH sql/schema.sql:
--    D:\xampp\mysql\bin\mysql.exe -u root < sql/seed.sql
--
--  Akun demo:
--    Admin  : admin@bazarslot.id  / Admin#12345
--    Tenant : tenant@bazarslot.id / Tenant#12345
-- ============================================================

USE bazarslot;

INSERT INTO users (nama, email, password_hash, role, no_hp, nama_usaha) VALUES
('Admin BazarSlot', 'admin@bazarslot.id',
 '$2y$10$Xfj7XBKiWJ57D9/tSTParePv7oaA7rjbyQnN8NiYpNp1B2x1mFaJK',
 'ADMIN', '081200000001', NULL),
('Tenant Bazar', 'tenant@bazarslot.id',
 '$2y$10$7.UQjiG8SCsyPJFgXRdct.JqGmynw6rFg9mhkPVWJkknhuCQXirG2',
 'TENANT', '081200000002', 'Dapur Bazar');

INSERT INTO events (nama_event, deskripsi, tgl_mulai, tgl_selesai, lokasi, kuota, biaya_sewa, status) VALUES
('Bazar UMKM Kampus 2026',
 'Bazar produk UMKM mahasiswa dan warga sekitar kampus.',
 '2026-12-10', '2026-12-12', 'Gedung A Universitas Muhammadiyah Yogyakarta',
 40, 150000, 'PUBLISHED'),
('Pasar Kreatif Mahasiswa',
 'Pasar kreatif untuk produk kerajinan dan kuliner mahasiswa.',
 '2027-01-15', '2027-01-17', 'Lapangan B Universitas Muhammadiyah Yogyakarta',
 30, 100000, 'DRAFT');

-- Pemetaan lokasi: Blok A = A01..A05, Blok B = B01..B05, Blok C = C01..C05, dan seterusnya.
INSERT INTO lapak (id_event, kode_lapak, blok, ukuran, biaya_sewa, fasilitas, status) VALUES
(1, 'A01', 'A', '3x3 m', 150000, 'Meja, kursi, listrik', 'TERSEDIA'),
(1, 'A02', 'A', '3x3 m', 150000, 'Meja, kursi, listrik', 'TERSEDIA'),
(1, 'A03', 'A', '3x3 m', 150000, 'Meja, kursi, listrik', 'TERSEDIA'),
(1, 'A04', 'A', '3x3 m', 150000, 'Meja, kursi, listrik', 'TERSEDIA'),
(1, 'A05', 'A', '3x3 m', 150000, 'Meja, kursi, listrik', 'TERSEDIA'),
(1, 'B01', 'B', '2x3 m', 150000, 'Meja, kursi', 'TERSEDIA'),
(1, 'B02', 'B', '2x3 m', 150000, 'Meja, kursi', 'TERSEDIA'),
(1, 'B03', 'B', '2x3 m', 150000, 'Meja, kursi', 'TERSEDIA'),
(1, 'B04', 'B', '2x3 m', 150000, 'Meja, kursi', 'TERSEDIA'),
(1, 'B05', 'B', '2x3 m', 150000, 'Meja, kursi', 'TERSEDIA'),
(2, 'C01', 'C', '3x3 m', 100000, 'Tenda, meja, kursi', 'TERSEDIA'),
(2, 'C02', 'C', '3x3 m', 100000, 'Tenda, meja, kursi', 'TERSEDIA'),
(2, 'C03', 'C', '3x3 m', 100000, 'Tenda, meja, kursi', 'TERSEDIA'),
(2, 'C04', 'C', '3x3 m', 100000, 'Tenda, meja, kursi', 'TERSEDIA'),
(2, 'C05', 'C', '3x3 m', 100000, 'Tenda, meja, kursi', 'TERSEDIA');
