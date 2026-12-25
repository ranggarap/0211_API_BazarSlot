// Uji end-to-end BazarSlot API v2.1 (Node.js 18+, memakai fetch bawaan).
// Jalankan:  node tests/test_api.mjs
// Base URL dapat diganti:  $env:BAZARSLOT_BASE_URL = 'http://localhost:1913/0211_BazarSlot_API/v1'
// PERINGATAN: skrip mengubah/menambah data. Impor ulang sql/schema.sql + sql/seed.sql setelahnya.

const BASE = (process.env.BAZARSLOT_BASE_URL || 'http://localhost:1913/0211_BazarSlot_API/v1').replace(/\/$/, '');
let pass = 0, fail = 0;
const failures = [];

function check(name, cond, detail = '') {
  if (cond) { pass++; console.log(`[PASS] ${name}`); }
  else { fail++; failures.push(`${name} ${detail}`); console.log(`[FAIL] ${name} ${detail}`); }
}

async function api(method, path, { token, json, form, raw } = {}) {
  const headers = {};
  if (token) headers.Authorization = `Bearer ${token}`;
  let body = form ?? undefined;
  if (json !== undefined) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(json); }
  let res;
  try {
    res = await fetch(BASE + path, { method, headers, body });
  } catch (e) {
    return { status: 0, error: String(e), data: null, buf: Buffer.alloc(0), ct: '' };
  }
  const ct = res.headers.get('content-type') || '';
  const buf = Buffer.from(await res.arrayBuffer());
  let data = null;
  if (!raw) { try { data = JSON.parse(buf.toString('utf8')); } catch { data = null; } }
  return { status: res.status, data, buf, ct };
}

function fd(obj) {
  const f = new FormData();
  for (const [k, v] of Object.entries(obj)) {
    if (v === undefined || v === null) continue;
    if (typeof v === 'object' && v.buf) f.append(k, new Blob([v.buf], { type: v.type }), v.name);
    else f.append(k, String(v));
  }
  return f;
}

const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const pdf = Buffer.from(`%PDF-1.4
1 0 obj
<< /Type /Catalog /Pages 2 0 R >>
endobj
2 0 obj
<< /Type /Pages /Kids [3 0 R] /Count 1 >>
endobj
3 0 obj
<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>
endobj
xref
0 4
0000000000 65535 f 
0000000009 00000 n 
0000000058 00000 n 
0000000115 00000 n 
trailer
<< /Size 4 /Root 1 0 R >>
startxref
183
%%EOF
`, 'latin1');
const fPng = { buf: png, type: 'image/png', name: 'gambar.png' };
const fPdf = { buf: pdf, type: 'application/pdf', name: 'berkas.pdf' };
const ts = Date.now();

/* ---------------------------------------------------------------- health & auth */
const health = await api('GET', '/health');
check('health 200 database ok', health.status === 200 && health.data?.data?.database === 'ok', JSON.stringify(health.data));

const adminLogin = await api('POST', '/auth/login', { json: { email: 'admin@bazarslot.id', password: 'Admin#12345' } });
check('login admin 200', adminLogin.status === 200 && !!adminLogin.data?.data?.access_token, `status=${adminLogin.status}`);
const admin = adminLogin.data?.data?.access_token;

const tenantLogin = await api('POST', '/auth/login', { json: { email: 'tenant@bazarslot.id', password: 'Tenant#12345' } });
check('login tenant 200', tenantLogin.status === 200 && !!tenantLogin.data?.data?.access_token, `status=${tenantLogin.status}`);
const tenant = tenantLogin.data?.data?.access_token;
const tenantRefresh = tenantLogin.data?.data?.refresh_token;
const adminId = adminLogin.data?.data?.user?.id;
const tenantId = tenantLogin.data?.data?.user?.id;

const wrongLogin = await api('POST', '/auth/login', { json: { email: 'tenant@bazarslot.id', password: 'salah' } });
check('login password salah 401', wrongLogin.status === 401, `status=${wrongLogin.status}`);
const invalidLogin = await api('POST', '/auth/login', { json: { email: 'bukan-email', password: '' } });
check('login validasi 422', invalidLogin.status === 422, `status=${invalidLogin.status}`);

const meAdmin = await api('GET', '/auth/me', { token: admin });
check('me admin 200 role ADMIN', meAdmin.status === 200 && meAdmin.data?.data?.role === 'ADMIN' && meAdmin.data?.data?.id === adminId);
const meTenant = await api('GET', '/auth/me', { token: tenant });
check('me tenant 200 role TENANT', meTenant.status === 200 && meTenant.data?.data?.role === 'TENANT');
const noToken = await api('GET', '/auth/me');
check('me tanpa token 401', noToken.status === 401, `status=${noToken.status}`);

const refreshRes = await api('POST', '/auth/refresh', { json: { refresh_token: tenantRefresh } });
check('refresh tenant 200 access_token baru', refreshRes.status === 200 && !!refreshRes.data?.data?.access_token, `status=${refreshRes.status}`);

/* ---------------------------------------------------------------- register */
const emailA = `uji_${ts}@bazarslot.id`;
const regMissing = await api('POST', '/auth/register', { json: { nama: 'Tanpa HP', email: `nohp_${ts}@bazarslot.id`, password: 'Rahasia#123', nama_usaha: 'Usaha' } });
check('register tanpa no_hp 422', regMissing.status === 422 && !!regMissing.data?.errors?.no_hp, `status=${regMissing.status} ${JSON.stringify(regMissing.data)}`);
const regA = await api('POST', '/auth/register', { json: { nama: 'Tenant Uji A', email: emailA, password: 'Rahasia#123', no_hp: '081234567890', nama_usaha: 'Usaha Uji A' } });
check('register tenant baru 201', regA.status === 201 && regA.data?.data?.email === emailA, `status=${regA.status} ${JSON.stringify(regA.data)}`);
const userAId = regA.data?.data?.id;
const regDup = await api('POST', '/auth/register', { json: { nama: 'Duplikat', email: emailA, password: 'Rahasia#123', no_hp: '081234567890', nama_usaha: 'Usaha' } });
check('register email duplikat 409', regDup.status === 409, `status=${regDup.status}`);
const regBadEmail = await api('POST', '/auth/register', { json: { nama: 'Bad', email: 'bukan-email', password: '123', no_hp: '', nama_usaha: '' } });
check('register validasi 422', regBadEmail.status === 422 && regBadEmail.data?.errors?.email, `status=${regBadEmail.status}`);

