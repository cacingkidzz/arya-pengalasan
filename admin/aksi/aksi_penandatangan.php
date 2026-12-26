<?php
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../koneksi.php';

// Penandatangan LPJ Pengeluaran: hanya admin, POST + CSRF.
kbap_guard(['admin']);

// =====================================================================
// Simpan nama + gambar tanda tangan penandatangan LPJ per odalan.
// (2026-12-26)
// - Tabel `penandatangan_odalan` (1 baris per odalan, UNIQUE id_odalan).
// - Gambar TTD (PNG/JPG, maks 2 MB) disimpan di admin/uploads/ttd/
//   dan hanya NAMA FILE yang disimpan di DB.
// - Upload baru menggantikan gambar lama (file lama dihapus setelah DB
//   berhasil); checkbox `hapus_ttd_<peran>` menghapus gambar.
// - Semua query prepared statement + audit_log INSERT/UPDATE.
// =====================================================================

$folder_ttd = __DIR__ . '/../uploads/ttd';

$teks = static function ($nilai): string {
    return is_scalar($nilai) ? trim((string) $nilai) : '';
};

$kembali = static function (string $jenis, int $id_odalan = 0, string $info = ''): void {
    $url = '../index.php?menu=penandatangan&pesan=' . rawurlencode($jenis);
    if ($id_odalan > 0) {
        $url .= '&id_odalan=' . $id_odalan;
    }
    if ($info !== '') {
        $url .= '&info=' . rawurlencode(mb_substr($info, 0, 300));
    }
    if ($id_odalan > 0) {
        $url .= '#odalan-' . $id_odalan;
    }
    header('Location: ' . $url);
    exit;
};

$peran = [
    'ketua_panitia' => [
        'nama'  => 'nama_ketua_panitia',
        'ttd'   => 'ttd_ketua_panitia',
        'label' => 'Ketua Panitia Odalan',
    ],
    'bendahara' => [
        'nama'  => 'nama_bendahara',
        'ttd'   => 'ttd_bendahara',
        'label' => 'Bendahara Odalan',
    ],
    'ketua_umum' => [
        'nama'  => 'nama_ketua_umum',
        'ttd'   => 'ttd_ketua_umum',
        'label' => 'Ketua Umum KBAP Pusat',
    ],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $kembali('penandatangan_gagal', 0, 'Permintaan tidak valid.');
}

$aksi = isset($_POST['aksi']) && is_scalar($_POST['aksi']) ? (string) $_POST['aksi'] : '';
if ($aksi !== 'simpan') {
    $kembali('penandatangan_gagal', 0, 'Aksi tidak dikenal.');
}

$id_odalan = isset($_POST['id_odalan']) && is_scalar($_POST['id_odalan']) ? (int) $_POST['id_odalan'] : 0;

