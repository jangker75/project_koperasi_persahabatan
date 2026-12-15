<?php

namespace App\Http\Controllers\Usipa;

use App\Http\Controllers\BaseAdminController;
use App\Models\Loan;
use App\Models\LoanHistory;
use App\Services\DynamicImageService;
use App\Services\LoanReportService;
use App\Services\LoanService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Yajra\DataTables\DataTables;

class LoanListController extends BaseAdminController
{
    public function __construct()
    {
        parent::__construct();
        $this->data['isadd'] = false;
        $this->data['currentIndex'] = route('admin.loan-list.index');
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $data = $this->data;
        $data['titlePage'] = 'Data Pinjaman';
        $loan = Loan::query()
        ->select('remaining_amount', 'contract_type_id')
        ->where('is_lunas', 0)
        ->approved()->get();
        $data['totalPinjaman'] = [
            "Total Pinjaman Uang" => $loan->where('contract_type_id', 1)->sum('remaining_amount'),
            "Total Pinjaman Barang" => $loan->where('contract_type_id', 2)->sum('remaining_amount'),
            "Total Kredit Anuitas" => $loan->where('contract_type_id', 4)->sum('remaining_amount'),
            "Total Pinjaman Uang Anuitas" => $loan->where('contract_type_id', 3)->sum('remaining_amount')
        ];
        return view('admin.pages.loan_list.index', $data);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Loan  $loan
     * @return \Illuminate\Http\Response
     */
    public function show(Loan $loan_list, Request $request)
    {
        // (new LoanService)->runMonthlyPaymentAnuitasCustom();
        if ($request->ajax()) {
            $data['loan'] = $loan_list;
            return view('admin.pages.loan_list.detail_card_loan', $data);
        }
        $data = $this->data;
        $data['titlePage'] = 'Detail Data';
        $data['loan'] = $loan_list;
        if($loan_list->interest_scheme_type_id == 3){
            $data['data_this_month'] = (new LoanService)->hitungAngsuranAnuitas(
                $loan_list->total_loan_amount,
                $loan_list->interest_amount_yearly,
                $loan_list->total_pay_month,
                $loan_list->first_payment_date
            );
        }
        return view('admin.pages.loan_list.detail', $data);
    }


    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Loan  $loan
     * @return \Illuminate\Http\Response
     */
    public function edit(Loan $loan)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Loan  $loan
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Loan $loan)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Loan  $loan
     * @return \Illuminate\Http\Response
     */
    public function destroy(Loan $loan)
    {
        //
    }

    public function fullPayment(Loan $loan)
    {
        $data = $this->data;
        $data['titlePage'] = 'Form Pelunasan';
        $data['loan'] = $loan;
        return view('admin.pages.loan_list.full_payment_form', $data);
    }
    public function fullPaymentStore()
    {
        (new LoanService())->fullPayment(loanId: request('loan_id'), description: request('description'));
        return redirect()->route('admin.loan-list.index')->with('success', 'Edit Lunas berhasil');
    }
    public function somePaymentStore()
    {
        (new LoanService())->somePayment(loanId: request('loan_id'), value: request('amount'), description: request('description'));
        return redirect()->route('admin.loan-list.index')->with('success', 'Revisi berhasil');
    }
    public function downloadKontrakPeminjamanPDF(Loan $loan_id)
    {
        $data['loan'] = $loan_id;
        // dd($data['loan']->employee);
        switch ($loan_id->contract_type_id) {
            case 1: //if contract pinjaman uang
                $pdf = Pdf::loadView('admin.export.PDF.permohonan_pinjaman_uang', $data);
                break;
            case 2: //if contract pinjaman barang
                $pdf = Pdf::loadView('admin.export.PDF.permohonan_kredit_barang', $data);
                break;
            case 4: //if contract pinjaman kendaraan
                $pdf = Pdf::loadView('admin.export.PDF.permohonan_kredit_kendaraan', $data);
                break;
            
            default:
                $pdf = Pdf::loadView('admin.export.PDF.permohonan_kredit_barang', $data);
                break;
        }
        // Instantiate canvas instance 
        $canvas = $pdf->getCanvas(); 
        
        // Get height and width of page 
        $w = $canvas->get_width(); 
        $h = $canvas->get_height(); 
        
        // Specify watermark image 
        $imageURL = asset('assets/images/logo/logo-koperasi-grayscale.png'); 
        $imgWidth = $imgHeight = 430; 
        
        // Set image opacity 
        $canvas->set_opacity(0.16); 
        
        // Specify horizontal and vertical position 
        $x = (($w-$imgWidth)/2); 
        $y = (($h-$imgHeight)/2); 
        
        // Add an image to the pdf 
        // $canvas->image($imageURL, $x, $y, $imgWidth, $imgHeight); 
        
        return $pdf->stream('kontrak.pdf');
    }
    public function uploadAttachment(Request $request)
    {
        $path = (new DynamicImageService())->uploadImage($request->file('attachment'), config('constant.LOAN_ATTACHMENT_PATH'));
        $loan = Loan::find(request('id'));
        $loan->update([
            'attachment' => $path,
        ]);
        return redirect()->back()->with('success', 'Upload Attachment berhasil');
    }
    public function destroyAttachment()
    {
        $loan = Loan::find(request('id'));
        (new DynamicImageService())->delete($loan->attachment);
        $loan->update([
            'attachment' => null,
        ]);
        return redirect()->back()->with('success', 'Delete Attachment berhasil');
    }

