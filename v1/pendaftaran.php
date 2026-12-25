<?php
/**
 * GET    /v1/pendaftaran                  — daftar pendaftaran (Tenant: milik sendiri)
 * GET    /v1/pendaftaran/{id}             — detail pendaftaran + usaha, lapak, pembayaran
 * POST   /v1/pendaftaran                  — buat pendaftaran (Tenant, multipart opsional: dokumen)
 * PUT    /v1/pendaftaran/{id}             — ubah data saat status MENUNGGU (Tenant)
 * PATCH  /v1/pendaftaran/{id}/verifikasi  — terima/tolak pendaftaran (Admin)
 * DELETE /v1/pendaftaran/{id}             — batalkan pendaftaran sebelum verifikasi
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'], '/')) : '';

/* REQ-28: pastikan kolom deskripsi tersedia pada basis data yang diimpor sebelum pembaruan ini. */
pastikan_kolom($conn, 'pendaftaran', 'deskripsi', 'TEXT NULL AFTER jenis_usaha');

const PENDAFTARAN_STATUSES = ['MENUNGGU', 'DITERIMA', 'DITOLAK', 'DIBATALKAN'];

function pendaftaran_payload(array $row): array
{
    foreach (['id_pendaftaran', 'id_user', 'id_event', 'id_lapak'] as $field) {
        if (isset($row[$field])) {
            $row[$field] = (int) $row[$field];
        }
    }
    if (isset($row['biaya_sewa'])) {
        $row['biaya_sewa'] = (int) $row['biaya_sewa'];
    }
    if (isset($row['jumlah_produk'])) {
        $row['jumlah_produk'] = (int) $row['jumlah_produk'];
    }
    if (isset($row['id_pembayaran']) && $row['id_pembayaran'] !== null) {
        $row['id_pembayaran'] = (int) $row['id_pembayaran'];
    }
    $row['dokumen_url'] = file_url($row['dokumen'] ?? null);
    return $row;
}

function pendaftaran_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        "SELECT p.*,
                u.nama AS nama_tenant, u.email, u.no_hp,
                e.nama_event, e.tgl_mulai, e.tgl_selesai, e.lokasi,
                l.kode_lapak, l.blok, l.ukuran, l.biaya_sewa,
                (SELECT COUNT(*) FROM produk pr WHERE pr.id_pendaftaran = p.id_pendaftaran) AS jumlah_produk,
                (SELECT pb.id_pembayaran FROM pembayaran pb WHERE pb.id_pendaftaran = p.id_pendaftaran LIMIT 1) AS id_pembayaran,
                (SELECT pb.status FROM pembayaran pb WHERE pb.id_pendaftaran = p.id_pendaftaran LIMIT 1) AS status_pembayaran
           FROM pendaftaran p
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE p.id_pendaftaran = ?",
        [$id]
    );
}

