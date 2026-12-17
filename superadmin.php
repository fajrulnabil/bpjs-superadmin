<?php
require_once __DIR__ . '/koneksi.php';

$totalPeserta = 0;
$totalFaskes = 0;
$totalKunjungan = 0;
$totalRujukan = 0;

$rowsKunjungan = [];
$rowsBelumBerobat = [];
$rowsRujukanRs = [];
$rowsObat = [];
$dbErrors = [];

function runQueryAll($conn, $pdo, string $sql, array &$errors): array {
    $out = [];
    try {
        if (isset($conn) && $conn instanceof mysqli) {
            $res = @$conn->query($sql);
            if ($res === false) {
                $errors[] = $conn->error;
                return [];
            }
            if ($res instanceof mysqli_result) {
                while ($row = $res->fetch_assoc()) {
                    $out[] = $row;
                }
                $res->free();
            }
            return $out;
        }
        if (isset($pdo) && $pdo instanceof PDO) {
            $stmt = $pdo->query($sql);
            if ($stmt) {
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
    return $out;
}

// 1. Ringkasan utama
$ringkasan = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        (SELECT COUNT(*) FROM peserta_bpjs) AS total_peserta,
        (SELECT COUNT(*) FROM faskes_tingkat_1) AS total_faskes,
        (SELECT COUNT(*) FROM kunjungan_berobat) AS total_kunjungan,
        (SELECT COUNT(*) FROM surat_rujukan) AS total_rujukan
", $dbErrors);

if (!empty($ringkasan[0])) {
    $totalPeserta   = (int)($ringkasan[0]['total_peserta'] ?? 0);
    $totalFaskes    = (int)($ringkasan[0]['total_faskes'] ?? 0);
    $totalKunjungan = (int)($ringkasan[0]['total_kunjungan'] ?? 0);
    $totalRujukan   = (int)($ringkasan[0]['total_rujukan'] ?? 0);
}

// 2. Data kunjungan berobat (sesuai skema 3NF)
$rowsKunjungan = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        kb.id_kunjungan,
        kb.tanggal_kunjungan,
        p.nomor_bpjs,
        p.nama_peserta,
        f.nama_faskes,
        dk.nama_dokter,
        kb.keluhan,
        kb.jenis_kunjungan,
        kb.status_biaya,
        kb.status_pelayanan,
        kb.catatan_dokter
    FROM kunjungan_berobat kb
    INNER JOIN peserta_bpjs p ON kb.id_peserta = p.id_peserta
    INNER JOIN faskes_tingkat_1 f ON kb.id_faskes = f.id_faskes
    INNER JOIN dokter dk ON kb.id_dokter = dk.id_dokter
    ORDER BY kb.id_kunjungan DESC
", $dbErrors);

// 3. Peserta BPJS aktif yang belum pernah kunjungan (NOT EXISTS)
$rowsBelumBerobat = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        p.nomor_bpjs,
        p.nik,
        p.nama_peserta,
        f.nama_faskes AS faskes_terdaftar,
        p.status_kepesertaan
    FROM peserta_bpjs p
    INNER JOIN faskes_tingkat_1 f ON p.id_faskes = f.id_faskes
    WHERE p.status_kepesertaan = 'Aktif'
      AND NOT EXISTS (
          SELECT 1 FROM kunjungan_berobat kb WHERE kb.id_peserta = p.id_peserta
      )
    ORDER BY p.id_peserta ASC
", $dbErrors);

// 4. Rekap rujukan masuk per Rumah Sakit (LEFT JOIN + agregasi)
$rowsRujukanRs = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        rs.nama_rs,
        rs.jenis_rs,
        rs.kota,
        COUNT(sr.id_rujukan) AS jumlah_rujukan
    FROM rumah_sakit rs
    LEFT JOIN surat_rujukan sr ON rs.id_rs = sr.id_rs
    GROUP BY rs.id_rs, rs.nama_rs, rs.jenis_rs, rs.kota
    ORDER BY jumlah_rujukan DESC, rs.nama_rs ASC
", $dbErrors);

// 5. Rekap pemakaian obat pada resep
$rowsObat = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        o.nama_obat,
        o.jenis_obat,
        o.satuan,
        o.stok AS sisa_stok,
        COALESCE(SUM(ro.jumlah), 0) AS total_diresepkan
    FROM obat o
    LEFT JOIN resep_obat ro ON o.id_obat = ro.id_obat
    GROUP BY o.id_obat, o.nama_obat, o.jenis_obat, o.satuan, o.stok
    ORDER BY total_diresepkan DESC, o.nama_obat ASC
", $dbErrors);

function e($val): string {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function badgeStatus(string $status): string {
    $s = strtolower(trim($status));
    if (str_contains($s, 'selesai')) {
        return '<span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>' . e($status) . '</span>';
    }
    if (str_contains($s, 'rujuk')) {
        return '<span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 ring-1 ring-inset ring-amber-600/20"><span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>' . e($status) . '</span>';
    }
    return '<span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 ring-1 ring-inset ring-slate-500/20">' . e($status) . '</span>';
}

function badgeBiaya(string $biaya): string {
    $b = strtolower(trim($biaya));
    if (str_contains($b, 'gratis') || str_contains($b, 'bpjs')) {
        return '<span class="inline-flex items-center rounded-md bg-teal-50 px-2 py-0.5 text-xs font-medium text-teal-700 ring-1 ring-inset ring-teal-600/20">' . e($biaya) . '</span>';
    }
    return '<span class="inline-flex items-center rounded-md bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-700 ring-1 ring-inset ring-sky-600/20">' . e($biaya) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Portal Pelayanan BPJS &amp; Rekam Medis</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased">

  <!-- Top Bar -->
  <header class="sticky top-0 z-30 border-b border-emerald-900/10 bg-gradient-to-r from-[#064e3b] via-[#047857] to-[#0369a1] text-white shadow-sm">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-3.5 sm:px-6 lg:px-8">
      <div class="flex items-center gap-3">
        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-white/15 font-extrabold text-emerald-100 ring-1 ring-white/25">
          JKN
        </div>
        <div>
          <div class="flex items-center gap-2">
            <span class="text-xs font-semibold uppercase tracking-wider text-emerald-100">Pelayanan BPJS &amp; Rekam Medis</span>
            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-400/20 px-2 py-0.5 text-[11px] font-medium text-emerald-100">
              <span class="h-1.5 w-1.5 rounded-full bg-emerald-300"></span> TiDB Cloud
            </span>
          </div>
          <p class="text-sm font-bold text-white">Portal Superadmin Terintegrasi</p>
        </div>
      </div>

      <div class="flex items-center gap-2">
        <button id="btnBackPreview" type="button" onclick="switchMode('preview')" class="hidden rounded-xl bg-white/10 px-3.5 py-2 text-xs font-semibold text-white ring-1 ring-white/25 transition hover:bg-white/20">
          ← Kembali ke Halaman Awal
        </button>
        <button id="btnShowWorkspace" type="button" onclick="switchMode('workspace')" class="rounded-xl bg-white px-4 py-2 text-xs font-bold text-emerald-900 shadow-sm transition hover:bg-emerald-50">
          Masuk Fitur BPJS →
        </button>
      </div>
    </div>
  </header>

  <!-- HALAMAN AWAL / PREVIEW PORTAL -->
  <section id="previewView" class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
    <div class="overflow-hidden rounded-3xl border border-emerald-900/10 bg-gradient-to-br from-emerald-950 via-emerald-900 to-sky-900 text-white shadow-lg">
      <div class="grid grid-cols-1 gap-8 p-7 sm:p-10 lg:grid-cols-12 lg:items-center">
        <div class="lg:col-span-7 space-y-5">
          <div class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3.5 py-1 text-xs font-semibold text-emerald-200 ring-1 ring-white/20">
            Sistem Informasi Pelayanan Kesehatan &amp; Rekam Medis (3NF)
          </div>
          <h1 class="text-2xl font-extrabold tracking-tight sm:text-4xl leading-tight">
            Layanan Pemantauan Peserta, Faskes Tingkat 1, Kunjungan &amp; Rujukan RS
          </h1>
          <p class="text-sm sm:text-base text-emerald-50/85 leading-relaxed max-w-2xl">
            Portal awal ini menampilkan ringkasan sistem pelayanan BPJS yang terhubung langsung ke basis data. Klik tombol di bawah untuk membuka fitur lengkap pemantauan kunjungan, rujukan rumah sakit, peserta aktif belum berobat, dan rekap obat.
          </p>

          <div class="flex flex-wrap items-center gap-3 pt-1">
            <button type="button" onclick="switchMode('workspace')" class="rounded-2xl bg-emerald-400 px-6 py-3.5 text-sm font-extrabold text-emerald-950 shadow-md transition hover:bg-emerald-300">
              Buka Fitur Lengkap BPJS
            </button>
            <button type="button" onclick="switchMode('workspace', 'analitik')" class="rounded-2xl bg-white/10 px-5 py-3.5 text-sm font-semibold text-white ring-1 ring-white/25 transition hover:bg-white/20">
              Lihat Analitik Rujukan &amp; Obat
            </button>
          </div>
        </div>

        <!-- Ringkasan Live di Preview -->
        <div class="lg:col-span-5 grid grid-cols-2 gap-3.5">
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur">
            <p class="text-xs text-emerald-200">Peserta BPJS</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalPeserta) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Data master peserta</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur">
            <p class="text-xs text-emerald-200">Faskes Tingkat 1</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalFaskes) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Puskesmas &amp; klinik</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur">
            <p class="text-xs text-emerald-200">Kunjungan Berobat</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalKunjungan) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Transaksi tercatat</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur">
            <p class="text-xs text-emerald-200">Surat Rujukan</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalRujukan) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Rujukan ke RS mitra</p>
          </div>
        </div>
      </div>
    </div>

    <!-- Preview Modul Fitur -->
    <div class="mt-8 grid grid-cols-1 gap-4 md:grid-cols-3">
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Modul 01</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Kunjungan &amp; Pelayanan Medis</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Pantau riwayat kunjungan, dokter pemeriksa, jenis kunjungan (Biasa/Darurat), status biaya BPJS, dan status pelayanan.
        </p>
      </div>
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-wider text-sky-700">Modul 02</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Rujukan RS &amp; Peserta Belum Berobat</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Rekap jumlah rujukan per rumah sakit serta daftar peserta BPJS berstatus aktif yang belum pernah melakukan kunjungan.
        </p>
      </div>
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-wider text-teal-700">Modul 03</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Pemakaian Obat &amp; Stok</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Cek total unit obat yang diresepkan pada kunjungan pasien beserta sisa stok terkini di basis data.
        </p>
      </div>
    </div>
  </section>

  <!-- WORKSPACE / FITUR LENGKAP BPJS -->
  <main id="workspaceView" class="hidden mx-auto max-w-7xl px-4 py-7 sm:px-6 lg:px-8 space-y-6">
    <!-- Stat Cards -->
    <section class="grid grid-cols-2 gap-4 lg:grid-cols-4">
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm">
        <p class="text-xs font-medium text-slate-500">Total Peserta BPJS</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalPeserta) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel peserta_bpjs</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm">
        <p class="text-xs font-medium text-slate-500">Total Faskes Tingkat 1</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalFaskes) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel faskes_tingkat_1</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm">
        <p class="text-xs font-medium text-slate-500">Total Kunjungan Berobat</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalKunjungan) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel kunjungan_berobat</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm">
        <p class="text-xs font-medium text-slate-500">Total Surat Rujukan</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalRujukan) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel surat_rujukan</p>
      </div>
    </section>

    <?php if (!empty($dbErrors)): ?>
      <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
        Catatan SQL: <?= e(implode(' | ', array_unique($dbErrors))) ?>
      </div>
    <?php endif; ?>

    <!-- Navigasi Tab Fitur -->
    <div class="flex flex-wrap gap-2 border-b border-slate-200 pb-3">
      <button type="button" data-tab="kunjungan" onclick="switchTab('kunjungan')" class="tab-btn rounded-xl bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm">
        Data Kunjungan (<?= count($rowsKunjungan) ?>)
      </button>
      <button type="button" data-tab="analitik" onclick="switchTab('analitik')" class="tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50">
        Rujukan RS &amp; Obat
      </button>
      <button type="button" data-tab="peserta" onclick="switchTab('peserta')" class="tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50">
        Peserta Aktif Belum Berobat (<?= count($rowsBelumBerobat) ?>)
      </button>
    </div>

    <!-- TAB 1: KUNJUNGAN -->
    <section id="tab-kunjungan" class="tab-panel overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
      <div class="flex flex-col gap-3 border-b border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 class="text-base font-bold text-slate-900">Data Kunjungan &amp; Pelayanan Medis</h2>
          <p class="text-xs text-slate-500">Menampilkan <span id="visibleCount" class="font-semibold text-slate-700"><?= count($rowsKunjungan) ?></span> data kunjungan</p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
          <input id="searchInput" type="text" placeholder="Cari peserta, no. BPJS, faskes, dokter..." class="w-full sm:w-64 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm text-slate-700 focus:border-emerald-600 focus:bg-white focus:outline-none">
          <select id="statusFilter" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700 focus:border-emerald-600 focus:bg-white focus:outline-none">
            <option value="">Semua Status</option>
            <option value="selesai">Selesai</option>
            <option value="dirujuk">Dirujuk</option>
          </select>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table id="kunjunganTable" class="min-w-full divide-y divide-slate-200 text-left text-sm">
          <thead class="bg-slate-900 text-xs font-semibold uppercase tracking-wider text-slate-100">
            <tr>
              <th class="px-4 py-3.5">ID</th>
              <th class="px-4 py-3.5">Tanggal</th>
              <th class="px-4 py-3.5">No. BPJS</th>
              <th class="px-4 py-3.5">Nama Peserta</th>
              <th class="px-4 py-3.5">Faskes</th>
              <th class="px-4 py-3.5">Dokter</th>
              <th class="px-4 py-3.5">Jenis</th>
              <th class="px-4 py-3.5">Biaya</th>
              <th class="px-4 py-3.5">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <?php if (!empty($rowsKunjungan)): ?>
              <?php foreach ($rowsKunjungan as $row): ?>
                <?php
                  $idVal     = (string)($row['id_kunjungan'] ?? '-');
                  $tglVal    = (string)($row['tanggal_kunjungan'] ?? '-');
                  $bpjsVal   = (string)($row['nomor_bpjs'] ?? '-');
                  $namaVal   = (string)($row['nama_peserta'] ?? '-');
                  $faskesVal = (string)($row['nama_faskes'] ?? '-');
                  $dokterVal = (string)($row['nama_dokter'] ?? '-');
                  $jenisVal  = (string)($row['jenis_kunjungan'] ?? '-');
                  $biayaVal  = (string)($row['status_biaya'] ?? '-');
                  $statusVal = (string)($row['status_pelayanan'] ?? '-');
                  $blob      = strtolower($idVal . ' ' . $tglVal . ' ' . $bpjsVal . ' ' . $namaVal . ' ' . $faskesVal . ' ' . $dokterVal . ' ' . $jenisVal . ' ' . $biayaVal . ' ' . $statusVal);
                ?>
                <tr class="data-row transition hover:bg-emerald-50/40" data-search="<?= e($blob) ?>" data-status="<?= e(strtolower(trim($statusVal))) ?>">
                  <td class="whitespace-nowrap px-4 py-3 font-semibold text-slate-700"><?= e($idVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 text-slate-600"><?= e($tglVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-medium text-slate-700"><?= e($bpjsVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 font-semibold text-slate-900"><?= e($namaVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 text-slate-700"><?= e($faskesVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 text-slate-700"><?= e($dokterVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3 text-slate-600"><?= e($jenisVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3"><?= badgeBiaya($biayaVal) ?></td>
                  <td class="whitespace-nowrap px-4 py-3"><?= badgeStatus($statusVal) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="9" class="px-4 py-8 text-center text-slate-500">Belum ada data kunjungan.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- TAB 2: ANALITIK RUJUKAN RS & OBAT -->
    <section id="tab-analitik" class="tab-panel hidden grid grid-cols-1 gap-6 lg:grid-cols-2">
      <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-4">
          <h3 class="text-base font-bold text-slate-900">Rekap Rujukan per Rumah Sakit</h3>
          <p class="text-xs text-slate-500">Jumlah surat rujukan masuk ke tiap rumah sakit</p>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
              <tr>
                <th class="px-4 py-3">Rumah Sakit</th>
                <th class="px-4 py-3">Kelas</th>
                <th class="px-4 py-3 text-right">Rujukan</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rowsRujukanRs as $rs): ?>
                <tr>
                  <td class="px-4 py-3 font-medium text-slate-900"><?= e($rs['nama_rs'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-slate-600"><?= e($rs['jenis_rs'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-right font-bold text-emerald-700"><?= e($rs['jumlah_rujukan'] ?? 0) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-4">
          <h3 class="text-base font-bold text-slate-900">Rekap Resep &amp; Stok Obat</h3>
          <p class="text-xs text-slate-500">Total unit diresepkan dan sisa stok tersedia</p>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
              <tr>
                <th class="px-4 py-3">Nama Obat</th>
                <th class="px-4 py-3 text-right">Diresepkan</th>
                <th class="px-4 py-3 text-right">Sisa Stok</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rowsObat as $ob): ?>
                <tr>
                  <td class="px-4 py-3 font-medium text-slate-900"><?= e($ob['nama_obat'] ?? '-') ?> <span class="text-xs text-slate-400">(<?= e($ob['satuan'] ?? '') ?>)</span></td>
                  <td class="px-4 py-3 text-right font-semibold text-sky-700"><?= e($ob['total_diresepkan'] ?? 0) ?></td>
                  <td class="px-4 py-3 text-right text-slate-700"><?= e($ob['sisa_stok'] ?? 0) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB 3: PESERTA AKTIF BELUM PERNAH BEROBAT -->
    <section id="tab-peserta" class="tab-panel hidden overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
      <div class="border-b border-slate-100 px-5 py-4">
        <h3 class="text-base font-bold text-slate-900">Peserta BPJS Aktif Belum Pernah Berobat</h3>
        <p class="text-xs text-slate-500">Peserta berstatus Aktif yang belum memiliki riwayat di tabel kunjungan_berobat</p>
      </div>
      <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
          <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
            <tr>
              <th class="px-4 py-3">No. BPJS</th>
              <th class="px-4 py-3">NIK</th>
              <th class="px-4 py-3">Nama Peserta</th>
              <th class="px-4 py-3">Faskes Terdaftar</th>
              <th class="px-4 py-3">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php if (!empty($rowsBelumBerobat)): ?>
              <?php foreach ($rowsBelumBerobat as $ps): ?>
                <tr>
                  <td class="px-4 py-3 font-mono text-xs font-semibold text-slate-700"><?= e($ps['nomor_bpjs'] ?? '-') ?></td>
                  <td class="px-4 py-3 font-mono text-xs text-slate-600"><?= e($ps['nik'] ?? '-') ?></td>
                  <td class="px-4 py-3 font-semibold text-slate-900"><?= e($ps['nama_peserta'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-slate-700"><?= e($ps['faskes_terdaftar'] ?? '-') ?></td>
                  <td class="px-4 py-3"><span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700"><?= e($ps['status_kepesertaan'] ?? 'Aktif') ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="5" class="px-4 py-8 text-center text-slate-500">Semua peserta aktif sudah pernah berobat.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <script>
    function switchMode(mode, initialTab = null) {
      const preview = document.getElementById('previewView');
      const workspace = document.getElementById('workspaceView');
      const btnBack = document.getElementById('btnBackPreview');
      const btnEnter = document.getElementById('btnShowWorkspace');

      if (mode === 'workspace') {
        preview.classList.add('hidden');
        workspace.classList.remove('hidden');
        btnEnter?.classList.add('hidden');
        btnBack?.classList.remove('hidden');
        if (initialTab) switchTab(initialTab);
      } else {
        workspace.classList.add('hidden');
        preview.classList.remove('hidden');
        btnBack?.classList.add('hidden');
        btnEnter?.classList.remove('hidden');
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function switchTab(tabName) {
      document.querySelectorAll('.tab-panel').forEach((el) => el.classList.add('hidden'));
      document.getElementById('tab-' + tabName)?.classList.remove('hidden');

      document.querySelectorAll('.tab-btn').forEach((btn) => {
        const active = btn.getAttribute('data-tab') === tabName;
        btn.className = active
          ? 'tab-btn rounded-xl bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm'
          : 'tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50';
      });
    }

    const searchInput = document.getElementById('searchInput');
    const statusFilter = document.getElementById('statusFilter');
    const visibleCount = document.getElementById('visibleCount');
    const rows = Array.from(document.querySelectorAll('#kunjunganTable tbody tr.data-row'));

    function filterRows() {
      const q = (searchInput?.value || '').toLowerCase().trim();
      const st = (statusFilter?.value || '').toLowerCase().trim();
      let shown = 0;

      rows.forEach((row) => {
        const blob = row.getAttribute('data-search') || '';
        const rowStatus = row.getAttribute('data-status') || '';
        const visible = (!q || blob.includes(q)) && (!st || rowStatus.includes(st));
        row.style.display = visible ? '' : 'none';
        if (visible) shown++;
      });

      if (visibleCount) visibleCount.textContent = shown;
    }

    searchInput?.addEventListener('input', filterRows);
    statusFilter?.addEventListener('change', filterRows);
  </script>
</body>
</html>