    public function downloadLoanReport($type)
    {
        $data = [];
        $contractTypelist = [
            "uang" => 1,
            "barang" => 2,
            "anuitas" => 4,
            "lainnya" => 3,
        ];
        $loans = Loan::with('employee')->where('is_lunas', 0)->approved()
        ->whereNull('deleted_at')
        ->when($type != 'all', function($row) use($type, $contractTypelist){
            $row->where('contract_type_id', $contractTypelist[$type]);
        })
        ->get();
        $loans->map(function($item) use(&$data){
            $data[$item->loan_date][] = $item;
        });

        $total = 0;
        $loan = Loan::query()
        ->select('remaining_amount', 'contract_type_id')
        ->where('is_lunas', 0)
        ->approved()->get();
        if($type == "uang"){
            $total = $loan->where('contract_type_id', 1)->sum('remaining_amount');
        }elseif($type == "barang"){
            $total = $loan->where('contract_type_id', 2)->sum('remaining_amount');
        }elseif($type == "anuitas"){
            $total = $loan->where('contract_type_id', 4)->sum('remaining_amount');
        }else{
            $total = $loan->where('contract_type_id', 3)->sum('remaining_amount');
        }

        $data['loans'] = $data;
        $data['title'] = 'Data Nasabah';
        $data['total'] = $total;
        $pdf = Pdf::loadView('admin.export.Excel.loan_report', $data)->setPaper('a4', 'landscape');
        $pdf->output();
        $dom_pdf = $pdf->getDomPDF();
        $canvas = $dom_pdf->getCanvas(); 
        $canvas->page_text(750, 18, "Hal {PAGE_NUM} dari {PAGE_COUNT}", null, 11, [0, 0, 0]);
        return $pdf->stream($data['title'].'.pdf');
    }

    public function downloadLoanReportV2($type)
    {
        $data = (new LoanReportService())->build($type);
        $data['title'] = 'Data Nasabah';
        $data['logo_src'] = $this->loanReportLogoSrc();

        $pdf = $this->makeLoanReportPdf('admin.export.Excel.loan_report_v2', $data);

        return $pdf->stream($data['title'].'.pdf');
    }

    private function loanReportLogoSrc(): string
    {
        $path = public_path('assets/images/logo/logo3.png');
        if (is_readable($path)) {
            return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
        }

        return asset('assets/images/logo/logo3.png');
    }