const loginA = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login tenant baru 200', loginA.status === 200 && !!loginA.data?.data?.access_token, `status=${loginA.status}`);
let tenantA = loginA.data?.data?.access_token;
const tenantARefresh = loginA.data?.data?.refresh_token;

/* ---------------------------------------------------------------- events */
const evAdmin = await api('GET', '/events', { token: admin });
check('events admin 200 total 2', evAdmin.status === 200 && evAdmin.data?.meta?.total === 2, `total=${evAdmin.data?.meta?.total}`);
const evTenant = await api('GET', '/events', { token: tenant });
check('events tenant hanya PUBLISHED (1)', evTenant.status === 200 && evTenant.data?.meta?.total === 1, `total=${evTenant.data?.meta?.total}`);
const evDraft = await api('GET', '/events/2', { token: tenant });
check('tenant buka event DRAFT 404', evDraft.status === 404, `status=${evDraft.status}`);
const evTenantStatusDraft = await api('GET', '/events?status=DRAFT', { token: tenant });
check('tenant filter status DRAFT 403', evTenantStatusDraft.status === 403, `status=${evTenantStatusDraft.status}`);

const evCreate = await api('POST', '/events', {
  token: admin,
  form: fd({
    nama_event: 'Event Uji Otomatis', deskripsi: 'Deskripsi uji', tgl_mulai: '2027-03-01', tgl_selesai: '2027-03-03',
    lokasi: 'Gedung Uji', kuota: '20', biaya_sewa: '50000', status: 'DRAFT', banner: fPng,
  }),
});
check('admin buat event multipart + banner 201', evCreate.status === 201 && !!evCreate.data?.data?.banner_url, `status=${evCreate.status} ${JSON.stringify(evCreate.data)}`);
const newEventId = evCreate.data?.data?.id_event;
const origBanner = evCreate.data?.data?.banner_url;

const evCreateTenant = await api('POST', '/events', { token: tenant, form: fd({ nama_event: 'X', tgl_mulai: '2027-03-01', tgl_selesai: '2027-03-03', lokasi: 'X', kuota: '1' }) });
check('tenant buat event 403', evCreateTenant.status === 403, `status=${evCreateTenant.status}`);
const evBad = await api('POST', '/events', { token: admin, form: fd({ nama_event: '', tgl_mulai: '2027-13-40', tgl_selesai: '2027-03-03', lokasi: '', kuota: '0' }) });
check('event validasi 422', evBad.status === 422 && evBad.data?.errors?.nama_event, `status=${evBad.status}`);

const evUpdate = await api('POST', `/events/${newEventId}`, {
  token: admin,
  form: fd({ _method: 'PUT', nama_event: 'Event Uji Diubah', deskripsi: 'Baru', tgl_mulai: '2027-03-01', tgl_selesai: '2027-03-05', lokasi: 'Gedung Baru', kuota: '25', biaya_sewa: '60000', status: 'DRAFT' }),
});
check('admin ubah event via POST _method=PUT 200 (banner tetap)', evUpdate.status === 200 && evUpdate.data?.data?.nama_event === 'Event Uji Diubah' && evUpdate.data?.data?.banner_url === origBanner, `status=${evUpdate.status} ${JSON.stringify(evUpdate.data?.data)}`);

const evPatch = await api('PATCH', `/events/${newEventId}/status`, { token: admin, json: { status: 'PUBLISHED' } });
check('patch status event PUBLISHED 200', evPatch.status === 200 && evPatch.data?.data?.status === 'PUBLISHED', `status=${evPatch.status}`);
const evPatchBad = await api('PATCH', `/events/${newEventId}/status`, { token: admin, json: { status: 'LAIN' } });
check('patch status event tidak valid 422', evPatchBad.status === 422, `status=${evPatchBad.status}`);
const evDeleteTenant = await api('DELETE', `/events/${newEventId}`, { token: tenant });
check('tenant hapus event 403', evDeleteTenant.status === 403, `status=${evDeleteTenant.status}`);
const evDelete = await api('DELETE', `/events/${newEventId}`, { token: admin });
check('admin hapus event 204', evDelete.status === 204, `status=${evDelete.status}`);

const evDetail = await api('GET', '/events/1', { token: tenant });
check('detail event 1 tenant 200 + jumlah_lapak', evDetail.status === 200 && typeof evDetail.data?.data?.jumlah_lapak === 'number' && typeof evDetail.data?.data?.jumlah_lapak_tersedia === 'number');
const origEventLokasi = evDetail.data?.data?.lokasi;
const evTanggal = await api('GET', '/events?tanggal=2026-01-01', { token: tenant });
check('filter tanggal event valid 200', evTanggal.status === 200, `status=${evTanggal.status}`);
const evLapak = await api('GET', '/events/1/lapak', { token: tenant });
check('lapak event 1 ada 10', evLapak.status === 200 && evLapak.data?.data?.length === 10, `len=${evLapak.data?.data?.length}`);

/* ---------------------------------------------------------------- lapak */
const peta = await api('GET', '/lapak/peta?event_id=1', { token: tenant });
const blokList = (peta.data?.data?.peta || []).map((b) => b.blok).join(',');
check('peta lapak blok A,B', peta.status === 200 && blokList === 'A,B' && peta.data?.data?.peta?.[0]?.lapak?.length === 5, `blok=${blokList} ${JSON.stringify(peta.data)}`);

const lapakCreate = await api('POST', '/lapak', {
  token: admin,
  form: fd({ id_event: '1', kode_lapak: 'Z99', blok: 'Z', ukuran: '2x2 m', biaya_sewa: '150000', fasilitas: 'Meja', status: 'TERSEDIA', gambar: fPng }),
});
check('admin buat lapak multipart + gambar 201', lapakCreate.status === 201 && !!lapakCreate.data?.data?.gambar_url, `status=${lapakCreate.status} ${JSON.stringify(lapakCreate.data)}`);
const newLapakId = lapakCreate.data?.data?.id_lapak;
const lapakDup = await api('POST', '/lapak', { token: admin, form: fd({ id_event: '1', kode_lapak: 'Z99', blok: 'Z', ukuran: '2x2 m', biaya_sewa: '100000', status: 'TERSEDIA' }) });
check('lapak duplikat 409', lapakDup.status === 409, `status=${lapakDup.status}`);
const lapakCreateTenant = await api('POST', '/lapak', { token: tenant, form: fd({ id_event: '1', kode_lapak: 'Y01', blok: 'Y', ukuran: '2x2', biaya_sewa: '1000' }) });
check('tenant buat lapak 403', lapakCreateTenant.status === 403, `status=${lapakCreateTenant.status}`);

