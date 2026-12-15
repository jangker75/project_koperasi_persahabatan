# Optimasi `admin/download-loan-report/{type}` — Rencana Implementasi

## Prinsip Utama

**Tidak boleh ada nilai yang berubah.** Semua angka di laporan saat ini sudah dinyatakan benar oleh user, termasuk "Total Akhir" untuk `type=all`. Optimasi hanya boleh mengubah *cara* data diambil dan dirender, bukan *hasilnya*.

Karena itu:

1. **Endpoint lama tidak disentuh.** Route, method, view, dan scope yang dipakai endpoint lama tetap seperti sekarang.
2. **Dibuat endpoint baru (v2)** yang berjalan berdampingan, sehingga hasil keduanya bisa dibandingkan pada data yang sama.
3. **Ada alat pembanding otomatis** (artisan command) yang memastikan isi v1 dan v2 identik untuk setiap `{type}` sebelum v2 dipakai.
4. Setelah terbukti identik, barulah link di halaman Data Pinjaman dialihkan ke v2. Endpoint lama tetap ada sampai user puas.

## Ringkasan Endpoint Saat Ini (v1)

| Komponen | Lokasi |
| --- | --- |
| Route | `routes/web.php` → `download-loan-report/{type}` (name `admin.download.loan.report`) |
| Controller | `app/Http/Controllers/Usipa/LoanListController.php` → `downloadLoanReport($type)` |
| View PDF | `resources/views/admin/export/Excel/loan_report.blade.php` |
| Pemanggil | `resources/views/admin/pages/loan_list/index.blade.php` (dropdown All / Uang / Barang / Kredit Anuitas / Uang Anuitas) |
| Library | `barryvdh/laravel-dompdf ^2.0`, Laravel 9, MySQL |

Nilai `{type}`: `all`, `uang` (contract_type_id 1), `barang` (2), `lainnya` (3), `anuitas` (4).

## Sumber Lambat di v1

| # | Masalah | Ditangani di v2? |
| --- | --- | --- |
| 1 | `contracttype` tidak di-eager load → N+1 (1 query per pinjaman) | Ya |
| 2 | Query kedua mengambil ulang semua pinjaman aktif hanya untuk menghitung `$total` | Ya, tanpa mengubah nilai (lihat "Aturan Nilai") |
| 3 | Scope `approved()` memakai `whereHas` (subquery `EXISTS` per baris) | Ya, lewat scope baru; scope lama tidak diubah |
| 4 | Tabel `loans` tanpa index | Ya, lihat [`../indexing/README.md`](../indexing/README.md) |
| 5 | Logo dimuat lewat URL HTTP (`asset()`) → DomPDF request ke server sendiri | Ya, file dibaca dari disk (gambar sama persis) |
| 6 | View menghitung `collect($loan)->sum(...)` 6× per grup | Ya, subtotal dihitung sekali di controller |
| 7 | `SELECT *` pada `loans` dan `employees` | Ya, hanya kolom yang dipakai |

## Aturan Nilai (wajib dipertahankan di v2)

Setiap baris di bawah adalah perilaku v1 yang harus direplikasi persis.

