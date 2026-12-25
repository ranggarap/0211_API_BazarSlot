<?php
/**
 * GET /v1/health — cek status API dan koneksi database.
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
require_method(['GET']);

$database = 'ok';
try {
    $row = db_one($conn, 'SELECT 1 AS ok');
    $database = ((int) ($row['ok'] ?? 0)) === 1 ? 'ok' : 'gagal';
} catch (Throwable $e) {
    $database = 'gagal';
}

ok([
    'name'     => APP_NAME,
    'version'  => APP_VERSION,
    'php'      => PHP_VERSION,
    'database' => $database,
    'time'     => date('c'),
], 'BazarSlot API berjalan.');
