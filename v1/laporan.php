<?php
/**
 * GET /v1/laporan/pendaftaran — laporan pendaftaran (Admin).
 *
 * Query:
 *   ?from=YYYY-MM-DD  tanggal awal (opsional)
 *   ?to=YYYY-MM-DD    tanggal akhir (opsional)
 *   ?status=          MENUNGGU|DITERIMA|DITOLAK|DIBATALKAN (opsional)
 *   ?event_id=        filter event tertentu (opsional)
 *   ?format=json|pdf  default json
 *
 * Format PDF dibalas langsung sebagai application/pdf (bukan envelope JSON),
 * sesuai kebutuhan cetak/unduh laporan.
 */

require_once __DIR__ . '/../koneks.php';
require_once __DIR__ . '/../helpers.php';

handle_cors();
require_method(['GET']);

$user = auth_user($conn);
require_admin($user);

const LAPORAN_STATUSES = ['MENUNGGU', 'DITERIMA', 'DITOLAK', 'DIBATALKAN'];

$from = trim((string) ($_GET['from'] ?? ''));
$to = trim((string) ($_GET['to'] ?? ''));
$format = strtolower(trim((string) ($_GET['format'] ?? 'json')));
$status = strtoupper(trim((string) ($_GET['status'] ?? '')));
$eventId = isset($_GET['event_id']) && $_GET['event_id'] !== '' ? (int) $_GET['event_id'] : 0;

$errors = [];
if ($from !== '' && !valid_date($from)) {
    $errors['from'] = 'Format tanggal awal harus YYYY-MM-DD.';
}
if ($to !== '' && !valid_date($to)) {
    $errors['to'] = 'Format tanggal akhir harus YYYY-MM-DD.';
}
if ($from !== '' && $to !== '' && valid_date($from) && valid_date($to) && $to < $from) {
    $errors['to'] = 'Tanggal akhir tidak boleh sebelum tanggal awal.';
}
if ($status !== '' && !in_array($status, LAPORAN_STATUSES, true)) {
    $errors['status'] = 'Status harus MENUNGGU, DITERIMA, DITOLAK, atau DIBATALKAN.';
}
if (!in_array($format, ['json', 'pdf'], true)) {
    $errors['format'] = 'Format harus json atau pdf.';
}
if ($errors) {
    fail('Validasi gagal.', 422, $errors);
}

$where = [];
$params = [];

if ($from !== '') {
    $where[] = 'DATE(p.created_at) >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 'DATE(p.created_at) <= ?';
    $params[] = $to;
}
if ($status !== '') {
    $where[] = 'p.status = ?';
    $params[] = $status;
}
if ($eventId > 0) {
    $where[] = 'p.id_event = ?';
    $params[] = $eventId;
}

$sqlWhere = $where ? implode(' AND ', $where) : '1=1';

$rows = db_all(
    $conn,
    "SELECT p.id_pendaftaran, p.nama_usaha, p.jenis_usaha, p.status, p.created_at,
            u.nama AS nama_tenant, u.email, u.no_hp,
            e.nama_event, e.tgl_mulai, e.tgl_selesai,
            l.kode_lapak, l.blok, l.biaya_sewa,
            (SELECT pb.status FROM pembayaran pb WHERE pb.id_pendaftaran = p.id_pendaftaran LIMIT 1) AS status_pembayaran
       FROM pendaftaran p
       JOIN users u ON u.id_user = p.id_user
       JOIN events e ON e.id_event = p.id_event
       JOIN lapak l ON l.id_lapak = p.id_lapak
      WHERE " . $sqlWhere . '
      ORDER BY p.created_at ASC, p.id_pendaftaran ASC',
    $params
);

foreach ($rows as &$row) {
    $row['id_pendaftaran'] = (int) $row['id_pendaftaran'];
    $row['biaya_sewa'] = (int) $row['biaya_sewa'];
}
unset($row);

$ringkasan = array_fill_keys(LAPORAN_STATUSES, 0);
$totalBiaya = 0;
foreach ($rows as $row) {
    $ringkasan[$row['status']] = ($ringkasan[$row['status']] ?? 0) + 1;
    $totalBiaya += (int) $row['biaya_sewa'];
}

$periode = [
    'from' => $from !== '' ? $from : null,
    'to'   => $to !== '' ? $to : null,
];

if ($format === 'json') {
    ok([
        'periode'   => $periode,
        'ringkasan' => [
            'total'      => count($rows),
            'per_status' => $ringkasan,
            'total_biaya_sewa' => $totalBiaya,
        ],
        'items' => $rows,
    ], 'Laporan pendaftaran.');
}

/* ------------------------------------------------------------ PDF */

$judul = 'LAPORAN PENDAFTARAN BAZARSLOT';
$lines = [
    $judul,
    str_repeat('=', strlen($judul)),
    'Dicetak       : ' . date('d-m-Y H:i'),
    'Periode       : ' . ($from !== '' ? $from : 'awal') . ' s.d. ' . ($to !== '' ? $to : 'sekarang'),
    'Status        : ' . ($status !== '' ? $status : 'SEMUA'),
    '',
    'RINGKASAN',
    'Total pendaftaran : ' . count($rows),
    'MENUNGGU          : ' . $ringkasan['MENUNGGU'],
    'DITERIMA          : ' . $ringkasan['DITERIMA'],
    'DITOLAK           : ' . $ringkasan['DITOLAK'],
    'DIBATALKAN        : ' . $ringkasan['DIBATALKAN'],
    'Total biaya sewa  : Rp ' . number_format($totalBiaya, 0, ',', '.'),
    '',
    'DAFTAR PENDAFTARAN',
    str_repeat('-', 78),
];

$maxRows = 30;
$ditampilkan = array_slice($rows, 0, $maxRows);
foreach ($ditampilkan as $i => $row) {
    $lines[] = ($i + 1) . '. ' . $row['nama_usaha'] . ' (' . $row['nama_tenant'] . ')';
    $lines[] = '   Event  : ' . $row['nama_event'];
    $lines[] = '   Lapak  : ' . $row['kode_lapak'] . ' | Status: ' . $row['status']
        . ' | Bayar: ' . ($row['status_pembayaran'] ?? 'BELUM_BAYAR');
    $lines[] = '   Tanggal: ' . substr((string) $row['created_at'], 0, 10)
        . ' | Biaya: Rp ' . number_format((int) $row['biaya_sewa'], 0, ',', '.');
}

if (count($rows) > $maxRows) {
    $lines[] = '';
    $lines[] = '... dan ' . (count($rows) - $maxRows) . ' pendaftaran lainnya.';
    $lines[] = 'Gunakan format=json untuk data lengkap.';
}

$lines[] = '';
$lines[] = 'Dicetak otomatis oleh BazarSlot API.';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="laporan-pendaftaran-' . date('Ymd-His') . '.pdf"');
echo pdf_from_lines($lines);
exit;
