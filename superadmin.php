<?php
require_once "koneksi.php";

// Hitung ringkasan data utama
$jml_peserta = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM peserta_bpjs"))['total'];
$jml_faskes  = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM faskes_tingkat_1"))['total'];
$jml_kunjungan = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM kunjungan_berobat"))['total'];

// Ambil daftar kunjungan terbaru
$sql = "SELECT 
            kb.id_kunjungan,
            kb.tanggal_kunjungan,
            p.nomor_bpjs,
            p.nama_peserta,
            f.nama_faskes,
            d.nama_dokter,
            kb.jenis_kunjungan,
            kb.status_biaya,
            kb.status_pelayanan
        FROM kunjungan_berobat kb
        JOIN peserta_bpjs p ON kb.id_peserta = p.id_peserta
        JOIN faskes_tingkat_1 f ON kb.id_faskes = f.id_faskes
        JOIN dokter d ON kb.id_dokter = d.id_dokter
        ORDER BY kb.id_kunjungan DESC";

$hasil = mysqli_query($conn, $sql);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Superadmin - Layanan BPJS & Rekam Medis</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 24px; background: #f5f7fa; }
        .kartu-wrapper { display: flex; gap: 16px; margin-bottom: 24px; }
        .kartu { background: #fff; padding: 16px 20px; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        .angka { font-size: 24px; font-weight: bold; margin-top: 6px; }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: left; font-size: 14px; }
        th { background: #1e293b; color: #fff; }
        tr:nth-child(even) { background: #f8fafc; }
    </style>
</head>
<body>
    <h2>Dashboard Superadmin — Pelayanan BPJS & Rekam Medis</h2>

    <div class="kartu-wrapper">
        <div class="kartu">
            <div>Total Peserta BPJS</div>
            <div class="angka"><?= $jml_peserta ?></div>
        </div>
        <div class="kartu">
            <div>Total Faskes Tingkat 1</div>
            <div class="angka"><?= $jml_faskes ?></div>
        </div>
        <div class="kartu">
            <div>Total Kunjungan Berobat</div>
            <div class="angka"><?= $jml_kunjungan ?></div>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Tanggal</th>
                <th>No. BPJS</th>
                <th>Nama Peserta</th>
                <th>Faskes</th>
                <th>Dokter</th>
                <th>Jenis</th>
                <th>Biaya</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php while ($row = mysqli_fetch_assoc($hasil)): ?>
            <tr>
                <td><?= htmlspecialchars($row['id_kunjungan']) ?></td>
                <td><?= htmlspecialchars($row['tanggal_kunjungan']) ?></td>
                <td><?= htmlspecialchars($row['nomor_bpjs']) ?></td>
                <td><?= htmlspecialchars($row['nama_peserta']) ?></td>
                <td><?= htmlspecialchars($row['nama_faskes']) ?></td>
                <td><?= htmlspecialchars($row['nama_dokter']) ?></td>
                <td><?= htmlspecialchars($row['jenis_kunjungan']) ?></td>
                <td><?= htmlspecialchars($row['status_biaya']) ?></td>
                <td><?= htmlspecialchars($row['status_pelayanan']) ?></td>
            </tr>
            <?php endwhile; ?>
        </tbody>
    </table>
</body>
</html>