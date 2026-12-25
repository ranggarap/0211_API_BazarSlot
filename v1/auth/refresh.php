<?php
/**
 * POST /v1/auth/refresh — menukar Refresh Token yang belum dicabut
 * dengan Access Token baru (tanpa login ulang).
 */

require_once __DIR__ . '/../../koneks.php';
require_once __DIR__ . '/../../helpers.php';

handle_cors();
require_method(['POST']);

$refreshToken = trim((string) param('refresh_token', ''));
if ($refreshToken === '') {
    fail('Validasi gagal.', 422, ['refresh_token' => 'Refresh Token wajib dikirim.']);
}

$row = db_one(
    $conn,
    'SELECT rt.id AS session_id, rt.revoked_at, u.*
       FROM refresh_tokens rt
       JOIN users u ON u.id_user = rt.id_user
      WHERE rt.token_hash = ?',
    [hash_token($refreshToken)]
);

if ($row === null) {
    fail('Refresh Token tidak valid.', 401);
}
if ($row['revoked_at'] !== null) {
    fail('Refresh Token sudah dicabut karena logout. Silakan login kembali.', 401);
}
if ((int) $row['status_aktif'] !== 1) {
    fail('Akun sudah dinonaktifkan.', 403);
}

$accessToken = issue_access_token($row, (int) $row['session_id']);

ok([
    'access_token'   => $accessToken,
    'token_type'     => 'Bearer',
    'berlaku_hingga' => 'logout',
    'user'           => public_user($row),
], 'Access Token berhasil diperbarui.');