    private function makeLoanReportPdf(string $view, array $data)
    {
        $fontDir = $this->ensureDompdfFontDirectory();

        $chroot = base_path();
        if ($chroot === '' || $chroot === false) {
            $chroot = public_path();
        }

        $pdf = Pdf::setOption('defaultFont', 'helvetica')
            ->setOption('isRemoteEnabled', true)
            ->setOption('fontDir', $fontDir)
            ->setOption('fontCache', $fontDir)
            ->setOption('chroot', $chroot)
            ->loadView($view, $data)
            ->setPaper('a4', 'landscape');

        $pdf->output();
        $pdf->getDomPDF()->getCanvas()->page_text(
            750,
            18,
            'Hal {PAGE_NUM} dari {PAGE_COUNT}',
            'helvetica',
            11,
            [0, 0, 0]
        );

        return $pdf;
    }

    private function ensureDompdfFontDirectory(): string
    {
        $fontDir = storage_path('fonts');
        File::ensureDirectoryExists($fontDir);

        $installedFonts = $fontDir.DIRECTORY_SEPARATOR.'installed-fonts.json';
        $shouldReset = false;

        if (is_file($installedFonts)) {
            $decoded = json_decode((string) file_get_contents($installedFonts), true);
            if (! is_array($decoded)) {
                $shouldReset = true;
            } else {
                foreach ($decoded as $variants) {
                    if (! is_array($variants)) {
                        $shouldReset = true;
                        break;
                    }
                    foreach ($variants as $variant) {
                        if (! is_string($variant) || $variant === '' || $variant === '/') {
                            $shouldReset = true;
                            break 2;
                        }
                    }
                }
            }
        }

        if ($shouldReset) {
            @unlink($installedFonts);
            @unlink($fontDir.DIRECTORY_SEPARATOR.'dompdf_font_family_cache.php');
        }

        if (! is_file($installedFonts)) {
            file_put_contents($installedFonts, "{}\n");
        }

        return $fontDir;
    }

