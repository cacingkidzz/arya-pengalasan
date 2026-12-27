<?php
/**
 * Cetak / simpan PDF Laporan Pengeluaran per odalan.
 *
 * Diperbarui 2026-12-02:
 *  - Ditambah **halaman sampul (cover) khusus 1 halaman** (logo, judul LPJ,
 *    nama odalan, tanggal kegiatan, ringkasan nominal, dan kolom tanda tangan
 *    bendahara). Di media cetak tinggi sampul dikunci 270mm + `page-break-after`
 *    sehingga selalu tepat satu halaman dan tabel data mulai di halaman 2.
 *  - Kolom "Kategori" dihapus (laporan cukup menampilkan uraian, rincian,
 *    qty, harga, jumlah). Join ke `kategori_pengeluaran` ikut dihapus.
 *
 * Diperbarui 2026-11-12:
 *  - Mencetak **kedua model data** (pengeluaran lama + transaksi baru). Dulu
 *    odalan 1 (hanya data lama) tercetak kosong, dan odalan 3 hanya data baru.
 *  - `id_odalan` divalidasi + prepared statement (sebelumnya disisipkan mentah
 *    ke SQL → SQL injection).
 *  - Role disamakan dengan menu `laporan_pengeluaran` (admin, bendahara,
 *    bagian_data). Dulu `bagian_data` melihat tombol tetapi ditolak 403.
 *  - Auto-print `onload` diganti toolbar "Cetak / Simpan PDF" + "Kembali".
 */
require_once __DIR__ . '/../security.php';
kbap_guard(['admin', 'bendahara', 'bagian_data'], false);

// Halaman ini dibuka langsung (bukan lewat admin/index.php) sehingga zona waktu
// php.ini (di XAMPP: Europe/Berlin) ikut terpakai. Samakan dengan aplikasi.
date_default_timezone_set('Asia/Makassar');

require_once __DIR__ . '/../koneksi.php';

