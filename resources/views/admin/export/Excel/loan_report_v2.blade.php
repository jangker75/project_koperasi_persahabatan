<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>{{ isset($title) ? $title : 'Report' }}</title>
    <style>
        table,
        th,
        td {
            padding: 5px;
            border: 1px solid black;
            border-collapse: collapse;
            font-size: 11px;
        }
        .logo-koperasi {
            position: absolute;
            top: 0%;
            left: 0%;
        }
        body,
        table,
        th,
        td {
            font-family: Helvetica, sans-serif;
        }
    </style>
</head>

<body>
    <div class="logo-koperasi">
        <img src="{{ $logo_src }}" width="100px" height="100px" alt="">
        <p style="margin-top: 0px">Koperasi Karya Husada</p>
    </div>
    <p style="text-align: center; font-size: 28px; margin-bottom: 70px;">REKAP PINJAMAN ANGGOTA <br>KOPERASI KARYA HUSADA</p>
    <table style="width: 100%;">
        <thead>
            <tr style="background-color: rgb(85, 205, 245); border-bottom: 4px double black;">
                <th>No.</th>
                <th>Register</th>
                <th>NIP</th>
                <th>Nama Karyawan</th>
                <th>No Kontrak</th>
                <th>Tipe Kontrak</th>
                <th>Pokok</th>
                <th>Bunga</th>
                <th>Adm</th>
                <th>Total</th>
            </tr>
        </thead>
        <tbody>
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
        </tbody>
    </table>
    <div style="float: right; font-weight: bold; border: 1px solid black; padding: 8px 12px;">Total Akhir : {{format_uang($total)}}</div>
</body>

</html>