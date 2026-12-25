# 0211_BazarSlot_API

Backend REST API aplikasi **BazarSlot** (Project Akhir Pengembangan Aplikasi Mobile 2026, SRS BazarSlot **v2.1**).
Dibangun dengan **PHP 8.2 native + mysqli** pada XAMPP, mengikuti pola perkuliahan (`koneks.php`, body `php://input` + `json_decode`, respons `json_encode`, header CORS). Tanpa framework dan tanpa Composer.

- Folder XAMPP: `C:\xampp\htdocs\0211_BazarSlot_API` (nama mengikuti 4 digit belakang NIM `20240140211`)
- Base URL: `http://localhost:1913/0211_BazarSlot_API/v1` (Apache `Listen 1913`)
- Repositori GitHub backend: `0211_API_BazarSlot` — https://github.com/ranggarap/0211_API_BazarSlot
- Repositori GitHub pasangan aplikasi Android: `0211_BazarSlot` — https://github.com/ranggarap/0211_BazarSlot (Kotlin + Jetpack Compose, MVVM)

---

## 1. Struktur folder

```
0211_BazarSlot_API/
├── .htaccess                # Options -Indexes, DirectoryIndex index.php
├── index.php                # informasi API + daftar endpoint
├── koneks.php               # koneksi mysqli, konstanta JWT_SECRET, UPLOAD_DIR
├── helpers.php              # CORS, respons JSON, validasi, DB, JWT, sesi, upload, PDF
├── docs/
│   └── BazarSlot_API.postman_collection.json   # koleksi Postman v2.1 (63 request)
├── sql/
│   ├── schema.sql           # 9 tabel (users, refresh_tokens, events, lapak, pendaftaran,
│   │                        #          pembayaran, produk, dokumen, qris) + foreign key
│   └── seed.sql             # akun demo, 2 event, 12 lapak
├── tests/
│   └── test_api.mjs         # 150 pengujian end-to-end (Node.js 18+, fetch bawaan)
├── uploads/                 # dibuat otomatis saat upload (banner, lapak, pendaftaran,
│                            #  bukti, produk, dokumen, qris)
└── v1/
    ├── .htaccess            # routing REST + forward header Authorization
    ├── health.php
    ├── dashboard.php
    ├── laporan.php
    ├── users.php
    ├── qris.php
    ├── events.php
    ├── lapak.php
    ├── pendaftaran.php
    ├── pembayaran.php
    ├── produk.php
    ├── dokumen.php
    └── auth/
        ├── register.php
        ├── login.php
        ├── refresh.php
        ├── logout.php
        └── me.php
```

---

## 2. Instalasi

1. Jalankan **Apache** dan **MySQL** dari XAMPP. Pastikan Apache mendengarkan port **1913** (`C:\xampp\apache\conf\httpd.conf` → `Listen 1913`) dan modul `rewrite_module` aktif serta `AllowOverride All` pada `htdocs`.
2. Salin folder backend ke `C:\xampp\htdocs\0211_BazarSlot_API`.
3. Impor basis data (butuh database `bazarslot`, dibuat oleh `schema.sql`):

   ```powershell
   $api = 'C:\xampp\htdocs\0211_BazarSlot_API'
   Get-Content "$api\sql\schema.sql" -Raw | & 'C:\xampp\mysql\bin\mysql.exe' -u root --default-character-set=utf8mb4
   Get-Content "$api\sql\seed.sql" -Raw | & 'C:\xampp\mysql\bin\mysql.exe' -u root --default-character-set=utf8mb4
   ```

   Atau lewat phpMyAdmin: impor `sql/schema.sql` lalu `sql/seed.sql`.
4. Cek kesehatan API (harus `"database": "ok"`):

   ```
   GET http://localhost:1913/0211_BazarSlot_API/v1/health
   ```
5. Pastikan folder `uploads/` dapat ditulis (di Windows biasanya sudah).

