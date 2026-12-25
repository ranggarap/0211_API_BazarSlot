<?php
/**
 * BazarSlot API — halaman informasi (root).
 * Semua endpoint sebenarnya berada di bawah /v1.
 */

require_once __DIR__ . '/koneks.php';
require_once __DIR__ . '/helpers.php';

handle_cors();

ok([
    'name'     => APP_NAME,
    'version'  => APP_VERSION,
    'base_url' => base_url() . '/v1',
    'health'   => base_url() . '/v1/health',
    'time'     => date('c'),
    'endpoints' => [
        'auth'       => ['POST /v1/auth/register', 'POST /v1/auth/login', 'POST /v1/auth/refresh', 'POST /v1/auth/logout', 'GET|PUT /v1/auth/me'],
        'users'      => ['GET /v1/users', 'PATCH /v1/users/{id}', 'DELETE /v1/users/{id}'],
        'events'     => ['GET|POST /v1/events', 'GET|PUT|DELETE /v1/events/{id}', 'PATCH /v1/events/{id}/status', 'GET /v1/events/{id}/lapak'],
        'lapak'      => ['GET|POST /v1/lapak', 'GET|PUT|DELETE /v1/lapak/{id}', 'PATCH /v1/lapak/{id}/status'],
        'pendaftaran' => ['GET|POST /v1/pendaftaran', 'GET|PUT|DELETE /v1/pendaftaran/{id}', 'PATCH /v1/pendaftaran/{id}/verifikasi'],
        'pembayaran' => ['GET|POST /v1/pembayaran', 'GET|DELETE /v1/pembayaran/{id}', 'GET /v1/pembayaran/{id}/qris', 'POST /v1/pembayaran/{id}/bukti', 'PATCH /v1/pembayaran/{id}/verifikasi'],
        'produk'     => ['GET|POST /v1/produk', 'GET|PUT|DELETE /v1/produk/{id}'],
        'pembayaran_bukti' => ['GET /v1/pembayaran/{id}/bukti'],
        'qris'       => ['GET /v1/qris', 'POST /v1/qris'],
        'dokumen'    => ['GET /v1/dokumen', 'GET /v1/dokumen/{id}', 'POST /v1/dokumen/generate', 'POST /v1/dokumen/{id}/berkas', 'PUT /v1/dokumen/{id}', 'GET /v1/dokumen/{id}/pdf', 'DELETE /v1/dokumen/{id}'],
        'dashboard'  => ['GET /v1/dashboard/summary'],
        'laporan'    => ['GET /v1/laporan/pendaftaran'],
    ],
], 'BazarSlot API aktif.');
