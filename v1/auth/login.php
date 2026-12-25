<?php
/**
 * POST /v1/auth/login — login dan penerbitan Access Token + Refresh Token.
 */

require_once __DIR__ . '/../../koneks.php';
require_once __DIR__ . '/../../helpers.php';

handle_cors();
require_method(['POST']);

$email    = strtolower(trim((string) param('email', '')));
$password = (string) param('password', '');

$errors = [];
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Format email tidak valid.';
}
if ($password === '') {
    $errors['password'] = 'Password wajib diisi.';
}
if ($errors) {
    fail('Validasi gagal.', 422, $errors);
}

$user = db_one($conn, 'SELECT * FROM users WHERE email = ?', [$email]);
if ($user === null || !password_verify($password, $user['password_hash'])) {
    fail('Email atau password salah.', 401);
}
if ((int) $user['status_aktif'] !== 1) {
    fail('Akun sudah dinonaktifkan. Hubungi Admin.', 403);
}

$refreshToken = issue_refresh_token();
$sessionId = db_insert(
    $conn,
    'INSERT INTO refresh_tokens (id_user, token_hash) VALUES (?, ?)',
    [(int) $user['id_user'], hash_token($refreshToken)]
);

$accessToken = issue_access_token($user, $sessionId);

ok([
    'access_token'   => $accessToken,
    'refresh_token'  => $refreshToken,
    'token_type'     => 'Bearer',
    'berlaku_hingga' => 'logout',
    'user'           => public_user($user),
], 'Login berhasil.');