/* ------------------------------------------------------------ GET */
if ($method === 'GET') {
    /* SEC-8: dokumen usaha hanya dapat diambil melalui endpoint berotorisasi. */
    if ($id > 0 && $action === 'dokumen') {
        $row = pendaftaran_detail($conn, $id);
        if ($row === null) {
            fail('Pendaftaran tidak ditemukan.', 404);
        }
        ensure_owner_or_admin($user, (int) $row['id_user']);
        $relative = $row['dokumen'] ?? null;
        $path = $relative ? UPLOAD_DIR . '/' . ltrim($relative, '/') : '';
        if (!$relative || !is_file($path)) {
            fail('Dokumen pendukung tidak ditemukan di server.', 404);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    if ($id > 0) {
        $row = pendaftaran_detail($conn, $id);
        if ($row === null) {
            fail('Pendaftaran tidak ditemukan.', 404);
        }
        ensure_owner_or_admin($user, (int) $row['id_user']);
        ok(pendaftaran_payload($row), 'Detail pendaftaran.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        $where[] = 'p.id_user = ?';
        $params[] = (int) $user['id_user'];
    }

    if (isset($_GET['event_id']) && $_GET['event_id'] !== '') {
        $where[] = 'p.id_event = ?';
        $params[] = (int) $_GET['event_id'];
    }

    $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
    if ($status !== '') {
        if (!in_array($status, PENDAFTARAN_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status pendaftaran tidak valid.']);
        }
        $where[] = 'p.status = ?';
        $params[] = $status;
    }

    push_like(['p.nama_usaha', 'p.jenis_usaha'], $_GET['q'] ?? null, $where, $params);

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM pendaftaran p WHERE ' . $sqlWhere, $params)['n'] ?? 0);
    $rows = db_all(
        $conn,
        "SELECT p.*,
                u.nama AS nama_tenant,
                e.nama_event, e.tgl_mulai, e.tgl_selesai, e.lokasi,
                l.kode_lapak, l.blok, l.biaya_sewa,
                (SELECT pb.status FROM pembayaran pb WHERE pb.id_pendaftaran = p.id_pendaftaran LIMIT 1) AS status_pembayaran
           FROM pendaftaran p
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          WHERE " . $sqlWhere . '
          ORDER BY p.created_at DESC, p.id_pendaftaran DESC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('pendaftaran_payload', $rows), $page, $limit, $total, 'Daftar pendaftaran.');
}

/* ------------------------------------------------------------ POST */
if ($method === 'POST') {
    if ($isAdmin) {
        fail('Pendaftaran dibuat oleh akun Tenant, bukan Admin.', 403);
    }

    $idEvent = to_int(param('id_event'));
    $idLapak = to_int(param('id_lapak'));
    $namaUsaha = trim((string) param('nama_usaha', ''));
    $jenisUsaha = trim((string) param('jenis_usaha', ''));

    $errors = [];
    if ($idEvent <= 0) {
        $errors['id_event'] = 'Event wajib dipilih.';
    }
    if ($idLapak <= 0) {
        $errors['id_lapak'] = 'Lapak wajib dipilih.';
    }
    if ($namaUsaha === '') {
        $errors['nama_usaha'] = 'Nama usaha wajib diisi.';
    }
    if ($jenisUsaha === '') {
        $errors['jenis_usaha'] = 'Jenis usaha wajib diisi.';
    }
    if ($errors) {
        fail('Validasi gagal.', 422, $errors);
    }

    $event = db_one($conn, 'SELECT id_event, status FROM events WHERE id_event = ?', [$idEvent]);
    if ($event === null) {
        fail('Validasi gagal.', 422, ['id_event' => 'Event tidak ditemukan.']);
    }
    if ($event['status'] !== 'PUBLISHED') {
        fail('Event belum dibuka untuk pendaftaran.', 409);
    }

    $lapak = db_one($conn, 'SELECT id_lapak, id_event, status FROM lapak WHERE id_lapak = ?', [$idLapak]);
    if ($lapak === null || (int) $lapak['id_event'] !== $idEvent) {
        fail('Validasi gagal.', 422, ['id_lapak' => 'Lapak tidak ditemukan pada event tersebut.']);
    }
    if ($lapak['status'] !== 'TERSEDIA') {
        fail('Lapak sudah dipesan atau tidak tersedia.', 409, ['id_lapak' => 'Pilih lapak lain.']);
    }

    $dokumen = upload_file('dokumen', 'pendaftaran', ['pdf', 'jpg', 'jpeg', 'png'], 5);

    /* REQ-30 & REQ-31: kunci baris lapak, cegah pendaftaran ganda/bersamaan. */
    $conn->begin_transaction();
    try {
        $dup = db_one(
            $conn,
            "SELECT id_pendaftaran FROM pendaftaran
              WHERE id_user = ? AND id_event = ? AND status IN ('MENUNGGU', 'DITERIMA') LIMIT 1 FOR UPDATE",
            [(int) $user['id_user'], $idEvent]
        );
        if ($dup !== null) {
            $conn->rollback();
            delete_upload($dokumen);
            fail('Anda masih memiliki pendaftaran aktif pada event ini.', 409, ['id_event' => 'Selesaikan atau batalkan pendaftaran yang ada terlebih dahulu.']);
        }
        $locked = db_one($conn, 'SELECT id_lapak, status FROM lapak WHERE id_lapak = ? FOR UPDATE', [$idLapak]);
        if ($locked === null || $locked['status'] !== 'TERSEDIA') {
            $conn->rollback();
            delete_upload($dokumen);
            fail('Lapak sudah dipesan atau tidak tersedia.', 409, ['id_lapak' => 'Pilih lapak lain.']);
        }
        $newId = db_insert(
            $conn,
            'INSERT INTO pendaftaran (id_user, id_event, id_lapak, nama_usaha, jenis_usaha, deskripsi, dokumen, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $user['id_user'], $idEvent, $idLapak, $namaUsaha, $jenisUsaha, trim((string) param('deskripsi', '')) ?: null, $dokumen, 'MENUNGGU']
        );
        db_exec($conn, "UPDATE lapak SET status = 'DIPESAN' WHERE id_lapak = ?", [$idLapak]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        delete_upload($dokumen);
        throw $e;
    }

    created(pendaftaran_payload(pendaftaran_detail($conn, $newId)), 'Pendaftaran berhasil dibuat dan menunggu verifikasi Admin.');
}

/* ------------------------------------------------------------ PUT */
if ($method === 'PUT') {
    if ($id <= 0) {
        fail('ID pendaftaran wajib disertakan pada URL.', 400);
    }

    $current = pendaftaran_detail($conn, $id);
    if ($current === null) {
        fail('Pendaftaran tidak ditemukan.', 404);
    }
    if ($isAdmin) {
        fail('Pendaftaran hanya dapat diubah oleh Tenant pemiliknya.', 403);
    }
    ensure_owner_or_admin($user, (int) $current['id_user']);
    if ($current['status'] !== 'MENUNGGU') {
        fail('Pendaftaran hanya dapat diubah selama status MENUNGGU.', 409);
    }

    $sets = [];
    $params = [];

    if (has_param('deskripsi')) {
        $sets[] = 'deskripsi = ?';
        $deskripsi = trim((string) param('deskripsi'));
        $params[] = $deskripsi !== '' ? $deskripsi : null;
    }

    if (has_param('nama_usaha')) {
        $namaUsaha = trim((string) param('nama_usaha'));
        if ($namaUsaha === '') {
            fail('Validasi gagal.', 422, ['nama_usaha' => 'Nama usaha tidak boleh kosong.']);
        }
        $sets[] = 'nama_usaha = ?';
        $params[] = $namaUsaha;
    }

    if (has_param('jenis_usaha')) {
        $jenisUsaha = trim((string) param('jenis_usaha'));
        if ($jenisUsaha === '') {
            fail('Validasi gagal.', 422, ['jenis_usaha' => 'Jenis usaha tidak boleh kosong.']);
        }
        $sets[] = 'jenis_usaha = ?';
        $params[] = $jenisUsaha;
    }

    $newLapakId = null;
    if (has_param('id_lapak')) {
        $newLapakId = to_int(param('id_lapak'));
        if ($newLapakId !== (int) $current['id_lapak']) {
            $lapak = db_one($conn, 'SELECT id_lapak, id_event, status FROM lapak WHERE id_lapak = ?', [$newLapakId]);
            if ($lapak === null || (int) $lapak['id_event'] !== (int) $current['id_event']) {
                fail('Validasi gagal.', 422, ['id_lapak' => 'Lapak tidak ditemukan pada event tersebut.']);
            }
            if ($lapak['status'] !== 'TERSEDIA') {
                fail('Lapak sudah dipesan atau tidak tersedia.', 409, ['id_lapak' => 'Pilih lapak lain.']);
            }
            $sets[] = 'id_lapak = ?';
            $params[] = $newLapakId;
        }
    }

    $dokumen = upload_file('dokumen', 'pendaftaran', ['pdf', 'jpg', 'jpeg', 'png'], 5);
    if ($dokumen !== null) {
        delete_upload($current['dokumen'] ?? null);
        $sets[] = 'dokumen = ?';
        $params[] = $dokumen;
    }

    if (!$sets) {
        fail('Tidak ada data yang diubah.', 422);
    }

    $conn->begin_transaction();
    try {
        $params[] = $id;
        db_exec($conn, 'UPDATE pendaftaran SET ' . implode(', ', $sets) . ' WHERE id_pendaftaran = ?', $params);
        if ($newLapakId !== null) {
            db_exec($conn, "UPDATE lapak SET status = 'TERSEDIA' WHERE id_lapak = ?", [(int) $current['id_lapak']]);
            db_exec($conn, "UPDATE lapak SET status = 'DIPESAN' WHERE id_lapak = ?", [$newLapakId]);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    ok(pendaftaran_payload(pendaftaran_detail($conn, $id)), 'Pendaftaran berhasil diperbarui.');
}

/* ------------------------------------------------------------ PATCH verifikasi */
if ($method === 'PATCH') {
    require_admin($user);
    if ($id <= 0 || $action !== 'verifikasi') {
        fail('Gunakan PATCH /v1/pendaftaran/{id}/verifikasi.', 400);
    }

    $current = db_one($conn, 'SELECT * FROM pendaftaran WHERE id_pendaftaran = ?', [$id]);
    if ($current === null) {
        fail('Pendaftaran tidak ditemukan.', 404);
    }
    if ($current['status'] !== 'MENUNGGU') {
        fail('Pendaftaran ini sudah diverifikasi sebelumnya.', 409);
    }

    $status = strtoupper(trim((string) param('status', '')));
    if (!in_array($status, ['DITERIMA', 'DITOLAK'], true)) {
        fail('Validasi gagal.', 422, ['status' => 'Status verifikasi harus DITERIMA atau DITOLAK.']);
    }

    $catatan = trim((string) param('catatan_admin', ''));
    /* REQ-34: alasan wajib diisi saat menolak. */
    if ($status === 'DITOLAK' && $catatan === '') {
        fail('Validasi gagal.', 422, ['catatan_admin' => 'Alasan penolakan wajib diisi.']);
    }

    $conn->begin_transaction();
    try {
        $locked = db_one($conn, 'SELECT * FROM pendaftaran WHERE id_pendaftaran = ? FOR UPDATE', [$id]);
        if ($locked === null) {
            $conn->rollback();
            fail('Pendaftaran tidak ditemukan.', 404);
        }
        if ($locked['status'] !== 'MENUNGGU') {
            $conn->rollback();
            fail('Pendaftaran ini sudah diverifikasi sebelumnya.', 409);
        }
        db_exec(
            $conn,
            'UPDATE pendaftaran SET status = ?, catatan_admin = ? WHERE id_pendaftaran = ?',
            [$status, $catatan !== '' ? $catatan : null, $id]
        );
        if ($status === 'DITOLAK') {
            db_exec($conn, "UPDATE lapak SET status = 'TERSEDIA' WHERE id_lapak = ?", [(int) $locked['id_lapak']]);
        } else {
            /* REQ-35: penerimaan otomatis membuat satu pembayaran BELUM_BAYAR. */
            $lapak = db_one($conn, 'SELECT biaya_sewa FROM lapak WHERE id_lapak = ?', [(int) $locked['id_lapak']]);
            $jumlah = (int) ($lapak['biaya_sewa'] ?? 0);
            $qris = db_one($conn, 'SELECT kode_qris FROM qris WHERE aktif = 1 ORDER BY id_qris DESC LIMIT 1');
            $kodeQris = $qris['kode_qris'] ?? ('QRIS-BZR-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT));
            $existing = db_one($conn, 'SELECT id_pembayaran FROM pembayaran WHERE id_pendaftaran = ?', [$id]);
            if ($existing === null) {
                db_insert(
                    $conn,
                    "INSERT INTO pembayaran (id_pendaftaran, jumlah, kode_qris, status)
                     VALUES (?, ?, ?, 'BELUM_BAYAR')",
                    [$id, $jumlah, $kodeQris]
                );
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    ok(pendaftaran_payload(pendaftaran_detail($conn, $id)), 'Pendaftaran ' . strtolower($status) . '.');
}

/* ------------------------------------------------------------ DELETE */
if ($id <= 0) {
    fail('ID pendaftaran wajib disertakan pada URL.', 400);
}

$current = db_one($conn, 'SELECT * FROM pendaftaran WHERE id_pendaftaran = ?', [$id]);
if ($current === null) {
    fail('Pendaftaran tidak ditemukan.', 404);
}
ensure_owner_or_admin($user, (int) $current['id_user']);
if ($current['status'] !== 'MENUNGGU') {
    fail('Pendaftaran hanya dapat dibatalkan sebelum diverifikasi Admin.', 409);
}

$conn->begin_transaction();
try {
    db_exec($conn, 'DELETE FROM pendaftaran WHERE id_pendaftaran = ?', [$id]);
    db_exec($conn, "UPDATE lapak SET status = 'TERSEDIA' WHERE id_lapak = ?", [(int) $current['id_lapak']]);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    throw $e;
}

delete_upload($current['dokumen'] ?? null);

no_content();
