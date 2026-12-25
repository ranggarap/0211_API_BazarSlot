<?php
/**
 * GET    /v1/lapak              — daftar lapak (?event_id=, ?status=, ?blok=, ?q=)
 * GET    /v1/lapak/peta         — pemetaan lokasi lapak per blok (A01–A05, B01–B05, …)
 * GET    /v1/lapak/{id}         — detail lapak + blok dan fasilitas
 * POST   /v1/lapak              — tambah lapak berdasarkan blok (Admin, multipart opsional: gambar denah)
 * PUT    /v1/lapak/{id}         — ubah lapak (Admin)
 * PATCH  /v1/lapak/{id}/status  — ubah status lapak (Admin)
 * DELETE /v1/lapak/{id}         — hapus lapak (Admin, 409 bila sudah dipesan/dibayar)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'], '/')) : '';

const LAPAK_STATUSES = ['TERSEDIA', 'DIPESAN', 'DIBAYAR', 'NONAKTIF'];

function lapak_payload(array $row): array
{
    $row['id_lapak'] = (int) $row['id_lapak'];
    $row['id_event'] = (int) $row['id_event'];
    $row['biaya_sewa'] = (int) $row['biaya_sewa'];
    $row['gambar_url'] = file_url($row['gambar'] ?? null);
    return $row;
}

function lapak_detail(mysqli $conn, int $id): ?array
{
    return db_one(
        $conn,
        'SELECT l.*, e.nama_event, e.status AS status_event
           FROM lapak l
           JOIN events e ON e.id_event = l.id_event
          WHERE l.id_lapak = ?',
        [$id]
    );
}

/* ------------------------------------------------------------ GET */
if ($method === 'GET') {
    /* Pemetaan lokasi: dikelompokkan per blok, tanpa koordinat X/Y. */
    if ($action === 'peta') {
        $wherePeta = [];
        $paramsPeta = [];
        if (!$isAdmin) {
            $wherePeta[] = "e.status = 'PUBLISHED'";
        }
        $eventIdPeta = isset($_GET['event_id']) && $_GET['event_id'] !== '' ? (int) $_GET['event_id'] : 0;
        if ($eventIdPeta > 0) {
            $wherePeta[] = 'l.id_event = ?';
            $paramsPeta[] = $eventIdPeta;
        }

        $sqlWherePeta = $wherePeta ? implode(' AND ', $wherePeta) : '1=1';
        $rowsPeta = db_all(
            $conn,
            'SELECT l.id_lapak, l.kode_lapak, l.blok, l.status, l.biaya_sewa, l.ukuran
               FROM lapak l
               JOIN events e ON e.id_event = l.id_event
              WHERE ' . $sqlWherePeta . '
              ORDER BY l.blok ASC, l.kode_lapak ASC',
            $paramsPeta
        );

        $grouped = [];
        foreach ($rowsPeta as $row) {
            $blok = $row['blok'] !== null && $row['blok'] !== '' ? $row['blok'] : '-';
            $grouped[$blok][] = [
                'id_lapak'   => (int) $row['id_lapak'],
                'kode_lapak' => $row['kode_lapak'],
                'ukuran'     => $row['ukuran'],
                'status'     => $row['status'],
                'biaya_sewa' => (int) $row['biaya_sewa'],
            ];
        }

        $peta = [];
        foreach ($grouped as $namaBlok => $items) {
            $peta[] = [
                'blok'       => $namaBlok,
                'kode_lapak' => array_column($items, 'kode_lapak'),
                'jumlah'     => count($items),
                'lapak'      => $items,
            ];
        }

        ok([
            'event_id' => $eventIdPeta > 0 ? $eventIdPeta : null,
            'peta'     => $peta,
        ], 'Pemetaan lokasi lapak per blok.');
    }

    if ($id > 0) {
        $row = lapak_detail($conn, $id);
        if ($row === null || (!$isAdmin && $row['status_event'] !== 'PUBLISHED')) {
            fail('Lapak tidak ditemukan.', 404);
        }
        ok(lapak_payload($row), 'Detail lapak.');
    }

    $where = [];
    $params = [];
    if (!$isAdmin) {
        $where[] = "e.status = 'PUBLISHED'";
    }

    if (isset($_GET['event_id']) && $_GET['event_id'] !== '') {
        $where[] = 'l.id_event = ?';
        $params[] = (int) $_GET['event_id'];
    }

    $status = strtoupper(trim((string) ($_GET['status'] ?? '')));
    if ($status !== '') {
        if (!in_array($status, LAPAK_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status lapak tidak valid.']);
        }
        $where[] = 'l.status = ?';
        $params[] = $status;
    }

    $blok = trim((string) ($_GET['blok'] ?? ''));
    if ($blok !== '') {
        $where[] = 'l.blok = ?';
        $params[] = $blok;
    }

    push_like(['l.kode_lapak', 'l.fasilitas'], $_GET['q'] ?? null, $where, $params);

    /* REQ-26: rentang biaya. */
    if (isset($_GET['min_biaya']) && $_GET['min_biaya'] !== '') {
        $where[] = 'l.biaya_sewa >= ?';
        $params[] = max(0, (int) $_GET['min_biaya']);
    }
    if (isset($_GET['max_biaya']) && $_GET['max_biaya'] !== '') {
        $where[] = 'l.biaya_sewa <= ?';
        $params[] = max(0, (int) $_GET['max_biaya']);
    }

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one(
        $conn,
        'SELECT COUNT(*) AS n FROM lapak l JOIN events e ON e.id_event = l.id_event WHERE ' . $sqlWhere,
        $params
    )['n'] ?? 0);

    $rows = db_all(
        $conn,
        'SELECT l.*, e.nama_event
           FROM lapak l
           JOIN events e ON e.id_event = l.id_event
          WHERE ' . $sqlWhere . '
          ORDER BY e.nama_event ASC, l.blok ASC, l.kode_lapak ASC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('lapak_payload', $rows), $page, $limit, $total, 'Daftar lapak.');
}