> Catatan: bila database diimpor dari versi skema lama, endpoint `pendaftaran.php`, `pembayaran.php`, `dokumen.php`, dan `qris.php` otomatis menambahkan kolom/tabel yang belum ada (`pendaftaran.deskripsi`, `pembayaran.verified_at`, tabel `qris`). Untuk instalasi bersih tetap gunakan `sql/schema.sql` terbaru.

### Akun demo (dari `seed.sql`)

| Peran | Email | Password |
|---|---|---|
| Admin | `admin@bazarslot.id` | `Admin#12345` |
| Tenant | `tenant@bazarslot.id` | `Tenant#12345` |

---

## 3. Konvensi API

| Aspek | Ketentuan |
|---|---|
| Base URL | `http://localhost:1913/0211_BazarSlot_API/v1` |
| Format | JSON UTF-8, `Content-Type: application/json` |
| Autentikasi | `Authorization: Bearer <access_token>` pada endpoint bertanda **Auth** |
| Envelope | `{ "success": bool, "message": string, "data": ..., "meta": ..., "errors": ... }` |
| Status | `200` OK, `201` Created, `204` No Content (DELETE), `401` token invalid/cabut, `403` peran terlarang/akun nonaktif, `404` tidak ditemukan, `409` konflik/duplikat, `422` validasi, `405` metode salah, `500` server error |
| Pagination | `?page=1&limit=20` (maks. `limit=100`), `meta` berisi `page`, `limit`, `total`, `total_pages` |
| Pencarian | `?q=...` (LIKE pada kolom relevan) |
| Tanggal | `YYYY-MM-DD` |
| Uang | Bilangan bulat rupiah, mis. `150000` |
| Method override | `POST` + `_method=PUT\|PATCH\|DELETE` atau header `X-HTTP-Method-Override` (dipakai aplikasi Android saat mengubah data dengan unggah berkas multipart) |

### Token & sesi

- **Access Token** = JWT HS256 tanpa klaim `exp`, berlaku sampai logout. Klaim `sid` menunjuk baris `refresh_tokens`; bila baris tersebut memiliki `revoked_at`, token langsung ditolak (`401`).
- **Refresh Token** = string acak 64 hex, disimpan di server sebagai SHA-256. `POST /auth/refresh` menerbitkan Access Token baru selama sesi belum dicabut (refresh token tidak dirotasi).
- **Logout** mencabut sesi (`revoked_at`): refresh token dan seluruh access token sesi tersebut ditolak.
- **Perubahan role / penonaktifan akun** oleh Admin mencabut semua sesi pengguna tersebut dan token lama langsung ditolak.
- Klien Android melakukan auto-refresh **sekali** saat menerima `401`, lalu mengarahkan pengguna ke halaman Login bila gagal.

Ganti `JWT_SECRET` di `koneks.php` sebelum deployment.

---

## 4. Daftar endpoint

### Autentikasi & Pengguna

| Metode | Endpoint | Akses | Keterangan |
|---|---|---|---|
| POST | `/auth/register` | Publik | Daftar akun Tenant (wajib `no_hp`, `nama_usaha`; password min. 8) |
| POST | `/auth/login` | Publik | Access Token + Refresh Token |
| POST | `/auth/refresh` | Publik | Perpanjang Access Token |
| POST | `/auth/logout` | Auth | Cabut sesi |
| GET / PUT | `/auth/me` | Auth | Lihat / ubah profil (`nama`, `no_hp`, `nama_usaha`, `password_lama`+`password_baru`) |
| GET | `/users` | Admin | Daftar pengguna (`?q=`, `?role=`, pagination) |
| PATCH | `/users/{id}` | Admin | Ubah `role` dan/atau `status_aktif` (409 untuk akun sendiri) |
| DELETE | `/users/{id}` | Admin | Nonaktifkan akun (204; 409 untuk akun sendiri) |

### Event & Lapak