// Pastikan odalan ada.
$odalan_ada = false;
if ($id_odalan > 0) {
    if ($stmt = $koneksi->prepare('SELECT id FROM odalan WHERE id = ? LIMIT 1')) {
        $stmt->bind_param('i', $id_odalan);
        $stmt->execute();
        $odalan_ada = (bool) $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}
if (!$odalan_ada) {
    $kembali('penandatangan_gagal', 0, 'Odalan tidak ditemukan.');
}

// Nama wajib diisi (maks. 255 karakter).
$nama = [];
foreach ($peran as $key => $p) {
    $nilai = $teks($_POST[$p['nama']] ?? '');
    if ($nilai === '' || mb_strlen($nilai) > 255) {
        $kembali('penandatangan_gagal', $id_odalan, 'Nama ' . $p['label'] . ' wajib diisi (maks. 255 karakter).');
    }
    $nama[$key] = $nilai;
}

// Ambil baris lama (bila ada).
$lama = null;
if ($stmt = $koneksi->prepare('SELECT * FROM penandatangan_odalan WHERE id_odalan = ? LIMIT 1')) {
    $stmt->bind_param('i', $id_odalan);
    $stmt->execute();
    $lama = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
}

if (!is_dir($folder_ttd)) {
    @mkdir($folder_ttd, 0775, true);
}

$ttd       = [];   // nama file yang akan disimpan (null = tanpa gambar)
$file_baru = [];   // path absolut file yang diunggah (untuk dibersihkan bila gagal)

foreach ($peran as $key => $p) {
    $kolom     = $p['ttd'];
    $lama_file = $lama ? ($lama[$kolom] ?? null) : null;
    $lama_file = ($lama_file !== null && $lama_file !== '') ? basename((string) $lama_file) : null;
    $ttd[$key] = $lama_file;

    $field_hapus = 'hapus_ttd_' . $key;
    $hapus = isset($_POST[$field_hapus]) && is_scalar($_POST[$field_hapus]) && (string) $_POST[$field_hapus] === '1';

    $field      = 'ttd_' . $key;
    $ada_upload = isset($_FILES[$field]) && is_array($_FILES[$field])
        && (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($ada_upload) {
        $f   = $_FILES[$field];
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($err !== UPLOAD_ERR_OK) {
            $pesan = in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Ukuran gambar ' . $p['label'] . ' melebihi batas server.'
                : 'Gagal mengunggah gambar ' . $p['label'] . ' (kode ' . $err . ').';
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, $pesan);
        }

        $tmp  = (string) ($f['tmp_name'] ?? '');
        $size = (int) ($f['size'] ?? 0);

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, 'Berkas gambar ' . $p['label'] . ' tidak valid.');
        }
        if ($size <= 0 || $size > 2 * 1024 * 1024) {
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, 'Ukuran gambar ' . $p['label'] . ' maksimal 2 MB.');
        }

        $info_img = @getimagesize($tmp);
        $mime     = is_array($info_img) ? (string) ($info_img['mime'] ?? '') : '';
        $ext      = null;
        if ($mime === 'image/png') {
            $ext = 'png';
        } elseif ($mime === 'image/jpeg') {
            $ext = 'jpg';
        }
        if ($ext === null) {
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, 'Gambar ' . $p['label'] . ' harus berformat PNG atau JPG.');
        }

        $lebar  = (int) ($info_img[0] ?? 0);
        $tinggi = (int) ($info_img[1] ?? 0);
        if ($lebar < 1 || $tinggi < 1 || $lebar > 4000 || $tinggi > 4000) {
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, 'Dimensi gambar ' . $p['label'] . ' maksimal 4000 x 4000 piksel.');
        }

        try {
            $acak = bin2hex(random_bytes(3));
        } catch (Throwable $e) {
            $acak = (string) mt_rand(100000, 999999);
        }
        $nama_baru = 'ttd_od' . $id_odalan . '_' . $key . '_' . date('Ymd_His') . '_' . $acak . '.' . $ext;
        $tujuan    = $folder_ttd . DIRECTORY_SEPARATOR . $nama_baru;

        if (!@move_uploaded_file($tmp, $tujuan)) {
            foreach ($file_baru as $fb) {
                @unlink($fb);
            }
            $kembali('penandatangan_gagal', $id_odalan, 'Gagal menyimpan gambar ' . $p['label'] . ' ke folder unggahan.');
        }

        $file_baru[] = $tujuan;
        $ttd[$key]   = $nama_baru;
    } elseif ($hapus) {
        $ttd[$key] = null;
    }
}

$data_lama_audit = $lama ? [
    'id_odalan'          => (int) $lama['id_odalan'],
    'nama_ketua_panitia' => (string) $lama['nama_ketua_panitia'],
    'ttd_ketua_panitia'  => ($lama['ttd_ketua_panitia'] !== null && $lama['ttd_ketua_panitia'] !== '') ? (string) $lama['ttd_ketua_panitia'] : null,
    'nama_bendahara'     => (string) $lama['nama_bendahara'],
    'ttd_bendahara'      => ($lama['ttd_bendahara'] !== null && $lama['ttd_bendahara'] !== '') ? (string) $lama['ttd_bendahara'] : null,
    'nama_ketua_umum'    => (string) $lama['nama_ketua_umum'],
    'ttd_ketua_umum'     => ($lama['ttd_ketua_umum'] !== null && $lama['ttd_ketua_umum'] !== '') ? (string) $lama['ttd_ketua_umum'] : null,
] : null;

