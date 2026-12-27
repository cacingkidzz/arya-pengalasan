<?php
require_once __DIR__ . '/../security.php';
kbap_guard_menu('penandatangan'); // hanya admin (lihat kbap_allowed_menus)

require_once __DIR__ . '/../koneksi.php';

// =====================================================================
// Kelola penandatangan LPJ Pengeluaran per odalan (2026-12-26)
// - 3 peran: Ketua Panitia Odalan, Bendahara Odalan, Ketua Umum KBAP Pusat
// - Nama + gambar tanda tangan (PNG/JPG, maks 2 MB) per odalan
// - Data disimpan di tabel `penandatangan_odalan` (1 baris per odalan)
// - Gambar disimpan di admin/uploads/ttd/ (DB hanya menyimpan nama file)
// - Semua output di-escape; form multipart + CSRF ke aksi_penandatangan.php
// =====================================================================

$esc = static function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};

$fmt_tanggal = static function ($t): string {
    $ts = strtotime((string) $t);
    return $ts ? date('d-m-Y', $ts) : '-';
};

$folder_ttd = __DIR__ . '/../uploads/ttd';
$url_ttd    = '../uploads/ttd';

// Nama default (sama dengan fallback di cetak_pdf.php).
$default_nama = [
    'ketua_panitia' => 'I Gusti Ngurah Ardana',
    'bendahara'     => 'I Gusti Ngurah Winaya',
    'ketua_umum'    => 'I Gusti Ngurah Susatia Putra',
];

$peran = [
    'ketua_panitia' => [
        'nama'  => 'nama_ketua_panitia',
        'ttd'   => 'ttd_ketua_panitia',
        'label' => 'Ketua Panitia Odalan',
        'ikon'  => 'bi-person-badge',
    ],
    'bendahara' => [
        'nama'  => 'nama_bendahara',
        'ttd'   => 'ttd_bendahara',
        'label' => 'Bendahara Odalan',
        'ikon'  => 'bi-cash-stack',
    ],
    'ketua_umum' => [
        'nama'  => 'nama_ketua_umum',
        'ttd'   => 'ttd_ketua_umum',
        'label' => 'Ketua Umum KBAP Pusat',
        'ikon'  => 'bi-award',
    ],
];

// 1. Daftar odalan (terbaru di atas).
$daftar_odalan = [];
if ($stmt = $koneksi->prepare('SELECT id, nama_odalan, tanggal FROM odalan ORDER BY tanggal DESC, id DESC')) {
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $daftar_odalan[] = $r;
    }
    $stmt->close();
}

// 2. Data penandatangan yang sudah tersimpan (tabel bisa belum ada sebelum migrasi).
$peta = [];
$tabel_siap = true;
$tabel_error = '';
try {
    $res = $koneksi->query('SELECT * FROM penandatangan_odalan');
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $peta[(int) $r['id_odalan']] = $r;
        }
        $res->free();
    }
} catch (Throwable $e) {
    $tabel_siap = false;
    $tabel_error = $e->getMessage();
    $peta = [];
}

// 2b. Diagnosa bila tabel tidak terbaca: database aktif + tabel mirip di
//     database lain yang bisa dilihat user DB (membantu kasus impor ke DB salah).
$diag_db = '';
$diag_tabel = [];
$diag_db_lain = [];
if (!$tabel_siap) {
    try {
        if ($r = $koneksi->query('SELECT DATABASE() AS db')) {
            $row = $r->fetch_assoc();
            $diag_db = (string) ($row['db'] ?? '');
            $r->free();
        }
    } catch (Throwable $e) {
        // abaikan: diagnosa bersifat tambahan
    }
    try {
        $res = $koneksi->query(
            "SELECT TABLE_SCHEMA, TABLE_NAME
               FROM information_schema.TABLES
              WHERE LOWER(TABLE_NAME) LIKE '%penandatangan%'
              ORDER BY TABLE_SCHEMA, TABLE_NAME"
        );
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $diag_tabel[] = $row;
                if ($diag_db !== '' && strcasecmp((string) $row['TABLE_SCHEMA'], $diag_db) !== 0) {
                    $diag_db_lain[(string) $row['TABLE_SCHEMA']] = true;
                }
            }
            $res->free();
        }
    } catch (Throwable $e) {
        // abaikan
    }
}

