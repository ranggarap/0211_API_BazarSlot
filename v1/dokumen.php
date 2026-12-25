<?php
/**
 * GET    /v1/dokumen              — daftar dokumen (?jenis=ASLI|TERBIT_ULANG, ?q=, ?tanggal=)
 * GET    /v1/dokumen/{id}         — detail dokumen
 * GET    /v1/dokumen/{id}/pdf     — mengunduh berkas PDF (wajib pemilik/Admin)
 * POST   /v1/dokumen/generate     — menerbitkan satu PDF gabungan setelah LUNAS (Tenant)
 * POST   /v1/dokumen/{id}/berkas  — mengunggah salinan PDF yang disusun aplikasi (Tenant)
 * PUT    /v1/dokumen/{id}         — menerbitkan ulang tanpa mengganti nomor (Tenant)
 * DELETE /v1/dokumen/{id}         — menghapus salinan berkas di server (pemilik/Admin)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PUT', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'], '/')) : '';

/* Kolom verified_at dipakai pada detail dokumen (waktu verifikasi pembayaran). */
pastikan_kolom($conn, 'pembayaran', 'verified_at', 'DATETIME NULL AFTER verified_by');

const DOKUMEN_JENIS = ['ASLI', 'TERBIT_ULANG'];
const DOKUMEN_JENIS_ALIAS = ['BUKTI_PEMBAYARAN', 'SURAT_IZIN'];

function dokumen_payload(array $row): array
{
    foreach (['id_dokumen', 'id_pembayaran', 'id_user', 'jumlah'] as $field) {
        if (isset($row[$field]) && $row[$field] !== null) {
            $row[$field] = (int) $row[$field];
        }
    }
    $row['file_url'] = file_url($row['file_path'] ?? null);
    return $row;
}

function dokumen_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        'SELECT d.*, pb.status AS status_pembayaran, pb.jumlah, pb.kode_qris,
                pb.tgl_bayar, pb.verified_at,
                p.id_user, p.nama_usaha, p.jenis_usaha,
                u.nama AS nama_tenant, e.nama_event, e.tgl_mulai, e.tgl_selesai, e.lokasi,
                l.kode_lapak, l.blok
           FROM dokumen d
           JOIN pembayaran pb ON pb.id_pembayaran = d.id_pembayaran
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE d.id_dokumen = ?',
        [$id]
    );
}

/** Data pembayaran siap terbit + detail untuk PDF. */
function dokumen_source(mysqli $conn, int $idPembayaran): ?array
{
    return db_one(
        $conn,
        'SELECT pb.*, p.id_user, p.nama_usaha, p.jenis_usaha, p.status AS status_pendaftaran,
                u.nama AS nama_tenant, e.nama_event, e.tgl_mulai, e.tgl_selesai, e.lokasi,
                l.kode_lapak, l.blok
           FROM pembayaran pb
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE pb.id_pembayaran = ?',
        [$idPembayaran]
    );
}

/** Hash isi dokumen untuk mendeteksi apakah data berubah sebelum terbit ulang. */
function dokumen_hash(array $row): string
{
    $parts = [
        $row['nama_tenant'] ?? '',
        $row['nama_usaha'] ?? '',
        $row['jenis_usaha'] ?? '',
        $row['nama_event'] ?? '',
        $row['tgl_mulai'] ?? '',
        $row['tgl_selesai'] ?? '',
        $row['lokasi'] ?? '',
        $row['kode_lapak'] ?? '',
        $row['blok'] ?? '',
        (string) ($row['jumlah'] ?? ''),
        $row['kode_qris'] ?? '',
        $row['status'] ?? '',
        $row['tgl_bayar'] ?? '',
        $row['verified_at'] ?? '',
    ];
    return hash('sha256', implode('|', $parts));
}

function dokumen_pdf_lines(array $row, string $nomor): array
{
    $judul = 'BUKTI PEMBAYARAN & SURAT IZIN BERJUALAN';
    return [
        $judul,
        str_repeat('=', strlen($judul)),
        'Nomor Dokumen : ' . $nomor,
        'Tanggal Terbit: ' . date('Y-m-d'),
        '',
        'BAGIAN 1 - RINGKASAN TRANSAKSI',
        str_repeat('-', 32),
        'Nama Tenant   : ' . $row['nama_tenant'],
        'Nama Usaha    : ' . $row['nama_usaha'],
        'Jenis Usaha   : ' . $row['jenis_usaha'],
        'Event         : ' . $row['nama_event'],
        'Periode       : ' . $row['tgl_mulai'] . ' s.d. ' . $row['tgl_selesai'],
        'Lokasi        : ' . $row['lokasi'],
        'Lapak         : ' . $row['kode_lapak'] . ' (Blok ' . ($row['blok'] ?? '-') . ')',
        'Jumlah Bayar  : Rp ' . number_format((int) $row['jumlah'], 0, ',', '.'),
        'Kode QRIS     : ' . ($row['kode_qris'] ?? '-'),
        'Status        : LUNAS',
        'Waktu Bayar   : ' . ($row['tgl_bayar'] ?? '-'),
        'Waktu Verifikasi: ' . ($row['verified_at'] ?? '-'),
        '',
        'BAGIAN 2 - SURAT IZIN BERJUALAN',
        str_repeat('-', 32),
        'Menyatakan bahwa Tenant ' . $row['nama_usaha'],
        'diizinkan berjualan pada Event ' . $row['nama_event'],
        'di Lapak ' . $row['kode_lapak'] . ' (Blok ' . ($row['blok'] ?? '-') . ')',
        'sesuai ketentuan yang ditetapkan oleh panitia BazarSlot.',
        '',
        'Dokumen ini diterbitkan otomatis oleh BazarSlot API.',
        'Simpan dokumen ini sebagai bukti resmi.',
    ];
}