const lapakUpdate = await api('POST', `/lapak/${newLapakId}`, {
  token: admin,
  form: fd({ _method: 'PUT', id_event: '1', kode_lapak: 'Z99', blok: 'Z', ukuran: '2x3 m', biaya_sewa: '175000', fasilitas: 'Meja + Kursi', status: 'TERSEDIA' }),
});
check('admin ubah lapak via POST _method=PUT 200', lapakUpdate.status === 200 && lapakUpdate.data?.data?.biaya_sewa === 175000 && lapakUpdate.data?.data?.gambar_url === lapakCreate.data?.data?.gambar_url, `status=${lapakUpdate.status} ${JSON.stringify(lapakUpdate.data?.data)}`);
const lapakStatus = await api('PATCH', `/lapak/${newLapakId}/status`, { token: admin, json: { status: 'DIPESAN' } });
check('patch status lapak DIPESAN 200', lapakStatus.status === 200 && lapakStatus.data?.data?.status === 'DIPESAN', `status=${lapakStatus.status} ${JSON.stringify(lapakStatus.data)}`);
const lapakStatusBad = await api('PATCH', `/lapak/${newLapakId}/status`, { token: admin, json: { status: 'DIBAYAR' } });
check('patch status manual ke DIBAYAR ditolak 422', lapakStatusBad.status === 422, `status=${lapakStatusBad.status}`);
const lapakStatusBack = await api('PATCH', `/lapak/${newLapakId}/status`, { token: admin, json: { status: 'TERSEDIA' } });
check('patch status lapak kembali TERSEDIA 200', lapakStatusBack.status === 200 && lapakStatusBack.data?.data?.status === 'TERSEDIA', `status=${lapakStatusBack.status}`);
const lapakDelete = await api('DELETE', `/lapak/${newLapakId}`, { token: admin });
check('admin hapus lapak 204', lapakDelete.status === 204, `status=${lapakDelete.status}`);

/* ---------------------------------------------------------------- pendaftaran */
const daftar1 = await api('POST', '/pendaftaran', {
  token: tenant,
  form: fd({ id_event: '1', id_lapak: '1', nama_usaha: 'Usaha Uji', jenis_usaha: 'Kuliner', deskripsi: 'Jualan makanan', dokumen: fPdf }),
});
check('tenant daftar lapak 1 201 + dokumen_url', daftar1.status === 201 && daftar1.data?.data?.status === 'MENUNGGU' && !!daftar1.data?.data?.dokumen_url, `status=${daftar1.status} ${JSON.stringify(daftar1.data)}`);
const idP1 = daftar1.data?.data?.id_pendaftaran;
const lapak1After1 = await api('GET', '/lapak/1', { token: admin });
check('lapak 1 jadi DIPESAN', lapak1After1.data?.data?.status === 'DIPESAN', `status=${lapak1After1.data?.data?.status}`);

const dokPendaftaran = await api('GET', `/pendaftaran/${idP1}/dokumen`, { token: tenant, raw: true });
check('unduh dokumen pendaftaran (pemilik) 200 pdf', dokPendaftaran.status === 200 && dokPendaftaran.ct.includes('pdf') && dokPendaftaran.buf.subarray(0, 5).toString() === '%PDF-', `status=${dokPendaftaran.status} ct=${dokPendaftaran.ct}`);
const dokPendaftaranA = await api('GET', `/pendaftaran/${idP1}/dokumen`, { token: tenantA, raw: true });
check('dokumen pendaftaran tenant lain 403', dokPendaftaranA.status === 403, `status=${dokPendaftaranA.status}`);

const daftarDup = await api('POST', '/pendaftaran', { token: tenant, form: fd({ id_event: '1', id_lapak: '2', nama_usaha: 'Usaha Uji', jenis_usaha: 'Kuliner' }) });
check('daftar kedua saat masih aktif 409', daftarDup.status === 409, `status=${daftarDup.status}`);
const daftarAdmin = await api('POST', '/pendaftaran', { token: admin, form: fd({ id_event: '1', id_lapak: '2', nama_usaha: 'X', jenis_usaha: 'Y' }) });
check('admin daftar 403', daftarAdmin.status === 403, `status=${daftarAdmin.status}`);
const daftarTenantA = await api('POST', '/pendaftaran', { token: tenantA, form: fd({ id_event: '1', id_lapak: '2', nama_usaha: 'Usaha A', jenis_usaha: 'Kriya' }) });
check('tenant A daftar lapak 2 201', daftarTenantA.status === 201, `status=${daftarTenantA.status}`);
const idPA = daftarTenantA.data?.data?.id_pendaftaran;

const daftarUpdate = await api('POST', `/pendaftaran/${idP1}`, {
  token: tenant,
  form: fd({ _method: 'PUT', nama_usaha: 'Usaha Uji Diubah', jenis_usaha: 'Kuliner', deskripsi: 'Deskripsi baru' }),
});
check('tenant ubah pendaftaran via POST _method=PUT 200', daftarUpdate.status === 200 && daftarUpdate.data?.data?.nama_usaha === 'Usaha Uji Diubah' && !!daftarUpdate.data?.data?.dokumen_url, `status=${daftarUpdate.status} ${JSON.stringify(daftarUpdate.data?.data)}`);

const tolakNoReason = await api('PATCH', `/pendaftaran/${idP1}/verifikasi`, { token: admin, json: { status: 'DITOLAK', catatan_admin: '' } });
check('verifikasi DITOLAK tanpa alasan 422', tolakNoReason.status === 422 && !!tolakNoReason.data?.errors?.catatan_admin, `status=${tolakNoReason.status}`);
const verifTenant = await api('PATCH', `/pendaftaran/${idP1}/verifikasi`, { token: tenant, json: { status: 'DITERIMA' } });
check('tenant verifikasi pendaftaran 403', verifTenant.status === 403, `status=${verifTenant.status}`);
const tolak = await api('PATCH', `/pendaftaran/${idP1}/verifikasi`, { token: admin, json: { status: 'DITOLAK', catatan_admin: 'Berkas kurang jelas' } });
check('verifikasi DITOLAK + alasan 200', tolak.status === 200 && tolak.data?.data?.status === 'DITOLAK' && tolak.data?.data?.catatan_admin === 'Berkas kurang jelas', `status=${tolak.status}`);
const lapak1AfterTolak = await api('GET', '/lapak/1', { token: admin });
check('lapak 1 kembali TERSEDIA setelah ditolak', lapak1AfterTolak.data?.data?.status === 'TERSEDIA', `status=${lapak1AfterTolak.data?.data?.status}`);