/* ------------------------------------------------------------ POST */
if ($method === 'POST') {
    require_admin($user);

    $idEvent = to_int(param('id_event'));
    $kode = strtoupper(trim((string) param('kode_lapak', '')));
    $blok = trim((string) param('blok', ''));
    $ukuran = trim((string) param('ukuran', ''));
    $biaya = to_int(param('biaya_sewa', 0));
    $fasilitas = trim((string) param('fasilitas', ''));
    $status = strtoupper(trim((string) param('status', 'TERSEDIA')));

    $errors = [];
    if ($idEvent <= 0) {
        $errors['id_event'] = 'Event wajib dipilih.';
    }
    if ($kode === '') {
        $errors['kode_lapak'] = 'Kode lapak wajib diisi.';
    }
    if ($blok === '') {
        $errors['blok'] = 'Blok wajib diisi (misal A, B, C).';
    }
    if ($ukuran === '') {
        $errors['ukuran'] = 'Ukuran lapak wajib diisi (misal 3x3 m).';
    }
    if ($biaya < 0) {
        $errors['biaya_sewa'] = 'Biaya sewa tidak boleh negatif.';
    }
    if (!in_array($status, LAPAK_STATUSES, true)) {
        $errors['status'] = 'Status lapak tidak valid.';
    }
    if ($errors) {
        fail('Validasi gagal.', 422, $errors);
    }

    $event = db_one($conn, 'SELECT id_event, kuota FROM events WHERE id_event = ?', [$idEvent]);
    if ($event === null) {
        fail('Validasi gagal.', 422, ['id_event' => 'Event tidak ditemukan.']);
    }
    /* REQ-20: jumlah lapak tidak melebihi kuota event. */
    $jumlahLapak = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM lapak WHERE id_event = ?', [$idEvent])['n'] ?? 0);
    if ($jumlahLapak >= (int) $event['kuota']) {
        fail('Kuota event sudah penuh (' . (int) $event['kuota'] . ' lapak).', 409, ['id_event' => 'Tambah kuota event terlebih dahulu.']);
    }
    if (db_one($conn, 'SELECT id_lapak FROM lapak WHERE id_event = ? AND kode_lapak = ?', [$idEvent, $kode]) !== null) {
        fail('Kode lapak sudah dipakai pada event ini.', 409, ['kode_lapak' => 'Gunakan kode lain.']);
    }

    $gambar = upload_file('gambar', 'lapak', ['jpg', 'jpeg', 'png'], 5);

    $newId = db_insert(
        $conn,
        'INSERT INTO lapak (id_event, kode_lapak, blok, ukuran, biaya_sewa, fasilitas, status, gambar)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $idEvent,
            $kode,
            $blok,
            $ukuran !== '' ? $ukuran : null,
            $biaya,
            $fasilitas !== '' ? $fasilitas : null,
            $status,
            $gambar,
        ]
    );

    created(lapak_payload(lapak_detail($conn, $newId)), 'Lapak berhasil dibuat.');
}

