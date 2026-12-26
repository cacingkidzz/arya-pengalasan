-- ============================================================================
-- Tabel `penandatangan_odalan`
-- Tanggal : 2026-12-26
-- Sifat   : PERUBAHAN SKEMA ADITIF (tabel baru; tidak mengubah data lama)
--
-- Fungsi
--   Menyimpan nama + gambar tanda tangan penandatangan LPJ Pengeluaran
--   per odalan:
--     - Ketua Panitia Odalan
--     - Bendahara Odalan
--     - Ketua Umum KBAP Pusat
--   Dipakai oleh admin/aksi/cetak_pdf.php agar saat laporan dicetak, nama
--   dan tanda tangan langsung muncul otomatis.
--
-- Kolom gambar (`ttd_*`) berisi NAMA FILE saja (tanpa path), disimpan di
-- folder admin/uploads/ttd/. NULL = belum ada gambar (ruang tetap kosong
-- untuk tanda tangan basah).
--
-- Relasi
--   id_odalan -> odalan.id (UNIQUE + FK, ON DELETE CASCADE)
--   Satu odalan hanya punya satu baris penandatangan.
--
-- Sifat idempoten
--   CREATE TABLE IF NOT EXISTS -> aman dijalankan berulang.
--
-- Jalankan dengan:
--   mysql -u root kbap < 2026-12-26_penandatangan_odalan.sql
-- ============================================================================

CREATE TABLE IF NOT EXISTS `penandatangan_odalan` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `id_odalan` INT(11) NOT NULL,
    `nama_ketua_panitia` VARCHAR(255) NOT NULL DEFAULT '',
    `ttd_ketua_panitia` VARCHAR(255) DEFAULT NULL,
    `nama_bendahara` VARCHAR(255) NOT NULL DEFAULT '',
    `ttd_bendahara` VARCHAR(255) DEFAULT NULL,
    `nama_ketua_umum` VARCHAR(255) NOT NULL DEFAULT '',
    `ttd_ketua_umum` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_penandatangan_odalan` (`id_odalan`),
    CONSTRAINT `fk_penandatangan_odalan`
        FOREIGN KEY (`id_odalan`) REFERENCES `odalan` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Verifikasi:
--   SHOW CREATE TABLE penandatangan_odalan;
--   SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE
--   FROM information_schema.REFERENTIAL_CONSTRAINTS
--   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'penandatangan_odalan';