const daftar2 = await api('POST', '/pendaftaran', { token: tenant, form: fd({ id_event: '1', id_lapak: '1', nama_usaha: 'Usaha Uji Diubah', jenis_usaha: 'Kuliner', deskripsi: 'Daftar ulang', dokumen: fPdf }) });
check('tenant daftar ulang lapak 1 201', daftar2.status === 201, `status=${daftar2.status} ${JSON.stringify(daftar2.data)}`);
const idP2 = daftar2.data?.data?.id_pendaftaran;

/* ---------------------------------------------------------------- qris (disiapkan sebelum tagihan dibuat agar kode QRIS aktif tersalin) */
const qrisTenant = await api('GET', '/qris', { token: tenant });
check('tenant akses qris 403', qrisTenant.status === 403, `status=${qrisTenant.status}`);
const qrisGet0 = await api('GET', '/qris', { token: admin });
check('admin GET qris 200', qrisGet0.status === 200, `status=${qrisGet0.status} ${JSON.stringify(qrisGet0.data)}`);
const qrisUpload = await api('POST', '/qris', { token: admin, form: fd({ kode_qris: 'QRIS-UJI-001', gambar: fPng }) });
check('admin unggah qris 200/201', [200, 201].includes(qrisUpload.status) && qrisUpload.data?.data?.kode_qris === 'QRIS-UJI-001' && !!qrisUpload.data?.data?.gambar_url, `status=${qrisUpload.status} ${JSON.stringify(qrisUpload.data)}`);
const qrisGet1 = await api('GET', '/qris', { token: admin });
check('admin GET qris aktif QRIS-UJI-001', qrisGet1.status === 200 && qrisGet1.data?.data?.kode_qris === 'QRIS-UJI-001' && Number(qrisGet1.data?.data?.aktif) === 1, `data=${JSON.stringify(qrisGet1.data?.data)}`);
const qrisUploadTenant = await api('POST', '/qris', { token: tenant, form: fd({ kode_qris: 'X', gambar: fPng }) });
check('tenant unggah qris 403', qrisUploadTenant.status === 403, `status=${qrisUploadTenant.status}`);

const verif = await api('PATCH', `/pendaftaran/${idP2}/verifikasi`, { token: admin, json: { status: 'DITERIMA', catatan_admin: 'Lengkap' } });
const idPay = verif.data?.data?.id_pembayaran;
check('verifikasi DITERIMA 200 + auto pembayaran BELUM_BAYAR', verif.status === 200 && verif.data?.data?.status === 'DITERIMA' && verif.data?.data?.status_pembayaran === 'BELUM_BAYAR' && !!idPay, `status=${verif.status} ${JSON.stringify(verif.data?.data)}`);
const verifAgain = await api('PATCH', `/pendaftaran/${idP2}/verifikasi`, { token: admin, json: { status: 'DITERIMA' } });
check('verifikasi ulang 409', verifAgain.status === 409, `status=${verifAgain.status}`);
const lapak1AfterTerima = await api('GET', '/lapak/1', { token: admin });
check('lapak 1 DIPESAN setelah diterima', lapak1AfterTerima.data?.data?.status === 'DIPESAN', `status=${lapak1AfterTerima.data?.data?.status}`);
const hapusDiterima = await api('DELETE', `/pendaftaran/${idP2}`, { token: tenant });
check('hapus pendaftaran DITERIMA 409', hapusDiterima.status === 409, `status=${hapusDiterima.status}`);
const detailP2A = await api('GET', `/pendaftaran/${idP2}`, { token: tenantA });
check('tenant A lihat pendaftaran tenant lain 403', detailP2A.status === 403, `status=${detailP2A.status}`);

const hapusBatal = await api('DELETE', `/pendaftaran/${idPA}`, { token: tenantA });
check('tenant A batalkan pendaftaran MENUNGGU 204', hapusBatal.status === 204, `status=${hapusBatal.status}`);
const lapak2AfterBatal = await api('GET', '/lapak/2', { token: admin });
check('lapak 2 kembali TERSEDIA setelah dibatalkan', lapak2AfterBatal.data?.data?.status === 'TERSEDIA', `status=${lapak2AfterBatal.data?.data?.status}`);

const listPendaftaran = await api('GET', '/pendaftaran?status=DITERIMA', { token: admin });
check('daftar pendaftaran filter DITERIMA >= 1', listPendaftaran.status === 200 && listPendaftaran.data?.meta?.total >= 1, `total=${listPendaftaran.data?.meta?.total}`);
const listPendaftaranTenant = await api('GET', '/pendaftaran', { token: tenantA });
check('daftar pendaftaran tenant A kosong setelah batal', listPendaftaranTenant.status === 200 && listPendaftaranTenant.data?.meta?.total === 0, `total=${listPendaftaranTenant.data?.meta?.total}`);

/* ---------------------------------------------------------------- pembayaran */
const payDetail = await api('GET', `/pembayaran/${idPay}`, { token: tenant });
check('detail pembayaran tenant 200 BELUM_BAYAR', payDetail.status === 200 && payDetail.data?.data?.status === 'BELUM_BAYAR' && payDetail.data?.data?.jumlah > 0, `status=${payDetail.status} ${JSON.stringify(payDetail.data?.data)}`);
const payDetailA = await api('GET', `/pembayaran/${idPay}`, { token: tenantA });
check('tenant A lihat pembayaran tenant lain 403', payDetailA.status === 403, `status=${payDetailA.status}`);

const qrisPay = await api('GET', `/pembayaran/${idPay}/qris`, { token: tenant });
const qd = qrisPay.data?.data || {};
check('qris pembayaran: salin kode QRIS aktif + instruksi[]', qrisPay.status === 200 && qd.kode_qris === 'QRIS-UJI-001' && Array.isArray(qd.instruksi) && qd.instruksi.length === 4 && !!qd.gambar_url && qd.gambar_url === qd.qris_gambar_url, `status=${qrisPay.status} ${JSON.stringify(qd)}`);
if (qd.gambar_url) {
  const imgRes = await fetch(qd.gambar_url);
  const imgBuf = Buffer.from(await imgRes.arrayBuffer());
  check('gambar qris dapat diakses publik 200 image/png', imgRes.status === 200 && (imgRes.headers.get('content-type') || '').includes('image/png') && imgBuf.length === png.length, `status=${imgRes.status} ct=${imgRes.headers.get('content-type')}`);
}