| Aspek | Perilaku v1 | Implementasi v2 |
| --- | --- | --- |
| Himpunan baris | `is_lunas = 0`, status `Approved`, tidak soft-deleted, filter `contract_type_id` bila `type != all` | Filter sama; status lewat `whereIn` ID (ekuivalen `whereHas`, termasuk bila ada >1 baris status bernama `Approved`) |
| Urutan baris | Tanpa `ORDER BY` → saat ini mengikuti urutan PK (`id`) karena full table scan | `orderBy('loans.id')` secara eksplisit |
| Urutan grup tanggal | Urutan kemunculan pertama `loan_date` saat iterasi baris | `groupBy('loan_date')` pada koleksi berurutan `id` (Collection mempertahankan urutan kemunculan pertama) |
| Kunci grup | String mentah `loan_date` dari DB (`Y-m-d`, tanpa cast) | Sama; tidak menambah cast |
| Nomor urut | `$loop->iteration` per grup | Sama |
| Kolom bunga | Accessor `actual_interest_amount` | Accessor yang sama; kolom pendukungnya ikut di-`select` |
| Subtotal per tanggal | `sum('remaining_amount')`, `sum('actual_interest_amount')`, `sum('admin_fee')`, dan total = jumlah ketiganya | Dihitung dengan fungsi yang sama, pada item dan urutan yang sama (urutan penjumlahan float identik) |
| Total Akhir `uang` / `barang` / `anuitas` | Jumlah `remaining_amount` seluruh pinjaman aktif tipe 1 / 2 / 4 | `$loans->sum('remaining_amount')` (himpunan barisnya sama persis) |
| Total Akhir `lainnya` | Jumlah `remaining_amount` tipe 3 | `$loans->sum('remaining_amount')` |
| **Total Akhir `all`** | **Jatuh ke cabang `else` → jumlah `remaining_amount` tipe 3 saja** | **`$loans->where('contract_type_id', 3)->sum('remaining_amount')` — dipertahankan apa adanya** |
| Format angka | `format_uang()` → `number_format($angka, 0, ',', '.')` | Sama |
| Tampilan PDF | Kertas A4 landscape, CSS, font default DomPDF, nomor halaman `Hal X dari Y` di (750, 18) | Sama persis; CSS dan font **tidak diubah** |
| Nama file | `Data Nasabah.pdf` | Sama |

> Catatan "Total Akhir": nilainya hanya sisa pokok (`remaining_amount`), tidak termasuk bunga dan adm. Ini perilaku v1 dan dipertahankan.

## Tahap 0 — Baseline (sebelum menyentuh apa pun)

1. **Simpan PDF v1** untuk kelima `{type}` dari data saat ini (atau dari salinan database produksi). File ini jadi acuan pembanding visual.
2. **Ukur performa v1** untuk `all` dan satu tipe lain (hanya di lokal, jangan di-commit):

```php
\DB::enableQueryLog();
$start = microtime(true);
// ... sebelum return:
logger()->info('loan-report-v1', [
    'type'     => $type,
    'queries'  => count(\DB::getQueryLog()),
    'query_ms' => collect(\DB::getQueryLog())->sum('time'),
    'total_ms' => round((microtime(true) - $start) * 1000),
    'peak_mb'  => round(memory_get_peak_usage(true) / 1048576, 1),
]);
```

## Tahap 1 — Endpoint v2

### 1.1 Route baru

Endpoint v1 tidak diubah. Tambahkan di blok "Download PDF":

```php
Route::get('download-loan-report-v2/{type}', [LoanListController::class, 'downloadLoanReportV2'])
    ->whereIn('type', ['all', 'uang', 'barang', 'anuitas', 'lainnya'])
    ->name('download.loan.report.v2');
```

`whereIn` hanya berlaku untuk v2 (tipe tidak valid → 404). Untuk tipe valid, perilakunya sama dengan v1.

### 1.2 Service pengumpul data

Logika data v2 dipisah ke `app/Services/LoanReportService.php` agar bisa dipakai controller **dan** command pembanding.

```php
<?php

namespace App\Services;

use App\Models\Loan;

class LoanReportService
{
    public const CONTRACT_TYPES = [
        'uang'    => 1,
        'barang'  => 2,
        'anuitas' => 4,
        'lainnya' => 3,
    ];

    public function build(string $type): array
    {
        $loans = Loan::query()
            ->select([
                'loans.id', 'loans.employee_id', 'loans.contract_type_id',
                'loans.transaction_number', 'loans.loan_date',
                'loans.total_loan_amount', 'loans.remaining_amount', 'loans.admin_fee',
                'loans.interest_amount', 'loans.interest_amount_type', 'loans.interest_scheme_type_id',
            ])
            ->with([
                'employee:id,nip,nik,first_name,last_name',
                'contracttype:id,name',
            ])
            ->where('loans.is_lunas', 0)
            ->approvedByStatusId()
            ->when($type != 'all', fn ($q) => $q->where('loans.contract_type_id', self::CONTRACT_TYPES[$type]))
            ->orderBy('loans.id')
            ->get();

        $groups = $loans->groupBy('loan_date')->map(function ($items) {
            $pokok = $items->sum('remaining_amount');
            $bunga = $items->sum('actual_interest_amount');
            $adm   = $items->sum('admin_fee');
            return [
                'items' => $items,
                'pokok' => $pokok,
                'bunga' => $bunga,
                'adm'   => $adm,
                'total' => $pokok + $bunga + $adm,
            ];
        });

        $totalContractType = self::CONTRACT_TYPES[$type] ?? 3;

        return [
            'groups' => $groups,
            'total'  => $loans->where('contract_type_id', $totalContractType)->sum('remaining_amount'),
        ];
    }
}
```