function tulis_pdf_dokumen(array $row, string $nomor, string $filename): string
{
    $directory = UPLOAD_DIR . '/dokumen';
    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        fail('Folder penyimpanan dokumen tidak dapat dibuat.', 500);
    }
    $relative = 'dokumen/' . $filename;
    if (file_put_contents($directory . '/' . $filename, pdf_from_lines(dokumen_pdf_lines($row, $nomor))) === false) {
        fail('Berkas PDF gagal dibuat di server.', 500);
    }
    return $relative;
}

/* ------------------------------------------------------------ GET pdf */
if ($method === 'GET' && $id > 0 && $action === 'pdf') {
    $row = dokumen_detail($conn, $id);
    if ($row === null) {
        fail('Dokumen tidak ditemukan.', 404);
    }
    ensure_owner_or_admin($user, (int) $row['id_user']);

    $path = UPLOAD_DIR . '/' . ltrim((string) $row['file_path'], '/');
    if (!is_file($path)) {
        fail('Berkas PDF tidak ditemukan di server.', 404);
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/* ------------------------------------------------------------ GET list / detail */
if ($method === 'GET') {
    if ($id > 0) {
        $row = dokumen_detail($conn, $id);
        if ($row === null) {
            fail('Dokumen tidak ditemukan.', 404);
        }
        ensure_owner_or_admin($user, (int) $row['id_user']);
        ok(dokumen_payload($row), 'Detail dokumen.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        $where[] = 'p.id_user = ?';
        $params[] = (int) $user['id_user'];
    }

    $jenis = strtoupper(trim((string) ($_GET['jenis'] ?? '')));
    if ($jenis !== '') {
        if (in_array($jenis, DOKUMEN_JENIS_ALIAS, true)) {
            $jenis = 'ASLI';
        }
        if (!in_array($jenis, DOKUMEN_JENIS, true)) {
            fail('Validasi gagal.', 422, ['jenis' => 'Jenis dokumen harus ASLI atau TERBIT_ULANG.']);
        }
        $where[] = 'd.jenis = ?';
        $params[] = $jenis;
    }

    $tanggal = trim((string) ($_GET['tanggal'] ?? ''));
    if ($tanggal !== '') {
        if (!valid_date($tanggal)) {
            fail('Validasi gagal.', 422, ['tanggal' => 'Format tanggal harus YYYY-MM-DD.']);
        }
        $where[] = 'd.tgl_terbit = ?';
        $params[] = $tanggal;
    }

    push_like(['d.nomor_dokumen', 'p.nama_usaha', 'u.nama'], $_GET['q'] ?? null, $where, $params);

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one(
        $conn,
        'SELECT COUNT(*) AS n FROM dokumen d
           JOIN pembayaran pb ON pb.id_pembayaran = d.id_pembayaran
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
          WHERE ' . $sqlWhere,
        $params
    )['n'] ?? 0);

    $rows = db_all(
        $conn,
        'SELECT d.*, p.nama_usaha, p.id_user, u.nama AS nama_tenant, e.nama_event
           FROM dokumen d
           JOIN pembayaran pb ON pb.id_pembayaran = d.id_pembayaran
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
          WHERE ' . $sqlWhere . '
          ORDER BY d.created_at DESC, d.id_dokumen DESC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('dokumen_payload', $rows), $page, $limit, $total, 'Daftar dokumen.');
}

/* ------------------------------------------------------------ POST generate */
if ($method === 'POST' && $id <= 0 && $action === 'generate') {
    if ($isAdmin) {
        fail('Dokumen diterbitkan oleh Tenant pemilik pembayaran.', 403);
    }

    $idPembayaran = to_int(param('id_pembayaran'));
    if ($idPembayaran <= 0) {
        fail('Validasi gagal.', 422, ['id_pembayaran' => 'Pembayaran wajib dipilih.']);
    }

    $jenis = strtoupper(trim((string) param('jenis', 'ASLI')));
    if (!in_array($jenis, array_merge(DOKUMEN_JENIS, DOKUMEN_JENIS_ALIAS), true)) {
        fail('Validasi gagal.', 422, ['jenis' => 'Jenis dokumen harus ASLI atau TERBIT_ULANG.']);
    }

    $row = dokumen_source($conn, $idPembayaran);
    if ($row === null) {
        fail('Pembayaran tidak ditemukan.', 404);
    }
    ensure_owner_or_admin($user, (int) $row['id_user']);
    if ($row['status_pendaftaran'] !== 'DITERIMA') {
        fail('Pendaftaran belum DITERIMA sehingga dokumen belum dapat diterbitkan.', 409);
    }
    if ($row['status'] !== 'LUNAS') {
        fail('Dokumen hanya dapat diterbitkan setelah pembayaran LUNAS.', 409);
    }

    $existing = db_one($conn, 'SELECT id_dokumen FROM dokumen WHERE id_pembayaran = ? LIMIT 1', [$idPembayaran]);
    if ($existing !== null) {
        fail('Dokumen untuk pembayaran ini sudah diterbitkan. Gunakan PUT /dokumen/{id} untuk menerbitkan ulang.', 409);
    }

    $nomor = 'BZR/' . date('Y') . '/BSI/' . str_pad((string) $idPembayaran, 6, '0', STR_PAD_LEFT);
    $filename = str_replace('/', '-', $nomor) . '.pdf';
    $relative = tulis_pdf_dokumen($row, $nomor, $filename);
    $hash = dokumen_hash($row);

    $newId = db_insert(
        $conn,
        "INSERT INTO dokumen (id_pembayaran, jenis, nomor_dokumen, tgl_terbit, file_path, konten_hash)
         VALUES (?, 'ASLI', ?, ?, ?, ?)",
        [$idPembayaran, $nomor, date('Y-m-d'), $relative, $hash]
    );

    created(dokumen_payload(dokumen_detail($conn, $newId)), 'Dokumen gabungan berhasil diterbitkan.');
}

/* ------------------------------------------------------------ POST berkas (unggah salinan PDF dari aplikasi) */
if ($method === 'POST' && $id > 0 && $action === 'berkas') {
    if ($isAdmin) {
        fail('Salinan PDF diunggah oleh Tenant pemilik dokumen.', 403);
    }
    $row = dokumen_detail($conn, $id);
    if ($row === null) {
        fail('Dokumen tidak ditemukan.', 404);
    }
    ensure_owner_or_admin($user, (int) $row['id_user']);

    $uploaded = upload_file('pdf', 'dokumen', ['pdf'], 5, true);
    delete_upload($row['file_path'] ?? null);
    db_exec($conn, 'UPDATE dokumen SET file_path = ? WHERE id_dokumen = ?', [$uploaded, $id]);
    ok(dokumen_payload(dokumen_detail($conn, $id)), 'Salinan PDF berhasil diunggah ke server.');
}

/* ------------------------------------------------------------ PUT terbit ulang */
if ($method === 'PUT') {
    if ($id <= 0) {
        fail('ID dokumen wajib disertakan pada URL.', 400);
    }
    if ($isAdmin) {
        fail('Dokumen diterbitkan ulang oleh Tenant pemilik dokumen.', 403);
    }
    $row = dokumen_detail($conn, $id);
    if ($row === null) {
        fail('Dokumen tidak ditemukan.', 404);
    }
    ensure_owner_or_admin($user, (int) $row['id_user']);

    $source = dokumen_source($conn, (int) $row['id_pembayaran']);
    if ($source === null) {
        fail('Pembayaran dokumen tidak ditemukan.', 404);
    }
    if ($source['status'] !== 'LUNAS') {
        fail('Dokumen hanya dapat diterbitkan ulang setelah pembayaran LUNAS.', 409);
    }

    $hashBaru = dokumen_hash($source);
    if ($row['konten_hash'] !== null && hash_equals($row['konten_hash'], $hashBaru)) {
        fail('Data dokumen tidak berubah sehingga tidak perlu diterbitkan ulang.', 409);
    }

    $filename = str_replace('/', '-', $row['nomor_dokumen']) . '.pdf';
    $relative = tulis_pdf_dokumen($source, $row['nomor_dokumen'], $filename);
    db_exec(
        $conn,
        "UPDATE dokumen SET jenis = 'TERBIT_ULANG', tgl_terbit = ?, file_path = ?, konten_hash = ? WHERE id_dokumen = ?",
        [date('Y-m-d'), $relative, $hashBaru, $id]
    );

    ok(dokumen_payload(dokumen_detail($conn, $id)), 'Dokumen berhasil diterbitkan ulang tanpa mengganti nomor.');
}

/* ------------------------------------------------------------ DELETE */
if ($id <= 0) {
    fail('ID dokumen wajib disertakan pada URL.', 400);
}
$row = dokumen_detail($conn, $id);
if ($row === null) {
    fail('Dokumen tidak ditemukan.', 404);
}
ensure_owner_or_admin($user, (int) $row['id_user']);

db_exec($conn, 'DELETE FROM dokumen WHERE id_dokumen = ?', [$id]);
delete_upload($row['file_path']);

no_content();