const uploadBukti1 = await api('POST', `/pembayaran/${idPay}/bukti`, { token: tenant, form: fd({ bukti: fPng }) });
check('tenant unggah bukti PNG 200 MENUNGGU_VERIFIKASI', uploadBukti1.status === 200 && uploadBukti1.data?.data?.status === 'MENUNGGU_VERIFIKASI' && !!uploadBukti1.data?.data?.bukti_bayar_url, `status=${uploadBukti1.status} ${JSON.stringify(uploadBukti1.data)}`);
const uploadAdmin = await api('POST', `/pembayaran/${idPay}/bukti`, { token: admin, form: fd({ bukti: fPng }) });
check('admin unggah bukti 403', uploadAdmin.status === 403, `status=${uploadAdmin.status}`);
const verifPayTenant = await api('PATCH', `/pembayaran/${idPay}/verifikasi`, { token: tenant, json: { status: 'LUNAS' } });
check('tenant verifikasi pembayaran 403', verifPayTenant.status === 403, `status=${verifPayTenant.status}`);

const tolakPay = await api('PATCH', `/pembayaran/${idPay}/verifikasi`, { token: admin, json: { status: 'DITOLAK' } });
check('admin tolak bukti 200 DITOLAK', tolakPay.status === 200 && tolakPay.data?.data?.status === 'DITOLAK', `status=${tolakPay.status} ${JSON.stringify(tolakPay.data)}`);
const lapak1AfterTolakPay = await api('GET', '/lapak/1', { token: admin });
check('lapak 1 tetap DIPESAN setelah tolak bayar', lapak1AfterTolakPay.data?.data?.status === 'DIPESAN', `status=${lapak1AfterTolakPay.data?.data?.status}`);

const uploadBukti2 = await api('POST', `/pembayaran/${idPay}/bukti`, { token: tenant, form: fd({ bukti: fPdf }) });
check('tenant unggah ulang bukti PDF 200 MENUNGGU_VERIFIKASI', uploadBukti2.status === 200 && uploadBukti2.data?.data?.status === 'MENUNGGU_VERIFIKASI', `status=${uploadBukti2.status}`);

const lunas = await api('PATCH', `/pembayaran/${idPay}/verifikasi`, { token: admin, json: { status: 'LUNAS' } });
check('admin verifikasi LUNAS 200 + verified_at', lunas.status === 200 && lunas.data?.data?.status === 'LUNAS' && !!lunas.data?.data?.verified_at, `status=${lunas.status}`);
const lapak1Lunas = await api('GET', '/lapak/1', { token: admin });
check('lapak 1 jadi DIBAYAR', lapak1Lunas.data?.data?.status === 'DIBAYAR', `status=${lapak1Lunas.data?.data?.status}`);
const uploadAfterLunas = await api('POST', `/pembayaran/${idPay}/bukti`, { token: tenant, form: fd({ bukti: fPng }) });
check('unggah bukti setelah LUNAS 409', uploadAfterLunas.status === 409, `status=${uploadAfterLunas.status}`);

const buktiTenant = await api('GET', `/pembayaran/${idPay}/bukti`, { token: tenant, raw: true });
check('unduh bukti (pemilik) 200 pdf', buktiTenant.status === 200 && buktiTenant.ct.includes('pdf') && buktiTenant.buf.subarray(0, 5).toString() === '%PDF-', `status=${buktiTenant.status} ct=${buktiTenant.ct}`);
const buktiAdmin = await api('GET', `/pembayaran/${idPay}/bukti`, { token: admin, raw: true });
check('unduh bukti (admin) 200', buktiAdmin.status === 200 && buktiAdmin.buf.length > 10, `status=${buktiAdmin.status}`);
const buktiA = await api('GET', `/pembayaran/${idPay}/bukti`, { token: tenantA, raw: true });
check('unduh bukti tenant lain 403', buktiA.status === 403, `status=${buktiA.status}`);

const listBayar = await api('GET', '/pembayaran?status=LUNAS', { token: tenant });
check('daftar pembayaran tenant status LUNAS >= 1', listBayar.status === 200 && listBayar.data?.meta?.total >= 1, `total=${listBayar.data?.meta?.total}`);
const listBayarAdmin = await api('GET', '/pembayaran', { token: admin });
check('daftar pembayaran admin 200', listBayarAdmin.status === 200 && listBayarAdmin.data?.meta?.total >= 1, `total=${listBayarAdmin.data?.meta?.total}`);
const hapusPayLunas = await api('DELETE', `/pembayaran/${idPay}`, { token: admin });
check('hapus pembayaran LUNAS 409', hapusPayLunas.status === 409, `status=${hapusPayLunas.status}`);

/* ---------------------------------------------------------------- produk */
const produkCreate = await api('POST', '/produk', {
  token: tenant,
  form: fd({ id_pendaftaran: String(idP2), nama_produk: 'Es Teh Uji', kategori: 'Minuman', harga: '5000', stok: '20', deskripsi: 'Manis dingin', gambar: fPng }),
});
check('tenant tambah produk multipart 201 + gambar_url', produkCreate.status === 201 && !!produkCreate.data?.data?.gambar_url, `status=${produkCreate.status} ${JSON.stringify(produkCreate.data)}`);
const idProduk = produkCreate.data?.data?.id_produk;

const produkUpdate = await api('POST', `/produk/${idProduk}`, { token: tenant, form: fd({ _method: 'PUT', nama_produk: 'Es Teh Uji', kategori: 'Minuman', harga: '6000', stok: '15', deskripsi: 'Manis dingin' }) });
check('tenant ubah produk via POST _method=PUT 200', produkUpdate.status === 200 && produkUpdate.data?.data?.harga === 6000 && produkUpdate.data?.data?.stok === 15, `status=${produkUpdate.status} ${JSON.stringify(produkUpdate.data)}`);

