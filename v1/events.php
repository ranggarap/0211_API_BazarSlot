<?php
/**
 * GET    /v1/events              — daftar event (?status=, ?q=, pagination)
 * GET    /v1/events/{id}         — detail event + jumlah lapak tersedia
 * GET    /v1/events/{id}/lapak   — daftar lapak pada event
 * POST   /v1/events              — tambah event (Admin)
 * PUT    /v1/events/{id}         — ubah event (Admin)
 * PATCH  /v1/events/{id}/status  — ubah status DRAFT/PUBLISHED/CLOSED (Admin)
 * DELETE /v1/events/{id}         — hapus event (Admin, 409 bila masih ada pendaftaran aktif)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'], '/')) : '';

const EVENT_STATUSES = ['DRAFT', 'PUBLISHED', 'CLOSED'];

function event_payload(array $row): array
{
    $row['id_event'] = (int) $row['id_event'];
    $row['kuota'] = (int) $row['kuota'];
    $row['biaya_sewa'] = (int) $row['biaya_sewa'];
    if (array_key_exists('jumlah_lapak', $row)) {
        $row['jumlah_lapak'] = (int) $row['jumlah_lapak'];
    }
    if (array_key_exists('jumlah_lapak_tersedia', $row)) {
        $row['jumlah_lapak_tersedia'] = (int) $row['jumlah_lapak_tersedia'];
    }
    $row['banner_url'] = file_url($row['banner'] ?? null);
    return $row;
}

function lapak_payload(array $row): array
{
    $row['id_lapak'] = (int) $row['id_lapak'];
    $row['id_event'] = (int) $row['id_event'];
    $row['biaya_sewa'] = (int) $row['biaya_sewa'];
    $row['gambar_url'] = file_url($row['gambar'] ?? null);
    return $row;
}

function event_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        "SELECT e.*,
                (SELECT COUNT(*) FROM lapak l WHERE l.id_event = e.id_event) AS jumlah_lapak,
                (SELECT COUNT(*) FROM lapak l WHERE l.id_event = e.id_event AND l.status = 'TERSEDIA') AS jumlah_lapak_tersedia
           FROM events e
          WHERE e.id_event = ?",
        [$id]
    );
}

/* ------------------------------------------------------------ GET */
if ($method === 'GET') {
    if ($id > 0 && $action === 'lapak') {
        $event = db_one($conn, 'SELECT id_event, status FROM events WHERE id_event = ?', [$id]);
        if ($event === null || (!$isAdmin && $event['status'] !== 'PUBLISHED')) {
            fail('Event tidak ditemukan.', 404);
        }
        $rows = db_all(
            $conn,
            'SELECT * FROM lapak WHERE id_event = ? ORDER BY blok ASC, kode_lapak ASC',
            [$id]
        );
        ok(array_map('lapak_payload', $rows), 'Daftar lapak pada event.');
    }

    if ($id > 0) {
        $row = event_detail($conn, $id);
        if ($row === null) {
            fail('Event tidak ditemukan.', 404);
        }
        if (!$isAdmin && $row['status'] !== 'PUBLISHED') {
            /* REQ-14: Tenant tetap dapat melihat event yang pernah didaftarinya. */
            $pernah = db_one(
                $conn,
                'SELECT id_pendaftaran FROM pendaftaran WHERE id_event = ? AND id_user = ? LIMIT 1',
                [$id, (int) $user['id_user']]
            );
            if ($pernah === null) {
                fail('Event tidak ditemukan.', 404);
            }
        }
        ok(event_payload($row), 'Detail event.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        /* REQ-14: PUBLISHED, atau event yang pernah didaftari Tenant tersebut. */
        $where[] = "(e.status = 'PUBLISHED' OR EXISTS (
            SELECT 1 FROM pendaftaran p WHERE p.id_event = e.id_event AND p.id_user = ?
        ))";
        $params[] = (int) $user['id_user'];
    }

    $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
    if ($status !== '') {
        if (!in_array($status, EVENT_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status harus DRAFT, PUBLISHED, atau CLOSED.']);
        }
        if (!$isAdmin && $status !== 'PUBLISHED') {
            fail('Tenant hanya dapat melihat event berstatus PUBLISHED.', 403);
        }
        $where[] = 'e.status = ?';
        $params[] = $status;
    }

    /* REQ-18: pencarian tanggal (event yang sedang berlangsung pada tanggal tersebut). */
    $tanggal = trim((string) ($_GET['tanggal'] ?? ''));
    if ($tanggal !== '') {
        if (!valid_date($tanggal)) {
            fail('Validasi gagal.', 422, ['tanggal' => 'Format tanggal harus YYYY-MM-DD.']);
        }
        $where[] = 'e.tgl_mulai <= ? AND e.tgl_selesai >= ?';
        $params[] = $tanggal;
        $params[] = $tanggal;
    }

    push_like(['e.nama_event', 'e.lokasi'], $_GET['q'] ?? null, $where, $params);

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM events e WHERE ' . $sqlWhere, $params)['n'] ?? 0);
    $rows = db_all(
        $conn,
        'SELECT e.*,
                (SELECT COUNT(*) FROM lapak l WHERE l.id_event = e.id_event) AS jumlah_lapak,
                (SELECT COUNT(*) FROM lapak l WHERE l.id_event = e.id_event AND l.status = \'TERSEDIA\') AS jumlah_lapak_tersedia
           FROM events e
          WHERE ' . $sqlWhere . '
          ORDER BY e.tgl_mulai DESC, e.id_event DESC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('event_payload', $rows), $page, $limit, $total, 'Daftar event.');
}

/* ------------------------------------------------------------ POST */
if ($method === 'POST') {
    require_admin($user);

    $nama = trim((string) param('nama_event', ''));
    $deskripsi = trim((string) param('deskripsi', ''));
    $mulai = (string) param('tgl_mulai', '');
    $selesai = (string) param('tgl_selesai', '');
    $lokasi = trim((string) param('lokasi', ''));
    $kuota = to_int(param('kuota', 0));
    $biaya = to_int(param('biaya_sewa', 0));
    $status = strtoupper(trim((string) param('status', 'DRAFT')));

    $errors = [];
    if ($nama === '') {
        $errors['nama_event'] = 'Nama event wajib diisi.';
    }
    if (!valid_date($mulai)) {
        $errors['tgl_mulai'] = 'Format tanggal mulai harus YYYY-MM-DD.';
    }
    if (!valid_date($selesai)) {
        $errors['tgl_selesai'] = 'Format tanggal selesai harus YYYY-MM-DD.';
    }
    if (valid_date($mulai) && valid_date($selesai) && $selesai < $mulai) {
        $errors['tgl_selesai'] = 'Tanggal selesai tidak boleh sebelum tanggal mulai.';
    }
    if ($lokasi === '') {
        $errors['lokasi'] = 'Lokasi wajib diisi.';
    }
    if ($kuota < 1) {
        $errors['kuota'] = 'Kuota minimal 1 lapak.';
    }
    if ($biaya < 0) {
        $errors['biaya_sewa'] = 'Biaya sewa tidak boleh negatif.';
    }
    if (!in_array($status, EVENT_STATUSES, true)) {
        $errors['status'] = 'Status harus DRAFT, PUBLISHED, atau CLOSED.';
    }
    if ($errors) {
        fail('Validasi gagal.', 422, $errors);
    }

    $banner = upload_file('banner', 'banner', ['jpg', 'jpeg', 'png'], 5);

    $newId = db_insert(
        $conn,
        'INSERT INTO events (nama_event, deskripsi, tgl_mulai, tgl_selesai, lokasi, kuota, biaya_sewa, status, banner)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $nama,
            $deskripsi !== '' ? $deskripsi : null,
            $mulai,
            $selesai,
            $lokasi,
            $kuota,
            $biaya,
            $status,
            $banner,
        ]
    );

    created(event_payload(event_detail($conn, $newId)), 'Event berhasil dibuat.');
}