| Metode | Endpoint | Akses | Keterangan |
|---|---|---|---|
| GET | `/events` | Auth | `?status=`, `?q=`, `?tanggal=`, pagination; Tenant hanya `PUBLISHED` (filter status lain 403) |
| GET | `/events/{id}` | Auth | Detail + `jumlah_lapak`, `jumlah_lapak_tersedia` (Tenant: 404 untuk event non-PUBLISHED yang belum pernah didaftari) |
| GET | `/events/{id}/lapak` | Auth | Lapak pada event |
| POST | `/events` | Admin | Tambah event (multipart `banner` JPG/PNG maks 5 MB) |
| PUT | `/events/{id}` | Admin | Ubah event (multipart; Android memakai `POST` + `_method=PUT`) |
| PATCH | `/events/{id}/status` | Admin | `DRAFT\|PUBLISHED\|CLOSED` |
| DELETE | `/events/{id}` | Admin | Hapus event (204; 409 bila masih ada pendaftaran aktif) |
| GET | `/lapak` | Auth | `?event_id=`, `?status=`, `?blok=`, `?q=`, `?min_biaya=`, `?max_biaya=` |
| GET | `/lapak/peta` | Auth | Denah referensi per blok (`?event_id=`): `peta[{blok, kode_lapak[], jumlah, lapak[]}]` |
| GET | `/lapak/{id}` | Auth | Detail + blok dan fasilitas |
| POST | `/lapak` | Admin | Tambah lapak (multipart `gambar`) |
| PUT | `/lapak/{id}` | Admin | Ubah lapak (multipart; `_method=PUT`) |
| PATCH | `/lapak/{id}/status` | Admin | `TERSEDIA\|NONAKTIF` (status `DIPESAN`/`DIBAYAR` diatur sistem; 422 bila manual) |
| DELETE | `/lapak/{id}` | Admin | Hapus lapak (409 bila terikat pendaftaran) |

### Pendaftaran, Pembayaran, QRIS, Produk, Dokumen

