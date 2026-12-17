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
$rowsTopPenyakit = [];
$rowsFaskesKunjungan = [];
$rowsPesertaRsuB = [];
$detailDiagnosisByKunjungan = [];
$detailResepByKunjungan = [];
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

// 2. Data kunjungan berobat (urut ID 1 sampai 16)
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
    ORDER BY kb.id_kunjungan ASC
", $dbErrors);

// 3. Detail diagnosis per kunjungan
$rowsDiag = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        kd.id_kunjungan,
        d.kode_icd10,
        d.nama_diagnosis,
        kd.jenis_diagnosis
    FROM kunjungan_diagnosis kd
    INNER JOIN diagnosis_icd10 d ON kd.id_diagnosis = d.id_diagnosis
    ORDER BY kd.id_kunjungan ASC, kd.jenis_diagnosis ASC
", $dbErrors);

foreach ($rowsDiag as $dg) {
    $kid = (string)($dg['id_kunjungan'] ?? '');
    if ($kid !== '') {
        $detailDiagnosisByKunjungan[$kid][] = $dg;
    }
}

// 4. Detail resep obat per kunjungan
$rowsResepDetail = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        ro.id_kunjungan,
        o.nama_obat,
        o.satuan,
        ro.dosis,
        ro.jumlah,
        ro.aturan_pakai
    FROM resep_obat ro
    INNER JOIN obat o ON ro.id_obat = o.id_obat
    ORDER BY ro.id_kunjungan ASC, ro.id_resep ASC
", $dbErrors);

foreach ($rowsResepDetail as $rp) {
    $kid = (string)($rp['id_kunjungan'] ?? '');
    if ($kid !== '') {
        $detailResepByKunjungan[$kid][] = $rp;
    }
}

// 5. Peserta BPJS aktif yang belum pernah kunjungan (NOT EXISTS)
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

// 6. Rekap rujukan masuk per Rumah Sakit (LEFT JOIN + agregasi)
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

// 7. Rekap pemakaian obat pada resep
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

// 8. Top penyakit dirujuk ke RS pada November 2026
$rowsTopPenyakit = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        d.kode_icd10,
        d.nama_diagnosis,
        COUNT(sr.id_rujukan) AS total_rujukan
    FROM diagnosis_icd10 d
    INNER JOIN kunjungan_diagnosis kd ON d.id_diagnosis = kd.id_diagnosis
    INNER JOIN kunjungan_berobat kb ON kd.id_kunjungan = kb.id_kunjungan
    INNER JOIN surat_rujukan sr ON kb.id_kunjungan = sr.id_kunjungan
    WHERE MONTH(sr.tanggal_rujukan) = 11
      AND YEAR(sr.tanggal_rujukan) = 2026
    GROUP BY d.id_diagnosis, d.kode_icd10, d.nama_diagnosis
    ORDER BY total_rujukan DESC, d.nama_diagnosis ASC
    LIMIT 5
", $dbErrors);

// 9. Rekap jumlah kunjungan per Faskes Tingkat 1
$rowsFaskesKunjungan = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT
        f.nama_faskes,
        f.jenis_faskes,
        f.status_faskes,
        COUNT(kb.id_kunjungan) AS jumlah_kunjungan
    FROM faskes_tingkat_1 f
    LEFT JOIN kunjungan_berobat kb ON f.id_faskes = kb.id_faskes
    GROUP BY f.id_faskes, f.nama_faskes, f.jenis_faskes, f.status_faskes
    ORDER BY jumlah_kunjungan DESC, f.nama_faskes ASC
", $dbErrors);

