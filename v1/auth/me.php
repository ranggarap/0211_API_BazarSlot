<?php
/**
 * GET /v1/auth/me — profil pengguna yang sedang login.
 * PUT /v1/auth/me — memperbarui profil (nama, no_hp, nama_usaha, password).
 */

require_once __DIR__ . '/../../koneks.php';
require_once __DIR__ . '/../../helpers.php';

handle_cors();
$method = require_method(['GET', 'PUT']);

$user = auth_user($conn);

if ($method === 'GET') {
    ok(public_user($user), 'Profil pengguna.');
}

$sets = [];
$params = [];

if (has_param('nama')) {
    $nama = trim((string) param('nama'));
    if ($nama === '') {
        fail('Validasi gagal.', 422, ['nama' => 'Nama tidak boleh kosong.']);
    }
    $sets[] = 'nama = ?';
    $params[] = $nama;
}

if (has_param('no_hp')) {
    $sets[] = 'no_hp = ?';
    $noHp = trim((string) param('no_hp'));
    $params[] = $noHp !== '' ? $noHp : null;
}

if (has_param('nama_usaha')) {
    $namaUsaha = trim((string) param('nama_usaha'));
    if ($user['role'] === 'TENANT' && $namaUsaha === '') {
        fail('Validasi gagal.', 422, ['nama_usaha' => 'Nama usaha wajib diisi untuk Tenant.']);
    }
    $sets[] = 'nama_usaha = ?';
    $params[] = $namaUsaha !== '' ? $namaUsaha : null;
}

$newPassword = has_param('password_baru') ? (string) param('password_baru') : (string) param('password', '');
if (has_param('password_baru') || has_param('password')) {
    $password = $newPassword;
    $passwordLama = (string) param('password_lama', '');
    if (strlen($password) < 8) {
        fail('Validasi gagal.', 422, ['password_baru' => 'Password minimal 8 karakter.']);
    }
    $current = db_one($conn, 'SELECT password_hash FROM users WHERE id_user = ?', [(int) $user['id_user']]);
    if ($current === null || !password_verify($passwordLama, $current['password_hash'])) {
        fail('Validasi gagal.', 422, ['password_lama' => 'Password lama tidak sesuai.']);
    }
    $sets[] = 'password_hash = ?';
    $params[] = password_hash($password, PASSWORD_BCRYPT);
}

if (!$sets) {
    fail('Tidak ada data yang diubah.', 422);
}

$params[] = (int) $user['id_user'];
db_exec($conn, 'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id_user = ?', $params);

$fresh = db_one(
    $conn,
    'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at
       FROM users WHERE id_user = ?',
    [(int) $user['id_user']]
);

ok(public_user($fresh), 'Profil berhasil diperbarui.');