// 3. Statistik ringkas.
$jml_odalan   = count($daftar_odalan);
$jml_lengkap  = 0; // punya baris + 3 gambar TTD
$jml_ttd      = 0; // total gambar TTD tersimpan
$jml_bernama  = 0; // sudah punya baris nama
foreach ($daftar_odalan as $o) {
    $id = (int) $o['id'];
    if (!isset($peta[$id])) {
        continue;
    }
    $baris = $peta[$id];
    $jml_bernama++;
    $gambar = 0;
    foreach ($peran as $p) {
        $f = $baris[$p['ttd']] ?? '';
        if ($f !== null && $f !== '' && is_file($folder_ttd . DIRECTORY_SEPARATOR . basename((string) $f))) {
            $gambar++;
            $jml_ttd++;
        }
    }
    if ($gambar === count($peran)) {
        $jml_lengkap++;
    }
}

// Odalan yang dipilih dari redirect (bila ada) untuk menyorot kartu.
$id_sorot = (isset($_GET['id_odalan']) && is_scalar($_GET['id_odalan'])) ? (int) $_GET['id_odalan'] : 0;
?>
<main class="app-main">
    <div class="app-content-header">
        <div class="container-fluid">
            <div class="row align-items-center">
                <div class="col-sm-8">
                    <h3 class="mb-1 fw-bold text-dark">
                        <i class="bi bi-pen me-2 text-primary"></i>Penandatangan LPJ
                    </h3>
                    <p class="text-muted small mb-0">
                        Atur nama &amp; gambar tanda tangan Ketua Panitia Odalan, Bendahara Odalan, dan
                        Ketua Umum KBAP Pusat untuk tiap odalan. Nama &amp; tanda tangan muncul otomatis
                        saat <a href="../index.php?menu=laporan_pengeluaran" class="text-decoration-underline">laporan pengeluaran</a> dicetak.
                    </p>
                </div>
                <div class="col-sm-4 text-end">
                    <span class="badge bg-primary me-1"><?= (int) $jml_odalan ?> odalan</span>
                    <span class="badge bg-success me-1"><?= (int) $jml_bernama ?> bernama</span>
                    <span class="badge bg-info text-dark"><?= (int) $jml_ttd ?> gambar TTD</span>
                </div>
            </div>
        </div>
    </div>

    <div class="app-content">
        <div class="container-fluid">

            <?php if (!$tabel_siap): ?>
                <div class="alert alert-warning">
                    <strong>Tabel <code>penandatangan_odalan</code> belum dapat dibaca.</strong>
                    Sementara itu laporan masih memakai nama default.
                    <details class="mt-2" open>
                        <summary class="fw-semibold" style="cursor:pointer;">Diagnosa (khusus admin)</summary>
                        <ul class="small mt-2 mb-2">
                            <li>Database aktif: <code><?= $esc($diag_db !== '' ? $diag_db : '(tidak diketahui)') ?></code></li>
                            <li>Pesan error: <code><?= $esc($tabel_error !== '' ? $tabel_error : '(tidak ada pesan)') ?></code></li>
                            <li>Tabel mirip yang terlihat oleh user DB:
                                <?php if ($diag_tabel): ?>
                                    <?php foreach ($diag_tabel as $dt): ?>
                                        <code><?= $esc($dt['TABLE_SCHEMA'] . '.' . $dt['TABLE_NAME']) ?></code>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <em>tidak ada</em>
                                <?php endif; ?>
                            </li>
                        </ul>
                        <?php if ($diag_db_lain): ?>
                            <div class="small">
                                <strong>Tabel ditemukan di database lain:</strong>
                                <?php foreach (array_keys($diag_db_lain) as $nama_db_lain): ?>
                                    <code><?= $esc($nama_db_lain) ?></code>
                                <?php endforeach; ?>.
                                Database yang dipakai aplikasi adalah
                                <code><?= $esc($diag_db !== '' ? $diag_db : '(tidak diketahui)') ?></code>.
                                Impor/ salin tabel ke database aktif, atau sesuaikan konfigurasi koneksi.
                            </div>
                        <?php else: ?>
                            <div class="small">
                                Pastikan impor <code>admin/migrasi/2026-12-26_penandatangan_odalan.sql</code>
                                dijalankan pada database aktif di atas tanpa error (tabel <code>odalan</code> harus ada
                                dan engine InnoDB). Bila nama tabel berbeda huruf besar/kecil, sesuaikan dengan
                                <code>penandatangan_odalan</code>.
                            </div>
                        <?php endif; ?>
                    </details>
                </div>
            <?php endif; ?>

            <div class="alert alert-light border small">
                <i class="bi bi-info-circle me-1 text-primary"></i>
                <strong>Petunjuk:</strong> gambar tanda tangan disarankan <strong>PNG transparan</strong>
                (atau JPG latar putih), ukuran maksimal <strong>2 MB</strong> dan dimensi maksimal 4000&times;4000 piksel.
                Bila gambar belum diunggah, ruang tanda tangan tetap kosong (bisa ditandatangani basah) dan nama tetap tercetak.
                Mengunggah gambar baru otomatis menggantikan gambar lama.
            </div>

            <?php if (!$daftar_odalan): ?>
                <div class="alert alert-info">Belum ada data odalan.</div>
            <?php endif; ?>

            <?php foreach ($daftar_odalan as $o): ?>
                <?php
                $id_o   = (int) $o['id'];
                $baris  = $peta[$id_o] ?? null;
                $gambar = 0;
                if ($baris) {
                    foreach ($peran as $p) {
                        $f = $baris[$p['ttd']] ?? '';
                        if ($f !== null && $f !== '' && is_file($folder_ttd . DIRECTORY_SEPARATOR . basename((string) $f))) {
                            $gambar++;
                        }
                    }
                }
                $status_badge = !$baris
                    ? '<span class="badge bg-secondary">Belum diatur</span>'
                    : ($gambar === count($peran)
                        ? '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Lengkap (3 TTD)</span>'
                        : '<span class="badge bg-warning text-dark">' . (int) $gambar . ' dari ' . count($peran) . ' gambar TTD</span>');
                ?>
                <div class="card border-0 shadow-sm mb-3" id="odalan-<?= $id_o ?>">
                    <div class="card-header bg-white d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div>
                            <h5 class="mb-0 fw-bold">
                                <?= $esc($o['nama_odalan']) ?>
                            </h5>
                            <div class="text-muted small">
                                <i class="bi bi-calendar-event me-1"></i><?= $esc($fmt_tanggal($o['tanggal'])) ?>
                                &middot; ID Odalan <?= $id_o ?>
                            </div>
                        </div>
                        <div><?= $status_badge ?></div>
                    </div>
                    <div class="card-body">
                        <form action="aksi/aksi_penandatangan.php" method="post" enctype="multipart/form-data" class="form-ttd" data-odalan="<?= $id_o ?>">
                            <input type="hidden" name="aksi" value="simpan">
                            <input type="hidden" name="id_odalan" value="<?= $id_o ?>">
                            <?= kbap_csrf_field() ?>

                            <div class="row g-3">
                                <?php foreach ($peran as $key => $p): ?>
                                    <?php
                                    $nama_tersimpan = $baris ? (string) ($baris[$p['nama']] ?? '') : '';
                                    $nama_nilai     = $nama_tersimpan !== '' ? $nama_tersimpan : $default_nama[$key];
                                    $file_ttd       = $baris ? (string) ($baris[$p['ttd']] ?? '') : '';
                                    $file_ttd       = $file_ttd !== '' ? basename($file_ttd) : '';
                                    $ada_gambar     = $file_ttd !== '' && is_file($folder_ttd . DIRECTORY_SEPARATOR . $file_ttd);
                                    $url_gambar     = $ada_gambar ? $url_ttd . '/' . rawurlencode($file_ttd) : '';
                                    ?>
                                    <div class="col-lg-4">
                                        <div class="border rounded p-3 h-100 bg-light bg-opacity-25">
                                            <label class="form-label fw-bold small text-uppercase text-muted mb-1" for="nama_<?= $esc($key) ?>_<?= $id_o ?>">
                                                <i class="bi <?= $esc($p['ikon']) ?> me-1"></i><?= $esc($p['label']) ?>
                                            </label>
                                            <input
                                                type="text"
                                                class="form-control mb-2 nama-ttd"
                                                id="nama_<?= $esc($key) ?>_<?= $id_o ?>"
                                                name="<?= $esc($p['nama']) ?>"
                                                value="<?= $esc($nama_nilai) ?>"
                                                maxlength="255"
                                                required>

                                            <div class="ttd-preview-box border rounded bg-white d-flex align-items-center justify-content-center mb-2"
                                                 style="height: 90px; overflow: hidden;">
                                                <img
                                                    src="<?= $ada_gambar ? $esc($url_gambar) : '' ?>"
                                                    alt="Tanda tangan <?= $esc($p['label']) ?>"
                                                    class="ttd-preview <?= $ada_gambar ? '' : 'd-none' ?>"
                                                    data-default-src="<?= $ada_gambar ? $esc($url_gambar) : '' ?>"
                                                    style="max-height: 84px; max-width: 100%; object-fit: contain;">
                                                <span class="ttd-kosong text-muted small <?= $ada_gambar ? 'd-none' : '' ?>">
                                                    <i class="bi bi-image me-1"></i>Belum ada gambar tanda tangan
                                                </span>
                                            </div>

                                            <input
                                                type="file"
                                                class="form-control form-control-sm input-ttd"
                                                name="ttd_<?= $esc($key) ?>"
                                                id="ttd_<?= $esc($key) ?>_<?= $id_o ?>"
                                                accept=".png,.jpg,.jpeg,image/png,image/jpeg">
                                            <div class="form-text small">PNG transparan / JPG, maks 2 MB.</div>

                                            <?php if ($ada_gambar): ?>
                                                <div class="form-check mt-2">
                                                    <input
                                                        class="form-check-input"
                                                        type="checkbox"
                                                        name="hapus_ttd_<?= $esc($key) ?>"
                                                        value="1"
                                                        id="hapus_ttd_<?= $esc($key) ?>_<?= $id_o ?>">
                                                    <label class="form-check-label small text-danger" for="hapus_ttd_<?= $esc($key) ?>_<?= $id_o ?>">
                                                        Hapus gambar tanda tangan ini
                                                    </label>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="d-flex justify-content-end align-items-center gap-2 mt-3">
                                <a href="../aksi/cetak_pdf.php?id_odalan=<?= $id_o ?>" class="btn btn-outline-danger btn-sm" target="_blank" rel="noopener">
                                    <i class="fa-solid fa-file-pdf me-1"></i> Pratinjau Cetak
                                </a>
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bi bi-save me-1"></i> Simpan Penandatangan
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>

        </div>
    </div>