// 10. Peserta pernah dirujuk ke RSU Kelas B
$rowsPesertaRsuB = runQueryAll($conn ?? null, $pdo ?? null, "
    SELECT DISTINCT
        p.nomor_bpjs,
        p.nama_peserta,
        p.alamat,
        rs.nama_rs
    FROM peserta_bpjs p
    INNER JOIN kunjungan_berobat kb ON p.id_peserta = kb.id_peserta
    INNER JOIN surat_rujukan sr ON kb.id_kunjungan = sr.id_kunjungan
    INNER JOIN rumah_sakit rs ON sr.id_rs = rs.id_rs
    WHERE rs.jenis_rs = 'RSU Kelas B'
    ORDER BY p.nama_peserta ASC
", $dbErrors);

$maxRujukanRs = 1;
foreach ($rowsRujukanRs as $r) {
    $val = (int)($r['jumlah_rujukan'] ?? 0);
    if ($val > $maxRujukanRs) $maxRujukanRs = $val;
}

$maxPenyakit = 1;
foreach ($rowsTopPenyakit as $p) {
    $val = (int)($p['total_rujukan'] ?? 0);
    if ($val > $maxPenyakit) $maxPenyakit = $val;
}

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
  <style>
    @keyframes fadeSlideUp {
      from {
        opacity: 0;
        transform: translateY(10px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    @keyframes floatSlow {
      0%, 100% { transform: translateY(0px); }
      50% { transform: translateY(-4px); }
    }
    .anim-enter {
      animation: fadeSlideUp 0.35s cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    .anim-float {
      animation: floatSlow 4s ease-in-out infinite;
    }
    .bar-fill {
      transition: width 0.7s cubic-bezier(0.22, 1, 0.36, 1);
    }
  </style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased selection:bg-emerald-200 selection:text-emerald-950">

  <!-- Top Bar -->
  <header class="sticky top-0 z-30 border-b border-emerald-900/10 bg-gradient-to-r from-[#064e3b] via-[#047857] to-[#0369a1] text-white shadow-sm">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-3.5 sm:px-6 lg:px-8">
      <div class="flex items-center gap-3">
        <div class="anim-float flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white p-1 shadow-sm ring-2 ring-emerald-200/70">
          <img
            src="logo-bpjs.png"
            alt="Logo BPJS"
            class="h-full w-full object-contain"
            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
          >
          <span class="hidden h-full w-full items-center justify-center text-xs font-extrabold text-emerald-900">JKN</span>
        </div>
        <div>
          <div class="flex items-center gap-2">
            <span class="text-xs font-semibold uppercase tracking-wider text-emerald-100">Pelayanan BPJS &amp; Rekam Medis</span>
            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-400/20 px-2 py-0.5 text-[11px] font-medium text-emerald-100">
              <span class="h-1.5 w-1.5 rounded-full bg-emerald-300 animate-ping"></span> TiDB Cloud
            </span>
          </div>
          <p class="text-sm font-bold text-white">Portal Superadmin Terintegrasi</p>
        </div>
      </div>

      <div class="flex items-center gap-2">
        <button id="btnBackPreview" type="button" onclick="switchMode('preview')" class="hidden rounded-xl bg-white/10 px-3.5 py-2 text-xs font-semibold text-white ring-1 ring-white/25 transition hover:bg-white/20 active:scale-95">
          ← Kembali ke Halaman Awal
        </button>
        <button id="btnShowWorkspace" type="button" onclick="switchMode('workspace')" class="rounded-xl bg-white px-4 py-2 text-xs font-bold text-emerald-900 shadow-sm transition hover:bg-emerald-50 active:scale-95">
          Masuk Fitur BPJS →
        </button>
      </div>
    </div>
  </header>

  <!-- HALAMAN AWAL / PREVIEW PORTAL -->
  <section id="previewView" class="anim-enter mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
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
            Portal awal ini menampilkan ringkasan sistem pelayanan BPJS yang terhubung langsung ke basis data. Klik tombol di bawah untuk membuka fitur lengkap pemantauan kunjungan, detail rekam medis &amp; resep, rujukan rumah sakit, peserta aktif belum berobat, dan rekap obat.
          </p>

          <div class="flex flex-wrap items-center gap-3 pt-1">
            <button type="button" onclick="switchMode('workspace')" class="rounded-2xl bg-emerald-400 px-6 py-3.5 text-sm font-extrabold text-emerald-950 shadow-md transition hover:-translate-y-0.5 hover:bg-emerald-300 active:translate-y-0">
              Buka Fitur Lengkap BPJS
            </button>
            <button type="button" onclick="switchMode('workspace', 'analitik')" class="rounded-2xl bg-white/10 px-5 py-3.5 text-sm font-semibold text-white ring-1 ring-white/25 transition hover:-translate-y-0.5 hover:bg-white/20 active:translate-y-0">
              Lihat Analitik Rujukan &amp; Obat
            </button>
          </div>
        </div>

        <!-- Ringkasan Live di Preview -->
        <div class="lg:col-span-5 grid grid-cols-2 gap-3.5">
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur transition hover:bg-white/15">
            <p class="text-xs text-emerald-200">Peserta BPJS</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalPeserta) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Data master peserta</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur transition hover:bg-white/15">
            <p class="text-xs text-emerald-200">Faskes Tingkat 1</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalFaskes) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Puskesmas &amp; klinik</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur transition hover:bg-white/15">
            <p class="text-xs text-emerald-200">Kunjungan Berobat</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalKunjungan) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Transaksi tercatat</p>
          </div>
          <div class="rounded-2xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur transition hover:bg-white/15">
            <p class="text-xs text-emerald-200">Surat Rujukan</p>
            <p class="mt-1 text-2xl font-extrabold"><?= number_format($totalRujukan) ?></p>
            <p class="mt-1 text-[11px] text-emerald-100/70">Rujukan ke RS mitra</p>
          </div>
        </div>
      </div>
    </div>

    <!-- Preview Modul Fitur -->
    <div class="mt-8 grid grid-cols-1 gap-4 md:grid-cols-3">
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Modul 01</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Kunjungan &amp; Detail Rekam Medis</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Pantau riwayat kunjungan, filter status, ekspor CSV, serta buka detail keluhan, diagnosis ICD-10, dan resep obat per kunjungan.
        </p>
      </div>
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-bold uppercase tracking-wider text-sky-700">Modul 02</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Analitik Rujukan, Faskes &amp; Obat</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Visualisasi bar rujukan per rumah sakit, penyakit terbanyak dirujuk (Nov 2026), kunjungan per faskes, serta pemakaian &amp; stok obat.
        </p>
      </div>
      <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-bold uppercase tracking-wider text-teal-700">Modul 03</p>
        <h2 class="mt-1 text-base font-bold text-slate-900">Peserta Belum Berobat &amp; RSU Kelas B</h2>
        <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">
          Daftar peserta BPJS aktif yang belum pernah melakukan kunjungan serta peserta yang tercatat pernah dirujuk ke RSU Kelas B.
        </p>
      </div>
    </div>
  </section>

  <!-- WORKSPACE / FITUR LENGKAP BPJS -->
  <main id="workspaceView" class="hidden mx-auto max-w-7xl px-4 py-7 sm:px-6 lg:px-8 space-y-6">
    <!-- Stat Cards -->
    <section class="grid grid-cols-2 gap-4 lg:grid-cols-4">
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-medium text-slate-500">Total Peserta BPJS</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalPeserta) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel peserta_bpjs</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-medium text-slate-500">Total Faskes Tingkat 1</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalFaskes) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel faskes_tingkat_1</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
        <p class="text-xs font-medium text-slate-500">Total Kunjungan Berobat</p>
        <p class="mt-2 text-3xl font-extrabold text-slate-900"><?= number_format($totalKunjungan) ?></p>
        <p class="mt-1 text-xs text-slate-400">Tabel kunjungan_berobat</p>
      </div>
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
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
      <button type="button" data-tab="kunjungan" onclick="switchTab('kunjungan')" class="tab-btn rounded-xl bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm transition">
        Data Kunjungan (<?= count($rowsKunjungan) ?>)
      </button>
      <button type="button" data-tab="analitik" onclick="switchTab('analitik')" class="tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">
        Rujukan RS, Penyakit &amp; Obat
      </button>
      <button type="button" data-tab="peserta" onclick="switchTab('peserta')" class="tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50">
        Peserta &amp; Faskes
      </button>
    </div>

    <!-- TAB 1: KUNJUNGAN + PANEL DETAIL REKAM MEDIS -->
    <section id="tab-kunjungan" class="tab-panel anim-enter space-y-5">
      <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
        <div class="flex flex-col gap-3 border-b border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h2 class="text-base font-bold text-slate-900">Data Kunjungan &amp; Pelayanan Medis</h2>
            <p class="text-xs text-slate-500">Menampilkan <span id="visibleCount" class="font-semibold text-slate-700"><?= count($rowsKunjungan) ?></span> data kunjungan — klik baris untuk melihat diagnosis &amp; resep</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <input id="searchInput" type="text" placeholder="Cari peserta, no. BPJS, faskes, dokter..." class="w-full sm:w-56 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm text-slate-700 focus:border-emerald-600 focus:bg-white focus:outline-none">
            <select id="statusFilter" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700 focus:border-emerald-600 focus:bg-white focus:outline-none">
              <option value="">Semua Status</option>
              <option value="selesai">Selesai</option>
              <option value="dirujuk">Dirujuk</option>
            </select>
            <button type="button" onclick="resetFilter()" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-600 transition hover:bg-slate-50 active:scale-95">
              Reset
            </button>
            <button type="button" onclick="exportKunjunganCsv()" class="rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-bold text-white transition hover:bg-emerald-700 active:scale-95">
              CSV
            </button>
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
                <th class="px-4 py-3.5 text-right">Detail</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
              <?php if (!empty($rowsKunjungan)): ?>
                <?php foreach ($rowsKunjungan as $row): ?>
                  <?php
                    $kid       = (string)($row['id_kunjungan'] ?? '');
                    $tglVal    = (string)($row['tanggal_kunjungan'] ?? '-');
                    $bpjsVal   = (string)($row['nomor_bpjs'] ?? '-');
                    $namaVal   = (string)($row['nama_peserta'] ?? '-');
                    $faskesVal = (string)($row['nama_faskes'] ?? '-');
                    $dokterVal = (string)($row['nama_dokter'] ?? '-');
                    $jenisVal  = (string)($row['jenis_kunjungan'] ?? '-');
                    $biayaVal  = (string)($row['status_biaya'] ?? '-');
                    $statusVal = (string)($row['status_pelayanan'] ?? '-');
                    $blob      = strtolower($kid . ' ' . $tglVal . ' ' . $bpjsVal . ' ' . $namaVal . ' ' . $faskesVal . ' ' . $dokterVal . ' ' . $jenisVal . ' ' . $biayaVal . ' ' . $statusVal);
                  ?>
                  <tr
                    onclick="showKunjunganDetail('<?= e($kid) ?>')"
                    class="data-row cursor-pointer transition hover:bg-emerald-50/50"
                    data-search="<?= e($blob) ?>"
                    data-status="<?= e(strtolower(trim($statusVal))) ?>"
                  >
                    <td class="whitespace-nowrap px-4 py-3 font-semibold text-slate-700"><?= e($kid) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-600"><?= e($tglVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-medium text-slate-700"><?= e($bpjsVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 font-semibold text-slate-900"><?= e($namaVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-700"><?= e($faskesVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-700"><?= e($dokterVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 text-slate-600"><?= e($jenisVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3"><?= badgeBiaya($biayaVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3"><?= badgeStatus($statusVal) ?></td>
                    <td class="whitespace-nowrap px-4 py-3 text-right">
                      <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Lihat</span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="10" class="px-4 py-8 text-center text-slate-500">Belum ada data kunjungan.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Panel Detail Rekam Medis, Diagnosis & Resep Obat -->
      <div id="detailPanel" class="hidden anim-enter rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
          <div>
            <span class="text-xs font-bold uppercase tracking-wider text-emerald-700">Detail Rekam Medis Kunjungan #<span id="detId">-</span></span>
            <h3 id="detPeserta" class="text-base font-bold text-slate-900">-</h3>
          </div>
          <button type="button" onclick="closeDetailPanel()" class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-200">
            Tutup
          </button>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-3">
          <div class="rounded-xl bg-slate-50 p-3.5">
            <p class="text-xs font-semibold text-slate-500">Keluhan &amp; Catatan Dokter</p>
            <p id="detKeluhan" class="mt-1.5 text-sm font-medium text-slate-800">-</p>
            <p id="detCatatan" class="mt-1 text-xs text-slate-500">-</p>
          </div>
          <div class="rounded-xl bg-slate-50 p-3.5">
            <p class="text-xs font-semibold text-slate-500">Diagnosis ICD-10</p>
            <ul id="detDiagnosis" class="mt-1.5 space-y-1 text-xs text-slate-800"></ul>
          </div>
          <div class="rounded-xl bg-slate-50 p-3.5">
            <p class="text-xs font-semibold text-slate-500">Resep Obat</p>
            <ul id="detResep" class="mt-1.5 space-y-1 text-xs text-slate-800"></ul>
          </div>
        </div>
      </div>
    </section>

    <!-- TAB 2: ANALITIK RUJUKAN RS, PENYAKIT & OBAT -->
    <section id="tab-analitik" class="tab-panel hidden anim-enter space-y-6">
      <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <!-- Rekap Rujukan per RS dengan Progress Bar -->
        <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
          <div class="border-b border-slate-100 px-5 py-4">
            <h3 class="text-base font-bold text-slate-900">Rekap Rujukan per Rumah Sakit</h3>
            <p class="text-xs text-slate-500">Proporsi surat rujukan masuk ke tiap rumah sakit</p>
          </div>
          <div class="divide-y divide-slate-100 p-5 space-y-3">
            <?php foreach ($rowsRujukanRs as $rs): ?>
              <?php
                $jml = (int)($rs['jumlah_rujukan'] ?? 0);
                $pct = $maxRujukanRs > 0 ? round(($jml / $maxRujukanRs) * 100) : 0;
              ?>
              <div class="pt-3 first:pt-0">
                <div class="flex items-center justify-between text-xs">
                  <span class="font-semibold text-slate-800"><?= e($rs['nama_rs'] ?? '-') ?> <span class="font-normal text-slate-400">(<?= e($rs['jenis_rs'] ?? '-') ?>)</span></span>
                  <span class="font-bold text-emerald-700"><?= $jml ?> rujukan</span>
                </div>
                <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                  <div class="bar-fill h-full rounded-full bg-gradient-to-r from-emerald-600 to-teal-400" style="width: <?= $pct ?>%"></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Top Penyakit Dirujuk Nov 2026 -->
        <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
          <div class="border-b border-slate-100 px-5 py-4">
            <h3 class="text-base font-bold text-slate-900">Penyakit Terbanyak Dirujuk (Nov 2026)</h3>
            <p class="text-xs text-slate-500">Berdasarkan diagnosis kunjungan yang memiliki surat rujukan</p>
          </div>
          <div class="p-5 space-y-3">
            <?php if (!empty($rowsTopPenyakit)): ?>
              <?php foreach ($rowsTopPenyakit as $idx => $pen): ?>
                <?php
                  $totPen = (int)($pen['total_rujukan'] ?? 0);
                  $pctPen = $maxPenyakit > 0 ? round(($totPen / $maxPenyakit) * 100) : 0;
                ?>
                <div>
                  <div class="flex items-center justify-between text-xs">
                    <span class="font-semibold text-slate-800">
                      <span class="mr-1.5 inline-flex h-5 w-5 items-center justify-center rounded-full bg-sky-100 text-[10px] font-bold text-sky-800"><?= $idx + 1 ?></span>
                      [<?= e($pen['kode_icd10'] ?? '-') ?>] <?= e($pen['nama_diagnosis'] ?? '-') ?>
                    </span>
                    <span class="font-bold text-sky-700"><?= $totPen ?>x</span>
                  </div>
                  <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                    <div class="bar-fill h-full rounded-full bg-gradient-to-r from-sky-600 to-cyan-400" style="width: <?= $pctPen ?>%"></div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php else: ?>
              <p class="text-xs text-slate-500">Belum ada data rujukan pada periode November 2026.</p>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Rekap Resep & Stok Obat -->
      <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-4">
          <h3 class="text-base font-bold text-slate-900">Rekap Resep &amp; Stok Obat</h3>
          <p class="text-xs text-slate-500">Total unit diresepkan dari resep_obat dan sisa stok di tabel obat</p>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
              <tr>
                <th class="px-4 py-3">Nama Obat</th>
                <th class="px-4 py-3">Jenis</th>
                <th class="px-4 py-3 text-right">Total Diresepkan</th>
                <th class="px-4 py-3 text-right">Sisa Stok</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rowsObat as $ob): ?>
                <tr class="transition hover:bg-slate-50">
                  <td class="px-4 py-3 font-medium text-slate-900"><?= e($ob['nama_obat'] ?? '-') ?> <span class="text-xs text-slate-400">(<?= e($ob['satuan'] ?? '') ?>)</span></td>
                  <td class="px-4 py-3 text-slate-600"><?= e($ob['jenis_obat'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-right font-semibold text-sky-700"><?= e($ob['total_diresepkan'] ?? 0) ?></td>
                  <td class="px-4 py-3 text-right font-semibold text-slate-700"><?= e($ob['sisa_stok'] ?? 0) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB 3: PESERTA AKTIF BELUM BEROBAT, PESERTA RSU KELAS B & FASKES -->
    <section id="tab-peserta" class="tab-panel hidden anim-enter space-y-6">
      <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
          <div class="border-b border-slate-100 px-5 py-4">
            <h3 class="text-base font-bold text-slate-900">Peserta BPJS Aktif Belum Pernah Berobat (<?= count($rowsBelumBerobat) ?>)</h3>
            <p class="text-xs text-slate-500">Peserta berstatus Aktif tanpa riwayat pada kunjungan_berobat</p>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
              <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
                <tr>
                  <th class="px-4 py-3">No. BPJS</th>
                  <th class="px-4 py-3">Nama Peserta</th>
                  <th class="px-4 py-3">Faskes Terdaftar</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php if (!empty($rowsBelumBerobat)): ?>
                  <?php foreach ($rowsBelumBerobat as $ps): ?>
                    <tr class="transition hover:bg-emerald-50/40">
                      <td class="px-4 py-3 font-mono text-xs font-semibold text-slate-700"><?= e($ps['nomor_bpjs'] ?? '-') ?></td>
                      <td class="px-4 py-3 font-semibold text-slate-900"><?= e($ps['nama_peserta'] ?? '-') ?></td>
                      <td class="px-4 py-3 text-slate-700"><?= e($ps['faskes_terdaftar'] ?? '-') ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr><td colspan="3" class="px-4 py-6 text-center text-slate-500">Semua peserta aktif sudah pernah berobat.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
          <div class="border-b border-slate-100 px-5 py-4">
            <h3 class="text-base font-bold text-slate-900">Peserta Pernah Dirujuk ke RSU Kelas B (<?= count($rowsPesertaRsuB) ?>)</h3>
            <p class="text-xs text-slate-500">Peserta dengan rujukan ke rumah sakit tipe RSU Kelas B</p>
          </div>
          <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
              <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
                <tr>
                  <th class="px-4 py-3">Nama Peserta</th>
                  <th class="px-4 py-3">Rumah Sakit</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php if (!empty($rowsPesertaRsuB)): ?>
                  <?php foreach ($rowsPesertaRsuB as $pr): ?>
                    <tr class="transition hover:bg-sky-50/40">
                      <td class="px-4 py-3 font-semibold text-slate-900"><?= e($pr['nama_peserta'] ?? '-') ?> <span class="block font-mono text-xs font-normal text-slate-500"><?= e($pr['nomor_bpjs'] ?? '-') ?></span></td>
                      <td class="px-4 py-3 text-slate-700"><?= e($pr['nama_rs'] ?? '-') ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr><td colspan="2" class="px-4 py-6 text-center text-slate-500">Belum ada rujukan ke RSU Kelas B.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Rekap Kunjungan per Faskes -->
      <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-4">
          <h3 class="text-base font-bold text-slate-900">Rekap Kunjungan per Faskes Tingkat 1</h3>
          <p class="text-xs text-slate-500">Jumlah kunjungan berobat di masing-masing faskes</p>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-900 text-xs font-semibold uppercase text-slate-100">
              <tr>
                <th class="px-4 py-3">Faskes</th>
                <th class="px-4 py-3">Jenis</th>
                <th class="px-4 py-3">Status</th>
                <th class="px-4 py-3 text-right">Kunjungan</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rowsFaskesKunjungan as $fk): ?>
                <tr class="transition hover:bg-slate-50">
                  <td class="px-4 py-3 font-semibold text-slate-900"><?= e($fk['nama_faskes'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-slate-600"><?= e($fk['jenis_faskes'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-slate-600"><?= e($fk['status_faskes'] ?? '-') ?></td>
                  <td class="px-4 py-3 text-right font-bold text-emerald-700"><?= e($fk['jumlah_kunjungan'] ?? 0) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </main>

  <script>
    const kunjunganMap = {};
    <?php foreach ($rowsKunjungan as $rk): ?>
      <?php $kKey = (string)($rk['id_kunjungan'] ?? ''); ?>
      kunjunganMap[<?= json_encode($kKey) ?>] = {
        id: <?= json_encode($kKey) ?>,
        peserta: <?= json_encode((string)($rk['nama_peserta'] ?? '-')) ?>,
        bpjs: <?= json_encode((string)($rk['nomor_bpjs'] ?? '-')) ?>,
        faskes: <?= json_encode((string)($rk['nama_faskes'] ?? '-')) ?>,
        dokter: <?= json_encode((string)($rk['nama_dokter'] ?? '-')) ?>,
        keluhan: <?= json_encode((string)($rk['keluhan'] ?? '-')) ?>,
        catatan: <?= json_encode((string)($rk['catatan_dokter'] ?? '-')) ?>,
        diagnosis: <?= json_encode($detailDiagnosisByKunjungan[$kKey] ?? []) ?>,
        resep: <?= json_encode($detailResepByKunjungan[$kKey] ?? []) ?>
      };
    <?php endforeach; ?>

    function showKunjunganDetail(id) {
      const item = kunjunganMap[String(id)];
      const panel = document.getElementById('detailPanel');
      if (!item || !panel) return;

      document.getElementById('detId').textContent = item.id;
      document.getElementById('detPeserta').textContent = `${item.peserta} (${item.bpjs}) — ${item.faskes}`;
      document.getElementById('detKeluhan').textContent = `Keluhan: ${item.keluhan || '-'}`;
      document.getElementById('detCatatan').textContent = `Dokter: ${item.dokter} | Catatan: ${item.catatan || '-'}`;

      const diagList = document.getElementById('detDiagnosis');
      diagList.innerHTML = '';
      if (item.diagnosis.length > 0) {
        item.diagnosis.forEach((d) => {
          const li = document.createElement('li');
          li.className = 'rounded-lg bg-white px-2.5 py-1.5 ring-1 ring-slate-200';
          li.textContent = `[${d.kode_icd10}] ${d.nama_diagnosis} (${d.jenis_diagnosis})`;
          diagList.appendChild(li);
        });
      } else {
        diagList.innerHTML = '<li class="text-slate-400">Tidak ada data diagnosis tercatat.</li>';
      }

      const resepList = document.getElementById('detResep');
      resepList.innerHTML = '';
      if (item.resep.length > 0) {
        item.resep.forEach((r) => {
          const li = document.createElement('li');
          li.className = 'rounded-lg bg-white px-2.5 py-1.5 ring-1 ring-slate-200';
          li.textContent = `${r.nama_obat} — ${r.jumlah} ${r.satuan} (${r.dosis}, ${r.aturan_pakai})`;
          resepList.appendChild(li);
        });
      } else {
        resepList.innerHTML = '<li class="text-slate-400">Tidak ada resep obat tercatat.</li>';
      }

      panel.classList.remove('hidden');
      panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function closeDetailPanel() {
      document.getElementById('detailPanel')?.classList.add('hidden');
    }

    function switchMode(mode, initialTab = null) {
      const preview = document.getElementById('previewView');
      const workspace = document.getElementById('workspaceView');
      const btnBack = document.getElementById('btnBackPreview');
      const btnEnter = document.getElementById('btnShowWorkspace');

      if (mode === 'workspace') {
        preview.classList.add('hidden');
        workspace.classList.remove('hidden');
        workspace.classList.remove('anim-enter');
        void workspace.offsetWidth;
        workspace.classList.add('anim-enter');
        btnEnter?.classList.add('hidden');
        btnBack?.classList.remove('hidden');
        if (initialTab) switchTab(initialTab);
      } else {
        workspace.classList.add('hidden');
        preview.classList.remove('hidden');
        preview.classList.remove('anim-enter');
        void preview.offsetWidth;
        preview.classList.add('anim-enter');
        btnBack?.classList.add('hidden');
        btnEnter?.classList.remove('hidden');
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function switchTab(tabName) {
      document.querySelectorAll('.tab-panel').forEach((el) => el.classList.add('hidden'));
      const target = document.getElementById('tab-' + tabName);
      if (target) {
        target.classList.remove('hidden');
        target.classList.remove('anim-enter');
        void target.offsetWidth;
        target.classList.add('anim-enter');
      }

      document.querySelectorAll('.tab-btn').forEach((btn) => {
        const active = btn.getAttribute('data-tab') === tabName;
        btn.className = active
          ? 'tab-btn rounded-xl bg-emerald-700 px-4 py-2 text-xs font-bold text-white shadow-sm transition'
          : 'tab-btn rounded-xl bg-white px-4 py-2 text-xs font-semibold text-slate-700 ring-1 ring-slate-200 transition hover:bg-slate-50';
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

    function resetFilter() {
      if (searchInput) searchInput.value = '';
      if (statusFilter) statusFilter.value = '';
      filterRows();
    }

    function exportKunjunganCsv() {
      const lines = [['ID', 'Tanggal', 'No. BPJS', 'Nama Peserta', 'Faskes', 'Dokter', 'Jenis', 'Biaya', 'Status']];
      rows.forEach((row) => {
        if (row.style.display === 'none') return;
        const cells = Array.from(row.querySelectorAll('td')).slice(0, 9);
        lines.push(cells.map((td) => '"' + (td.innerText || '').trim().replace(/"/g, '""') + '"'));
      });
      const csvContent = lines.map((l) => l.join(',')).join('\n');
      const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'kunjungan_bpjs.csv';
      a.click();
      URL.revokeObjectURL(url);
    }

    searchInput?.addEventListener('input', filterRows);
    statusFilter?.addEventListener('change', filterRows);
  </script>
</body>
</html>