$data_baru_audit = [
    'id_odalan'          => $id_odalan,
    'nama_ketua_panitia' => $nama['ketua_panitia'],
    'ttd_ketua_panitia'  => $ttd['ketua_panitia'],
    'nama_bendahara'     => $nama['bendahara'],
    'ttd_bendahara'      => $ttd['bendahara'],
    'nama_ketua_umum'    => $nama['ketua_umum'],
    'ttd_ketua_umum'     => $ttd['ketua_umum'],
];

try {
    $koneksi->begin_transaction();

    $n_kt = $nama['ketua_panitia'];
    $t_kt = $ttd['ketua_panitia'];
    $n_bd = $nama['bendahara'];
    $t_bd = $ttd['bendahara'];
    $n_ku = $nama['ketua_umum'];
    $t_ku = $ttd['ketua_umum'];

    if ($lama) {
        $stmt = $koneksi->prepare(
            'UPDATE penandatangan_odalan
                SET nama_ketua_panitia = ?, ttd_ketua_panitia = ?,
                    nama_bendahara = ?, ttd_bendahara = ?,
                    nama_ketua_umum = ?, ttd_ketua_umum = ?
              WHERE id_odalan = ?'
        );
        $stmt->bind_param('ssssssi', $n_kt, $t_kt, $n_bd, $t_bd, $n_ku, $t_ku, $id_odalan);
        $stmt->execute();
        $stmt->close();

        $id_record  = (int) $lama['id'];
        $aksi_audit = 'UPDATE';
    } else {
        $stmt = $koneksi->prepare(
            'INSERT INTO penandatangan_odalan
                (id_odalan, nama_ketua_panitia, ttd_ketua_panitia,
                 nama_bendahara, ttd_bendahara,
                 nama_ketua_umum, ttd_ketua_umum)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('issssss', $id_odalan, $n_kt, $t_kt, $n_bd, $t_bd, $n_ku, $t_ku);
        $stmt->execute();
        $id_record  = (int) $stmt->insert_id;
        $stmt->close();
        $aksi_audit = 'INSERT';
    }

    kbap_audit_log(
        $koneksi,
        'penandatangan_odalan',
        $aksi_audit,
        $id_record,
        $data_lama_audit,
        $data_baru_audit,
        ($aksi_audit === 'INSERT' ? 'Tambah' : 'Ubah') . ' penandatangan LPJ odalan id ' . $id_odalan
    );

    $koneksi->commit();
} catch (Throwable $e) {
    try {
        $koneksi->rollback();
    } catch (Throwable $e2) {
        // abaikan
    }
    foreach ($file_baru as $fb) {
        @unlink($fb);
    }
    error_log('aksi_penandatangan simpan: ' . $e->getMessage());
    $kembali('penandatangan_gagal', $id_odalan, 'Gagal menyimpan data ke database.');
}

// Hapus gambar lama yang sudah diganti/dihapus setelah DB berhasil.
foreach ($peran as $key => $p) {
    $lama_file = $lama ? ($lama[$p['ttd']] ?? null) : null;
    $lama_file = ($lama_file !== null && $lama_file !== '') ? basename((string) $lama_file) : null;
    $sekarang  = $ttd[$key];
    if ($lama_file !== null && $lama_file !== $sekarang) {
        $path_lama = $folder_ttd . DIRECTORY_SEPARATOR . $lama_file;
        if (is_file($path_lama)) {
            @unlink($path_lama);
        }
    }
}

$kembali('penandatangan', $id_odalan);