</main>

<script>
(function () {
    // Sorot kartu odalan yang baru disimpan.
    var sorot = <?= (int) $id_sorot ?>;
    if (sorot > 0) {
        var el = document.getElementById('odalan-' + sorot);
        if (el) {
            el.classList.add('border', 'border-primary');
            setTimeout(function () { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 250);
        }
    }

    // Pratinjau gambar sebelum diunggah + nonaktifkan checkbox hapus bila memilih file baru.
    document.querySelectorAll('form.form-ttd').forEach(function (form) {
        form.querySelectorAll('input.input-ttd').forEach(function (input) {
            input.addEventListener('change', function () {
                var box   = input.closest('.ttd-preview-box');
                var img   = box ? box.querySelector('.ttd-preview') : null;
                var kosong = box ? box.querySelector('.ttd-kosong') : null;
                var hapus = input.closest('.border').querySelector('input[type="checkbox"][name^="hapus_ttd_"]');
                if (!img) { return; }
                if (input.files && input.files[0]) {
                    var url = URL.createObjectURL(input.files[0]);
                    img.src = url;
                    img.classList.remove('d-none');
                    if (kosong) { kosong.classList.add('d-none'); }
                    if (hapus) { hapus.checked = false; }
                } else {
                    var def = img.getAttribute('data-default-src') || '';
                    if (def) {
                        img.src = def;
                        img.classList.remove('d-none');
                        if (kosong) { kosong.classList.add('d-none'); }
                    } else {
                        img.removeAttribute('src');
                        img.classList.add('d-none');
                        if (kosong) { kosong.classList.remove('d-none'); }
                    }
                }
            });
        });

        // Bila checkbox hapus dicentang, sembunyikan pratinjau.
        form.querySelectorAll('input[type="checkbox"][name^="hapus_ttd_"]').forEach(function (cb) {
            cb.addEventListener('change', function () {
                var blok  = cb.closest('.border');
                var box   = blok ? blok.querySelector('.ttd-preview-box') : null;
                var img   = box ? box.querySelector('.ttd-preview') : null;
                var kosong = box ? box.querySelector('.ttd-kosong') : null;
                var file  = blok ? blok.querySelector('input.input-ttd') : null;
                if (!box) { return; }
                if (cb.checked) {
                    if (img) { img.classList.add('d-none'); }
                    if (kosong) { kosong.classList.remove('d-none'); }
                    if (file) { file.value = ''; }
                } else {
                    var def = img ? (img.getAttribute('data-default-src') || '') : '';
                    if (def && img) {
                        img.src = def;
                        img.classList.remove('d-none');
                        if (kosong) { kosong.classList.add('d-none'); }
                    }
                }
            });
        });
    });
})();
</script>
