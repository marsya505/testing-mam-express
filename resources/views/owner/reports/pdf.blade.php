@php use App\Models\Order; @endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>{{ $typeLabel }} — {{ $periodLabel }}</title>
    <style>
        @page { margin: 32px 36px; }
        body { font-family: DejaVu Sans, sans-serif; color: #12332d; font-size: 10px; }
        h1 { margin: 0 0 4px; font-size: 18px; }
        h3 { margin: 22px 0 6px; font-size: 12px; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; }
        .summary { margin: 14px 0 16px; border-collapse: separate; border-spacing: 8px 0; margin-left: -8px; width: 103%; }
        .summary td { border: 1px solid #e5e7eb; padding: 8px 12px; width: 33%; }
        .summary strong { display: block; font-size: 15px; margin-top: 3px; }
        .data th { background: #eef3f2; text-align: left; padding: 7px 6px; font-weight: bold; }
        .data td { padding: 7px 6px; border-bottom: 1px solid #e5e7eb; }
        .right { text-align: right; }
        .total { margin-top: 12px; background: #e6f4f1; font-weight: bold; }
        .total td { padding: 9px 10px; }
        .breakdown { width: 55%; }
        .breakdown td { padding: 4px 0; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
    </style>
</head>

<body>
    <h1>Mam Express — {{ $typeLabel }}</h1>
    <div class="muted">Candi Panggung, Malang • {{ $periodLabel }} • {{ $summary['orders'] }} transactions</div>

    <table class="summary">
        <tr>
            <td>Total orders <strong>{{ $summary['orders'] }}</strong></td>
            <td>Revenue <strong>{{ Order::rupiah($summary['revenue']) }}</strong></td>
            <td>Total weight <strong>{{ Order::kg($summary['weight']) }} kg</strong></td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th>Date</th>
                <th>Order code</th>
                <th>Customer</th>
                <th>Service</th>
                <th>Weight</th>
                <th>Revenue</th>
                <th>Paid</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($orders as $o)
                <tr>
                    <td>{{ $o->waktu_pesanan->format('M. j, Y') }}</td>
                    <td>{{ $o->kode_pesanan }}</td>
                    <td>{{ $o->customer->nama }}</td>
                    <td>{{ $o->service->nama_layanan }}</td>
                    <td>{{ Order::kg($o->berat_kg) }} kg</td>
                    <td>{{ Order::rupiah($o->total_harga) }}</td>
                    <td>{{ $o->is_paid ? 'Fully paid' : 'Unpaid' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="muted" style="text-align:center">No transactions in this period.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="total">
        <tr>
            <td>Total • {{ $summary['orders'] }} orders • {{ Order::kg($summary['weight']) }} kg</td>
            <td class="right">{{ Order::rupiah($summary['revenue']) }}</td>
        </tr>
    </table>

    <h3>Revenue breakdown</h3>
    <table class="breakdown">
        <tr><td>Main Services</td><td class="right">{{ Order::rupiah($breakdown['main']) }}</td></tr>
        @foreach ($breakdown['addons'] as $addon)
            <tr><td>{{ $addon->name }}</td><td class="right">{{ Order::rupiah($addon->total) }}</td></tr>
        @endforeach
    </table>
</body>

</html>