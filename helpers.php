<?php
/**
 * helpers.php — fungsi bantu bersama untuk seluruh endpoint BazarSlot API.
 *
 * Isi: CORS, amplop respons JSON, pembacaan body (php://input), validasi,
 * akses database dengan prepared statement, JWT HS256, autentikasi sesi,
 * unggah berkas, dan pembuat PDF sederhana.
 */

if (!defined('JWT_SECRET')) {
    require_once __DIR__ . '/koneks.php';
}

/* Semua error tak tertangani tetap dibalas sebagai JSON. */
set_exception_handler(function (Throwable $e) {
    $code = 500;
    $message = 'Terjadi kesalahan pada server.';
    if ($e instanceof mysqli_sql_exception && (int) $e->getCode() === 1062) {
        $code = 409;
        $message = 'Data sudah ada (duplikat). Periksa kembali nilai unik yang dikirim.';
    }
    error_log('[BazarSlot API] ' . $e->getMessage());
    json_response($code, [
        'success' => false,
        'message' => $message,
    ]);
});

/* ------------------------------------------------------------------ CORS */

function handle_cors(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-HTTP-Method-Override');
    header('Access-Control-Max-Age: 86400');

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/* ------------------------------------------------------- respons JSON */

function json_response(int $code, array $payload): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ok($data = null, string $message = 'OK', int $code = 200): void
{
    $payload = ['success' => true, 'message' => $message];
    if ($data !== null) {
        $payload['data'] = $data;
    }
    json_response($code, $payload);
}

function created($data, string $message = 'Data berhasil dibuat.'): void
{
    ok($data, $message, 201);
}

function ok_list(array $rows, int $page, int $limit, int $total, string $message = 'OK'): void
{
    json_response(200, [
        'success' => true,
        'message' => $message,
        'data'    => $rows,
        'meta'    => [
            'page'       => $page,
            'limit'      => $limit,
            'total'      => $total,
            'total_pages' => (int) ceil($total / max(1, $limit)),
        ],
    ]);
}

function fail(string $message, int $code = 400, ?array $errors = null): void
{
    $payload = ['success' => false, 'message' => $message];
    if ($errors !== null) {
        $payload['errors'] = $errors;
    }
    json_response($code, $payload);
}

function no_content(): void
{
    http_response_code(204);
    exit;
}

/* ------------------------------------------------------- metode & input */

function request_method(): string
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $override = $_POST['_method']
        ?? $_GET['_method']
        ?? ($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? '');

    if ($method === 'POST' && is_string($override) && $override !== '') {
        $method = strtoupper($override);
    }
    return $method;
}

function require_method(array $allowed): string
{
    $method = request_method();
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        fail('Metode ' . $method . ' tidak didukung pada endpoint ini.', 405);
    }
    return $method;
}

function body(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $data = [];
        return $data;
    }

    $json = json_decode($raw, true);
    if (!is_array($json)) {
        fail('Body permintaan harus berupa JSON yang valid.', 400);
    }
    $data = $json;
    return $data;
}

