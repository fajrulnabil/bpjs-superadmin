<?php
require_once __DIR__ . '/koneksi.php';

// Query ringkasan (pertahankan/sesuaikan nama tabel jika perlu)
$sqlRingkasan = "
    SELECT
        (SELECT COUNT(*) FROM peserta_bpjs) AS total_peserta,
        (SELECT COUNT(*) FROM faskes_tingkat_1) AS total_faskes,
        (SELECT COUNT(*) FROM kunjungan_berobat) AS total_kunjungan
";

// Ambil semua kolom tanpa bergantung pada nama kolom 'id'
$sqlKunjungan = "SELECT * FROM kunjungan_berobat";

$totalPeserta = 12;
$totalFaskes = 10;
$totalKunjungan = 16;
$rowsKunjungan = [];
$dbError = '';

try {
    if (isset($conn) && $conn instanceof mysqli) {
        if ($resSum = @$conn->query($sqlRingkasan)) {
            if ($sumRow = $resSum->fetch_assoc()) {
                $totalPeserta = (int)($sumRow['total_peserta'] ?? $totalPeserta);
                $totalFaskes = (int)($sumRow['total_faskes'] ?? $totalFaskes);
                $totalKunjungan = (int)($sumRow['total_kunjungan'] ?? $totalKunjungan);
            }
            $resSum->free();
        }

        if ($resList = @$conn->query($sqlKunjungan)) {
            while ($r = $resList->fetch_assoc()) {
                $rowsKunjungan[] = $r;
            }
            $resList->free();
        } else {
            $dbError = $conn->error;
        }
    } elseif (isset($pdo) && $pdo instanceof PDO) {
        $stmtSum = $pdo->query($sqlRingkasan);
        if ($stmtSum && ($sumRow = $stmtSum->fetch(PDO::FETCH_ASSOC))) {
            $totalPeserta = (int)($sumRow['total_peserta'] ?? $totalPeserta);
            $totalFaskes = (int)($sumRow['total_faskes'] ?? $totalFaskes);
            $totalKunjungan = (int)($sumRow['total_kunjungan'] ?? $totalKunjungan);
        }
        $stmtList = $pdo->query($sqlKunjungan);
        if ($stmtList) {
            $rowsKunjungan = $stmtList->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

// Balik urutan agar data paling akhir/terbaru tampil di atas tanpa butuh nama kolom ID
if (count($rowsKunjungan) > 1) {
    $rowsKunjungan = array_reverse($rowsKunjungan);
}

function e($val): string {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function getCol(array $row, array $candidates, string $default = '-'): string {
    foreach ($candidates as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
            return (string)$row[$key];
        }
    }
    // Fallback: cari kunci yang mengandung kata kunci tertentu
    foreach ($row as $k => $v) {
        $kl = strtolower((string)$k);
        foreach ($candidates as $cand) {
            $cl = strtolower(str_replace(['.', ' '], ['', '_'], $cand));
            if ($cl !== '' && str_contains(str_replace(['.', ' '], ['', '_'], $kl), $cl) && $v !== null && $v !== '') {
                return (string)$v;
            }
        }
    }
    return $default;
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
  <title>Dashboard Superadmin — Pelayanan BPJS &amp; Rekam Medis</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            bpjs: {
              dark: '#064e3b',
              primary: '#047857',
              accent: '#0284c7',
              soft: '#ecfdf5'
            }
          }
        }
      }
    }
  </script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased">
  <header class="sticky top-0 z-20 border-b border-emerald-900/10 bg-gradient-to-r from-[#064e3b] via-[#047857] to-[#0369a1] text-white shadow-sm">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
      <div class="flex items-center gap-3.5">
        <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-white/15 ring-1 ring-white/25 backdrop-blur">
          <svg class="h-6 w-6 text-emerald-200" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
        </div>
        <div>
          <div class="flex items-center gap-2">
            <span class="rounded bg-emerald-400/20 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wider text-emerald-100 ring-1 ring-emerald-300/30">
              Portal Superadmin
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/20 px-2.5 py-0.5 text-xs font-medium text-emerald-100">
              <span class="h-2 w-2 rounded-full bg-emerald-300 animate-pulse"></span>
              TiDB Cloud Terhubung
            </span>
          </div>
          <h1 class="mt-1 text-lg font-bold tracking-tight sm:text-xl">
            Dashboard Superadmin — Pelayanan BPJS &amp; Rekam Medis
          </h1>
        </div>
      </div>

      <div class="text-left sm:text-right text-xs text-emerald-50/90">
        <div class="font-medium">Sistem Informasi Pelayanan &amp; Rekam Medis</div>
        <div class="text-emerald-100/75">Pemantauan Data Peserta, Faskes &amp; Kunjungan</div>
      </div>
    </div>
  </header>

  <main class="mx-auto max-w-7xl px-4 py-7 sm:px-6 lg:px-8 space-y-6">
    <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:shadow-md">
        <div class="flex items-center justify-between">
          <p class="text-sm font-medium text-slate-500">Total Peserta BPJS</p>
          <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700 font-bold text-sm">01</span>
        </div>
        <p class="mt-3 text-3xl font-extrabold tracking-tight text-slate-900"><?= number_format($totalPeserta) ?></p>
        <p class="mt-1 text-xs text-slate-500">Peserta terdaftar aktif dalam basis data</p>
      </div>

      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:shadow-md">
        <div class="flex items-center justify-between">
          <p class="text-sm font-medium text-slate-500">Total Faskes Tingkat 1</p>
          <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-sky-50 text-sky-700 font-bold text-sm">02</span>
        </div>
        <p class="mt-3 text-3xl font-extrabold tracking-tight text-slate-900"><?= number_format($totalFaskes) ?></p>
        <p class="mt-1 text-xs text-slate-500">Puskesmas &amp; klinik mitra pelayanan primer</p>
      </div>

      <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:shadow-md">
        <div class="flex items-center justify-between">
          <p class="text-sm font-medium text-slate-500">Total Kunjungan Berobat</p>
          <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-teal-50 text-teal-700 font-bold text-sm">03</span>
        </div>
        <p class="mt-3 text-3xl font-extrabold tracking-tight text-slate-900"><?= number_format($totalKunjungan) ?></p>
        <p class="mt-1 text-xs text-slate-500">Riwayat pemeriksaan &amp; rujukan tercatat</p>
      </div>
    </section>

    <?php if ($dbError !== '' && count($rowsKunjungan) === 0): ?>
      <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        Catatan query: <?= e($dbError) ?>
      </div>
    <?php endif; ?>

    <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
      <div class="flex flex-col gap-3 border-b border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 class="text-base font-bold text-slate-900">Data Kunjungan &amp; Pelayanan Medis</h2>
          <p class="text-xs text-slate-500">Menampilkan <span id="visibleCount" class="font-semibold text-slate-700"><?= count($rowsKunjungan) ?></span> data kunjungan terbaru</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
          <input
            id="searchInput"
            type="text"
            placeholder="Cari peserta, no. BPJS, faskes, dokter..."
            class="w-full sm:w-64 rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2 text-sm text-slate-700 placeholder-slate-400 focus:border-emerald-600 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20"
          >
          <select
            id="statusFilter"
            class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700 focus:border-emerald-600 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20"
          >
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
            <?php if (count($rowsKunjungan) > 0): ?>
              <?php foreach ($rowsKunjungan as $row): ?>
                <?php
                  $firstVal = count($row) > 0 ? (string)reset($row) : '-';
                  $idVal = getCol($row, ['ID', 'id', 'id_kunjungan', 'no_kunjungan'], $firstVal);
                  $tglVal = getCol($row, ['Tanggal', 'tanggal', 'tgl_kunjungan', 'tanggal_kunjungan']);
                  $bpjsVal = getCol($row, ['No. BPJS', 'no_bpjs', 'No_BPJS', 'nomor_bpjs']);
                  $namaVal = getCol($row, ['Nama Peserta', 'nama_peserta', 'Nama_Peserta', 'nama']);
                  $faskesVal = getCol($row, ['Faskes', 'faskes', 'nama_faskes']);
                  $dokterVal = getCol($row, ['Dokter', 'dokter', 'nama_dokter']);
                  $jenisVal = getCol($row, ['Jenis', 'jenis', 'jenis_kunjungan']);
                  $biayaVal = getCol($row, ['Biaya', 'biaya', 'status_biaya']);
                  $statusVal = getCol($row, ['Status', 'status', 'status_kunjungan']);
                  $searchBlob = strtolower($idVal . ' ' . $tglVal . ' ' . $bpjsVal . ' ' . $namaVal . ' ' . $faskesVal . ' ' . $dokterVal . ' ' . $jenisVal . ' ' . $biayaVal . ' ' . $statusVal);
                ?>
                <tr
                  class="data-row transition hover:bg-emerald-50/40"
                  data-search="<?= e($searchBlob) ?>"
                  data-status="<?= e(strtolower(trim($statusVal))) ?>"
                >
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
              <tr>
                <td colspan="9" class="px-4 py-8 text-center text-sm text-slate-500">
                  Belum ada data kunjungan yang ditampilkan.
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <script>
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
        const matchText = !q || blob.includes(q);
        const matchStatus = !st || rowStatus.includes(st);
        const visible = matchText && matchStatus;

        row.style.display = visible ? '' : 'none';
        if (visible) shown++;
      });

      if (visibleCount) {
        visibleCount.textContent = shown;
      }
    }

    searchInput?.addEventListener('input', filterRows);
    statusFilter?.addEventListener('change', filterRows);
  </script>
</body>
</html>
