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
            ->whereNull('loans.deleted_at')
            ->when($type != 'all', fn ($q) => $q->where('loans.contract_type_id', self::CONTRACT_TYPES[$type]))
            ->get();

        $grouped = [];
        foreach ($loans as $loan) {
            $grouped[$loan->loan_date][] = $loan;
        }

        $groups = collect($grouped)->map(function ($items) {
            $collection = collect($items);
            $pokok = $collection->sum('remaining_amount');
            $bunga = $collection->sum('actual_interest_amount');
            $adm   = $collection->sum('admin_fee');

            return [
                'items' => $collection,
                'pokok' => $pokok,
                'bunga' => $bunga,
                'adm'   => $adm,
                'total' => $pokok + $bunga + $adm,
            ];
        });

        $loanTotals = Loan::query()
            ->select('remaining_amount', 'contract_type_id')
            ->where('is_lunas', 0)
            ->approvedByStatusId()
            ->get();

        if ($type == 'uang') {
            $total = $loanTotals->where('contract_type_id', 1)->sum('remaining_amount');
        } elseif ($type == 'barang') {
            $total = $loanTotals->where('contract_type_id', 2)->sum('remaining_amount');
        } elseif ($type == 'anuitas') {
            $total = $loanTotals->where('contract_type_id', 4)->sum('remaining_amount');
        } else {
            $total = $loanTotals->where('contract_type_id', 3)->sum('remaining_amount');
        }

        return [
            'groups' => $groups,
            'total'  => $total,
        ];
    }
}