<?php
/**
 * GET    /v1/produk        — daftar produk (?pendaftaran_id=, ?kategori=, ?q=)
 * GET    /v1/produk/{id}   — detail produk
 * POST   /v1/produk        — tambah produk (Tenant, multipart opsional: gambar maks 3 MB)
 * PUT    /v1/produk/{id}   — ubah produk dan stok (Tenant)
 * DELETE /v1/produk/{id}   — hapus produk milik sendiri (Tenant)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PUT', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

function produk_payload(array $row): array
{
    foreach (['id_produk', 'id_pendaftaran', 'harga', 'stok'] as $field) {
        if (isset($row[$field])) {
            $row[$field] = (int) $row[$field];
        }
    }
    if (isset($row['id_user'])) {
        $row['id_user'] = (int) $row['id_user'];
    }
    $row['gambar_url'] = file_url($row['gambar'] ?? null);
    return $row;
}

function produk_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        'SELECT pr.*, p.id_user, p.nama_usaha, p.status AS status_pendaftaran
           FROM produk pr
           JOIN pendaftaran p ON p.id_pendaftaran = pr.id_pendaftaran
          WHERE pr.id_produk = ?',
        [$id]
    );
}

/* ------------------------------------------------------------ GET */
if ($method === 'GET') {
    if ($id > 0) {
        $row = produk_detail($conn, $id);
        if ($row === null) {
            fail('Produk tidak ditemukan.', 404);
        }
        ensure_owner_or_admin($user, (int) $row['id_user']);
        ok(produk_payload($row), 'Detail produk.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        $where[] = 'p.id_user = ?';
        $params[] = (int) $user['id_user'];
    }

    if (isset($_GET['pendaftaran_id']) && $_GET['pendaftaran_id'] !== '') {
        $where[] = 'pr.id_pendaftaran = ?';
        $params[] = (int) $_GET['pendaftaran_id'];
    }

    $kategori = trim((string) ($_GET['kategori'] ?? ''));
    if ($kategori !== '') {
        $where[] = 'pr.kategori = ?';
        $params[] = $kategori;
    }

    /* REQ-56: rentang harga. */
    if (isset($_GET['min_harga']) && $_GET['min_harga'] !== '') {
        $where[] = 'pr.harga >= ?';
        $params[] = max(0, (int) $_GET['min_harga']);
    }
    if (isset($_GET['max_harga']) && $_GET['max_harga'] !== '') {
        $where[] = 'pr.harga <= ?';
        $params[] = max(0, (int) $_GET['max_harga']);
    }

    push_like(['pr.nama_produk', 'pr.kategori'], $_GET['q'] ?? null, $where, $params);

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one(
        $conn,
        'SELECT COUNT(*) AS n FROM produk pr JOIN pendaftaran p ON p.id_pendaftaran = pr.id_pendaftaran WHERE ' . $sqlWhere,
        $params
    )['n'] ?? 0);

    $rows = db_all(
        $conn,
        'SELECT pr.*, p.nama_usaha
           FROM produk pr
           JOIN pendaftaran p ON p.id_pendaftaran = pr.id_pendaftaran
          WHERE ' . $sqlWhere . '
          ORDER BY pr.nama_produk ASC, pr.id_produk ASC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('produk_payload', $rows), $page, $limit, $total, 'Daftar produk.');
}

