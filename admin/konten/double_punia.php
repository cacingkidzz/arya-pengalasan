<?php
require_once __DIR__ . '/../security.php';
kbap_guard_menu('double_punia'); // wajib login + hak akses menu

require_once __DIR__ . '/../koneksi.php';

// =====================================================================
// HALAMAN BARU (2026-11-30)
// Deteksi "dobel penulisan" dana punia.
//
// Kunci deteksi: kombinasi (id_piodalan + nama_donatur + jumlah_punia +
// tanggal_punia) yang muncul lebih dari satu kali. Kolom `alamat`,
// `keterangan`, dan `metode_pembayaran` sengaja TIDAK ikut dikunci karena
// pada data nyata punia ganda sering ditulis dengan alamat/keterangan
// berbeda (mis. "Kawan Gianyar" vs "Bongkasa", atau nama sama dengan
// alamat kosong).
//
// Halaman ini hanya MEMBACA data. Tindakan hapus memakai endpoint resmi
// `aksi/aksi_dana_punia.php?aksi=hapus` (CSRF + audit_log), dengan
// `sumber=double` agar setelah dihapus pengguna kembali ke halaman ini.
// =====================================================================
$esc = static function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};
$rupiah = static function ($n) {
    return 'Rp ' . number_format((float) $n, 0, ',', '.');
};
$tanggal_rapi = static function ($t) {
    $ts = strtotime((string) $t);
    return $ts ? date('d/m/Y', $ts) : '-';
};
$sel_donatur = static function (array $row, array $odalan_list) use ($esc, $rupiah, $tanggal_rapi) {
    $id_od = (int) $row['id_piodalan'];
    $nama_od = $odalan_list[$id_od]['nama_odalan'] ?? ('Piodalan #' . $id_od);
    $alamat = trim((string) $row['alamat']);
    $html = '<div class="fw-bold text-dark">' . $esc($row['nama_donatur'])
        . ' <span class="text-muted fw-normal small">#' . (int) $row['id_punia'] . '</span></div>';
    $html .= '<div class="small text-muted"><i class="bi bi-geo-alt me-1"></i>'
        . $esc($alamat !== '' ? $alamat : '-') . '</div>';
    $html .= '<div class="small">' . $rupiah($row['jumlah_punia'])
        . ' &middot; ' . $esc($tanggal_rapi($row['tanggal_punia'])) . '</div>';
    $html .= '<div class="small text-primary">' . $esc($nama_od) . '</div>';
    return $html;
};

// 1. Master odalan (sekali query)
$odalan_list = [];
if ($q_odalan = $koneksi->query('SELECT id, nama_odalan, tanggal FROM odalan ORDER BY tanggal DESC, id DESC')) {
    while ($r = $q_odalan->fetch_assoc()) {
        $odalan_list[(int) $r['id']] = $r;
    }
    $q_odalan->free();
}

// 2. Filter odalan (0 = semua odalan)
$f_odalan = (isset($_GET['id_piodalan']) && is_scalar($_GET['id_piodalan'])) ? (int) $_GET['id_piodalan'] : 0;
if (!array_key_exists($f_odalan, $odalan_list)) {
    $f_odalan = 0;
}

// 3. Ambil semua baris yang termasuk grup duplikat
$sql = "SELECT d.id_punia, d.id_piodalan, d.nama_donatur, d.alamat, d.jumlah_punia,
               d.keterangan, d.metode_pembayaran, d.tanggal_punia,
               o.nama_odalan, g.n AS jumlah_sama, g.id_pertama
        FROM dana_punia d
        JOIN odalan o ON o.id = d.id_piodalan
        JOIN (
            SELECT id_piodalan, nama_donatur, jumlah_punia, tanggal_punia,
                   COUNT(*) AS n, MIN(id_punia) AS id_pertama
            FROM dana_punia
            GROUP BY id_piodalan, nama_donatur, jumlah_punia, tanggal_punia
            HAVING COUNT(*) > 1
        ) g
          ON g.id_piodalan   = d.id_piodalan
         AND g.nama_donatur  = d.nama_donatur
         AND g.jumlah_punia  = d.jumlah_punia
         AND g.tanggal_punia = d.tanggal_punia";