const produkList = await api('GET', `/produk?pendaftaran_id=${idP2}`, { token: tenant });
check('daftar produk tenant 200 >= 1', produkList.status === 200 && produkList.data?.meta?.total >= 1, `total=${produkList.data?.meta?.total}`);
const produkListAdmin = await api('GET', '/produk', { token: admin });
check('daftar produk admin 200', produkListAdmin.status === 200 && produkListAdmin.data?.meta?.total >= 1, `total=${produkListAdmin.data?.meta?.total}`);
const produkCreateAdmin = await api('POST', '/produk', { token: admin, form: fd({ id_pendaftaran: String(idP2), nama_produk: 'Admin', kategori: 'X', harga: '1', stok: '1' }) });
check('admin tambah produk 403', produkCreateAdmin.status === 403, `status=${produkCreateAdmin.status}`);
const produkUpdateAdmin = await api('POST', `/produk/${idProduk}`, { token: admin, form: fd({ _method: 'PUT', nama_produk: 'Admin', harga: '1' }) });
check('admin ubah produk 403', produkUpdateAdmin.status === 403, `status=${produkUpdateAdmin.status}`);
const produkDeleteAdmin = await api('DELETE', `/produk/${idProduk}`, { token: admin });
check('admin hapus produk 403', produkDeleteAdmin.status === 403, `status=${produkDeleteAdmin.status}`);
const produkDeleteOther = await api('DELETE', `/produk/${idProduk}`, { token: tenantA });
check('tenant lain hapus produk 403', produkDeleteOther.status === 403, `status=${produkDeleteOther.status}`);
const produkCreateOther = await api('POST', '/produk', { token: tenantA, form: fd({ id_pendaftaran: String(idP2), nama_produk: 'Bukan Milik', kategori: 'X', harga: '1', stok: '1' }) });
check('tenant lain tambah produk pada pendaftaran orang 403/404', [403, 404].includes(produkCreateOther.status), `status=${produkCreateOther.status}`);

/* ---------------------------------------------------------------- dokumen */
const genAdmin = await api('POST', '/dokumen/generate', { token: admin, json: { id_pembayaran: idPay } });
check('admin generate dokumen 403', genAdmin.status === 403, `status=${genAdmin.status}`);
const gen = await api('POST', '/dokumen/generate', { token: tenant, json: { id_pembayaran: idPay } });
check('tenant generate dokumen 201 ASLI + nomor', gen.status === 201 && gen.data?.data?.jenis === 'ASLI' && !!gen.data?.data?.nomor_dokumen, `status=${gen.status} ${JSON.stringify(gen.data)}`);
const idDok = gen.data?.data?.id_dokumen;
const nomorDok = gen.data?.data?.nomor_dokumen;
const genAgain = await api('POST', '/dokumen/generate', { token: tenant, json: { id_pembayaran: idPay } });
check('generate ulang dokumen yang sama 409', genAgain.status === 409, `status=${genAgain.status}`);

const dokDetail = await api('GET', `/dokumen/${idDok}`, { token: tenant });
const d = dokDetail.data?.data || {};
check('detail dokumen 200 + field lengkap', dokDetail.status === 200 && d.status_pembayaran === 'LUNAS' && d.kode_qris === 'QRIS-UJI-001' && !!d.nama_tenant && !!d.nama_event && !!d.kode_lapak && !!d.tgl_bayar && !!d.verified_at, `status=${dokDetail.status} keys=${Object.keys(d).join(',')}`);

const pdfTenant = await api('GET', `/dokumen/${idDok}/pdf`, { token: tenant, raw: true });
check('unduh PDF dokumen (tenant) 200 %PDF + judul', pdfTenant.status === 200 && pdfTenant.ct.includes('pdf') && pdfTenant.buf.subarray(0, 5).toString() === '%PDF-' && pdfTenant.buf.toString('latin1').includes('BUKTI PEMBAYARAN & SURAT IZIN BERJUALAN'), `status=${pdfTenant.status} ct=${pdfTenant.ct}`);
const pdfAdmin = await api('GET', `/dokumen/${idDok}/pdf`, { token: admin, raw: true });
check('unduh PDF dokumen (admin) 200', pdfAdmin.status === 200 && pdfAdmin.buf.subarray(0, 5).toString() === '%PDF-', `status=${pdfAdmin.status}`);
const pdfA = await api('GET', `/dokumen/${idDok}/pdf`, { token: tenantA, raw: true });
check('unduh PDF dokumen tenant lain 403', pdfA.status === 403, `status=${pdfA.status}`);

const dokListTenant = await api('GET', '/dokumen', { token: tenant });
check('daftar dokumen tenant >= 1', dokListTenant.status === 200 && dokListTenant.data?.meta?.total >= 1, `total=${dokListTenant.data?.meta?.total}`);
const dokListAdmin = await api('GET', '/dokumen?jenis=ASLI', { token: admin });
check('daftar dokumen admin filter ASLI >= 1', dokListAdmin.status === 200 && dokListAdmin.data?.meta?.total >= 1, `total=${dokListAdmin.data?.meta?.total}`);
const dokListA = await api('GET', '/dokumen', { token: tenantA });
check('daftar dokumen tenant A kosong', dokListA.status === 200 && dokListA.data?.meta?.total === 0, `total=${dokListA.data?.meta?.total}`);

const dokUpload = await api('POST', `/dokumen/${idDok}/berkas`, { token: tenant, form: fd({ pdf: fPdf }) });
check('tenant unggah salinan PDF 200', dokUpload.status === 200 && dokUpload.data?.data?.id_dokumen === idDok, `status=${dokUpload.status} ${JSON.stringify(dokUpload.data)}`);
const dokUploadAdmin = await api('POST', `/dokumen/${idDok}/berkas`, { token: admin, form: fd({ pdf: fPdf }) });
check('admin unggah salinan PDF 403', dokUploadAdmin.status === 403, `status=${dokUploadAdmin.status}`);

const reissueSame = await api('PUT', `/dokumen/${idDok}`, { token: tenant, json: {} });
check('terbit ulang data tetap 409', reissueSame.status === 409, `status=${reissueSame.status} ${JSON.stringify(reissueSame.data)}`);