| Metode | Endpoint | Akses | Keterangan |
|---|---|---|---|
| GET | `/pendaftaran` | Auth | Tenant hanya data sendiri; `?status=`, `?event_id=`, `?q=` |
| GET | `/pendaftaran/{id}` | Auth | Detail lengkap + `id_pembayaran`, `status_pembayaran` |
| GET | `/pendaftaran/{id}/dokumen` | Auth | Unduh dokumen pendukung pendaftaran |
| POST | `/pendaftaran` | Tenant | Daftar lapak (multipart `dokumen`; lapak → `DIPESAN`, 409 bila sudah diambil) |
| PUT | `/pendaftaran/{id}` | Tenant | Ubah saat `MENUNGGU` (multipart; `_method=PUT`) |
| PATCH | `/pendaftaran/{id}/verifikasi` | Admin | `DITERIMA\|DITOLAK` + `catatan_admin` (wajib bila DITOLAK). DITERIMA membuat pembayaran `BELUM_BAYAR` otomatis; DITOLAK mengembalikan lapak `TERSEDIA` |
| DELETE | `/pendaftaran/{id}` | Tenant | Batalkan sebelum verifikasi (lapak kembali `TERSEDIA`) |
| GET | `/pembayaran` | Auth | `?status=`, `?pendaftaran_id=`, `?q=` |
| GET | `/pembayaran/{id}` | Auth | Detail + bukti |
| GET | `/pembayaran/{id}/qris` | Tenant | Kode QRIS, gambar QRIS aktif, nominal, dan 4 langkah instruksi |
| GET | `/pembayaran/{id}/bukti` | Auth | Unduh bukti bayar (pemilik/Admin) |
| POST | `/pembayaran` | Admin | Buat tagihan untuk pendaftaran `DITERIMA` (menyalin kode QRIS aktif) |
| POST | `/pembayaran/{id}/bukti` | Tenant | Unggah/ganti bukti JPG/PNG/PDF maks. 5 MB → `MENUNGGU_VERIFIKASI` (409 bila LUNAS) |
| PATCH | `/pembayaran/{id}/verifikasi` | Admin | `LUNAS\|DITOLAK`; LUNAS → lapak `DIBAYAR`, DITOLAK → lapak tetap `DIPESAN`; 409 bila sudah diverifikasi |
| DELETE | `/pembayaran/{id}` | Auth | Batalkan sebelum LUNAS (409 bila LUNAS) |
| GET | `/qris` | Admin | QRIS aktif (`{id_qris, kode_qris, gambar_url, aktif}`) |
| POST | `/qris` | Admin | Unggah/ganti gambar QRIS aktif (multipart `gambar` JPG/PNG maks. 5 MB) |
| GET | `/produk` | Auth | `?pendaftaran_id=`, `?kategori=`, `?q=` (Admin hanya baca) |
| GET | `/produk/{id}` | Auth | Detail produk |
| POST | `/produk` | Tenant | Tambah produk (multipart `gambar` JPG/PNG maks. 3 MB) |
| PUT | `/produk/{id}` | Tenant | Ubah produk (multipart; `_method=PUT`) |
| DELETE | `/produk/{id}` | Tenant | Hapus produk |
| GET | `/dokumen` | Auth | `?jenis=ASLI\|TERBIT_ULANG`, `?q=` |
| POST | `/dokumen/generate` | Tenant | Terbitkan satu PDF gabungan **Bukti Pembayaran & Surat Izin Berjualan** (harus LUNAS; 409 bila sudah ada) |
| GET | `/dokumen/{id}` | Auth | Detail dokumen + data sumber (tenant, event, lapak, pembayaran) |
| GET | `/dokumen/{id}/pdf` | Auth | Stream `application/pdf` |
| POST | `/dokumen/{id}/berkas` | Tenant | Unggah salinan PDF yang dibuat aplikasi (multipart `pdf`) |
| PUT | `/dokumen/{id}` | Tenant | Terbit ulang: nomor tetap, jenis → `TERBIT_ULANG`; 409 bila data sumber tidak berubah |
| DELETE | `/dokumen/{id}` | Tenant | Hapus dokumen beserta berkas |

### Dashboard, Laporan, Health

| Metode | Endpoint | Akses | Keterangan |
|---|---|---|---|
| GET | `/dashboard/summary` | Auth | Ringkasan berbeda untuk Admin dan Tenant |
| GET | `/laporan/pendaftaran` | Admin | `?from=`, `?to=`, `?status=`, `?event_id=`, `?format=json\|pdf` |
| GET | `/health` | Publik | Status API + database |

---

## 5. Panduan singkat

### Admin

1. Masuk dengan `admin@bazarslot.id` / `Admin#12345`.
2. **Event** → tambah event (banner opsional), ubah status `DRAFT → PUBLISHED` agar terlihat Tenant.
3. **Lapak** → pilih event → tambah lapak per blok (`A01`–`A05`, dst.) beserta biaya sewa, fasilitas, dan gambar.
4. **QRIS** (menu Profil → Kode QRIS) → unggah gambar QRIS aktif (JPG/PNG maks. 5 MB). QRIS aktif dipakai tagihan berikutnya.
5. **Daftar** → buka pendaftaran `MENUNGGU` → Terima (pembayaran `BELUM_BAYAR` dibuat otomatis) atau Tolak dengan alasan wajib (lapak kembali `TERSEDIA`).
6. **Bayar** → buka pembayaran `MENUNGGU_VERIFIKASI`, periksa bukti, lalu setujui (`LUNAS`, lapak `DIBAYAR`) atau tolak (`DITOLAK`, lapak tetap `DIPESAN`).
7. **Laporan** (menu Profil → Laporan Pendaftaran) → filter periode/status/event, unduh PDF.
8. **Kelola Akun** (menu Profil → Kelola Akun) → cari pengguna, ubah role/status, atau nonaktifkan akun (tidak dapat menonaktifkan akun sendiri).

### Tenant

