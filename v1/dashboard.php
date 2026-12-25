<?php
/**
 * GET /v1/dashboard/summary — ringkasan data untuk Dashboard.
 *
 * Admin menerima ringkasan seluruh sistem (event, lapak, pendaftaran,
 * pembayaran, pengguna, produk, dokumen). Tenant hanya menerima ringkasan
 * data miliknya sendiri beserta jumlah event yang sedang dibuka.
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
require_method(['GET']);

$user = auth_user($conn);
$isAdmin = ($user['role'] === 'ADMIN');
$userId = (int) $user['id_user'];

/**
 * Mengubah hasil GROUP BY status menjadi array lengkap
 * (status yang belum muncul tetap bernilai 0).
 */
function status_counts(array $rows, string $field, array $allowed): array
{
    $out = array_fill_keys($allowed, 0);
    foreach ($rows as $row) {
        $out[$row[$field]] = (int) $row['n'];
    }
    return $out;
}

function total_of(array $counts): int
{
    return array_sum($counts);
}

if ($isAdmin) {
    $eventCounts = status_counts(
        db_all($conn, 'SELECT status, COUNT(*) AS n FROM events GROUP BY status'),
        'status',
        ['DRAFT', 'PUBLISHED', 'CLOSED']
    );

    $lapakCounts = status_counts(
        db_all($conn, 'SELECT status, COUNT(*) AS n FROM lapak GROUP BY status'),
        'status',
        ['TERSEDIA', 'DIPESAN', 'DIBAYAR', 'NONAKTIF']
    );

    $pendaftaranCounts = status_counts(
        db_all($conn, 'SELECT status, COUNT(*) AS n FROM pendaftaran GROUP BY status'),
        'status',
        ['MENUNGGU', 'DITERIMA', 'DITOLAK', 'DIBATALKAN']
    );

    $pembayaranCounts = status_counts(
        db_all($conn, 'SELECT status, COUNT(*) AS n FROM pembayaran GROUP BY status'),
        'status',
        ['BELUM_BAYAR', 'MENUNGGU_VERIFIKASI', 'LUNAS', 'DITOLAK']
    );

    $pendapatan = (int) (db_one(
        $conn,
        "SELECT COALESCE(SUM(jumlah), 0) AS total FROM pembayaran WHERE status = 'LUNAS'"
    )['total'] ?? 0);

    $pengguna = db_one(
        $conn,
        "SELECT COUNT(*) AS total,
                SUM(role = 'TENANT') AS tenant,
                SUM(role = 'ADMIN') AS admin
           FROM users"
    );

    $produk = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM produk')['n'] ?? 0);
    $dokumen = (int) (db_one($conn, 'SELECT COUNT(*) AS n FROM dokumen')['n'] ?? 0);

    $terbaru = db_all(
        $conn,
        "SELECT p.id_pendaftaran, p.nama_usaha, p.status, p.created_at,
                u.nama AS nama_tenant, e.nama_event, l.kode_lapak
           FROM pendaftaran p
           JOIN users u ON u.id_user = p.id_user
           JOIN events e ON e.id_event = p.id_event
           JOIN lapak l ON l.id_lapak = p.id_lapak
          ORDER BY p.created_at DESC, p.id_pendaftaran DESC
          LIMIT 5"
    );

    foreach ($terbaru as &$row) {
        $row['id_pendaftaran'] = (int) $row['id_pendaftaran'];
    }
    unset($row);

    ok([
        'role'        => 'ADMIN',
        'events'      => ['total' => total_of($eventCounts), 'per_status' => $eventCounts],
        'lapak'       => ['total' => total_of($lapakCounts), 'per_status' => $lapakCounts],
        'pendaftaran' => ['total' => total_of($pendaftaranCounts), 'per_status' => $pendaftaranCounts],
        'pembayaran'  => [
            'total'            => total_of($pembayaranCounts),
            'per_status'       => $pembayaranCounts,
            'total_pendapatan' => $pendapatan,
        ],
        'pengguna' => [
            'total'  => (int) ($pengguna['total'] ?? 0),
            'tenant' => (int) ($pengguna['tenant'] ?? 0),
            'admin'  => (int) ($pengguna['admin'] ?? 0),
        ],
        'produk'  => ['total' => $produk],
        'dokumen' => ['total' => $dokumen],
        'pendaftaran_terbaru' => $terbaru,
    ], 'Ringkasan dashboard Admin.');
}

