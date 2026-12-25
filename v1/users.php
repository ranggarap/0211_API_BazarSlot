<?php
/**
 * GET    /v1/users        — daftar pengguna (Admin, mendukung ?q=, ?role=, pagination)
 * PATCH  /v1/users/{id}   — ubah peran / status aktif (Admin, 409 untuk akun sendiri)
 * DELETE /v1/users/{id}   — menonaktifkan akun pengguna (Admin, 409 untuk akun sendiri)
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
$method = require_method(['GET', 'PATCH', 'DELETE']);

$user = auth_user($conn);
require_admin($user);

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($method === 'GET') {
    $where = [];
    $params = [];
    push_like(['nama', 'email', 'nama_usaha', 'no_hp'], $_GET['q'] ?? null, $where, $params);

    $role = strtoupper(trim((string) ($_GET['role'] ?? '')));
    if ($role !== '') {
        if (!in_array($role, ['ADMIN', 'TENANT'], true)) {
            fail('Validasi gagal.', 422, ['role' => 'Role harus ADMIN atau TENANT.']);
        }
        $where[] = 'role = ?';
        $params[] = $role;
    }

    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    [$page, $limit, $offset] = pagination();

    $total = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM users WHERE ' . $sqlWhere, $params)['n'] ?? 0);
    $rows = db_all(
        $conn,
        'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at
           FROM users WHERE ' . $sqlWhere . '
          ORDER BY nama ASC
          LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );

    ok_list(array_map('public_user', $rows), $page, $limit, $total, 'Daftar pengguna.');
}

if ($id <= 0) {
    fail('ID pengguna wajib disertakan pada URL.', 400);
}
if ($id === (int) $user['id_user']) {
    fail('Admin tidak dapat mengubah atau menonaktifkan akunnya sendiri.', 409);
}

$target = db_one($conn, 'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at FROM users WHERE id_user = ?', [$id]);
if ($target === null) {
    fail('Pengguna tidak ditemukan.', 404);
}

/* PATCH /v1/users/{id} — ubah peran atau status aktif */
if ($method === 'PATCH') {
    $sets = [];
    $params = [];
    $ubah = false;

    if (has_param('role')) {
        $role = strtoupper(trim((string) param('role')));
        if (!in_array($role, ['ADMIN', 'TENANT'], true)) {
            fail('Validasi gagal.', 422, ['role' => 'Role harus ADMIN atau TENANT.']);
        }
        $sets[] = 'role = ?';
        $params[] = $role;
        $ubah = true;
    }

    if (has_param('status_aktif')) {
        $status = (int) param('status_aktif');
        if (!in_array($status, [0, 1], true)) {
            fail('Validasi gagal.', 422, ['status_aktif' => 'Status aktif harus 1 atau 0.']);
        }
        $sets[] = 'status_aktif = ?';
        $params[] = $status;
        $ubah = true;
    }

    if (!$ubah) {
        fail('Tidak ada data yang diubah.', 422);
    }

    $conn->begin_transaction();
    try {
        $params[] = $id;
        db_exec($conn, 'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id_user = ?', $params);
        /* Perubahan peran atau status mencabut seluruh sesi akun yang diubah. */
        db_exec($conn, 'UPDATE refresh_tokens SET revoked_at = NOW() WHERE id_user = ? AND revoked_at IS NULL', [$id]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $fresh = db_one(
        $conn,
        'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at FROM users WHERE id_user = ?',
        [$id]
    );
    ok(public_user($fresh), 'Akun berhasil diperbarui. Sesi akun tersebut telah dicabut.');
}

/* DELETE /v1/users/{id} — menonaktifkan akun (riwayat tetap ada) */
db_exec($conn, 'UPDATE users SET status_aktif = 0 WHERE id_user = ?', [$id]);
db_exec($conn, 'UPDATE refresh_tokens SET revoked_at = NOW() WHERE id_user = ? AND revoked_at IS NULL', [$id]);

no_content();