if ($f_odalan > 0) {
    $sql .= " WHERE d.id_piodalan = ?";
}
$sql .= " ORDER BY d.tanggal_punia DESC, d.nama_donatur ASC, d.id_punia ASC";

$data_rows = [];
if ($stmt = $koneksi->prepare($sql)) {
    if ($f_odalan > 0) {
        $stmt->bind_param('i', $f_odalan);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $data_rows[] = $r;
    }
    $stmt->close();
}

// 4. Kelompokkan + hitung ringkasan
$grup = [];
foreach ($data_rows as $r) {
    $kunci = $r['id_piodalan'] . '|' . $r['nama_donatur'] . '|' . $r['jumlah_punia'] . '|' . $r['tanggal_punia'];
    if (!isset($grup[$kunci])) {
        $grup[$kunci] = [
            'nama_odalan'   => $r['nama_odalan'],
            'tanggal_punia' => $r['tanggal_punia'],
            'nama_donatur'  => $r['nama_donatur'],
            'jumlah_punia'  => (float) $r['jumlah_punia'],
            'id_pertama'    => (int) $r['id_pertama'],
            'baris'         => [],
        ];
    }
    $grup[$kunci]['baris'][] = $r;
}

$jumlah_grup     = count($grup);
$jumlah_baris    = count($data_rows);
$baris_berlebih  = max(0, $jumlah_baris - $jumlah_grup);
$nominal_total   = 0.0;
$nominal_lebih   = 0.0;
foreach ($grup as $g) {
    $nominal_total += $g['jumlah_punia'] * count($g['baris']);
    $nominal_lebih += $g['jumlah_punia'] * (count($g['baris']) - 1);
}

// 5. Deteksi "nama mirip" (2026-11-30)
//    Kemungkinan dobel input oleh ORANG BERBEDA: ejaan/singkatan nama sedikit
//    berbeda, tetapi nominal ATAU alamatnya sama, dalam odalan yang sama.
//    Bagian ini hanya menyusun kandidat untuk diperiksa petugas; tidak
//    mengubah data apa pun.
$semua_punia = [];
$sql_semua = "SELECT d.id_punia, d.id_piodalan, d.nama_donatur, d.alamat,
                     d.jumlah_punia, d.tanggal_punia
              FROM dana_punia d";
if ($f_odalan > 0) {
    $sql_semua .= " WHERE d.id_piodalan = ?";
}
$sql_semua .= " ORDER BY d.id_piodalan ASC, d.id_punia ASC";
if ($stmt_semua = $koneksi->prepare($sql_semua)) {
    if ($f_odalan > 0) {
        $stmt_semua->bind_param('i', $f_odalan);
    }
    $stmt_semua->execute();
    $res_semua = $stmt_semua->get_result();
    while ($r = $res_semua->fetch_assoc()) {
        $semua_punia[] = $r;
    }
    $stmt_semua->close();
}

// Singkatan umum nama Bali → bentuk lengkap, agar "Gst" dan "Gusti" setara.
$singkatan_nama = [
    'gst' => 'gusti', 'ngr' => 'ngurah', 'nym' => 'nyoman',
    'pt'  => 'putra', 'kt'  => 'ketut', 'bpk' => 'bapak',
];
$token_nama = static function ($nama) use ($singkatan_nama) {
    $s = strtolower(trim((string) $nama));
    $s = preg_replace('/\([^)]*\)/', ' ', $s);           // buang isi dalam kurung
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);      // tanda baca → spasi
    $t = preg_split('/\s+/', trim($s));
    $o = [];
    foreach ($t as $w) {
        if ($w === '') {
            continue;
        }
        $o[] = $singkatan_nama[$w] ?? $w;
    }
    if (count($o) > 1 && in_array($o[0], ['i', 'ni'], true)) {
        array_shift($o);                                  // sapaan "I"/"Ni" di depan
    }
    return $o;
};
$rapi_alamat = static function ($alamat) {
    return preg_replace('/\s+/', ' ', strtolower(trim((string) $alamat)));
};