/* ------------------------------------------------------------ Tenant */

$pendaftaranCounts = status_counts(
    db_all($conn, 'SELECT status, COUNT(*) AS n FROM pendaftaran WHERE id_user = ? GROUP BY status', [$userId]),
    'status',
    ['MENUNGGU', 'DITERIMA', 'DITOLAK', 'DIBATALKAN']
);

$pembayaranCounts = status_counts(
    db_all(
        $conn,
        'SELECT pb.status, COUNT(*) AS n
           FROM pembayaran pb
           JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
          WHERE p.id_user = ?
          GROUP BY pb.status',
        [$userId]
    ),
    'status',
    ['BELUM_BAYAR', 'MENUNGGU_VERIFIKASI', 'LUNAS', 'DITOLAK']
);

$totalDibayar = (int) (db_one(
    $conn,
    "SELECT COALESCE(SUM(pb.jumlah), 0) AS total
       FROM pembayaran pb
       JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
      WHERE p.id_user = ? AND pb.status = 'LUNAS'",
    [$userId]
)['total'] ?? 0);

$produk = (int) (db_one(
    $conn,
    'SELECT COUNT(*) AS n
       FROM produk pr
       JOIN pendaftaran p ON p.id_pendaftaran = pr.id_pendaftaran
      WHERE p.id_user = ?',
    [$userId]
)['n'] ?? 0);

$dokumen = (int) (db_one(
    $conn,
    'SELECT COUNT(*) AS n
       FROM dokumen d
       JOIN pembayaran pb ON pb.id_pembayaran = d.id_pembayaran
       JOIN pendaftaran p ON p.id_pendaftaran = pb.id_pendaftaran
      WHERE p.id_user = ?',
    [$userId]
)['n'] ?? 0);

$eventTersedia = (int) (db_one(
    $conn,
    "SELECT COUNT(*) AS n FROM events WHERE status = 'PUBLISHED'"
)['n'] ?? 0);

$lapakTersedia = (int) (db_one(
    $conn,
    "SELECT COUNT(*) AS n
       FROM lapak l
       JOIN events e ON e.id_event = l.id_event
      WHERE l.status = 'TERSEDIA' AND e.status = 'PUBLISHED'"
)['n'] ?? 0);

$terbaru = db_all(
    $conn,
    "SELECT p.id_pendaftaran, p.nama_usaha, p.status, p.created_at,
            e.nama_event, l.kode_lapak,
            (SELECT pb.status FROM pembayaran pb WHERE pb.id_pendaftaran = p.id_pendaftaran LIMIT 1) AS status_pembayaran
       FROM pendaftaran p
       JOIN events e ON e.id_event = p.id_event
       JOIN lapak l ON l.id_lapak = p.id_lapak
      WHERE p.id_user = ?
      ORDER BY p.created_at DESC, p.id_pendaftaran DESC
      LIMIT 5",
    [$userId]
);

foreach ($terbaru as &$row) {
    $row['id_pendaftaran'] = (int) $row['id_pendaftaran'];
}
unset($row);

ok([
    'role'        => 'TENANT',
    'pendaftaran' => ['total' => total_of($pendaftaranCounts), 'per_status' => $pendaftaranCounts],
    'pembayaran'  => [
        'total'         => total_of($pembayaranCounts),
        'per_status'    => $pembayaranCounts,
        'total_dibayar' => $totalDibayar,
    ],
    'produk'  => ['total' => $produk],
    'dokumen' => ['total' => $dokumen],
    'event_tersedia' => $eventTersedia,
    'lapak_tersedia' => $lapakTersedia,
    'pendaftaran_terbaru' => $terbaru,
], 'Ringkasan dashboard Tenant.');