// Admin ubah lokasi event 1 agar data sumber dokumen berubah.
const evChange = await api('POST', '/events/1', { token: admin, form: fd({ _method: 'PUT', lokasi: 'Lokasi Berubah Untuk Uji' }) });
check('admin ubah lokasi event 1 (ubah data sumber) 200', evChange.status === 200 && evChange.data?.data?.lokasi === 'Lokasi Berubah Untuk Uji', `status=${evChange.status} ${JSON.stringify(evChange.data)}`);
const reissue = await api('PUT', `/dokumen/${idDok}`, { token: tenant, json: {} });
check('terbit ulang setelah data berubah 200 TERBIT_ULANG nomor tetap', reissue.status === 200 && reissue.data?.data?.jenis === 'TERBIT_ULANG' && reissue.data?.data?.nomor_dokumen === nomorDok, `status=${reissue.status} ${JSON.stringify(reissue.data)}`);
const dokUploadAfterReissue = await api('POST', `/dokumen/${idDok}/berkas`, { token: tenant, form: fd({ pdf: fPdf }) });
check('unggah salinan setelah terbit ulang 200', dokUploadAfterReissue.status === 200, `status=${dokUploadAfterReissue.status}`);
const reissueAdmin = await api('PUT', `/dokumen/${idDok}`, { token: admin, json: {} });
check('admin terbit ulang dokumen 403', reissueAdmin.status === 403, `status=${reissueAdmin.status}`);
const dokDeleteA = await api('DELETE', `/dokumen/${idDok}`, { token: tenantA });
check('tenant lain hapus dokumen 403', dokDeleteA.status === 403, `status=${dokDeleteA.status}`);

// Kembalikan lokasi event 1.
const evRestore = await api('POST', '/events/1', { token: admin, form: fd({ _method: 'PUT', lokasi: origEventLokasi }) });
check('kembalikan lokasi event 1 200', evRestore.status === 200 && evRestore.data?.data?.lokasi === origEventLokasi, `status=${evRestore.status}`);

/* ---------------------------------------------------------------- dashboard */
const dashAdmin = await api('GET', '/dashboard/summary', { token: admin });
const da = dashAdmin.data?.data || {};
check('dashboard admin 200 struktur lengkap', dashAdmin.status === 200 && da.role === 'ADMIN' && !!da.events?.per_status && !!da.lapak?.per_status && !!da.pendaftaran?.per_status && !!da.pembayaran?.per_status && typeof da.pengguna?.total === 'number' && typeof da.produk?.total === 'number' && typeof da.dokumen?.total === 'number' && Array.isArray(da.pendaftaran_terbaru), `status=${dashAdmin.status} ${JSON.stringify(da).slice(0, 400)}`);
const dashTenant = await api('GET', '/dashboard/summary', { token: tenant });
const dt = dashTenant.data?.data || {};
check('dashboard tenant 200 struktur lengkap', dashTenant.status === 200 && dt.role === 'TENANT' && typeof dt.event_tersedia === 'number' && typeof dt.lapak_tersedia === 'number' && !!dt.pembayaran?.per_status && Array.isArray(dt.pendaftaran_terbaru), `status=${dashTenant.status} ${JSON.stringify(dt).slice(0, 400)}`);

/* ---------------------------------------------------------------- laporan */
const lap = await api('GET', '/laporan/pendaftaran', { token: admin });
const lr = lap.data?.data || {};
check('laporan JSON admin 200 + ringkasan', lap.status === 200 && lr.ringkasan?.total >= 1 && !!lr.ringkasan?.per_status && typeof lr.ringkasan?.total_biaya_sewa === 'number' && Array.isArray(lr.items) && !!lr.periode, `status=${lap.status} ${JSON.stringify(lr).slice(0, 300)}`);
const lapFilter = await api('GET', '/laporan/pendaftaran?from=2020-01-01&to=2030-12-31&status=DITERIMA', { token: admin });
check('laporan filter 200', lapFilter.status === 200 && lapFilter.data?.data?.items?.every((i) => i.status === 'DITERIMA'), `status=${lapFilter.status}`);
const lapTenant = await api('GET', '/laporan/pendaftaran', { token: tenant });
check('laporan oleh tenant 403', lapTenant.status === 403, `status=${lapTenant.status}`);
const lapPdf = await api('GET', '/laporan/pendaftaran?format=pdf', { token: admin, raw: true });
check('laporan PDF admin 200 %PDF', lapPdf.status === 200 && lapPdf.ct.includes('pdf') && lapPdf.buf.subarray(0, 5).toString() === '%PDF-' && lapPdf.buf.length > 500, `status=${lapPdf.status} ct=${lapPdf.ct} len=${lapPdf.buf.length}`);
const lapPdfTenant = await api('GET', '/laporan/pendaftaran?format=pdf', { token: tenant, raw: true });
check('laporan PDF oleh tenant 403', lapPdfTenant.status === 403, `status=${lapPdfTenant.status}`);

/* ---------------------------------------------------------------- users */
const usersList = await api('GET', '/users?q=tenant', { token: admin });
check('users list admin cari 200', usersList.status === 200 && usersList.data?.meta?.total >= 1, `status=${usersList.status} total=${usersList.data?.meta?.total}`);
const usersTenant = await api('GET', '/users', { token: tenant });
check('users list oleh tenant 403', usersTenant.status === 403, `status=${usersTenant.status}`);
const nonaktifSelf = await api('DELETE', `/users/${adminId}`, { token: admin });
check('admin nonaktifkan akun sendiri 409', nonaktifSelf.status === 409, `status=${nonaktifSelf.status}`);
const patchSelf = await api('PATCH', `/users/${adminId}`, { token: admin, json: { status_aktif: 0 } });
check('admin ubah status sendiri 409', patchSelf.status === 409, `status=${patchSelf.status}`);

const patchRoleA = await api('PATCH', `/users/${userAId}`, { token: admin, json: { role: 'ADMIN' } });
check('admin ubah role tenant A -> ADMIN 200', patchRoleA.status === 200 && patchRoleA.data?.data?.role === 'ADMIN', `status=${patchRoleA.status} ${JSON.stringify(patchRoleA.data)}`);
const oldTokenAfterRoleChange = await api('GET', '/auth/me', { token: tenantA });
check('sesi lama tenant A dicabut setelah ubah role 401', oldTokenAfterRoleChange.status === 401, `status=${oldTokenAfterRoleChange.status}`);
const loginAAdmin = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login ulang tenant A sebagai ADMIN 200', loginAAdmin.status === 200 && loginAAdmin.data?.data?.user?.role === 'ADMIN', `status=${loginAAdmin.status} ${JSON.stringify(loginAAdmin.data?.data?.user)}`);
tenantA = loginAAdmin.data?.data?.access_token;
const usersByAAsAdmin = await api('GET', '/users', { token: tenantA });
check('tenant A (kini ADMIN) dapat akses users 200', usersByAAsAdmin.status === 200, `status=${usersByAAsAdmin.status}`);
const patchRoleA2 = await api('PATCH', `/users/${userAId}`, { token: admin, json: { role: 'TENANT' } });
check('admin ubah role tenant A -> TENANT 200', patchRoleA2.status === 200 && patchRoleA2.data?.data?.role === 'TENANT', `status=${patchRoleA2.status}`);
const loginATenant = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login ulang tenant A sebagai TENANT 200', loginATenant.status === 200 && loginATenant.data?.data?.user?.role === 'TENANT', `status=${loginATenant.status}`);
tenantA = loginATenant.data?.data?.access_token;
const tenantARefresh2 = loginATenant.data?.data?.refresh_token;
const usersByAAgain = await api('GET', '/users', { token: tenantA });
check('tenant A kembali TENANT ditolak 403', usersByAAgain.status === 403, `status=${usersByAAgain.status}`);