Penjelasan bagian yang sensitif terhadap nilai:

- `$totalContractType = CONTRACT_TYPES[$type] ?? 3` mereplikasi rantai `if/elseif/else` v1: `uang`→1, `barang`→2, `anuitas`→4, sisanya (`lainnya` dan `all`)→3.
- Total v1 dihitung dari query terpisah dengan filter dasar yang sama (`is_lunas = 0`, `approved()`, soft delete). Jadi untuk tipe X, himpunan "pinjaman aktif bertipe X" di query kedua v1 sama dengan `$loans` yang difilter tipe X. Query kedua bisa dihapus tanpa mengubah nilai.
- Kolom `total_loan_amount`, `interest_amount`, `interest_amount_type`, `interest_scheme_type_id`, `remaining_amount` wajib di-`select` karena dipakai accessor `actual_interest_amount`.
- `employee` tetap memakai `SoftDeletes` default (sama dengan v1).

### 1.3 Method controller

Di `LoanListController`, method lama `downloadLoanReport` **tidak diubah**. Tambahkan:

```php
public function downloadLoanReportV2($type)
{
    $data = (new LoanReportService())->build($type);
    $data['title'] = 'Data Nasabah';

    $pdf = Pdf::loadView('admin.export.Excel.loan_report_v2', $data)->setPaper('a4', 'landscape');
    $pdf->output();
    $pdf->getDomPDF()->getCanvas()
        ->page_text(750, 18, "Hal {PAGE_NUM} dari {PAGE_COUNT}", null, 11, [0, 0, 0]);
    return $pdf->stream($data['title'].'.pdf');
}
```

### 1.4 View baru `resources/views/admin/export/Excel/loan_report_v2.blade.php`

Salin `loan_report.blade.php` **apa adanya** (head, CSS, judul, header tabel, kotak Total Akhir), lalu hanya ubah dua hal:

**a. Sumber logo** dari URL ke file lokal (gambar yang sama persis):

```blade
<img src="{{ public_path('assets/images/logo/logo3.png') }}" width="100px" height="100px" alt="">
```

Bila DomPDF menolak path lokal (masalah `chroot`), gunakan data URI:

```blade
<img src="data:image/png;base64,{{ base64_encode(file_get_contents(public_path('assets/images/logo/logo3.png'))) }}" width="100px" height="100px" alt="">
```

**b. Isi `<tbody>`** memakai subtotal yang sudah dihitung:

```blade
@foreach ($groups as $tanggal => $group)
    <tr>
        <td colspan="10" style="font-weight: bold">Tanggal : {{ $tanggal }}</td>
    </tr>
    @foreach ($group['items'] as $item)
        <tr>
            <td>{{ $loop->iteration }}</td>
            <td>{{ $item->employee->nip }}</td>
            <td style="width: 7%;">{{ $item->employee->nik }}</td>
            <td>{{ $item->employee->full_name }}</td>
            <td>{{ $item->transaction_number }}</td>
            <td>{{ $item->contracttype->name }}</td>
            <td>{{ format_uang($item->remaining_amount) }}</td>
            <td>{{ format_uang($item->actual_interest_amount) }}</td>
            <td>{{ format_uang($item->admin_fee) }}</td>
            <td>{{ format_uang($item->remaining_amount + $item->actual_interest_amount + $item->admin_fee) }}</td>
        </tr>
    @endforeach
    <tr style="font-weight: bold; border-bottom: 4px double black;">
        <td style="text-align: right;" colspan="6">Total Tanggal {{ $tanggal }} :</td>
        <td>{{ format_uang($group['pokok']) }}</td>
        <td>{{ format_uang($group['bunga']) }}</td>
        <td>{{ format_uang($group['adm']) }}</td>
        <td>{{ format_uang($group['total']) }}</td>
    </tr>
@endforeach
```

