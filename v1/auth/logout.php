<?php
/**
 * POST /v1/auth/logout — mencabut Refresh Token dan mengakhiri sesi.
 * Setelah ini Access Token dari sesi tersebut ditolak server.
 */

require_once __DIR__ . '/../../koneks.php';
require_once __DIR__ . '/../../helpers.php';

handle_cors();
require_method(['POST']);

$user = auth_user($conn);

db_exec(
    $conn,
    'UPDATE refresh_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL',
    [(int) $user['sid']]
);

ok([
    'revoked_session' => (int) $user['sid'],
], 'Logout berhasil. Refresh Token dicabut dan Access Token tidak lagi berlaku.');
