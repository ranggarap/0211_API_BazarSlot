<?php
/**
 * POST /v1/auth/register — registrasi akun Tenant.
 */

require_once __DIR__ . '/../../koneks.php';
require_once __DIR__ . '/../../helpers.php';

handle_cors();
require_method(['POST']);

$nama      = trim((string) param('nama', ''));
$email     = strtolower(trim((string) param('email', '')));
$password  = (string) param('password', '');
$noHp      = trim((string) param('no_hp', ''));
$namaUsaha = trim((string) param('nama_usaha', ''));

$errors = [];
if ($nama === '') {
    $errors['nama'] = 'Nama wajib diisi.';
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Format email tidak valid.';
}
if (strlen($password) < 8) {
    $errors['password'] = 'Password minimal 8 karakter.';
}
if ($noHp === '') {
    $errors['no_hp'] = 'Nomor telepon wajib diisi.';
}
if ($namaUsaha === '') {
    $errors['nama_usaha'] = 'Nama usaha wajib diisi.';
}
if ($errors) {
    fail('Validasi gagal.', 422, $errors);
}

if (db_one($conn, 'SELECT id_user FROM users WHERE email = ?', [$email]) !== null) {
    fail('Email sudah terdaftar.', 409, ['email' => 'Email sudah digunakan akun lain.']);
}

$id = db_insert(
    $conn,
    'INSERT INTO users (nama, email, password_hash, role, no_hp, nama_usaha)
     VALUES (?, ?, ?, ?, ?, ?)',
    [
        $nama,
        $email,
        password_hash($password, PASSWORD_BCRYPT),
        'TENANT',
        $noHp !== '' ? $noHp : null,
        $namaUsaha,
    ]
);

$user = db_one(
    $conn,
    'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at
       FROM users WHERE id_user = ?',
    [$id]
);

created(public_user($user), 'Registrasi berhasil. Silakan login.');
