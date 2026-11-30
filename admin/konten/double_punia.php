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