Ekspresi per baris (termasuk kolom Total) sengaja dibiarkan identik dengan v1.

### 1.5 Akses v2 selama masa uji

Pilih salah satu:

- **Tanpa perubahan UI (disarankan di awal):** akses langsung lewat URL `/admin/download-loan-report-v2/{type}`.
- **Link sementara:** tambahkan item "(v2)" di dropdown `loan_list/index.blade.php` di bawah item v1, hapus setelah peralihan ke v2 selesai.

## Tahap 2 — Database

Detail di [`../indexing/README.md`](../indexing/README.md). Ringkas:

- Scope **baru** `approvedByStatusId()` di `Loan` (scope lama `approved()` tidak diubah, sehingga v1 dan 7 file lain pengguna scope tetap berperilaku sama).
- Index `loans` dibuat manual lewat Navicat dengan SQL native: [`../indexing/add_report_indexes.sql`](../indexing/add_report_indexes.sql).

## Tahap 3 — Pembanding Otomatis v1 vs v2

Command `php artisan loan-report:compare` yang menjalankan logika data v1 (disalin persis dari `downloadLoanReport`) dan `LoanReportService` v2 pada database yang sama, lalu membandingkan hasil per `{type}`.

File: `app/Console/Commands/CompareLoanReport.php`

```php
<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Services\LoanReportService;
use Illuminate\Console\Command;

class CompareLoanReport extends Command
{
    protected $signature = 'loan-report:compare {type?}';
    protected $description = 'Bandingkan isi laporan pinjaman v1 dan v2';

    public function handle()
    {
        $types = $this->argument('type') ? [$this->argument('type')] : ['all', 'uang', 'barang', 'anuitas', 'lainnya'];
        $failed = false;

        foreach ($types as $type) {
            $v1 = $this->normalize(...$this->buildV1($type));
            $v2 = $this->normalizeV2((new LoanReportService())->build($type));

            if ($v1 === $v2) {
                $this->info("[$type] IDENTIK");
                continue;
            }
            $failed = true;
            $this->error("[$type] BERBEDA");
            $this->line(json_encode(['v1' => $v1, 'v2' => $v2], JSON_PRETTY_PRINT));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function buildV1(string $type): array
    {
        // Salinan persis logika downloadLoanReport() v1.
        $data = [];
        $contractTypelist = ["uang" => 1, "barang" => 2, "anuitas" => 4, "lainnya" => 3];
        $loans = Loan::with('employee')->where('is_lunas', 0)->approved()
            ->whereNull('deleted_at')
            ->when($type != 'all', function ($row) use ($type, $contractTypelist) {
                $row->where('contract_type_id', $contractTypelist[$type]);
            })
            ->get();
        $loans->map(function ($item) use (&$data) {
            $data[$item->loan_date][] = $item;
        });

        $loan = Loan::query()->select('remaining_amount', 'contract_type_id')
            ->where('is_lunas', 0)->approved()->get();
        if ($type == "uang") {
            $total = $loan->where('contract_type_id', 1)->sum('remaining_amount');
        } elseif ($type == "barang") {
            $total = $loan->where('contract_type_id', 2)->sum('remaining_amount');
        } elseif ($type == "anuitas") {
            $total = $loan->where('contract_type_id', 4)->sum('remaining_amount');
        } else {
            $total = $loan->where('contract_type_id', 3)->sum('remaining_amount');
        }
        return [$data, $total];
    }

    private function row($item): array
    {
        return [
            $item->employee->nip,
            $item->employee->nik,
            $item->employee->full_name,
            $item->transaction_number,
            $item->contracttype->name,
            format_uang($item->remaining_amount),
            format_uang($item->actual_interest_amount),
            format_uang($item->admin_fee),
            format_uang($item->remaining_amount + $item->actual_interest_amount + $item->admin_fee),
        ];
    }

    private function normalize(array $groups, $total): array
    {
        $out = [];
        foreach ($groups as $tanggal => $items) {
            $c = collect($items);
            $out[] = [
                'tanggal' => (string) $tanggal,
                'rows'    => array_map(fn ($i) => $this->row($i), $items),
                'pokok'   => format_uang($c->sum('remaining_amount')),
                'bunga'   => format_uang($c->sum('actual_interest_amount')),
                'adm'     => format_uang($c->sum('admin_fee')),
                'total'   => format_uang($c->sum('remaining_amount') + $c->sum('actual_interest_amount') + $c->sum('admin_fee')),
            ];
        }
        return ['groups' => $out, 'total' => format_uang($total)];
    }

    private function normalizeV2(array $data): array
    {
        $out = [];
        foreach ($data['groups'] as $tanggal => $g) {
            $out[] = [
                'tanggal' => (string) $tanggal,
                'rows'    => $g['items']->map(fn ($i) => $this->row($i))->all(),
                'pokok'   => format_uang($g['pokok']),
                'bunga'   => format_uang($g['bunga']),
                'adm'     => format_uang($g['adm']),
                'total'   => format_uang($g['total']),
            ];
        }
        return ['groups' => $out, 'total' => format_uang($data['total'])];
    }
}
```