1. Daftar akun baru atau masuk dengan `tenant@bazarslot.id` / `Tenant#12345`.
2. **Event** → pilih event `PUBLISHED` → **Lapak** → pilih lapak `TERSEDIA` → **Daftar Sekarang** (isi data usaha, unggah dokumen pendukung).
3. **Daftar** → pantau status pendaftaran (`MENUNGGU`/`DITERIMA`/`DITOLAK` + alasan). Pendaftaran `MENUNGGU` dapat diubah/dibatalkan.
4. **Bayar** → setelah `DITERIMA` buka tagihan `BELUM_BAYAR`, pindai QRIS, unggah bukti (JPG/PNG/PDF maks. 5 MB). Bila ditolak, unggah ulang bukti.
5. **Dokumen** (menu Profil → Dokumen) → setelah `LUNAS`, buat dokumen PDF gabungan **Bukti Pembayaran & Surat Izin Berjualan**, pratinjau, bagikan, atau terbit ulang bila data berubah (nomor tetap).
6. **Produk** → kelola daftar produk pada pendaftaran yang diterima (gambar JPG/PNG maks. 3 MB).
7. **Profil** → ubah data akun/kata sandi dan keluar.

---

## 6. Koleksi Postman

Berkas `docs/BazarSlot_API.postman_collection.json` berisi **63 request** dalam 11 folder (Health, Auth & Profil, Kelola Akun, Event, Lapak, Pendaftaran, Pembayaran, QRIS, Produk, Dokumen, Dashboard & Laporan).

1. Import berkas tersebut di Postman.
2. Sesuaikan variabel `base_url` bila perlu (default `http://localhost:1913/0211_BazarSlot_API/v1`).
3. Jalankan **Login Admin** dan **Login Tenant** — skrip test menyimpan `admin_token` dan `tenant_token` ke variabel koleksi.
4. Isi variabel `id_event`, `id_lapak`, `id_pendaftaran`, `id_pembayaran`, `id_produk`, `id_dokumen`, `id_user` sesuai data dari respons sebelumnya.

---

## 7. Pengujian

Skrip `tests/test_api.mjs` menjalankan **150 pemeriksaan end-to-end** terhadap server yang berjalan (butuh Node.js 18+):

```powershell
Set-Location 'C:\xampp\htdocs\0211_BazarSlot_API'
node tests/test_api.mjs
# atau arahkan ke base URL lain:
$env:BAZARSLOT_BASE_URL = 'http://127.0.0.1:1913/0211_BazarSlot_API/v1'; node tests/test_api.mjs
```

Cakupan: health, login/refresh/logout, register & validasi, events (CRUD, status, filter role), lapak (CRUD, peta, status), pendaftaran (daftar/ubah/verifikasi terima-tolak/batal, transaksi lapak), pembayaran (bukti, tolak, unggah ulang, LUNAS → lapak `DIBAYAR`, unduh bukti), QRIS admin & penyalinan kode ke tagihan, produk (CRUD, hak akses), dokumen (generate, PDF, unggah salinan, terbit ulang 409/200, hapus), dashboard, laporan JSON/PDF, kelola akun (role, nonaktifkan, 409 akun sendiri, pencabutan sesi), profil & ganti password, serta hak akses 401/403.

Terakhir dijalankan: **150/150 lulus** (23-12-2026, PHP 8.2.12 + MariaDB 10.4 XAMPP). Skrip mengubah/menambah data, jadi impor ulang `sql/schema.sql` + `sql/seed.sql` dan kosongkan `uploads/` bila ingin kembali ke kondisi awal.

---

## 8. Status fitur

