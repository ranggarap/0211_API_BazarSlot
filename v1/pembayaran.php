<?php
/**
 * GET    /v1/pembayaran                    — daftar pembayaran (Tenant: milik sendiri)
 * GET    /v1/pembayaran/{id}               — detail pembayaran + bukti
 * GET    /v1/pembayaran/{id}/qris          — kode QRIS dan instruksi (Tenant)
 * POST   /v1/pembayaran                    — buat catatan pembayaran (Admin/Server)
 * POST   /v1/pembayaran/{id}/bukti         — unggah/ganti bukti (Tenant, maks 5 MB)
 * PATCH  /v1/pembayaran/{id}/verifikasi    — setujui/tolak bukti (Admin)
 * DELETE /v1/pembayaran/{id}               — batalkan pembayaran sebelum verifikasi
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PATCH', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'], '/')) : '';

/* REQ-44: pastikan kolom verified_at tersedia pada basis data yang diimpor sebelum pembaruan ini. */
pastikan_kolom($conn, 'pembayaran', 'verified_at', 'DATETIME NULL AFTER verified_by');

const PEMBAYARAN_STATUSES = ['BELUM_BAYAR', 'MENUNGGU_VERIFIKASI', 'LUNAS', 'DITOLAK'];

function pembayaran_payload(array $row): array
{
    foreach (['id_pembayaran', 'id_pendaftaran', 'jumlah'] as $field) {
        if (isset($row[$field])) {
            $row[$field] = (int) $row[$field];
        }
    }
    if (isset($row['verified_by']) && $row['verified_by'] !== null) {
        $row['verified_by'] = (int) $row['verified_by'];
    }
    if (isset($row['id_dokumen']) && $row['id_dokumen'] !== null) {
        $row['id_dokumen'] = (int) $row['id_dokumen'];
    }
    $row['bukti_bayar_url'] = file_url($row['bukti_bayar'] ?? null);
    return $row;
}

function pembayaran_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        'SELECT pb.*, p.id_user, p.nama_usaha, p.jenis_usaha, p.id_event, p.id_lapak,
                u.nama AS nama_tenant, e.nama_event, l.kode_lapak,
                (SELECT d.id_dokumen FROM dokumen d WHERE d.id_pembayaran = pb.id_pembayaran LIMIT 1) AS id_dokumen
           FROM pembayaran pb
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE pb.id_pembayaran = ?',
        [$id]
    );
}