    public function downloadBuktiPelunasanPDF(Loan $loan)
    {
        $data['loan'] = $loan;
        $data['title'] = 'Form bukti pelunasan';
        $pdf = Pdf::loadView('admin.export.PDF.form_bukti_lunas', $data);
        return $pdf->stream($data['title'].'.pdf');
    }
    public function downloadFormAkadPDF(Loan $loan)
    {
        $data['loan'] = $loan;
        $data['title'] = 'Form Akad';
        if ($loan->contract_type_id == 1) {
            $data['titleFormAkad'] = "SURAT PERJANJIAN KREDIT UNIT SIMPAN PINJAM";
        }else if ($loan->contract_type_id == 2) {
            $data['titleFormAkad'] = "SURAT PERJANJIAN KREDIT BARANG";
        }else if ($loan->contract_type_id == 4) {
            $data['titleFormAkad'] = "SURAT PERJANJIAN KREDIT ANUITAS";
        }else{
            $data['titleFormAkad'] = "SURAT PERJANJIAN KREDIT UANG ANUITAS";
        }

        if($loan->interest_scheme_type_id == 3){
            $data['anuitas'] = (new LoanService)->hitungAngsuranAnuitas(
                $loan->total_loan_amount,
                $loan->interest_amount_yearly,
                $loan->total_pay_month,
                $loan->first_payment_date
            );
        }
        
        // return view('admin.export.PDF.form_akad_pinjaman', $data);die;
        $pdf = Pdf::loadView('admin.export.PDF.form_akad_pinjaman', $data);
        return $pdf->stream($data['title'].'.pdf');
    }
    public function downloadFormSimulationPDF(Loan $loan)
    {
        $loanSimulation = (new LoanService())->calculateLoanSimulation(
            firstPaymentDate: $loan->first_payment_date,
            totalLoanAmount: $loan->total_loan_amount,
            interestType: $loan->interest_amount_type,
            interestScheme: $loan->interestscheme->name,
            totalPayMonth: $loan->total_pay_month,
            payPerXMonth: $loan->pay_per_x_month,
            totalInterestAmount: $loan->interest_amount,
            profitCompanyRatio: $loan->profit_company_ratio
        );
        $loanCountHistory = LoanHistory::where('loan_id', $loan->id)->count() - 1;
        $data['title'] = 'Simulasi Pinjaman';
        $data['lastrow'] = $loanSimulation['lastrow'];
        $data['loan'] = $loan;
        $new_data = [];
        foreach ($loanSimulation['data'] as $index => &$item) {
            $statBayar = "Belum bayar";
            if($index < $loanCountHistory){
                $statBayar = "Sudah bayar";
            }
            $item['status_bayar'] = $statBayar;
            $new_data[] = $item;
        }
        $data['data'] = $new_data;
        $pdf = Pdf::loadView('admin.export.PDF.loan_simulasi_berjalan', $data);
        return $pdf->stream($data['title'].'.pdf');
    }
    public function getIndexDatatables()
    {
        $keyword = request('keyword');
        $status = request('status');
        $query = Loan::query()
        ->with('approvalstatus', 'employee', 'contracttype')
        ->select('loans.*')
        ->when($status == "Lunas", function($row){
            $row->where('is_lunas',1);
        })
        ->when($status != '' && $status != 'All' && $status != 'Lunas', function($row) use($status){
            $row->whereHas('approvalstatus', function($query) use($status){
                $query->statusLoanApproval()->where('name', $status);
            });
        })
        ;
        $datatable = new DataTables();
        return $datatable->eloquent($query)
            ->addIndexColumn(true)
            ->editColumn('total_loan_amount', function($row){
                return format_uang($row->total_loan_amount);
            })
            ->editColumn('loan_date', function($row){
                return format_hari_tanggal($row->loan_date);
            })
            ->editColumn('remaining_amount', function($row){
                return format_uang($row->remaining_amount);
            })
            ->addColumn('full_name', function($row){
                return $row->employee->full_name;
            })
            ->filterColumn('full_name', function($row) use($keyword){
                return $row->whereHas('employee', function($q) use($keyword){
                    $q->where('employees.first_name', 'like' , ["%$keyword%"])
                    ->orWhere('employees.last_name', 'like' , ["%$keyword%"]);
                });
            })
            ->editColumn('approvalstatus.name', function($row){
                $class = ($row->approvalstatus->name == 'Waiting') ? 'bg-warning' : (($row->approvalstatus->name == 'Approved') ? 'bg-success' : 'bg-danger');
                $btn = '<span class="badge '.$class.' rounded-pill text-white fw-bold p-2 px-3">'.$row->approvalstatus->name.'</span>';
                return $btn;
            })
            ->addColumn('status_lunas', function($row){
                $class = ($row->is_lunas) ? 'bg-success' : 'bg-warning';
                $text = ($row->is_lunas) ? 'Lunas' : 'Belum Lunas';
                $btn = '<span class="badge '.$class.' rounded-pill text-white fw-bold p-2 px-3">'.$text.'</span>';
                return $btn;
            })
            ->addColumn('actions', function($row){
                $btn = '<div class="d-flex justify-content-center btn-group btn-list">';
                $btn = $btn . '<a class="btn btn-sm btn-warning" href="'. route("admin.loan-list.show", [$row]) .'" type="button"><i class="fa fa-eye"></i></a>';
                if(!$row->is_lunas && $row->approvalstatus->name == 'Approved'){
                    $btn = $btn . '<a class="btn btn-sm btn-primary badge" href="'. route("admin.loan.fullpayment", [$row]) .'" type="button">Pelunasan/Revisi</a>';
                    $btn = $btn . '<a class="btn btn-sm btn-success" target="_blank" href="'. route("admin.download.kontrak.peminjaman", [$row->id]) .'" type="button"><i class="fa fa-download"></i> Kontrak</a>';
                }
                if($row->is_pelunasan_manual != 0){
                    $btn = $btn . '<a class="btn btn-sm btn-warning" target="_blank" href="'. route("admin.download.bukti-pelunasan", [$row->id]) .'" type="button"><i class="fa fa-download"></i> bukti pelunasan</a>';
                }
                if(!$row->is_lunas && $row->approvalstatus->name == 'Approved'){
                    $btn = $btn . '<a class="btn btn-sm btn-success" target="_blank" href="'. route("admin.download.form-akad", [$row->id]) .'" type="button"><i class="fa fa-download"></i> form akad</a>';
                }
                $btn = $btn . '</div>';
                return $btn;
            })
            ->rawColumns(['actions', 'status', 'full_name', 'status_lunas','approvalstatus.name'])
            ->make(true);
    }
}