| Modul | SRS | Status | Keterangan |
|---|---|---|---|
| Autentikasi & sesi (JWT + refresh + revoke) | 3.1, REQ-1..12 | Selesai | Token disimpan hash di server; role/status dicabut seketika |
| Profil & ganti password | REQ-10 | Selesai | `GET/PUT /auth/me` |
| Event CRUDS + banner | 3.2 | Selesai | Tenant hanya `PUBLISHED` dan event yang pernah didaftari |
| Lapak CRUDS + peta per blok | 3.3 | Selesai | `/lapak/peta`, status `DIPESAN`/`DIBAYAR` dikunci sistem |
| Pendaftaran + verifikasi | 3.4, REQ-28..37 | Selesai | Transaksi `FOR UPDATE`, tolak wajib alasan, auto-tagihan |
| Pembayaran QRIS + bukti + verifikasi | 3.5, REQ-38..48 | Selesai | Maks. 5 MB, LUNAS → lapak `DIBAYAR`, tolak → tetap `DIPESAN` |
| Kelola QRIS Admin | REQ-48 | Selesai | `GET/POST /qris` |
| Produk Tenant | 3.6 | Selesai | Gambar maks. 3 MB, Admin hanya baca |
| Dokumen PDF gabungan + terbit ulang | 3.7 | Selesai | Nomor tetap, `konten_hash` untuk deteksi perubahan (409) |
| Dashboard per role | 3.8 | Selesai | `/dashboard/summary` |
| Laporan pendaftaran + PDF | 3.9 | Selesai | Filter periode/status/event, `format=pdf` |
| Kelola akun Admin | 3.10 | Selesai | Cari, ubah role/status, nonaktifkan, 409 akun sendiri |
| Koleksi Postman | Lampiran | Selesai | `docs/BazarSlot_API.postman_collection.json` |
| Pengujian otomatis | — | Selesai | `tests/test_api.mjs` 150/150 lulus |
| Repositori Git ≥ 30 commit | Operating Env | Selesai | Repositori GitHub `0211_API_BazarSlot`, branch `main`, berisi 32 commit bertahap per modul (bootstrap, helper, skema, tiap endpoint, pengujian, dokumentasi) |

---

## 9. Progres mingguan

| Minggu | Tanggal | Fokus | Status |
|---|---|---|---|
| 1 | 20–26 Nov 2026 | Analisis SRS v1.0–1.7, perancangan basis data, kerangka `koneks.php` + `helpers.php` | Selesai |
| 2 | 27 Nov–03 Des 2026 | SRS v2.1 (75 REQ), skema 9 tabel + seed, autentikasi JWT + refresh token + revoke | Selesai |
| 3 | 04–10 Des 2026 | Endpoint events, lapak (+ peta blok), pendaftaran + verifikasi transaksional, pembayaran + bukti | Selesai |
| 4 | 11–17 Des 2026 | QRIS admin, produk, dokumen PDF gabungan + terbit ulang, dashboard, laporan JSON/PDF, kelola akun | Selesai |
| 5 | 18–23 Des 2026 | Penyelarasan SRS v2.1 (`qris`, `verified_at`, `deskripsi`), koleksi Postman, uji end-to-end 150 pemeriksaan, README | Selesai |
| 6 | 24–30 Des 2026 | Inisialisasi repositori Git `0211_API_BazarSlot` (folder XAMPP `0211_BazarSlot_API`) dengan commit bertahap per endpoint, publikasi ke GitHub, penyelarasan README dengan Pedoman Project Akhir PAM 2026, verifikasi SRS v2.1, uji integrasi dengan aplikasi Android di emulator | Selesai |

---

## 10. Catatan pengembangan

