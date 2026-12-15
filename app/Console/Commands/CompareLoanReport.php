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
        $types = $this->argument('type')
            ? [$this->argument('type')]
            : ['all', 'uang', 'barang', 'anuitas', 'lainnya'];

        $failed = false;

        foreach ($types as $type) {
            [$groups, $total] = $this->buildV1($type);
            $v1 = $this->normalize($groups, $total);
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
        $data = [];
        $contractTypelist = ['uang' => 1, 'barang' => 2, 'anuitas' => 4, 'lainnya' => 3];
        $loans = Loan::with(['employee', 'contracttype'])
            ->where('is_lunas', 0)
            ->approved()
            ->whereNull('deleted_at')
            ->when($type != 'all', function ($row) use ($type, $contractTypelist) {
                $row->where('contract_type_id', $contractTypelist[$type]);
            })
            ->get();

        $loans->map(function ($item) use (&$data) {
            $data[$item->loan_date][] = $item;
        });

        $loan = Loan::query()
            ->select('remaining_amount', 'contract_type_id')
            ->where('is_lunas', 0)
            ->approved()
            ->get();

        if ($type == 'uang') {
            $total = $loan->where('contract_type_id', 1)->sum('remaining_amount');
        } elseif ($type == 'barang') {
            $total = $loan->where('contract_type_id', 2)->sum('remaining_amount');
        } elseif ($type == 'anuitas') {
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
                'total'   => format_uang(
                    $c->sum('remaining_amount') + $c->sum('actual_interest_amount') + $c->sum('admin_fee')
                ),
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