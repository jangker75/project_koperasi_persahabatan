# Optimasi `admin/download-loan-report/{type}` — Indexing & Scope Status

Bagian dari [rencana optimasi](../planning/README.md), Tahap 2. Prinsipnya sama: **tidak ada nilai yang berubah**, dan perilaku endpoint v1 serta halaman lain tidak boleh terpengaruh.

## Kondisi Saat Ini

Query `loans` di v1:

```sql
SELECT * FROM loans
WHERE is_lunas = 0
  AND EXISTS (
      SELECT * FROM master_data_statuses
      WHERE master_data_statuses.id = loans.loan_approval_status_id
        AND type = 'status_loan_approval'
        AND name = 'Approved'
  )
  AND contract_type_id = ?        -- tidak ada untuk type=all
  AND deleted_at IS NULL;         -- muncul dua kali (SoftDeletes + whereNull manual)
```

Struktur index saat ini (dari migrasi):

| Tabel | Index yang ada | Kolom yang difilter / di-join |
| --- | --- | --- |
| `loans` | `PRIMARY (id)` saja | `is_lunas`, `loan_approval_status_id`, `contract_type_id`, `deleted_at`, `employee_id` |
| `master_data_statuses` | `PRIMARY (id)` saja | `type`, `name` |
| `employees` | `PRIMARY (id)`, `UNIQUE (phone)` | `id` (PK, sudah cukup) |
| `contract_types` | `PRIMARY (id)` | `id` (PK, sudah cukup) |

Akibatnya query `loans` selalu full table scan, lalu menjalankan subquery `EXISTS` untuk setiap baris.

## 1. Scope Baru `approvedByStatusId()` di `App\Models\Loan`

Scope lama (`approved()`, `waitingApproval()`, `rejected()`) **tidak diubah**, karena dipakai juga oleh v1 dan 7 file lain. Scope baru hanya dipakai v2.

```php
use Illuminate\Support\Facades\Cache;

public static function loanStatusIds(string $name): array
{
    return Cache::rememberForever("loan_approval_status_ids.$name", fn () =>
        MasterDataStatus::statusLoanApproval()->where('name', $name)->pluck('id')->all()
    );
}

public function scopeApprovedByStatusId($query)
{
    return $query->whereIn($this->qualifyColumn('loan_approval_status_id'), static::loanStatusIds('Approved'));
}
```

Mengapa ekuivalen dengan `whereHas` lama:

- `whereHas` menghasilkan "baris loans yang `loan_approval_status_id`-nya cocok dengan **salah satu** status `type = status_loan_approval` dan `name = Approved`". `whereIn` dengan **semua** ID hasil `pluck` memberi himpunan yang sama, termasuk bila ada lebih dari satu baris status bernama `Approved`. Karena itu dipakai `pluck` + `whereIn`, bukan `value` + `where`.
- Bila tidak ada status yang cocok, `whereIn` dengan array kosong menghasilkan `WHERE 0 = 1`, yaitu hasil kosong, sama dengan `whereHas`.
- `qualifyColumn` menghasilkan `loans.loan_approval_status_id`, aman bila query di-join.

Risiko cache: bila baris status pinjaman di `master_data_statuses` ditambah, diubah namanya, atau di-seed ulang, cache harus dibersihkan (`php artisan cache:clear` atau `Cache::forget('loan_approval_status_ids.Approved')`). Kalau tidak, v2 bisa berbeda dari v1. Command `loan-report:compare` akan mendeteksi kondisi ini.

Bila risiko cache tidak diinginkan, hapus `Cache::rememberForever` dan jalankan `pluck` setiap request. Biayanya hanya satu query kecil ke tabel yang sangat kecil.

## 2. Index (SQL Native, Eksekusi Manual)

Index dibuat manual lewat Navicat memakai file [`add_report_indexes.sql`](./add_report_indexes.sql), bukan migrasi Laravel. Jalankan per langkah sesuai urutan di file tersebut:

1. **Cek kondisi sebelum**: `SHOW INDEX`, ID status `Approved`, dan `EXPLAIN` sebelum index.
2. **Buat index**:

```sql
ALTER TABLE loans
    ADD INDEX loans_report_idx (is_lunas, loan_approval_status_id, contract_type_id),
    ALGORITHM=INPLACE, LOCK=NONE;

ALTER TABLE loans
    ADD INDEX loans_employee_id_idx (employee_id),
    ALGORITHM=INPLACE, LOCK=NONE;

ALTER TABLE master_data_statuses
    ADD INDEX master_data_statuses_type_name_idx (type, name),
    ALGORITHM=INPLACE, LOCK=NONE;
```

3. **Verifikasi**: `SHOW INDEX`, `EXPLAIN` sesudah index, lalu `ANALYZE TABLE`.

Rollback ada di bagian akhir file SQL (dalam bentuk komentar).

> Karena tidak lewat migrasi, index ini tidak tercatat di repo. Bila database dibuat ulang (`migrate:fresh`, environment baru), jalankan ulang file SQL ini.

Index hanya mempercepat pencarian dan tidak mengubah isi data maupun hasil filter.

### Alasan desain

