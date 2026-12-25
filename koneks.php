<?php
/**
 * koneks.php — konfigurasi dan koneksi database BazarSlot API
 *
 * Pola mengikuti materi perkuliahan (koneks.php + mysqli_connect), dengan
 * tambahan penanganan error agar API selalu membalas JSON, bukan halaman HTML.
 *
 * Jalankan MySQL dari XAMPP, lalu impor sql/schema.sql dan sql/seed.sql
 * sehingga database "bazarslot" tersedia.
 */

$server   = "localhost";
$user     = "root";
$password = "";
$namadb   = "bazarslot";

define('APP_NAME', 'BazarSlot API');
define('APP_VERSION', 'v1');

/* Ganti nilai ini sebelum deploy. Dipakai untuk menandatangani JWT (HS256). */
define('JWT_SECRET', 'bazarslot-jwt-secret-2026-ganti-sebelum-deploy-9f3a7c1e');
define('TOKEN_ISSUER', 'bazarslot-api');

/* Folder fisik penyimpanan berkas unggahan (bukti bayar, dokumen, gambar). */
define('UPLOAD_DIR', __DIR__ . '/uploads');

ini_set('display_errors', '0');
error_reporting(E_ALL);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = mysqli_connect($server, $user, $password, $namadb);
    mysqli_set_charset($conn, 'utf8mb4');
} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Koneksi database gagal. Pastikan MySQL XAMPP berjalan dan database "bazarslot" sudah diimpor dari sql/schema.sql.',
        'errors'  => ['detail' => $e->getMessage()],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
