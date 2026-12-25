<?php
/**
 * GET  /v1/qris — QRIS aktif (Admin)
 * POST /v1/qris — unggah/ganti gambar QRIS aktif (Admin, multipart gambar JPG/PNG maks 5 MB)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'POST']);

$user = auth_user($conn);
require_admin($user);

/* Pastikan tabel qris tersedia pada basis data yang diimpor sebelum pembaruan SRS v2.1. */
$conn->query(
    "CREATE TABLE IF NOT EXISTS qris (
        id_qris     INT UNSIGNED NOT NULL AUTO_INCREMENT,
        kode_qris   VARCHAR(100) NOT NULL,
        gambar      VARCHAR(255) NOT NULL,
        aktif       TINYINT(1) NOT NULL DEFAULT 1,
        updated_by  INT UNSIGNED NULL,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id_qris),
        KEY idx_qris_aktif (aktif)
    ) ENGINE = InnoDB"
);

function qris_payload(array $row): array
{
    return [
        'id_qris'    => (int) $row['id_qris'],
        'kode_qris'  => $row['kode_qris'],
        'gambar'     => $row['gambar'],
        'gambar_url' => file_url($row['gambar']),
        'aktif'      => (int) $row['aktif'],
        'created_at' => $row['created_at'] ?? null,
        'updated_at' => $row['updated_at'] ?? null,
    ];
}

if ($method === 'GET') {
    $row = db_one($conn, 'SELECT * FROM qris WHERE aktif = 1 ORDER BY id_qris DESC LIMIT 1');
    if ($row === null) {
        ok([
            'id_qris'    => null,
            'kode_qris'  => null,
            'gambar'     => null,
            'gambar_url' => null,
            'aktif'      => 0,
            'created_at' => null,
            'updated_at' => null,
        ], 'Belum ada gambar QRIS aktif.');
    }
    ok(qris_payload($row), 'QRIS aktif.');
}

$kode = trim((string) param('kode_qris', ''));
if ($kode === '') {
    $kode = 'QRIS-BAZARSLOT';
}
if (strlen($kode) > 100) {
    fail('Validasi gagal.', 422, ['kode_qris' => 'Kode QRIS maksimal 100 karakter.']);
}

$gambar = upload_file('gambar', 'qris', ['jpg', 'jpeg', 'png'], 5, true);

$conn->begin_transaction();
try {
    db_exec($conn, 'UPDATE qris SET aktif = 0 WHERE aktif = 1');
    $newId = db_insert(
        $conn,
        'INSERT INTO qris (kode_qris, gambar, aktif, updated_by) VALUES (?, ?, 1, ?)',
        [$kode, $gambar, (int) $user['id_user']]
    );
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    delete_upload($gambar);
    throw $e;
}

$row = db_one($conn, 'SELECT * FROM qris WHERE id_qris = ?', [$newId]);
ok(qris_payload($row), 'QRIS aktif berhasil diperbarui.');
