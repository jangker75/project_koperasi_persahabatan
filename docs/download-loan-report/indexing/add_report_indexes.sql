-- =====================================================================
-- Optimasi admin/download-loan-report — Index tabel loans & master_data_statuses
-- Target  : MySQL 5.7.7+ / 8.x (InnoDB)
-- Eksekusi: manual lewat Navicat, per langkah, di luar jam sibuk, setelah backup.
-- Index tidak mengubah data maupun hasil query; hanya mempercepat pencarian.
-- =====================================================================


-- ---------------------------------------------------------------------
-- LANGKAH 1. Cek kondisi sebelum (simpan hasilnya untuk pembanding)
-- ---------------------------------------------------------------------

-- Index yang sudah ada. Pastikan nama index di Langkah 2 belum terpakai.
SHOW INDEX FROM loans;
SHOW INDEX FROM master_data_statuses;

-- ID status Approved yang dipakai di EXPLAIN (catat hasilnya).
SELECT id, name, type
FROM master_data_statuses
WHERE type = 'status_loan_approval';

-- Rencana eksekusi sebelum index (ganti 2 dengan ID Approved di atas).
EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2) AND contract_type_id = 1
  AND deleted_at IS NULL
ORDER BY id;

EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2)
  AND deleted_at IS NULL
ORDER BY id;


-- ---------------------------------------------------------------------
-- LANGKAH 2. Buat index
-- ALGORITHM=INPLACE, LOCK=NONE: online, tabel tetap bisa dibaca & ditulis.
-- Bila MySQL menolak opsi tersebut, hapus bagian "ALGORITHM=INPLACE, LOCK=NONE".
-- ---------------------------------------------------------------------

-- Wajib: index utama laporan.
ALTER TABLE loans
    ADD INDEX loans_report_idx (is_lunas, loan_approval_status_id, contract_type_id),
    ALGORITHM=INPLACE, LOCK=NONE;

-- Opsional: relasi Employee -> loans dan halaman Nasabah.
ALTER TABLE loans
    ADD INDEX loans_employee_id_idx (employee_id),
    ALGORITHM=INPLACE, LOCK=NONE;

-- Opsional: mempercepat whereHas status (scope lama) dan lookup ID status.
-- Butuh MySQL 5.7.7+ / MariaDB 10.2+ (key 2 x VARCHAR(255) utf8mb4).
ALTER TABLE master_data_statuses
    ADD INDEX master_data_statuses_type_name_idx (type, name),
    ALGORITHM=INPLACE, LOCK=NONE;


-- ---------------------------------------------------------------------
-- LANGKAH 3. Verifikasi
-- ---------------------------------------------------------------------

SHOW INDEX FROM loans;
SHOW INDEX FROM master_data_statuses;

-- Target: type = ref, key = loans_report_idx, rows jauh lebih kecil dari sebelum.
EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2) AND contract_type_id = 1
  AND deleted_at IS NULL
ORDER BY id;

EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2)
  AND deleted_at IS NULL
ORDER BY id;

-- Perbarui statistik agar optimizer memakai index baru (aman, read-only terhadap data).
ANALYZE TABLE loans, master_data_statuses;


-- ---------------------------------------------------------------------
-- ROLLBACK (jalankan hanya bila ingin membatalkan)
-- ---------------------------------------------------------------------

-- ALTER TABLE loans DROP INDEX loans_report_idx, ALGORITHM=INPLACE, LOCK=NONE;
-- ALTER TABLE loans DROP INDEX loans_employee_id_idx, ALGORITHM=INPLACE, LOCK=NONE;
-- ALTER TABLE master_data_statuses DROP INDEX master_data_statuses_type_name_idx, ALGORITHM=INPLACE, LOCK=NONE;