function param(string $key, $default = null)
{
    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    $b = body();
    if (array_key_exists($key, $b)) {
        return $b[$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return $default;
}

function has_param(string $key): bool
{
    if (array_key_exists($key, $_POST)) {
        return true;
    }
    $b = body();
    if (array_key_exists($key, $b)) {
        return true;
    }
    return array_key_exists($key, $_GET);
}

function is_blank($value): bool
{
    return $value === null || (is_string($value) && trim($value) === '');
}

function require_fields(array $fields): void
{
    $errors = [];
    foreach ($fields as $field => $label) {
        if (is_blank(param($field))) {
            $errors[$field] = $label . ' wajib diisi.';
        }
    }
    if ($errors) {
        fail('Validasi gagal.', 422, $errors);
    }
}

function to_int($value, int $default = 0): int
{
    if ($value === null || $value === '') {
        return $default;
    }
    return (int) $value;
}

function valid_date(?string $value): bool
{
    if ($value === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function pagination(): array
{
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $limit = (int) ($_GET['limit'] ?? 20);
    if ($limit < 1) {
        $limit = 20;
    }
    if ($limit > 100) {
        $limit = 100;
    }
    return [$page, $limit, ($page - 1) * $limit];
}

function push_like(array $columns, $keyword, array &$where, array &$params): void
{
    $keyword = trim((string) $keyword);
    if ($keyword === '') {
        return;
    }
    $escaped = '%' . addcslashes($keyword, '%_\\') . '%';
    $parts = [];
    foreach ($columns as $column) {
        $parts[] = $column . ' LIKE ?';
        $params[] = $escaped;
    }
    $where[] = '(' . implode(' OR ', $parts) . ')';
}

/* ------------------------------------------------------- URL publik */

function base_url(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:1913';
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');

    $pos = strpos($script, '/v1/');
    $root = $pos !== false ? substr($script, 0, $pos) : rtrim(dirname($script), '/');

    return $scheme . '://' . $host . $root;
}

function file_url(?string $relativePath): ?string
{
    if ($relativePath === null || $relativePath === '') {
        return null;
    }
    return base_url() . '/uploads/' . ltrim(str_replace('\\', '/', $relativePath), '/');
}

/* ------------------------------------------------------- akses database */

function db_types(array $params): string
{
    $types = '';
    foreach ($params as $value) {
        if (is_int($value)) {
            $types .= 'i';
        } elseif (is_float($value)) {
            $types .= 'd';
        } else {
            $types .= 's';
        }
    }
    return $types;
}

function db_all(mysqli $conn, string $sql, array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param(db_types($params), ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function db_one(mysqli $conn, string $sql, array $params = []): ?array
{
    $rows = db_all($conn, $sql, $params);
    return $rows[0] ?? null;
}

function db_exec(mysqli $conn, string $sql, array $params = []): int
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param(db_types($params), ...$params);
    }
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}

function db_insert(mysqli $conn, string $sql, array $params = []): int
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param(db_types($params), ...$params);
    }
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    return (int) $id;
}

/**
 * Menambahkan kolom yang belum ada pada basis data yang diimpor dari versi skema
 * sebelumnya. Nama tabel/kolom selalu konstanta internal, bukan masukan pengguna.
 */
function pastikan_kolom(mysqli $conn, string $table, string $column, string $definition): void
{
    $cek = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $conn->real_escape_string($column) . "'");
    if ($cek !== false && $cek->num_rows === 0) {
        $conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

/* ------------------------------------------------------- JWT HS256 */

function b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64url_decode(string $data): string
{
    $padding = strlen($data) % 4;
    if ($padding > 0) {
        $data .= str_repeat('=', 4 - $padding);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function jwt_encode(array $payload): string
{
    $header = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = b64url_encode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $signature = b64url_encode(hash_hmac('sha256', $header . '.' . $body, JWT_SECRET, true));
    return $header . '.' . $body . '.' . $signature;
}

function jwt_decode(?string $token): ?array
{
    if ($token === null || $token === '') {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$header, $payload, $signature] = $parts;

    $decodedHeader = json_decode(b64url_decode($header), true);
    if (!is_array($decodedHeader) || ($decodedHeader['alg'] ?? '') !== 'HS256') {
        return null;
    }

    $expected = b64url_encode(hash_hmac('sha256', $header . '.' . $payload, JWT_SECRET, true));
    if (!hash_equals($expected, $signature)) {
        return null;
    }

    $decodedPayload = json_decode(b64url_decode($payload), true);
    return is_array($decodedPayload) ? $decodedPayload : null;
}

/**
 * Access Token tidak memiliki klaim "exp": berlaku hingga logout.
 * Klaim "sid" menunjuk baris refresh_tokens (sesi) yang dicabut saat logout.
 */
function issue_access_token(array $user, int $sessionId): string
{
    return jwt_encode([
        'iss' => TOKEN_ISSUER,
        'sub' => (int) $user['id_user'],
        'role' => $user['role'],
        'sid' => $sessionId,
        'typ' => 'access',
        'iat' => time(),
        'jti' => bin2hex(random_bytes(8)),
    ]);
}

function issue_refresh_token(): string
{
    return bin2hex(random_bytes(32));
}

function hash_token(string $token): string
{
    return hash('sha256', $token);
}

/* ------------------------------------------------------- autentikasi sesi */

function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if ($header === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $header = $value;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
        return trim($m[1]);
    }
    return null;
}

function auth_user(mysqli $conn, bool $required = true): ?array
{
    $token = bearer_token();
    if ($token === null) {
        if ($required) {
            fail('Token tidak ditemukan. Sertakan header Authorization: Bearer <access_token>.', 401);
        }
        return null;
    }

    $payload = jwt_decode($token);
    if ($payload === null || ($payload['typ'] ?? '') !== 'access') {
        fail('Access Token tidak valid.', 401);
    }

    $userId = (int) ($payload['sub'] ?? 0);
    $sessionId = (int) ($payload['sid'] ?? 0);
    if ($userId <= 0 || $sessionId <= 0) {
        fail('Access Token tidak valid.', 401);
    }

    $session = db_one($conn, 'SELECT id, revoked_at FROM refresh_tokens WHERE id = ? AND id_user = ?', [$sessionId, $userId]);
    if ($session === null) {
        fail('Sesi tidak ditemukan. Silakan login kembali.', 401);
    }
    if ($session['revoked_at'] !== null) {
        fail('Sesi sudah berakhir karena logout. Silakan login kembali.', 401);
    }

    $user = db_one(
        $conn,
        'SELECT id_user, nama, email, role, no_hp, nama_usaha, status_aktif, created_at
           FROM users WHERE id_user = ?',
        [$userId]
    );
    if ($user === null) {
        fail('Pengguna tidak ditemukan.', 401);
    }
    if ((int) $user['status_aktif'] !== 1) {
        fail('Akun sudah dinonaktifkan.', 403);
    }

    $user['sid'] = $sessionId;
    return $user;
}

function require_admin(array $user): void
{
    if (($user['role'] ?? '') !== 'ADMIN') {
        fail('Akses ditolak. Endpoint ini hanya untuk Admin.', 403);
    }
}

function ensure_owner_or_admin(array $user, int $ownerId): void
{
    if ($user['role'] !== 'ADMIN' && (int) $user['id_user'] !== $ownerId) {
        fail('Akses ditolak. Anda tidak berhak mengakses data milik pengguna lain.', 403);
    }
}

function public_user(array $user): array
{
    return [
        'id'           => (int) $user['id_user'],
        'nama'         => $user['nama'],
        'email'        => $user['email'],
        'role'         => $user['role'],
        'no_hp'        => $user['no_hp'],
        'nama_usaha'   => $user['nama_usaha'],
        'status_aktif' => (int) $user['status_aktif'],
        'created_at'   => $user['created_at'],
    ];
}

/* ------------------------------------------------------- unggah berkas */

function upload_file(string $field, string $subdir, array $allowedExtensions, int $maxMb, bool $required = false): ?string
{
    if (!isset($_FILES[$field])) {
        if ($required) {
            fail('Validasi gagal.', 422, [$field => 'Berkas wajib diunggah.']);
        }
        return null;
    }

    $file = $_FILES[$field];
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            fail('Validasi gagal.', 422, [$field => 'Berkas wajib diunggah.']);
        }
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        fail('Berkas gagal diunggah (kode ' . $file['error'] . ').', 400);
    }
    if ((int) $file['size'] > $maxMb * 1024 * 1024) {
        fail('Validasi gagal.', 422, [$field => 'Ukuran berkas maksimal ' . $maxMb . ' MB.']);
    }

    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        fail('Validasi gagal.', 422, [
            $field => 'Format berkas harus ' . implode(', ', $allowedExtensions) . '.',
        ]);
    }

    /* SEC-7: periksa MIME asli berkas, bukan hanya ekstensi. */
    $mimeMap = [
        'jpg'  => ['image/jpeg', 'image/jpg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/jpg', 'image/pjpeg'],
        'png'  => ['image/png', 'image/x-png'],
        'pdf'  => ['application/pdf'],
    ];
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        $allowedMimes = $mimeMap[$extension] ?? [];
        if ($detected !== false && !in_array($detected, $allowedMimes, true)) {
            fail('Validasi gagal.', 422, [
                $field => 'Isi berkas tidak sesuai dengan format ' . $extension . '.',
            ]);
        }
    }

    $directory = UPLOAD_DIR . '/' . trim($subdir, '/');
    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        fail('Folder penyimpanan berkas tidak dapat dibuat.', 500);
    }

    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $name)) {
        fail('Berkas gagal disimpan di server.', 500);
    }

    return trim($subdir, '/') . '/' . $name;
}

function delete_upload(?string $relativePath): void
{
    if ($relativePath === null || $relativePath === '') {
        return;
    }
    $path = UPLOAD_DIR . '/' . ltrim(str_replace('\\', '/', $relativePath), '/');
    if (is_file($path)) {
        @unlink($path);
    }
}

/* ------------------------------------------------------- PDF sederhana */

function pdf_escape(string $text): string
{
    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    if ($converted === false) {
        $converted = $text;
    }
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
}

/**
 * Membuat PDF satu halaman tanpa library tambahan (sesuai stack PHP native).
 */
function pdf_from_lines(array $lines): string
{
    $content = "BT\n/F1 11 Tf\n50 792 Td\n15 TL\n";
    foreach ($lines as $line) {
        $content .= '(' . pdf_escape((string) $line) . ") Tj\nT*\n";
    }
    $content .= "ET\n";

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
            . '/Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        4 => '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream',
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];
    foreach ($objects as $number => $object) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
    }

    $xrefPosition = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefPosition . "\n%%EOF\n";

    return $pdf;
}