/* ------------------------------------------------------------ POST */
if ($method === 'POST') {
    if ($isAdmin) {
        fail('Produk ditambahkan oleh akun Tenant, bukan Admin.', 403);
    }

    $idPendaftaran = to_int(param('id_pendaftaran'));
    $nama = trim((string) param('nama_produk', ''));
    $kategori = trim((string) param('kategori', ''));
    $deskripsi = trim((string) param('deskripsi', ''));
    $harga = to_int(param('harga', 0));
    $stok = to_int(param('stok', 0));

    $errors = [];
    if ($idPendaftaran <= 0) {
        $errors['id_pendaftaran'] = 'Pendaftaran wajib dipilih.';
    }
    if ($nama === '') {
        $errors['nama_produk'] = 'Nama produk wajib diisi.';
    }
    if ($kategori === '') {
        $errors['kategori'] = 'Kategori produk wajib diisi.';
    }
    if ($harga < 0) {
        $errors['harga'] = 'Harga tidak boleh negatif.';
    }
    if ($stok < 0) {
        $errors['stok'] = 'Stok tidak boleh negatif.';
    }
    if ($errors) {
        fail('Validasi gagal.', 422, $errors);
    }

    $pendaftaran = db_one(
        $conn,
        'SELECT id_pendaftaran, id_user, status FROM pendaftaran WHERE id_pendaftaran = ?',
        [$idPendaftaran]
    );
    if ($pendaftaran === null || (int) $pendaftaran['id_user'] !== (int) $user['id_user']) {
        fail('Pendaftaran tidak ditemukan atau bukan milik Anda.', 403);
    }
    if (in_array($pendaftaran['status'], ['DITOLAK', 'DIBATALKAN'], true)) {
        fail('Pendaftaran sudah ditolak/dibatalkan sehingga tidak dapat menambah produk.', 409);
    }

    $gambar = upload_file('gambar', 'produk', ['jpg', 'jpeg', 'png'], 3);

    $newId = db_insert(
        $conn,
        'INSERT INTO produk (id_pendaftaran, nama_produk, kategori, deskripsi, harga, stok, gambar)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [
            $idPendaftaran,
            $nama,
            $kategori !== '' ? $kategori : null,
            $deskripsi !== '' ? $deskripsi : null,
            $harga,
            $stok,
            $gambar,
        ]
    );

    created(produk_payload(produk_detail($conn, $newId)), 'Produk berhasil ditambahkan.');
}

/* ------------------------------------------------------------ PUT */
if ($method === 'PUT') {
    if ($id <= 0) {
        fail('ID produk wajib disertakan pada URL.', 400);
    }
    if ($isAdmin) {
        fail('Produk hanya dapat diubah oleh Tenant pemiliknya.', 403);
    }

    $current = produk_detail($conn, $id);
    if ($current === null) {
        fail('Produk tidak ditemukan.', 404);
    }
    if ((int) $current['id_user'] !== (int) $user['id_user']) {
        fail('Akses ditolak. Produk ini milik Tenant lain.', 403);
    }

    $sets = [];
    $params = [];

    if (has_param('nama_produk')) {
        $nama = trim((string) param('nama_produk'));
        if ($nama === '') {
            fail('Validasi gagal.', 422, ['nama_produk' => 'Nama produk tidak boleh kosong.']);
        }
        $sets[] = 'nama_produk = ?';
        $params[] = $nama;
    }

    if (has_param('kategori')) {
        $kategori = trim((string) param('kategori'));
        $sets[] = 'kategori = ?';
        $params[] = $kategori !== '' ? $kategori : null;
    }

    if (has_param('deskripsi')) {
        $deskripsi = trim((string) param('deskripsi'));
        $sets[] = 'deskripsi = ?';
        $params[] = $deskripsi !== '' ? $deskripsi : null;
    }

    if (has_param('harga')) {
        $harga = to_int(param('harga'));
        if ($harga < 0) {
            fail('Validasi gagal.', 422, ['harga' => 'Harga tidak boleh negatif.']);
        }
        $sets[] = 'harga = ?';
        $params[] = $harga;
    }

    if (has_param('stok')) {
        $stok = to_int(param('stok'));
        if ($stok < 0) {
            fail('Validasi gagal.', 422, ['stok' => 'Stok tidak boleh negatif.']);
        }
        $sets[] = 'stok = ?';
        $params[] = $stok;
    }

    $gambar = upload_file('gambar', 'produk', ['jpg', 'jpeg', 'png'], 3);
    if ($gambar !== null) {
        delete_upload($current['gambar'] ?? null);
        $sets[] = 'gambar = ?';
        $params[] = $gambar;
    }

    if (!$sets) {
        fail('Tidak ada data yang diubah.', 422);
    }

    $params[] = $id;
    db_exec($conn, 'UPDATE produk SET ' . implode(', ', $sets) . ' WHERE id_produk = ?', $params);

    ok(produk_payload(produk_detail($conn, $id)), 'Produk berhasil diperbarui.');
}

/* ------------------------------------------------------------ DELETE */
if ($id <= 0) {
    fail('ID produk wajib disertakan pada URL.', 400);
}
if ($isAdmin) {
    fail('Produk hanya dapat dihapus oleh Tenant pemiliknya.', 403);
}

$current = produk_detail($conn, $id);
if ($current === null) {
    fail('Produk tidak ditemukan.', 404);
}
if ((int) $current['id_user'] !== (int) $user['id_user']) {
    fail('Akses ditolak. Produk ini milik Tenant lain.', 403);
}

db_exec($conn, 'DELETE FROM produk WHERE id_produk = ?', [$id]);
delete_upload($current['gambar'] ?? null);

no_content();