**`loans_report_idx (is_lunas, loan_approval_status_id, contract_type_id)`**

- Ketiganya filter kesetaraan (`=` / `IN`) pada query v2, jadi semuanya bisa dipakai index.
- Untuk `type=all`, prefix `(is_lunas, loan_approval_status_id)` tetap dipakai.
- v2 mengurutkan dengan `ORDER BY loans.id`. Di InnoDB, setiap secondary index secara implisit menyimpan PK (`id`) di ujungnya, sehingga untuk tipe tertentu baris sudah terurut `id` di dalam index dan tidak perlu filesort. Karena itu `loan_date` **tidak** dimasukkan (berbeda dari rancangan awal): v2 tidak mengurutkan berdasarkan `loan_date` agar urutan sama dengan v1.
- Index yang sama juga mempercepat `index()` (kartu total di halaman Data Pinjaman) dan datatables, tanpa mengubah hasilnya.
- `deleted_at` tidak dimasukkan: hampir semua baris bernilai `NULL`, jadi selektivitasnya rendah.

**`loans_employee_id_idx (employee_id)`**

- Tidak dipakai langsung oleh laporan ini (eager load `employee` memakai PK `employees.id`), tetapi berguna untuk relasi `Employee → loans` dan halaman Nasabah. Termasuk di file SQL yang sama karena biayanya kecil. Boleh dilewati bila ingin perubahan seminimal mungkin.

**`master_data_statuses_type_name_idx (type, name)`** (opsional)

- Mempercepat `whereHas` di scope lama (v1 dan halaman lain) serta query `pluck` di scope baru. Tabelnya kecil, jadi boleh dilewati.
- Kedua kolom `VARCHAR(255)` utf8mb4 → panjang key 2 × 1020 byte. Butuh MySQL ≥ 5.7.7 / MariaDB ≥ 10.2 (row format `DYNAMIC`, batas 3072 byte). Pada versi lebih lama, lewati index ini.

## 3. Risiko Urutan v1 Setelah Index

Ini satu-satunya hal yang bisa berubah pada v1. Yang berubah adalah **urutan tampil**, bukan nilai.

- Query v1 tidak punya `ORDER BY`. Saat ini MySQL melakukan full table scan pada clustered index, sehingga baris keluar terurut `id`. Urutan grup tanggal di PDF v1 mengikuti urutan ini.
- Setelah index ditambah, optimizer bisa memilih `loans_report_idx`. Untuk filter `is_lunas` + `contract_type_id` dengan `EXISTS`, urutan baris yang keluar bisa menjadi urutan index `(is_lunas, loan_approval_status_id, contract_type_id, id)`. Untuk `type=all`, baris bisa keluar dikelompokkan per status/tipe kontrak terlebih dahulu, bukan murni `id`.
- Dampaknya: semua angka (per baris, subtotal per tanggal, Total Akhir) tetap sama, tetapi urutan baris atau urutan grup tanggal di PDF v1 berpotensi bergeser.

Mitigasi (pilih bersama user):

| Opsi | Keterangan |
| --- | --- |
| A. Jalankan SQL index **setelah** link dialihkan ke v2 (Tahap 5) | v1 tidak lagi dipakai harian; v2 punya `ORDER BY loans.id` eksplisit sehingga urutannya stabil. **Disarankan.** |
| B. Jalankan SQL index lebih awal, lalu bandingkan PDF v1 dengan PDF baseline Tahap 0 | Bila urutan v1 bergeser, pembanding `loan-report:compare` akan menunjukkan `BERBEDA` hanya karena urutan. v2 tetap mengikuti urutan `id` (urutan v1 sebelum index). |
| C. Tambahkan `orderBy('id')` ke v1 | Bertentangan dengan prinsip "v1 tidak disentuh"; hanya bila user setuju. |

## 4. Verifikasi dengan `EXPLAIN`

Jalankan sebelum dan sesudah index dibuat (sudah ada di Langkah 1 dan 3 file SQL) (ganti `2` dengan ID status `Approved` yang sebenarnya):

```sql
EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2) AND contract_type_id = 1
  AND deleted_at IS NULL
ORDER BY id;

EXPLAIN SELECT id FROM loans
WHERE is_lunas = 0 AND loan_approval_status_id IN (2)
  AND deleted_at IS NULL
ORDER BY id;
```

| Kolom `EXPLAIN` | Sebelum | Target sesudah |
| --- | --- | --- |
| `type` | `ALL` | `ref` |
| `key` | `NULL` | `loans_report_idx` |
| `rows` | ≈ total baris `loans` | ≈ jumlah pinjaman aktif sesuai filter |
| `Extra` | `Using where` | `Using index condition; Using where` (query pertama tanpa filesort) |

Cek index terpasang:

```sql
SHOW INDEX FROM loans;
SHOW INDEX FROM master_data_statuses;
```

Setelah index dibuat, jalankan ulang `php artisan loan-report:compare`. Kelima tipe harus `IDENTIK`, kecuali dalam kondisi yang dijelaskan di bagian 3 opsi B.

## Rollback

Jalankan blok ROLLBACK di akhir `add_report_indexes.sql`. Scope baru cukup di-revert lewat git. Tidak ada perubahan data.