/* ------------------------------------------------------------ PUT */
if ($method === 'PUT') {
    require_admin($user);
    if ($id <= 0) {
        fail('ID lapak wajib disertakan pada URL.', 400);
    }

    $current = lapak_detail($conn, $id);
    if ($current === null) {
        fail('Lapak tidak ditemukan.', 404);
    }

    $sets = [];
    $params = [];

    if (has_param('id_event')) {
        $idEvent = to_int(param('id_event'));
        if (db_one($conn, 'SELECT id_event FROM events WHERE id_event = ?', [$idEvent]) === null) {
            fail('Validasi gagal.', 422, ['id_event' => 'Event tidak ditemukan.']);
        }
        $sets[] = 'id_event = ?';
        $params[] = $idEvent;
    }

    if (has_param('kode_lapak')) {
        $kode = strtoupper(trim((string) param('kode_lapak')));
        if ($kode === '') {
            fail('Validasi gagal.', 422, ['kode_lapak' => 'Kode lapak tidak boleh kosong.']);
        }
        $idEventCheck = has_param('id_event') ? to_int(param('id_event')) : (int) $current['id_event'];
        $duplicate = db_one(
            $conn,
            'SELECT id_lapak FROM lapak WHERE id_event = ? AND kode_lapak = ? AND id_lapak <> ?',
            [$idEventCheck, $kode, $id]
        );
        if ($duplicate !== null) {
            fail('Kode lapak sudah dipakai pada event ini.', 409, ['kode_lapak' => 'Gunakan kode lain.']);
        }
        $sets[] = 'kode_lapak = ?';
        $params[] = $kode;
    }

    foreach (['blok', 'ukuran', 'fasilitas'] as $field) {
        if (has_param($field)) {
            $value = trim((string) param($field));
            if ($field === 'blok' && $value === '') {
                fail('Validasi gagal.', 422, ['blok' => 'Blok tidak boleh kosong.']);
            }
            $sets[] = $field . ' = ?';
            $params[] = $value !== '' ? $value : null;
        }
    }

    if (has_param('biaya_sewa')) {
        $biaya = to_int(param('biaya_sewa'));
        if ($biaya < 0) {
            fail('Validasi gagal.', 422, ['biaya_sewa' => 'Biaya sewa tidak boleh negatif.']);
        }
        /* REQ-23: biaya hanya dapat diubah ketika lapak TERSEDIA. */
        if ($current['status'] !== 'TERSEDIA' && $biaya !== (int) $current['biaya_sewa']) {
            fail('Biaya lapak yang sudah dipesan atau dibayar tidak dapat diubah.', 409, ['biaya_sewa' => 'Biaya hanya dapat diubah saat lapak TERSEDIA.']);
        }
        $sets[] = 'biaya_sewa = ?';
        $params[] = $biaya;
    }

    if (has_param('status')) {
        $status = strtoupper(trim((string) param('status')));
        if (!in_array($status, LAPAK_STATUSES, true)) {
            fail('Validasi gagal.', 422, ['status' => 'Status lapak tidak valid.']);
        }
        if ($current['status'] !== 'TERSEDIA' && $status === 'TERSEDIA') {
            $aktif = (int) (db_one(
                $conn,
                "SELECT COUNT(*) AS n FROM pendaftaran WHERE id_lapak = ? AND status IN ('MENUNGGU', 'DITERIMA')",
                [$id]
            )['n'] ?? 0);
            if ($aktif > 0) {
                fail('Status lapak tidak dapat dikembalikan ke TERSEDIA karena masih ada pendaftaran aktif.', 409);
            }
        }
        $sets[] = 'status = ?';
        $params[] = $status;
    }

    $gambar = upload_file('gambar', 'lapak', ['jpg', 'jpeg', 'png'], 5);
    if ($gambar !== null) {
        delete_upload($current['gambar'] ?? null);
        $sets[] = 'gambar = ?';
        $params[] = $gambar;
    }

    if (!$sets) {
        fail('Tidak ada data yang diubah.', 422);
    }

    $params[] = $id;
    db_exec($conn, 'UPDATE lapak SET ' . implode(', ', $sets) . ' WHERE id_lapak = ?', $params);

    ok(lapak_payload(lapak_detail($conn, $id)), 'Lapak berhasil diperbarui.');
}