/* ------------------------------------------------------------ PUT */
if ($method === 'PUT') {
    require_admin($user);
    if ($id <= 0) {
        fail('ID event wajib disertakan pada URL.', 400);
    }

    $current = event_detail($conn, $id);
    if ($current === null) {
        fail('Event tidak ditemukan.', 404);
    }

    $sets = [];
    $params = [];

    if (has_param('nama_event')) {
        $nama = trim((string) param('nama_event'));
        if ($nama === '') {
            fail('Validasi gagal.', 422, ['nama_event' => 'Nama event tidak boleh kosong.']);
        }
        $sets[] = 'nama_event = ?';
        $params[] = $nama;
    }

    if (has_param('deskripsi')) {
        $sets[] = 'deskripsi = ?';
        $deskripsi = trim((string) param('deskripsi'));
        $params[] = $deskripsi !== '' ? $deskripsi : null;
    }

    $mulai = has_param('tgl_mulai') ? (string) param('tgl_mulai') : $current['tgl_mulai'];
    $selesai = has_param('tgl_selesai') ? (string) param('tgl_selesai') : $current['tgl_selesai'];
    if (!valid_date($mulai) || !valid_date($selesai)) {
        fail('Validasi gagal.', 422, ['tgl_mulai' => 'Format tanggal harus YYYY-MM-DD.']);
    }
    if ($selesai < $mulai) {
        fail('Validasi gagal.', 422, ['tgl_selesai' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.']);
    }
    if (has_param('tgl_mulai')) {
        $sets[] = 'tgl_mulai = ?';
        $params[] = $mulai;
    }
    if (has_param('tgl_selesai')) {
        $sets[] = 'tgl_selesai = ?';
        $params[] = $selesai;
    }

    if (has_param('lokasi')) {
        $lokasi = trim((string) param('lokasi'));
        if ($lokasi === '') {
            fail('Validasi gagal.', 422, ['lokasi' => 'Lokasi tidak boleh kosong.']);
        }
        $sets[] = 'lokasi = ?';
        $params[] = $lokasi;
    }

    if (has_param('kuota')) {
        $kuota = to_int(param('kuota'));
        if ($kuota < 1) {
            fail('Validasi gagal.', 422, ['kuota' => 'Kuota minimal 1 lapak.']);
        }
        $jumlahLapak = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM lapak WHERE id_event = ?', [$id])['n'] ?? 0);
        if ($kuota < $jumlahLapak) {
            fail('Validasi gagal.', 422, ['kuota' => 'Kuota tidak boleh kurang dari jumlah lapak yang sudah ada (' . $jumlahLapak . ').']);
        }
        $sets[] = 'kuota = ?';
        $params[] = $kuota;
    }

    if (has_param('biaya_sewa')) {
        $biaya = to_int(param('biaya_sewa'));
        if ($biaya < 0) {
            fail('Validasi gagal.', 422, ['biaya_sewa' => 'Biaya sewa tidak boleh negatif.']);
        }
        $sets[] = 'biaya_sewa = ?';
        $params[] = $biaya;
    }

    if (has_param('status')) {
        $status = strtoupper(trim((string) param('status')));
        if (!in_array($status, EVENT_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status harus DRAFT, PUBLISHED, atau CLOSED.']);
        }
        if ($status === 'DRAFT') {
            $aktif = (int) (db_one(
                $conn,
                "SELECT COUNT(*) AS n FROM pendaftaran WHERE id_event = ? AND status IN ('MENUNGGU', 'DITERIMA')",
                [$id]
            )['n'] ?? 0);
            if ($aktif > 0) {
                fail('Status DRAFT tidak dapat dipilih karena masih ada pendaftaran aktif.', 409);
            }
        }
        $sets[] = 'status = ?';
        $params[] = $status;
    }

    $banner = upload_file('banner', 'banner', ['jpg', 'jpeg', 'png'], 5);
    if ($banner !== null) {
        delete_upload($current['banner'] ?? null);
        $sets[] = 'banner = ?';
        $params[] = $banner;
    }

    if (!$sets) {
        fail('Tidak ada data yang diubah.', 422);
    }

    $params[] = $id;
    db_exec($conn, 'UPDATE events SET ' . implode(', ', $sets) . ' WHERE id_event = ?', $params);

    ok(event_payload(event_detail($conn, $id)), 'Event berhasil diperbarui.');
}

/* ------------------------------------------------------------ PATCH status */
if ($method === 'PATCH') {
    require_admin($user);
    if ($id <= 0 || $action !== 'status') {
        fail('Gunakan PATCH /v1/events/{id}/status.', 400);
    }

    $current = db_one($conn, 'SELECT id_event FROM events WHERE id_event = ?', [$id]);
    if ($current === null) {
        fail('Event tidak ditemukan.', 404);
    }

    $status = strtoupper(trim((string) param('status', '')));
    if (!in_array($status, EVENT_STATUSES, true)) {
        fail('Validasi gagal.', 422, ['status' => 'Status harus DRAFT, PUBLISHED, atau CLOSED.']);
    }
    if ($status === 'DRAFT') {
        $aktif = (int) (db_one(
            $conn,
            "SELECT COUNT(*) AS n FROM pendaftaran WHERE id_event = ? AND status IN ('MENUNGGU', 'DITERIMA')",
            [$id]
        )['n'] ?? 0);
        if ($aktif > 0) {
            fail('Status DRAFT tidak dapat dipilih karena masih ada pendaftaran aktif.', 409);
        }
    }

    db_exec($conn, 'UPDATE events SET status = ? WHERE id_event = ?', [$status, $id]);
    ok(event_payload(event_detail($conn, $id)), 'Status event diperbarui menjadi ' . $status . '.');
}

/* ------------------------------------------------------------ DELETE */
require_admin($user);
if ($id <= 0) {
    fail('ID event wajib disertakan pada URL.', 400);
}

$current = db_one($conn, 'SELECT id_event, banner FROM events WHERE id_event = ?', [$id]);
if ($current === null) {
    fail('Event tidak ditemukan.', 404);
}

$active = (int) (db_one(
    $conn,
    "SELECT COUNT(*) AS n FROM pendaftaran WHERE id_event = ? AND status IN ('MENUNGGU', 'DITERIMA')",
    [$id]
)['n'] ?? 0);
if ($active > 0) {
    fail('Event tidak dapat dihapus karena masih memiliki ' . $active . ' pendaftaran aktif.', 409);
}

/* Riwayat pendaftaran tidak aktif ikut terhapus (setara ON DELETE CASCADE). */
$conn->begin_transaction();
try {
    db_exec(
        $conn,
        "DELETE d FROM dokumen d
           JOIN pembayaran pb ON pb.id_pembayaran = d.id_pembayaran
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
          WHERE p.id_event = ? AND p.status NOT IN ('MENUNGGU', 'DITERIMA')",
        [$id]
    );
    db_exec($conn, "DELETE FROM pendaftaran WHERE id_event = ? AND status NOT IN ('MENUNGGU', 'DITERIMA')", [$id]);
    db_exec($conn, 'DELETE FROM events WHERE id_event = ?', [$id]);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    throw $e;
}
delete_upload($current['banner'] ?? null);

no_content();