const nonaktifA = await api('DELETE', `/users/${userAId}`, { token: admin });
check('admin nonaktifkan tenant A 204', nonaktifA.status === 204, `status=${nonaktifA.status}`);
const meADeactivated = await api('GET', '/auth/me', { token: tenantA });
check('token tenant A setelah dinonaktifkan ditolak (401 sesi dicabut/403)', [401, 403].includes(meADeactivated.status), `status=${meADeactivated.status}`);
const loginADeactivated = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login akun nonaktif 403', loginADeactivated.status === 403, `status=${loginADeactivated.status}`);
const refreshADeactivated = await api('POST', '/auth/refresh', { json: { refresh_token: tenantARefresh2 } });
check('refresh akun nonaktif ditolak (401/403)', [401, 403].includes(refreshADeactivated.status), `status=${refreshADeactivated.status}`);
const activateA = await api('PATCH', `/users/${userAId}`, { token: admin, json: { status_aktif: 1 } });
check('admin aktifkan kembali tenant A 200', activateA.status === 200 && Number(activateA.data?.data?.status_aktif) === 1, `status=${activateA.status}`);
const loginA2 = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login tenant A setelah diaktifkan kembali 200', loginA2.status === 200, `status=${loginA2.status}`);
tenantA = loginA2.data?.data?.access_token;

/* ---------------------------------------------------------------- profil & password (tenant A) */
const profileUpdate = await api('PUT', '/auth/me', { token: tenantA, json: { nama: 'Tenant Uji A Diubah', no_hp: '0899999999', nama_usaha: 'Usaha A Baru' } });
check('PUT /auth/me ubah profil 200', profileUpdate.status === 200 && profileUpdate.data?.data?.nama === 'Tenant Uji A Diubah' && profileUpdate.data?.data?.nama_usaha === 'Usaha A Baru', `status=${profileUpdate.status} ${JSON.stringify(profileUpdate.data)}`);
const profileNoUsaha = await api('PUT', '/auth/me', { token: tenantA, json: { nama_usaha: '' } });
check('PUT /auth/me tenant nama_usaha kosong 422', profileNoUsaha.status === 422, `status=${profileNoUsaha.status}`);
const pwdWrongOld = await api('PUT', '/auth/me', { token: tenantA, json: { password_lama: 'salah', password_baru: 'BaruSekali#456' } });
check('ganti password lama salah 422', pwdWrongOld.status === 422 && !!pwdWrongOld.data?.errors?.password_lama, `status=${pwdWrongOld.status}`);
const pwdShort = await api('PUT', '/auth/me', { token: tenantA, json: { password_lama: 'Rahasia#123', password_baru: 'pendek' } });
check('ganti password baru < 8 422', pwdShort.status === 422 && !!pwdShort.data?.errors?.password_baru, `status=${pwdShort.status}`);
const pwdOk = await api('PUT', '/auth/me', { token: tenantA, json: { password_lama: 'Rahasia#123', password_baru: 'BaruSekali#456' } });
check('ganti password benar 200', pwdOk.status === 200, `status=${pwdOk.status} ${JSON.stringify(pwdOk.data)}`);
const loginOldPwd = await api('POST', '/auth/login', { json: { email: emailA, password: 'Rahasia#123' } });
check('login dengan password lama 401', loginOldPwd.status === 401, `status=${loginOldPwd.status}`);
const loginNewPwd = await api('POST', '/auth/login', { json: { email: emailA, password: 'BaruSekali#456' } });
check('login dengan password baru 200', loginNewPwd.status === 200 && !!loginNewPwd.data?.data?.access_token, `status=${loginNewPwd.status}`);

/* ---------------------------------------------------------------- hapus dokumen & logout */
const dokDelete = await api('DELETE', `/dokumen/${idDok}`, { token: tenant });
check('tenant hapus dokumen sendiri 204', dokDelete.status === 204, `status=${dokDelete.status}`);
const produkDelete = await api('DELETE', `/produk/${idProduk}`, { token: tenant });
check('tenant hapus produk sendiri 204', produkDelete.status === 204, `status=${produkDelete.status}`);

const logoutA = await api('POST', '/auth/logout', { token: loginNewPwd.data?.data?.access_token });
check('logout tenant A 200', logoutA.status === 200, `status=${logoutA.status}`);
const meAfterLogout = await api('GET', '/auth/me', { token: loginNewPwd.data?.data?.access_token });
check('token setelah logout 401', meAfterLogout.status === 401, `status=${meAfterLogout.status}`);
const refreshAfterLogoutA = await api('POST', '/auth/refresh', { json: { refresh_token: loginNewPwd.data?.data?.refresh_token } });
check('refresh setelah logout 401', refreshAfterLogoutA.status === 401, `status=${refreshAfterLogoutA.status}`);

// Logout tenant utama juga mencabut refresh token yang dipakai untuk refresh sebelumnya.
const logoutTenant = await api('POST', '/auth/logout', { token: tenant });
check('logout tenant utama 200', logoutTenant.status === 200, `status=${logoutTenant.status}`);
const refreshAfterLogout = await api('POST', '/auth/refresh', { json: { refresh_token: tenantRefresh } });
check('refresh tenant setelah logout 401', refreshAfterLogout.status === 401, `status=${refreshAfterLogout.status}`);

console.log('');
console.log(`TOTAL: ${pass + fail}  PASS: ${pass}  FAIL: ${fail}`);
if (fail) { console.log('--- GAGAL ---'); failures.forEach((f) => console.log(' - ' + f)); process.exitCode = 1; }