$per_odalan = [];
foreach ($semua_punia as $r) {
    $r['tok'] = $token_nama($r['nama_donatur']);
    $r['alamat_rapi'] = $rapi_alamat($r['alamat']);
    $per_odalan[(int) $r['id_piodalan']][] = $r;
}

$mirip = [];
foreach ($per_odalan as $id_od => $list) {
    $n = count($list);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $a = $list[$i];
            $b = $list[$j];

            // Lewati pasangan yang sudah tampil sebagai duplikat persis di tabel utama.
            if (trim((string) $a['nama_donatur']) === trim((string) $b['nama_donatur'])
                && (float) $a['jumlah_punia'] === (float) $b['jumlah_punia']
                && (string) $a['tanggal_punia'] === (string) $b['tanggal_punia']) {
                continue;
            }

            $nominal_sama = ((float) $a['jumlah_punia'] === (float) $b['jumlah_punia']);
            $alamat_sama = ($a['alamat_rapi'] !== '' && $a['alamat_rapi'] === $b['alamat_rapi']);
            if (!$nominal_sama && !$alamat_sama) {
                continue; // syarat wajib: nominal atau alamat sama
            }

            $ta = $a['tok'];
            $tb = $b['tok'];
            if (!$ta || !$tb) {
                continue;
            }
            $skor = 0.0;
            similar_text(implode(' ', $ta), implode(' ', $tb), $skor);
            $akhir_a = end($ta);
            $akhir_b = end($tb);
            $skor_akhir = 0.0;
            similar_text($akhir_a, $akhir_b, $skor_akhir);

            // "Gelar" (semua kata kecuali kata terakhir) dianggap sama bila
            // tiap kata mirip ≥80% — menangani Gst/Gusti, Pt/Putu, dll.
            $gelar_sama = (count($ta) === count($tb));
            if ($gelar_sama) {
                for ($k = 0; $k < count($ta) - 1; $k++) {
                    if ($ta[$k] === $tb[$k]) {
                        continue;
                    }
                    $pk = 0.0;
                    similar_text($ta[$k], $tb[$k], $pk);
                    if ($pk < 80) {
                        $gelar_sama = false;
                        break;
                    }
                }
            }

            // Ada kata lain (selain kata terakhir) yang sama/mirip — dipakai
            // untuk kandidat yang alamatnya sama tetapi susunan gelarnya beda.
            $kata_sama = false;
            foreach ($ta as $wa) {
                if ($wa === $akhir_a) {
                    continue;
                }
                foreach ($tb as $wb) {
                    if ($wb === $akhir_b) {
                        continue;
                    }
                    if ($wa === $wb) {
                        $kata_sama = true;
                        break 2;
                    }
                    $pw = 0.0;
                    similar_text($wa, $wb, $pw);
                    if ($pw >= 80) {
                        $kata_sama = true;
                        break 2;
                    }
                }
            }

            $nama_mirip = ($skor >= 92)
                || ($gelar_sama && $skor_akhir >= 70)
                || ($alamat_sama && $skor_akhir >= 90 && $kata_sama);
            if (!$nama_mirip) {
                continue;
            }
            if (!(($nominal_sama && $skor >= 80) || ($alamat_sama && $skor >= 75))) {
                continue;
            }

            // Satu pasangan nama cukup tampil sekali per odalan.
            $kunci = $id_od . '|' . implode(' ', array_slice($ta, 0, -1)) . '|' . implode(' ', array_slice($tb, 0, -1))
                . '|' . (strcmp($akhir_a, $akhir_b) <= 0 ? $akhir_a . '~' . $akhir_b : $akhir_b . '~' . $akhir_a);
            if (isset($mirip[$kunci])) {
                continue;
            }

            $alasan = [];
            if ($nominal_sama) {
                $alasan[] = 'Nominal sama';
            }
            if ($alamat_sama) {
                $alasan[] = 'Alamat sama';
            }
            if ($skor >= 92) {
                $tingkat = 'Tinggi';
                $alasan[] = 'Nama sangat mirip';
            } elseif ($gelar_sama && $skor_akhir >= 75) {
                $tingkat = 'Sedang';
                $alasan[] = 'Gelar sama & nama mirip';
            } else {
                $tingkat = 'Rendah';
                $alasan[] = 'Nama hampir sama';
            }

            $mirip[$kunci] = [
                'skor'    => round($skor, 1),
                'tingkat' => $tingkat,
                'alasan'  => $alasan,
                'a'       => $a,
                'b'       => $b,
            ];
        }
    }
}
$mirip = array_values($mirip);
usort($mirip, static function ($p, $q2) {
    if ($p['skor'] === $q2['skor']) {
        return (int) $p['a']['id_punia'] <=> (int) $q2['a']['id_punia'];
    }
    return $q2['skor'] <=> $p['skor'];
});
$jumlah_mirip = count($mirip);
$id_mirip = [];
foreach ($mirip as $m) {
    $id_mirip[(int) $m['a']['id_punia']] = true;
    $id_mirip[(int) $m['b']['id_punia']] = true;
}
$jumlah_baris_mirip = count($id_mirip);