- **Rename folder**: cukup ubah nama folder menjadi `<NIM>_BazarSlot_API`. Kode tidak perlu diubah karena `base_url()` dihitung otomatis dari `SCRIPT_NAME` dan `.htaccess` tidak memakai `RewriteBase`. Perbarui base URL di `BuildConfig` aplikasi Android.
- **Pemetaan lokasi lapak**: tanpa koordinat; blok A = `A01`–`A05`, B = `B01`–`B05`, C = `C01`–`C05`, dst. `GET /lapak/peta` mengembalikan pengelompokan per blok beserta statusnya.
- **PDF gabungan**: satu berkas berjudul `BUKTI PEMBAYARAN & SURAT IZIN BERJUALAN` (ringkasan transaksi + kalimat izin berjualan). Aplikasi Android membuat PDF lokal dengan susunan yang sama, mengunggah salinannya ke `POST /dokumen/{id}/berkas`, dan menyimpan salinan lokal di `filesDir/dokumen`.
- **QRIS aktif**: `POST /qris` menonaktifkan QRIS lama dan mengaktifkan yang baru; tagihan yang dibuat setelahnya menyalin `kode_qris` aktif. Tagihan lama tetap menyimpan kode saat dibuat, tetapi layar pembayaran menampilkan gambar QRIS aktif terbaru.
- **Deployment**: ganti `JWT_SECRET` di `koneks.php`, gunakan HTTPS, dan batasi CORS ke origin yang diperlukan.
- **Repositori Git**: repositori GitHub backend adalah `0211_API_BazarSlot` (`main`, 32 commit bertahap) dengan remote:

  ```powershell
  git remote add origin https://github.com/ranggarap/0211_API_BazarSlot.git
  git push -u origin main
  ```

  Nama folder XAMPP dan base URL tetap `0211_BazarSlot_API` agar sesuai SRS dan konfigurasi aplikasi Android; hanya nama repositori GitHub yang mengikuti `0211_API_BazarSlot`.

---

## 11. Kesesuaian dengan Pedoman Project Akhir PAM 2026

| Ketentuan Pedoman | Pemenuhan di backend `0211_API_BazarSlot` (folder XAMPP `0211_BazarSlot_API`) |
|---|---|
| Authentication: login/register, access token JWT, refresh token | `v1/auth/register.php`, `v1/auth/login.php`, `v1/auth/refresh.php`, `v1/auth/logout.php`, `v1/auth/me.php`; JWT HS256 + refresh token disimpan hash di `refresh_tokens` |
| Authorization (role-based) | Kolom `role` (`ADMIN`/`TENANT`) dan `status_aktif`; `auth_user()`, `require_admin()`, `ensure_owner_or_admin()`; sesi dicabut saat role/status berubah atau akun dinonaktifkan |
| 4+ entitas data utama yang tersimpan, saling terhubung, field dinamis | 9 tabel: `users`, `refresh_tokens`, `events`, `lapak`, `pendaftaran`, `pembayaran`, `produk`, `dokumen`, `qris` dengan foreign key (`sql/schema.sql`) |
| 5+ fitur CRUDS + Search | Modul Event, Lapak, Pendaftaran, Pembayaran, Produk, Dokumen, dan Pengguna; seluruh endpoint daftar mendukung `?q=` (LIKE) serta filter tambahan (`status`, `event_id`, `role`, tanggal) |
| REST API Integration (JSON) | `index.php` + seluruh file `v1/*.php`; respons seragam `{success, message, data, meta}`; body JSON `php://input` |
| Database minimal MySQL (Room dilarang) | MySQL/MariaDB XAMPP `bazarslot`, `mysqli` native; aplikasi Android tidak memakai Room |
| File Storage | Unggah banner/gambar/bukti/dokumen ke `uploads/` melalui `upload_file()`; unduh bukti dan PDF dokumen melalui endpoint `/pembayaran/{id}/bukti` dan `/dokumen/{id}/pdf`; file lokal aplikasi (PDF gabungan) diunggah ke `POST /dokumen/{id}/berkas` |
| Selaras SRS | Mengikuti **SRS BazarSlot v2.1** (revisi 3 Des 2026, 75 REQ): 25+ endpoint, aturan status Tabel B.3, `qris`, `verified_at`, `deskripsi` |
| Minimal 30 commit bertahap | 32 commit di branch `main` repositori GitHub `0211_API_BazarSlot`; koleksi Postman (`docs/`) dan 150 pemeriksaan uji (`tests/test_api.mjs`) ikut di-commit |