/* ------------------------------------------------------------ GET */
if ($method === 'GET') {
    if ($id > 0) {
        $row = pembayaran_detail($conn, $id);
        if ($row === null) {
            fail('Pembayaran tidak ditemukan.', 404);
        }
        ensure_owner_or_admin($user, (int) $row['id_user']);

        /* SEC-8: bukti bayar diambil melalui endpoint yang memeriksa hak akses. */
        if ($action === 'bukti') {
            $relative = $row['bukti_bayar'] ?? null;
            $path = $relative ? UPLOAD_DIR . '/' . ltrim($relative, '/') : '';
            if (!$relative || !is_file($path)) {
                fail('Bukti pembayaran belum diunggah atau tidak ditemukan.', 404);
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');
            header('Content-Type: ' . $mime);
            header('Content-Disposition: inline; filename="' . basename($path) . '"');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }

        if ($action === 'qris') {
            $instruksi = [
                'Buka aplikasi pembayaran (mobile banking / e-wallet) yang mendukung QRIS.',
                'Pindai kode QRIS atau masukkan kode ' . ($row['kode_qris'] ?? '-') . ' secara manual.',
                'Bayar sesuai nominal Rp ' . number_format((int) $row['jumlah'], 0, ',', '.') . '.',
                'Unggah bukti pembayaran melalui menu Pembayaran agar diverifikasi Admin.',
            ];
            $qrisAktif = db_one($conn, 'SELECT gambar FROM qris WHERE aktif = 1 ORDER BY id_qris DESC LIMIT 1');
            $gambarUrl = $qrisAktif ? file_url($qrisAktif['gambar']) : null;
            ok([
                'id_pembayaran'   => (int) $row['id_pembayaran'],
                'jumlah'          => (int) $row['jumlah'],
                'kode_qris'       => $row['kode_qris'],
                'status'          => $row['status'],
                'instruksi'       => $instruksi,
                'gambar_url'      => $gambarUrl,
                'qris_gambar_url' => $gambarUrl,
            ], 'Data QRIS pembayaran.');
        }

        ok(pembayaran_payload($row), 'Detail pembayaran.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        $where[] = 'p.id_user = ?';
        $params[] = (int) $user['id_user'];
    }

    if (isset($_GET['pendaftaran_id']) && $_GET['pendaftaran_id'] !== '') {
        $where[] = 'pb.id_pendaftaran = ?';
        $params[] = (int) $_GET['pendaftaran_id'];
    }

    $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
    if ($status !== '') {
        if (!in_array($status, PEMBAYARAN_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status pembayaran tidak valid.']);
        }
        $where[] = 'pb.status = ?';
        $params[] = $status;
    }

    push_like(['p.nama_usaha', 'u.nama'], $_GET['q'] ?? null, $where, $params);

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one(
        $conn,
        'SELECT COUNT(*) AS n FROM pembayaran pb
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
          WHERE ' . $sqlWhere,
        $params
    )['n'] ?? 0);

    $rows = db_all(
        $conn,
        'SELECT pb.*, p.nama_usaha, p.id_user, u.nama AS nama_tenant, e.nama_event, l.kode_lapak
           FROM pembayaran pb
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE ' . $sqlWhere . '
          ORDER BY pb.created_at DESC, pb.id_pembayaran DESC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('pembayaran_payload', $rows), $page, $limit, $total, 'Daftar pembayaran.');
}

/* ------------------------------------------------------------ POST bukti */
if ($method === 'POST' && $id > 0 && $action === 'bukti') {
    $row = pembayaran_detail($conn, $id);
    if ($row === null) {
        fail('Pembayaran tidak ditemukan.', 404);
    }
    if ($isAdmin) {
        fail('Bukti pembayaran hanya dapat diunggah oleh Tenant pemilik tagihan.', 403);
    }
    ensure_owner_or_admin($user, (int) $row['id_user']);
    if ($row['status'] === 'LUNAS') {
        fail('Pembayaran sudah LUNAS dan tidak dapat diubah.', 409);
    }

    $bukti = upload_file('bukti', 'bukti', ['pdf', 'jpg', 'jpeg', 'png'], 5, true);

    delete_upload($row['bukti_bayar'] ?? null);
    db_exec(
        $conn,
        "UPDATE pembayaran
            SET bukti_bayar = ?, tgl_bayar = ?, status = 'MENUNGGU_VERIFIKASI'
          WHERE id_pembayaran = ?",
        [$bukti, date('Y-m-d'), $id]
    );

    ok(pembayaran_payload(pembayaran_detail($conn, $id)), 'Bukti pembayaran berhasil diunggah dan menunggu verifikasi Admin.');
}

/* ------------------------------------------------------------ POST */
if ($method === 'POST') {
    require_admin($user);

    $idPendaftaran = to_int(param('id_pendaftaran'));
    if ($idPendaftaran <= 0) {
        fail('Validasi gagal.', 422, ['id_pendaftaran' => 'Pendaftaran wajib dipilih.']);
    }

    $pendaftaran = db_one(
        $conn,
        'SELECT p.*, l.biaya_sewa FROM pendaftaran p JOIN lapak l ON l.id_lapak = p.id_lapak WHERE p.id_pendaftaran = ?',
        [$idPendaftaran]
    );
    if ($pendaftaran === null) {
        fail('Validasi gagal.', 422, ['id_pendaftaran' => 'Pendaftaran tidak ditemukan.']);
    }
    if ($pendaftaran['status'] !== 'DITERIMA') {
        fail('Pembayaran hanya dapat dibuat untuk pendaftaran yang sudah DITERIMA.', 409);
    }

    $existing = db_one($conn, 'SELECT id_pembayaran FROM pembayaran WHERE id_pendaftaran = ?', [$idPendaftaran]);
    if ($existing !== null) {
        fail('Pembayaran untuk pendaftaran ini sudah ada.', 409, ['id_pendaftaran' => 'Gunakan data pembayaran yang sudah dibuat.']);
    }

    $jumlah = has_param('jumlah') ? to_int(param('jumlah')) : (int) $pendaftaran['biaya_sewa'];
    if ($jumlah <= 0) {
        fail('Validasi gagal.', 422, ['jumlah' => 'Jumlah pembayaran harus lebih dari 0.']);
    }

    $kodeQris = trim((string) param('kode_qris', ''));
    if ($kodeQris === '') {
        /* Salin kode QRIS aktif yang ditetapkan Admin (bila ada). */
        $qrisAktif = db_one($conn, 'SELECT kode_qris FROM qris WHERE aktif = 1 ORDER BY id_qris DESC LIMIT 1');
        $kodeQris = $qrisAktif['kode_qris'] ?? ('QRIS-BZR-' . str_pad((string) $idPendaftaran, 6, '0', STR_PAD_LEFT));
    }

    $newId = db_insert(
        $conn,
        "INSERT INTO pembayaran (id_pendaftaran, jumlah, kode_qris, status)
         VALUES (?, ?, ?, 'BELUM_BAYAR')",
        [$idPendaftaran, $jumlah, $kodeQris]
    );

    created(pembayaran_payload(pembayaran_detail($conn, $newId)), 'Catatan pembayaran berhasil dibuat.');
}

/* ------------------------------------------------------------ PATCH verifikasi */
if ($method === 'PATCH') {
    require_admin($user);
    if ($id <= 0 || $action !== 'verifikasi') {
        fail('Gunakan PATCH /v1/pembayaran/{id}/verifikasi.', 400);
    }

    $row = pembayaran_detail($conn, $id);
    if ($row === null) {
        fail('Pembayaran tidak ditemukan.', 404);
    }
    if ($row['status'] !== 'MENUNGGU_VERIFIKASI') {
        if (in_array($row['status'], ['LUNAS', 'DITOLAK'], true)) {
            fail('Pembayaran ini sudah diverifikasi sebelumnya.', 409);
        }
        fail('Pembayaran belum memiliki bukti yang menunggu verifikasi.', 409);
    }

    $status = strtoupper(trim((string) param('status', '')));
    if (!in_array($status, ['LUNAS', 'DITOLAK'], true)) {
        fail('Validasi gagal.', 422, ['status' => 'Status verifikasi harus LUNAS atau DITOLAK.']);
    }

    /* REQ-44 & REQ-45: kunci pembayaran, catat verified_by/verified_at, lapak DIBAYAR satu transaksi. */
    $conn->begin_transaction();
    try {
        $locked = db_one(
            $conn,
            'SELECT pb.id_pembayaran, pb.status, p.id_lapak
               FROM pembayaran pb
               JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
              WHERE pb.id_pembayaran = ? FOR UPDATE',
            [$id]
        );
        if ($locked === null) {
            $conn->rollback();
            fail('Pembayaran tidak ditemukan.', 404);
        }
        if ($locked['status'] !== 'MENUNGGU_VERIFIKASI') {
            $conn->rollback();
            fail('Pembayaran ini sudah diverifikasi sebelumnya.', 409);
        }
        db_exec(
            $conn,
            'UPDATE pembayaran SET status = ?, verified_by = ?, verified_at = NOW() WHERE id_pembayaran = ?',
            [$status, (int) $user['id_user'], $id]
        );
        if ($status === 'LUNAS') {
            db_exec($conn, "UPDATE lapak SET status = 'DIBAYAR' WHERE id_lapak = ?", [(int) $locked['id_lapak']]);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    ok(pembayaran_payload(pembayaran_detail($conn, $id)), 'Pembayaran diverifikasi sebagai ' . $status . '.');
}

/* ------------------------------------------------------------ DELETE */
if ($id <= 0) {
    fail('ID pembayaran wajib disertakan pada URL.', 400);
}

$row = pembayaran_detail($conn, $id);
if ($row === null) {
    fail('Pembayaran tidak ditemukan.', 404);
}
ensure_owner_or_admin($user, (int) $row['id_user']);
if ($row['status'] === 'LUNAS') {
    fail('Pembayaran LUNAS tidak dapat dibatalkan.', 409);
}

$dokumenFiles = db_all($conn, 'SELECT file_path FROM dokumen WHERE id_pembayaran = ?', [$id]);
if ($dokumenFiles) {
    fail('Pembayaran yang sudah memiliki dokumen tidak dapat dihapus.', 409);
}

db_exec($conn, 'DELETE FROM pembayaran WHERE id_pembayaran = ?', [$id]);
delete_upload($row['bukti_bayar'] ?? null);
foreach ($dokumenFiles as $dokumen) {
    delete_upload($dokumen['file_path']);
}

no_content();