$ada_filter = ($f_odalan > 0);
$url_reset  = 'index.php?menu=double_punia';
?>
<style>
    .dp-grup-awal td { border-top: 2px solid #dee2e6; }
    .dp-asli { background-color: #f8f9fa; }
    .dp-kandidat { background-color: #fff5f5; }
</style>

<main class="app-main">
    <div class="app-content-header">
        <div class="container-fluid">
            <div class="row align-items-center g-2">
                <div class="col-12 col-lg-8">
                    <h3 class="mb-0 text-danger fw-bold">
                        <i class="bi bi-exclamation-diamond me-2"></i> Dana Punia Double
                    </h3>
                    <p class="text-muted small mb-0">
                        Donasi yang tercatat lebih dari sekali dengan
                        <strong>nama, nominal, dan tanggal yang sama</strong> pada odalan yang sama.
                        <span class="badge bg-danger ms-1"><?= number_format($jumlah_baris, 0, ',', '.') ?> baris</span>
                        <span class="badge bg-dark"><?= $rupiah($nominal_total) ?></span>
                    </p>
                    <p class="text-muted small mb-0 mt-1">
                        Bagian bawah juga memeriksa <strong>nama yang mirip</strong> (kemungkinan dobel input
                        oleh orang berbeda) dengan nominal atau alamat yang sama.
                    </p>
                </div>
                <div class="col-12 col-lg-4 text-lg-end">
                    <a href="index.php?menu=dana_punia<?= $f_odalan > 0 ? '&id_piodalan=' . (int) $f_odalan : '' ?>" class="btn btn-outline-success btn-sm">
                        <i class="bi bi-heart-fill me-1"></i> Buka Data Dana Punia
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="app-content">
        <div class="container-fluid">

            <!-- Filter odalan -->
            <div class="card border-0 shadow-sm rounded-3 mb-3">
                <div class="card-body py-3">
                    <form method="GET" action="index.php" class="row g-2 align-items-end">
                        <input type="hidden" name="menu" value="double_punia">
                        <div class="col-12 col-lg-4">
                            <label class="form-label small text-muted mb-1" for="filter-odalan">Piodalan</label>
                            <select id="filter-odalan" name="id_piodalan" class="form-select">
                                <option value="0">Semua piodalan</option>
                                <?php foreach ($odalan_list as $id_o => $o) : ?>
                                    <option value="<?= (int) $id_o ?>" <?= $f_odalan === (int) $id_o ? 'selected' : '' ?>>
                                        <?= $esc($o['nama_odalan']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-lg-4">
                            <label class="form-label small text-muted mb-1" for="cari-cepat">Cari cepat (nama / keterangan)</label>
                            <input type="search" id="cari-cepat" class="form-control" placeholder="Saring baris yang tampil...">
                        </div>
                        <div class="col-12 col-lg-4 d-flex gap-2">
                            <button type="submit" class="btn btn-primary flex-fill">
                                <i class="fas fa-search"></i> Terapkan
                            </button>
                            <?php if ($ada_filter) : ?>
                                <a href="<?= $esc($url_reset) ?>" class="btn btn-outline-secondary" title="Reset filter">
                                    <i class="fas fa-rotate-left"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Ringkasan -->
            <div class="row g-3 mb-3">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small text-uppercase">Grup terdeteksi</div>
                            <div class="h4 mb-0 fw-bold text-dark"><?= number_format($jumlah_grup, 0, ',', '.') ?></div>
                            <div class="small text-muted">kombinasi nama + nominal + tanggal</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small text-uppercase">Baris terlibat</div>
                            <div class="h4 mb-0 fw-bold text-dark"><?= number_format($jumlah_baris, 0, ',', '.') ?></div>
                            <div class="small text-muted"><?= number_format($baris_berlebih, 0, ',', '.') ?> baris berlebih</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <div class="text-muted small text-uppercase">Nominal tercatat</div>
                            <div class="h5 mb-0 fw-bold text-success"><?= $rupiah($nominal_total) ?></div>
                            <div class="small text-muted">seluruh baris di atas</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-danger border-3">
                        <div class="card-body">
                            <div class="text-muted small text-uppercase">Estimasi kelebihan</div>
                            <div class="h5 mb-0 fw-bold text-danger"><?= $rupiah($nominal_lebih) ?></div>
                            <div class="small text-muted">bila 1 baris per grup dipertahankan</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="alert alert-light border d-flex gap-2 align-items-start">
                <i class="bi bi-info-circle text-primary mt-1"></i>
                <div class="small">
                    Baris dengan latar abu-abu adalah data dengan <strong>ID terkecil</strong> pada grupnya
                    (disarankan dipertahankan). Baris berlatar merah muda adalah <strong>kandidat dobel</strong>
                    yang bisa dihapus bila memang salah input.
                    Pemeriksaan hanya memakai nama, nominal, dan tanggal &mdash; alamat/keterangan boleh berbeda.
                    Penghapusan tetap memakai menu Dana Punia (tercatat di Jejak Audit).
                </div>
            </div>

            <!-- Tabel -->
            <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
                <div class="card-header bg-white border-0 pt-3 pb-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-list-check me-1"></i> Rincian Punia Double</h6>
                    <span class="badge bg-light text-dark border" id="badgeTampil">
                        <?= number_format($jumlah_baris, 0, ',', '.') ?> baris tampil
                    </span>
                </div>
                <div class="table-responsive">
                    <table id="tabelDoublePunia" class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th class="text-center" style="width: 70px;">Grup</th>
                                <th style="width: 90px;">ID</th>
                                <th style="width: 110px;">Tanggal</th>
                                <th>Donatur</th>
                                <th>Keterangan</th>
                                <th class="text-center" style="width: 100px;">Metode</th>
                                <th class="text-end" style="width: 130px;">Jumlah</th>
                                <th class="text-center" style="width: 150px;">Status</th>
                                <th class="text-center" style="width: 70px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($jumlah_baris === 0) : ?>
                                <tr>
                                    <td colspan="9" class="text-center text-muted py-5">
                                        <i class="bi bi-check-circle text-success fs-2 d-block mb-2"></i>
                                        Tidak ada punia ganda<?= $ada_filter ? ' untuk piodalan yang dipilih' : '' ?>.
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php $no_grup = 0; ?>
                                <?php foreach ($grup as $kunci => $g) : ?>
                                    <?php
                                    $no_grup++;
                                    $urut_baris = 0;
                                    $jml_baris_grup = count($g['baris']);
                                    ?>
                                    <?php foreach ($g['baris'] as $row) : ?>
                                        <?php
                                        $urut_baris++;
                                        $asli = ((int) $row['id_punia'] === (int) $g['id_pertama']);
                                        $kelas = $asli ? 'dp-asli' : 'dp-kandidat';
                                        if ($urut_baris === 1) {
                                            $kelas .= ' dp-grup-awal';
                                        }
                                        ?>
                                        <tr class="<?= $kelas ?>"
                                            data-cari="<?= $esc(strtolower($row['nama_donatur'] . ' ' . (string) $row['alamat'] . ' ' . (string) $row['keterangan'] . ' ' . $row['nama_odalan'])) ?>">
                                            <td class="text-center fw-bold text-secondary">
                                                <?= $no_grup ?>
                                                <div class="small text-muted fw-normal"><?= (int) $urut_baris ?>/<?= (int) $jml_baris_grup ?></div>
                                            </td>
                                            <td class="text-muted">#<?= (int) $row['id_punia'] ?></td>
                                            <td class="text-nowrap small"><?= $esc($tanggal_rapi($row['tanggal_punia'])) ?></td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= $esc($row['nama_donatur']) ?></div>
                                                <div class="small text-muted">
                                                    <i class="bi bi-geo-alt me-1"></i><?= $esc($row['alamat'] !== null && trim((string) $row['alamat']) !== '' ? $row['alamat'] : '-') ?>
                                                </div>
                                                <div class="small text-primary"><?= $esc($row['nama_odalan']) ?></div>
                                            </td>
                                            <td class="small fst-italic text-muted">
                                                <?= $esc($row['keterangan'] !== null && trim((string) $row['keterangan']) !== '' ? $row['keterangan'] : '-') ?>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-<?= strtolower((string) $row['metode_pembayaran']) === 'tunai' ? 'warning' : (strtolower((string) $row['metode_pembayaran']) === 'qris' ? 'primary' : 'info text-white') ?> rounded-pill text-uppercase" style="font-size: 0.65rem;">
                                                    <?= $esc($row['metode_pembayaran']) ?>
                                                </span>
                                            </td>
                                            <td class="text-end fw-bold text-success text-nowrap"><?= $rupiah($row['jumlah_punia']) ?></td>
                                            <td class="text-center">
                                                <?php if ($asli) : ?>
                                                    <span class="badge bg-secondary">Asli (ID terkecil)</span>
                                                <?php else : ?>
                                                    <span class="badge bg-danger">Kandidat dobel</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <a href="aksi/aksi_dana_punia.php?aksi=hapus&id=<?= (int) $row['id_punia'] ?>&sumber=double&csrf_token=<?= $esc(kbap_csrf_token()) ?>"
                                                    class="btn btn-sm btn-outline-danger btn-hapus-punia"
                                                    data-nama="<?= $esc($row['nama_donatur']) ?>"
                                                    data-jumlah="<?= $rupiah($row['jumlah_punia']) ?>"
                                                    data-asli="<?= $asli ? '1' : '0' ?>"
                                                    title="Hapus punia ini">
                                                    <i class="bi bi-trash"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-footer bg-white border-top small text-muted">
                    Total nominal seluruh baris: <strong><?= $rupiah($nominal_total) ?></strong>
                    &middot; estimasi kelebihan <strong class="text-danger"><?= $rupiah($nominal_lebih) ?></strong>
                </div>
            </div>

            <!-- Bagian 2: nama mirip (kemungkinan dobel input oleh orang berbeda) -->
            <div class="card border-0 shadow-sm rounded-3 overflow-hidden mt-4" id="kartuMirip">
                <div class="card-header bg-white border-0 pt-3 pb-2">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h6 class="mb-0 fw-bold text-dark">
                            <i class="bi bi-people me-1"></i> Nama Mirip &mdash; Kemungkinan Dobel Input
                        </h6>
                        <div class="d-flex gap-2">
                            <span class="badge bg-danger"><?= number_format($jumlah_mirip, 0, ',', '.') ?> pasangan</span>
                            <span class="badge bg-dark"><?= number_format($jumlah_baris_mirip, 0, ',', '.') ?> baris</span>
                        </div>
                    </div>
                    <p class="text-muted small mb-0 mt-1">
                        Nama yang ejaannya mirip (beda huruf atau singkatan seperti <em>Gst</em>/<em>Gusti</em>,
                        <em>Pt</em>/<em>Putu</em>) dengan <strong>nominal atau alamat yang sama</strong> pada odalan yang sama.
                        Berguna bila data diinput dua kali oleh orang berbeda.
                    </p>
                </div>
                <div class="card-body py-2">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-lg-5">
                            <label class="visually-hidden" for="cari-mirip">Cari kandidat nama mirip</label>
                            <input type="search" id="cari-mirip" class="form-control form-control-sm"
                                placeholder="Saring kandidat (nama / alamat)...">
                        </div>
                        <div class="col-12 col-lg-7 small text-muted">
                            Diurutkan dari skor tertinggi.
                            <span class="badge bg-danger">Tinggi</span> nama sangat mirip (&ge;92%),
                            <span class="badge bg-warning text-dark">Sedang</span> gelar sama,
                            <span class="badge bg-secondary">Rendah</span> nama hampir sama.
                        </div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table id="tabelMirip" class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th class="text-center" style="width: 100px;">Skor</th>
                                <th>Donatur A</th>
                                <th>Donatur B</th>
                                <th style="width: 190px;">Kemiripan</th>
                                <th class="text-center" style="width: 130px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($jumlah_mirip === 0) : ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-5">
                                        <i class="bi bi-check-circle text-success fs-2 d-block mb-2"></i>
                                        Tidak ada nama mirip dengan nominal/alamat sama<?= $ada_filter ? ' untuk piodalan yang dipilih' : '' ?>.
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ($mirip as $m) : ?>
                                    <?php
                                    $warna_tingkat = $m['tingkat'] === 'Tinggi'
                                        ? 'danger'
                                        : ($m['tingkat'] === 'Sedang' ? 'warning text-dark' : 'secondary');
                                    $cari_mirip = strtolower(
                                        $m['a']['nama_donatur'] . ' ' . (string) $m['a']['alamat'] . ' '
                                        . $m['b']['nama_donatur'] . ' ' . (string) $m['b']['alamat'] . ' '
                                        . implode(' ', $m['alasan'])
                                    );
                                    ?>
                                    <tr data-cari="<?= $esc($cari_mirip) ?>">
                                        <td class="text-center">
                                            <span class="badge bg-<?= $warna_tingkat ?>"><?= $esc($m['tingkat']) ?></span>
                                            <div class="small text-muted"><?= number_format($m['skor'], 1, ',', '.') ?>%</div>
                                        </td>
                                        <td class="small"><?= $sel_donatur($m['a'], $odalan_list) ?></td>
                                        <td class="small"><?= $sel_donatur($m['b'], $odalan_list) ?></td>
                                        <td class="small">
                                            <?php foreach ($m['alasan'] as $alasan) : ?>
                                                <div><i class="bi bi-dot"></i><?= $esc($alasan) ?></div>
                                            <?php endforeach; ?>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <a href="aksi/aksi_dana_punia.php?aksi=hapus&id=<?= (int) $m['a']['id_punia'] ?>&sumber=double&csrf_token=<?= $esc(kbap_csrf_token()) ?>"
                                                class="btn btn-sm btn-outline-danger btn-hapus-punia"
                                                data-nama="<?= $esc($m['a']['nama_donatur']) ?>"
                                                data-jumlah="<?= $rupiah($m['a']['jumlah_punia']) ?>"
                                                data-asli="0"
                                                title="Hapus baris A (<?= (int) $m['a']['id_punia'] ?>)">
                                                A <i class="bi bi-trash"></i>
                                            </a>
                                            <a href="aksi/aksi_dana_punia.php?aksi=hapus&id=<?= (int) $m['b']['id_punia'] ?>&sumber=double&csrf_token=<?= $esc(kbap_csrf_token()) ?>"
                                                class="btn btn-sm btn-outline-danger btn-hapus-punia"
                                                data-nama="<?= $esc($m['b']['nama_donatur']) ?>"
                                                data-jumlah="<?= $rupiah($m['b']['jumlah_punia']) ?>"
                                                data-asli="0"
                                                title="Hapus baris B (<?= (int) $m['b']['id_punia'] ?>)">
                                                B <i class="bi bi-trash"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-footer bg-white border-top small text-muted">
                    Kandidat dihitung otomatis dari kemiripan ejaan nama (singkatan Gst/Ngr/Nym/Pt/Kt diseragamkan)
                    ditambah nominal/alamat yang sama. <strong>Periksa dulu sebelum menghapus</strong> &mdash;
                    dua orang berbeda bisa memiliki nama yang mirip.
                </div>
            </div>
        </div>
    </div>
</main>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        var cari    = document.getElementById('cari-cepat');
        var badge   = document.getElementById('badgeTampil');
        var semua   = Array.prototype.slice.call(document.querySelectorAll('#tabelDoublePunia tbody tr[data-cari]'));

        function perbarui() {
            var tampil = semua.filter(function (tr) { return tr.style.display !== 'none'; }).length;
            if (badge) {
                badge.innerText = tampil.toLocaleString('id-ID') + ' baris tampil';
            }
        }

        if (cari) {
            cari.addEventListener('input', function () {
                var q = this.value.toLowerCase().trim();
                semua.forEach(function (tr) {
                    tr.style.display = (q === '' || (tr.dataset.cari || '').indexOf(q) !== -1) ? '' : 'none';
                });
                perbarui();
            });
        }

        // Pencarian cepat khusus tabel "Nama Mirip"
        var cariMirip = document.getElementById('cari-mirip');
        var barisMirip = Array.prototype.slice.call(document.querySelectorAll('#tabelMirip tbody tr[data-cari]'));
        if (cariMirip) {
            cariMirip.addEventListener('input', function () {
                var q = this.value.toLowerCase().trim();
                barisMirip.forEach(function (tr) {
                    tr.style.display = (q === '' || (tr.dataset.cari || '').indexOf(q) !== -1) ? '' : 'none';
                });
            });
        }

        // Konfirmasi hapus (endpoint resmi + audit_log)
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.btn-hapus-punia');
            if (!btn) {
                return;
            }
            e.preventDefault();
            var url   = btn.getAttribute('href');
            var nama  = btn.getAttribute('data-nama') || '';
            var jml   = btn.getAttribute('data-jumlah') || '';
            var asli  = btn.getAttribute('data-asli') === '1';
            var pesan = 'Punia "' + nama + '" (' + jml + ') akan dihapus permanen dan tercatat di Jejak Audit.'
                + (asli ? '\n\nPERHATIAN: ini baris dengan ID terkecil (biasanya data asli).' : '');

            if (typeof Swal === 'undefined') {
                if (window.confirm(pesan)) {
                    window.location.href = url;
                }
                return;
            }
            Swal.fire({
                title: 'Hapus Punia?',
                text: pesan,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Ya, Hapus',
                cancelButtonText: 'Batal'
            }).then(function (r) {
                if (r.isConfirmed) {
                    window.location.href = url;
                }
            });
        });
    });
</script>