Yang dibandingkan adalah **string yang tampil di PDF** (sudah lewat `format_uang`), dalam urutan tampil: urutan grup, urutan baris, isi setiap sel, subtotal per tanggal, dan Total Akhir. Jika `IDENTIK` untuk kelima tipe, isi tabel v1 dan v2 sama persis.

> Command ini juga membandingkan urutan. Bila suatu saat hasilnya `BERBEDA` hanya karena urutan, artinya urutan v1 (yang tanpa `ORDER BY`) telah berubah — lihat bagian "Risiko urutan v1" di dokumen indexing.

## Tahap 4 — Verifikasi

1. `php artisan loan-report:compare` → kelima tipe `IDENTIK`. Jalankan di lokal dengan salinan data produksi, lalu di staging/produksi.
2. Bandingkan visual PDF v1 vs v2 untuk kelima tipe (buka berdampingan): logo, judul, header, jumlah halaman, nomor halaman, kotak Total Akhir.
3. Ulangi pengukuran Tahap 0 untuk v2. Target jumlah query: 3 (loans, employees, contract_types) + 1 query ID status bila cache kosong, berapa pun jumlah barisnya.
4. `/admin/download-loan-report-v2/xyz` → 404.
5. Endpoint v1 tetap berfungsi dan nilainya sama dengan PDF baseline Tahap 0.

## Tahap 5 — Peralihan (setelah user setuju)

1. Ubah link dropdown di `loan_list/index.blade.php` dari `admin.download.loan.report` ke `admin.download.loan.report.v2`.
2. Biarkan v1 tetap ada selama masa transisi untuk pembanding.
3. Setelah transisi selesai (keputusan user): hapus route + method + view v1 dan command pembanding, atau arahkan route v1 ke v2.

## Di Luar Cakupan (karena berisiko mengubah tampilan/nilai)

- Mengubah font, CSS tabel, atau layout PDF.
- Memperbaiki semantik "Total Akhir" untuk `all` atau memasukkan bunga/adm ke Total Akhir.
- Mengubah scope `approved()` / `waitingApproval()` / `rejected()` yang sudah ada.
- Cache PDF, queue, atau export Excel — bisa direncanakan terpisah bila v2 masih kurang cepat.

## Urutan Pengerjaan & Risiko

| Urutan | Pekerjaan | Pengaruh ke v1 |
| --- | --- | --- |
| 1 | Tahap 0 baseline (PDF + angka performa) | Tidak ada |
| 2 | Tahap 1 (route, service, controller, view v2) | Tidak ada (file/method baru) |
| 3 | Tahap 2 scope baru `approvedByStatusId()` | Tidak ada (scope baru) |
| 4 | Tahap 3 command pembanding → harus `IDENTIK` | Tidak ada |
| 5 | Tahap 2 eksekusi SQL index (manual, Navicat) | Nilai tidak berubah; urutan baris v1 berpotensi berubah, lihat dokumen indexing |
| 6 | Tahap 4 verifikasi ulang setelah index | — |
| 7 | Tahap 5 peralihan link | Link dipindah ke v2 |