/* ------------------------------------------------------------ PATCH status */
if ($method === 'PATCH') {
    require_admin($user);
    if ($id <= 0 || $action !== 'status') {
        fail('Gunakan PATCH /v1/lapak/{id}/status.', 400);
    }

    if (db_one($conn, 'SELECT id_lapak FROM lapak WHERE id_lapak = ?', [$id]) === null) {
        fail('Lapak tidak ditemukan.', 404);
    }

    $status = strtoupper(trim((string) param('status', '')));
    if (!in_array($status, ['TERSEDIA', 'DIPESAN'], true)) {
        fail('Validasi gagal.', 422, ['status' => 'Admin hanya dapat menandai lapak TERSEDIA atau DIPESAN secara manual.']);
    }

    /* REQ-24: penandaan manual hanya bila lapak tidak memiliki pendaftaran aktif. */
    $aktif = (int) (db_one(
        $conn,
        "SELECT COUNT(*) AS n FROM pendaftaran WHERE id_lapak = ? AND status IN ('MENUNGGU', 'DITERIMA')",
        [$id]
    )['n'] ?? 0);
    if ($aktif > 0) {
        fail('Status lapak mengikuti pendaftaran aktif dan tidak dapat diubah manual.', 409);
    }

    db_exec($conn, 'UPDATE lapak SET status = ? WHERE id_lapak = ?', [$status, $id]);
    ok(lapak_payload(lapak_detail($conn, $id)), 'Status lapak diperbarui menjadi ' . $status . '.');
}

/* ------------------------------------------------------------ DELETE */
require_admin($user);
if ($id <= 0) {
    fail('ID lapak wajib disertakan pada URL.', 400);
}

$current = db_one($conn, 'SELECT id_lapak, status, gambar FROM lapak WHERE id_lapak = ?', [$id]);
if ($current === null) {
    fail('Lapak tidak ditemukan.', 404);
}
if (in_array($current['status'], ['DIPESAN', 'DIBAYAR'], true)) {
    fail('Lapak tidak dapat dihapus karena sudah dipesan atau dibayar.', 409);
}

$used = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM pendaftaran WHERE id_lapak = ?', [$id])['n'] ?? 0);
if ($used > 0) {
    fail('Lapak tidak dapat dihapus karena memiliki riwayat pendaftaran.', 409);
}

db_exec($conn, 'DELETE FROM lapak WHERE id_lapak = ?', [$id]);
delete_upload($current['gambar'] ?? null);

no_content();