$esc = static function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};
$fmt_tanggal = static function ($t): string {
    $ts = strtotime((string) $t);
    return $ts ? date('d-m-Y', $ts) : '-';
};
$rupiah = static function ($n): string {
    return number_format((float) $n, 0, ',', '.');
};
$fmt_tanggal_panjang = static function ($t): string {
    $ts = strtotime((string) $t);
    if (!$ts) {
        return '-';
    }
    $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return date('j', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
};

$id_odalan = (isset($_GET['id_odalan']) && is_scalar($_GET['id_odalan'])) ? (int) $_GET['id_odalan'] : 0;

$odalan = null;
if ($id_odalan > 0) {
    $stmt = $koneksi->prepare('SELECT id, nama_odalan, tanggal FROM odalan WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $id_odalan);
        $stmt->execute();
        $odalan = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
}

if (!$odalan) {
    http_response_code(404);
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Odalan tidak ditemukan</title>
        <style>
            body { font-family: Arial, Helvetica, sans-serif; padding: 40px; color: #333; }
            a { color: #0d6efd; }
        </style>
    </head>
    <body>
        <h2>Odalan tidak ditemukan</h2>
        <p>Parameter <code>id_odalan</code> tidak valid atau odalan sudah dihapus.</p>
        <p><a href="../index.php?menu=laporan_pengeluaran">&larr; Kembali ke laporan pengeluaran</a></p>
    </body>
    </html>
    <?php
    exit;
}

$nama_odalan = (string) $odalan['nama_odalan'];
$tanggal_odalan = (string) $odalan['tanggal'];

// ---------------------------------------------------------------------------
// Kumpulkan blok data: catatan lama (per baris) dan nota baru (per nota).
// ---------------------------------------------------------------------------
$blok = [];
$jml_lama = 0;
$jml_nota = 0;
$jml_rincian = 0;
$grand_total = 0.0;

// Model lama
$stmt = $koneksi->prepare(
    "SELECT p.id_pengeluaran,
            DATE(p.tanggal_pengeluaran) AS tanggal,
            p.nama_pengeluaran,
            p.keterangan,
            p.jumlah
     FROM pengeluaran p
     WHERE p.id_piodalan = ?
     ORDER BY p.tanggal_pengeluaran, p.id_pengeluaran"
);
if ($stmt) {
    $stmt->bind_param('i', $id_odalan);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $blok[] = [
            'tanggal'  => (string) $r['tanggal'],
            'rank'     => 0,
            'urut'     => (int) $r['id_pengeluaran'],
            'tipe'     => 'lama',
            'nama'     => (string) $r['nama_pengeluaran'],
            'rincian'  => (string) ($r['keterangan'] ?? ''),
            'jumlah'   => (float) $r['jumlah'],
        ];
        $jml_lama++;
        $grand_total += (float) $r['jumlah'];
    }
    $stmt->close();
}

// Model baru (dikelompokkan per nota)
$nota_map = [];
$stmt = $koneksi->prepare(
    "SELECT DATE(t.tanggal) AS tanggal,
            t.id_transaksi,
            t.keterangan AS nota,
            dt.id_detail,
            dt.nama_barang,
            dt.satuan,
            dt.harga,
            dt.jumlah AS qty,
            dt.total
     FROM detail_transaksi dt
     JOIN transaksi t ON t.id_transaksi = dt.id_transaksi
     WHERE t.id_piodalan = ?
     ORDER BY t.tanggal, t.id_transaksi, dt.id_detail"
);
if ($stmt) {
    $stmt->bind_param('i', $id_odalan);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $id_t = (int) $r['id_transaksi'];
        if (!isset($nota_map[$id_t])) {
            $nota_map[$id_t] = [
                'tanggal' => (string) $r['tanggal'],
                'rank'    => 1,
                'urut'    => $id_t,
                'tipe'    => 'nota',
                'nama'    => (string) ($r['nota'] ?? ''),
                'items'   => [],
                'total'   => 0.0,
            ];
        }
        $nota_map[$id_t]['items'][] = [
            'nama'  => (string) $r['nama_barang'],
            'qty'   => (float) $r['qty'],
            'satuan' => (string) $r['satuan'],
            'harga' => (float) $r['harga'],
            'total' => (float) $r['total'],
        ];
        $nota_map[$id_t]['total'] += (float) $r['total'];
        $jml_rincian++;
        $grand_total += (float) $r['total'];
    }
    $stmt->close();
}
foreach ($nota_map as $n) {
    $blok[] = $n;
    $jml_nota++;
}

usort($blok, static function ($a, $b) {
    $c = strcmp((string) $a['tanggal'], (string) $b['tanggal']);
    if ($c !== 0) {
        return $c;
    }
    if ($a['rank'] !== $b['rank']) {
        return $a['rank'] <=> $b['rank'];
    }
    return $a['urut'] <=> $b['urut'];
});

// Kelompokkan per tanggal untuk subtotal harian.
$per_tanggal = [];
foreach ($blok as $b) {
    $per_tanggal[$b['tanggal']][] = $b;
}

// Penandatangan laporan (dapat disesuaikan untuk tiap odalan).
// Default di bawah dipakai bila baris `penandatangan_odalan` untuk odalan ini
// belum ada / nama kosong / tabel belum dibuat (sebelum migrasi di produksi).
$nama_ketua_panitia = 'I Gusti Ngurah Ardana';
$nama_bendahara     = 'I Gusti Ngurah Winaya';
$nama_ketua_umum    = 'I Gusti Ngurah Susatia Putra';

$folder_ttd = __DIR__ . '/../uploads/ttd';
$ttd_ketua_panitia_url = '';
$ttd_bendahara_url     = '';
$ttd_ketua_umum_url    = '';
$error_penandatangan   = '';

try {
    if ($stmt = $koneksi->prepare(
        'SELECT nama_ketua_panitia, ttd_ketua_panitia,
                nama_bendahara, ttd_bendahara,
                nama_ketua_umum, ttd_ketua_umum
           FROM penandatangan_odalan
          WHERE id_odalan = ? LIMIT 1'
    )) {
        $stmt->bind_param('i', $id_odalan);
        $stmt->execute();
        $pt = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($pt) {
            if (trim((string) ($pt['nama_ketua_panitia'] ?? '')) !== '') {
                $nama_ketua_panitia = trim((string) $pt['nama_ketua_panitia']);
            }
            if (trim((string) ($pt['nama_bendahara'] ?? '')) !== '') {
                $nama_bendahara = trim((string) $pt['nama_bendahara']);
            }
            if (trim((string) ($pt['nama_ketua_umum'] ?? '')) !== '') {
                $nama_ketua_umum = trim((string) $pt['nama_ketua_umum']);
            }

            $ambil_ttd = static function ($file) use ($folder_ttd): string {
                $file = basename((string) $file);
                if ($file !== '' && is_file($folder_ttd . DIRECTORY_SEPARATOR . $file)) {
                    return '../uploads/ttd/' . rawurlencode($file);
                }
                return '';
            };
            $ttd_ketua_panitia_url = $ambil_ttd($pt['ttd_ketua_panitia'] ?? '');
            $ttd_bendahara_url     = $ambil_ttd($pt['ttd_bendahara'] ?? '');
            $ttd_ketua_umum_url    = $ambil_ttd($pt['ttd_ketua_umum'] ?? '');
        }
    }
} catch (Throwable $e) {
    // Tabel belum ada / gagal dibaca: tetap cetak dengan nama default.
    $error_penandatangan = $e->getMessage();
    error_log('cetak_pdf penandatangan: ' . $e->getMessage());
}

$logo_path = __DIR__ . '/../dist/assets/img/bg-logo.png';
$logo_url  = '../dist/assets/img/bg-logo.png';
$jumlah_baris = $jml_lama + $jml_rincian;
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LPJ Pengeluaran - <?= $esc($nama_odalan) ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10pt;
            color: #222;
            margin: 0;
            padding: 12px;
            background: #f1f5f9;
        }
        .sheet {
            background: #fff;
            max-width: 210mm;
            margin: 0 auto;
            padding: 12mm 10mm;
            box-shadow: 0 2px 10px rgba(0, 0, 0, .12);
        }
        .sheet + .sheet { margin-top: 10mm; }

        /* ---------- Halaman sampul (dipaksa tepat 1 halaman) ---------- */
        .sheet.cover {
            display: flex;
            flex-direction: column;
            min-height: 297mm;
            padding: 0;
        }
        .cover-frame {
            flex: 1 1 auto;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            margin: 6mm;
            padding: 10mm 12mm;
            border: 4px double #1e293b;
            text-align: center;
        }
        .cover-top img { display: block; margin: 0 auto 8px; }
        .cover-org {
            font-size: 11pt;
            font-weight: bold;
            letter-spacing: 2px;
            text-transform: uppercase;
        }
        .cover-loc {
            font-size: 9pt;
            letter-spacing: 4px;
            text-transform: uppercase;
            color: #475569;
            margin-top: 3px;
        }
        .cover-mid { margin: 12mm 0; }
        .cover-kicker {
            font-size: 10pt;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #475569;
        }
        .cover-judul {
            margin: 6px 0 0;
            font-size: 30pt;
            line-height: 1.15;
            letter-spacing: 2px;
            text-transform: uppercase;
        }
        .cover-rule {
            width: 40mm;
            height: 3px;
            background: #1e293b;
            margin: 7mm auto;
        }
        .cover-odalan { font-size: 15pt; font-weight: bold; }
        .cover-tanggal { margin-top: 10px; font-size: 10pt; color: #334155; }
        .cover-tanggal strong { font-size: 11.5pt; }
        .cover-box {
            width: 132mm;
            margin: 0 auto;
            border-collapse: collapse;
            font-size: 9.5pt;
        }
        .cover-box td { border: 1px solid #cbd5e1; padding: 5px 10px; }
        .cover-box .label { text-align: left; color: #475569; }
        .cover-box .nilai { text-align: right; font-weight: bold; }
        .cover-box tr.total td { background: #f1f5f9; font-size: 10.5pt; }
        .cover-bottom { font-size: 9.5pt; color: #334155; }
        .cover-bottom .jabatan { font-weight: bold; }
        .cover-bottom .ruang { height: 16mm; }
        .cover-catatan {
            margin-top: 6mm;
            font-size: 8pt;
            font-style: italic;
            color: #64748b;
        }
        .toolbar {
            max-width: 210mm;
            margin: 0 auto 10px;
            display: flex;
            gap: 8px;
            justify-content: flex-end;
        }
        .toolbar a, .toolbar button {
            font: inherit;
            font-size: 9pt;
            text-decoration: none;
            border: 1px solid #94a3b8;
            background: #fff;
            color: #1e293b;
            padding: 6px 14px;
            border-radius: 6px;
            cursor: pointer;
        }
        .toolbar button.primary {
            background: #0d6efd;
            border-color: #0d6efd;
            color: #fff;
        }
        .toolbar .toolbar-note {
            margin-right: auto;
            font-size: 8.5pt;
            color: #92400e;
            background: #fef3c7;
            border: 1px solid #fcd34d;
            padding: 5px 10px;
            border-radius: 6px;
        }
        .toolbar .toolbar-note a {
            border: 0;
            padding: 0;
            background: transparent;
            color: #92400e;
            text-decoration: underline;
        }
        .header { text-align: center; margin-bottom: 12px; }
        .header img { display: block; margin: 0 auto 6px; }
        .header h2 { margin: 0; font-size: 13pt; letter-spacing: .5px; text-transform: uppercase; }
        .header .odalan { font-weight: bold; font-size: 11pt; margin-top: 4px; }
        .header .tanggal { font-style: italic; font-size: 9pt; color: #555; }

        .ringkasan {
            width: 100%;
            border-collapse: collapse;
            margin: 10px 0 12px;
            font-size: 9pt;
        }
        .ringkasan td {
            border: 1px solid #cbd5e1;
            padding: 5px 8px;
        }
        .ringkasan .label { color: #475569; width: 18%; }
        .ringkasan .nilai { font-weight: bold; }

        table.data {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        table.data th, table.data td {
            border: 1px solid #000;
            padding: 3px 4px;
            font-size: 8pt;
            vertical-align: top;
            word-wrap: break-word;
        }
        /* Nominal jangan terpotong di tengah angka (mis. grand total). */
        table.data td.text-right { white-space: nowrap; }
        table.data th {
            background: #e2e8f0;
            text-transform: uppercase;
            font-size: 7.5pt;
            text-align: center;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .fw-bold { font-weight: bold; }
        tr.subtotal td { background: #f1f5f9; font-weight: bold; }
        tr.subtotal-nota td { background: #f8fafc; font-style: italic; }
        tr.grand td { background: #e2e8f0; font-weight: bold; }

        .ttd {
            width: 100%;
            margin-top: 28px;
            border: none;
            font-size: 9pt;
        }
        .ttd td { border: none; text-align: center; padding: 0; }
        .ttd .ruang {
            height: 55px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .ttd .ttd-nama { font-weight: bold; }
        .ttd-dua { display: flex; align-items: flex-start; }
        .ttd-dua .ttd-blok { flex: 1 1 50%; }
        .ttd-tengah { margin-top: 12px; line-height: 1.35; }
        .ttd .ruang-mengetahui {
            height: 45px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .ttd .ttd-img {
            display: block;
            max-height: 52px;
            max-width: 140px;
            width: auto;
            height: auto;
            object-fit: contain;
        }
        .ttd .ruang-mengetahui .ttd-img { max-height: 42px; }

        @media print {
            @page { size: A4 portrait; margin: 10mm; }
            body { background: #fff; padding: 0; font-size: 9pt; }
            .sheet { box-shadow: none; max-width: none; padding: 0; margin: 0; }
            .no-print { display: none !important; }
            tr { page-break-inside: avoid; }
            thead { display: table-header-group; }

            /* Sampul: tinggi dikunci 270mm (area cetak A4 = 277mm) dan dipaksa
               pindah halaman setelahnya, sehingga selalu tepat 1 halaman. */
            .sheet.cover {
                min-height: 0;
                height: 270mm;
                page-break-after: always;
                break-after: page;
            }
            .sheet.cover + .sheet { margin-top: 0; }
            .cover-frame { margin: 0; }
            .cover-mid { margin: 10mm 0; }
            .cover-bottom .ruang { height: 14mm; }

            /* Blok tanda tangan jangan terpotong ke halaman berikutnya. */
            .ttd { page-break-inside: avoid; break-inside: avoid; margin-top: 20px; }
            .ttd .ruang { height: 45px; }
            .ttd .ruang-mengetahui { height: 40px; }
            .ttd .ttd-img { max-height: 42px; max-width: 120px; }
            .ttd .ruang-mengetahui .ttd-img { max-height: 34px; }
        }
    </style>
</head>

<body>
    <div class="toolbar no-print">
        <?php if ($error_penandatangan !== '' && in_array('penandatangan', kbap_allowed_menus(kbap_role()), true)): ?>
            <span class="toolbar-note">
                Tabel <code>penandatangan_odalan</code> belum terbaca — laporan memakai nama default.
                <a href="../index.php?menu=penandatangan&id_odalan=<?= (int) $id_odalan ?>#odalan-<?= (int) $id_odalan ?>">Lihat diagnosa</a>
            </span>
        <?php endif; ?>
        <a href="../index.php?menu=laporan_pengeluaran&id_piodalan=<?= (int) $id_odalan ?>">&larr; Kembali</a>
        <?php if (in_array('penandatangan', kbap_allowed_menus(kbap_role()), true)): ?>
            <a href="../index.php?menu=penandatangan&id_odalan=<?= (int) $id_odalan ?>#odalan-<?= (int) $id_odalan ?>">Atur Penandatangan</a>
        <?php endif; ?>
        <button type="button" class="primary" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>

    <div class="sheet cover">
        <div class="cover-frame">
            <div class="cover-top">
                <?php if (is_file($logo_path)): ?>
                    <img src="<?= $esc($logo_url) ?>" alt="Logo" width="86">
                <?php endif; ?>
                <div class="cover-org">Merajan Agung Arya Pengalasan Pusat</div>
                <div class="cover-loc">Bedulu</div>
            </div>

            <div class="cover-mid">
                <div class="cover-kicker">Laporan Pertanggung Jawaban</div>
                <h1 class="cover-judul">Pengeluaran</h1>
                <div class="cover-rule"></div>
                <div class="cover-odalan"><?= $esc($nama_odalan) ?></div>
                <div class="cover-tanggal">
                    Tanggal Kegiatan<br>
                    <strong><?= $esc($fmt_tanggal_panjang($tanggal_odalan)) ?></strong>
                </div>
            </div>

            <div class="cover-box-wrap">
                <table class="cover-box">
                    <tr class="total">
                        <td class="label">Total Pengeluaran</td>
                        <td class="nilai">Rp <?= $esc($rupiah($grand_total)) ?></td>
                    </tr>
                    <tr>
                        <td class="label">Jumlah Baris Catatan</td>
                        <td class="nilai"><?= (int) $jumlah_baris ?> baris</td>
                    </tr>
                    <tr>
                        <td class="label">Catatan Lama / Nota</td>
                        <td class="nilai"><?= (int) $jml_lama ?> / <?= (int) $jml_nota ?></td>
                    </tr>
                    <tr>
                        <td class="label">Rincian Barang (Nota)</td>
                        <td class="nilai"><?= (int) $jml_rincian ?> item</td>
                    </tr>
                </table>
            </div>

            <div class="cover-bottom">
                <div>Bedulu, <?= $esc($fmt_tanggal_panjang(date('Y-m-d'))) ?></div>
                <div class="cover-catatan">
                    Dokumen dicetak dari Sistem Informasi Merajan Agung Arya Pengalasan Pusat
                    pada <?= $esc(date('d-m-Y H:i')) ?> WITA.
                </div>
            </div>
        </div>
    </div>

    <div class="sheet">
        <div class="header">
            <?php if (is_file($logo_path)): ?>
                <img src="<?= $esc($logo_url) ?>" alt="Logo" width="46">
            <?php endif; ?>
            <h2>Laporan Pertanggung Jawaban Pengeluaran</h2>
            <div class="odalan"><?= $esc($nama_odalan) ?></div>
            <div class="tanggal">Tanggal Kegiatan: <?= $esc($fmt_tanggal($tanggal_odalan)) ?></div>
        </div>

        <table class="ringkasan">
            <tr>
                <td class="label">Total Pengeluaran</td>
                <td class="nilai text-right" style="width:22%;">Rp <?= $esc($rupiah($grand_total)) ?></td>
                <td class="label">Jumlah Baris</td>
                <td class="nilai text-right"><?= (int) $jumlah_baris ?></td>
            </tr>
            <tr>
                <td class="label">Catatan Lama</td>
                <td class="nilai text-right"><?= (int) $jml_lama ?></td>
                <td class="label">Nota / Rincian</td>
                <td class="nilai text-right"><?= (int) $jml_nota ?> / <?= (int) $jml_rincian ?></td>
            </tr>
        </table>

        <table class="data">
            <?php
            // Lebar Nota/Uraian mengikuti isian terpanjang: minimal 15% agar header
            // "NOTA / URAIAN" muat satu baris, maksimal 20% agar Rincian tidak terhimpit.
            // Perkiraan 1,75 mm per karakter pada font 8pt + padding 2,65 mm, lebar A4 190 mm.
            $nota_maks = 0;
            foreach ($blok as $b) {
                $panjang = function_exists('mb_strlen')
                    ? mb_strlen((string) $b['nama'])
                    : strlen((string) $b['nama']);
                if ($panjang > $nota_maks) {
                    $nota_maks = $panjang;
                }
            }
            $lebar_nota = (int) min(20, max(15, ceil(($nota_maks * 1.75 + 2.65) / 190 * 100)));
            // Sisa: 100 - (No 4,5 + Tanggal 12 + Qty 9 + Harga 10 + Jumlah 16,5)
            $lebar_rincian = 48 - $lebar_nota;
            $pct = static function ($v): string {
                return number_format((float) $v, 1, '.', '');
            };
            ?>
            <colgroup>
                <col style="width: 4.5%;">
                <col style="width: 12%;">
                <col style="width: <?= $pct($lebar_nota) ?>%;">
                <col style="width: <?= $pct($lebar_rincian) ?>%;">
                <col style="width: 9%;">
                <col style="width: 10%;">
                <col style="width: 16.5%;">
            </colgroup>
            <thead>
                <tr>
                    <th>No</th>
                    <th>Tanggal</th>
                    <th>Nota / Uraian</th>
                    <th>Rincian</th>
                    <th>Qty</th>
                    <th>Harga</th>
                    <th>Jumlah</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($per_tanggal)): ?>
                    <tr>
                        <td colspan="7" class="text-center" style="padding: 14px;">
                            Belum ada pengeluaran untuk odalan ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php
                    $no = 1;
                    foreach ($per_tanggal as $tanggal => $daftar):
                        $subtotal = 0.0;
                        foreach ($daftar as $b) {
                            $subtotal += $b['tipe'] === 'nota' ? (float) $b['total'] : (float) $b['jumlah'];
                        }
                    ?>
                        <?php foreach ($daftar as $b): ?>
                            <?php if ($b['tipe'] === 'lama'): ?>
                                <tr>
                                    <td class="text-center"><?= $no++ ?></td>
                                    <td class="text-center"><?= $esc($fmt_tanggal($b['tanggal'])) ?></td>
                                    <td><?= $esc($b['nama'] !== '' ? $b['nama'] : '-') ?></td>
                                    <td><?= $esc($b['rincian'] !== '' ? $b['rincian'] : '-') ?></td>
                                    <td class="text-center">-</td>
                                    <td class="text-right">-</td>
                                    <td class="text-right"><?= $esc($rupiah($b['jumlah'])) ?></td>
                                </tr>
                            <?php else: ?>
                                <?php $jml_item = count($b['items']); ?>
                                <?php foreach ($b['items'] as $i => $it): ?>
                                    <tr>
                                        <?php if ($i === 0): ?>
                                            <td class="text-center" rowspan="<?= (int) $jml_item ?>"><?= $no++ ?></td>
                                            <td class="text-center" rowspan="<?= (int) $jml_item ?>"><?= $esc($fmt_tanggal($b['tanggal'])) ?></td>
                                            <td rowspan="<?= (int) $jml_item ?>"><?= $esc($b['nama'] !== '' ? $b['nama'] : 'Nota') ?></td>
                                        <?php endif; ?>
                                        <td><?= $esc($it['nama'] !== '' ? $it['nama'] : '-') ?></td>
                                        <td class="text-center">
                                            <?= $esc(rtrim(rtrim(number_format((float) $it['qty'], 2, ',', '.'), '0'), ',')) ?>
                                            <?= $esc($it['satuan']) ?>
                                        </td>
                                        <td class="text-right"><?= $esc($rupiah($it['harga'])) ?></td>
                                        <td class="text-right"><?= $esc($rupiah($it['total'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="subtotal-nota">
                                    <td colspan="6" class="text-right">Total <?= $esc($b['nama'] !== '' ? $b['nama'] : 'nota') ?></td>
                                    <td class="text-right"><?= $esc($rupiah($b['total'])) ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <tr class="subtotal">
                            <td colspan="6" class="text-right">Subtotal <?= $esc($fmt_tanggal($tanggal)) ?></td>
                            <td class="text-right"><?= $esc($rupiah($subtotal)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="grand">
                        <td colspan="6" class="text-right" style="padding: 7px;">GRAND TOTAL KESELURUHAN</td>
                        <td class="text-right" style="padding: 7px;">Rp <?= $esc($rupiah($grand_total)) ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <table class="ttd">
            <tr>
                <td colspan="2">
                    <div class="ttd-tanggal">Bedulu, <?= $esc(date('d-m-Y')) ?></div>
                    <div class="ttd-dua">
                        <div class="ttd-blok">
                            <div>Ketua Panitia Odalan</div>
                            <div class="ruang">
                                <?php if ($ttd_ketua_panitia_url !== ''): ?>
                                    <img class="ttd-img" src="<?= $esc($ttd_ketua_panitia_url) ?>" alt="Tanda tangan Ketua Panitia Odalan">
                                <?php endif; ?>
                            </div>
                            <div class="ttd-nama">( <?= $esc($nama_ketua_panitia) ?> )</div>
                        </div>
                        <div class="ttd-blok">
                            <div>Bendahara Odalan</div>
                            <div class="ruang">
                                <?php if ($ttd_bendahara_url !== ''): ?>
                                    <img class="ttd-img" src="<?= $esc($ttd_bendahara_url) ?>" alt="Tanda tangan Bendahara Odalan">
                                <?php endif; ?>
                            </div>
                            <div class="ttd-nama">( <?= $esc($nama_bendahara) ?> )</div>
                        </div>
                    </div>
                    <div class="ttd-tengah">
                        <div class="fw-bold">Mengetahui,</div>
                        <div>Ketua Umum KBAP Pusat</div>
                        <div class="ruang-mengetahui">
                            <?php if ($ttd_ketua_umum_url !== ''): ?>
                                <img class="ttd-img" src="<?= $esc($ttd_ketua_umum_url) ?>" alt="Tanda tangan Ketua Umum KBAP Pusat">
                            <?php endif; ?>
                        </div>
                        <div class="ttd-nama">( <?= $esc($nama_ketua_umum) ?> )</div>
                    </div>
                </td>
            </tr>
        </table>
    </div>
</body>

</html>
