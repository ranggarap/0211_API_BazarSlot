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

