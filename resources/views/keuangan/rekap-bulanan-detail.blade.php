@extends('template.layout')
@section('navbar') @include('template.nav') @endsection
@section('container')
<div class="container-fluid">
    <nav class="mt-2 mb-3" aria-label="breadcrumb">
        <ul id="breadcrumb" class="mb-0">
            <li><a href="{{ route('handover.index') }}"><i class="ti ti-home"></i></a></li>
            <li><a href="javascript:void(0)">Keuangan</a></li>
            <li><a href="javascript:void(0)">Rekap Bulanan</a></li>
        </ul>
    </nav>

    <div class="card shadow-sm border-0 rounded-3 mb-4" style="border: 1px solid #ebf1f6;">
        <div class="card-body py-3 px-4 d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-circle d-flex align-items-center justify-content-center" style="background: rgba(93, 135, 255, 0.1); width: 46px; height: 46px; min-width: 46px;"><i class="ti ti-report-money fs-5" style="color: #5D87FF;"></i></div>
                <div><h4 class="mb-0 fw-bold text-dark">Rekap Bulanan</h4><small class="text-muted">Gabungan Buku Kas Tunai dan Buku Bank sesuai format laporan Excel</small></div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-light text-primary border fs-6">{{ $months[$selectedMonth] }} {{ $selectedYear }}</span>
                <a href="{{ route('keuangan.rekap-bulanan') }}" class="btn btn-sm btn-outline-secondary"><i class="ti ti-arrow-left me-1"></i>Daftar periode</a>
            </div>
        </div>
    </div>

    @if(!$recap['hasData'])
    <div class="alert alert-warning border-0 shadow-sm"><i class="ti ti-info-circle me-1"></i>Belum ada laporan Buku Kas Tunai atau Buku Bank untuk {{ $months[$selectedMonth] }} {{ $selectedYear }}. Nilai rekap ditampilkan sebagai Rp 0.</div>
    @else
    <div class="alert alert-primary bg-light-primary border-0 py-2 px-3 mb-3">
        <i class="ti ti-info-circle me-1"></i>Rekap ini menggabungkan data dari kedua buku. Saldo sebelumnya tetap ditampilkan tersendiri dan ikut dihitung dalam total penerimaan, mengikuti panduan Excel.
    </div>
    @endif

    @php($openingSubtotal = $recap['sections'][0]['items'][0]['subtotal'] ?? 0)
    <div class="row g-3 mb-3">
        <div class="col-xl-3 col-sm-6"><div class="card border-0 shadow-sm h-100"><div class="card-body"><small class="text-muted">Sisa saldo sebelumnya</small><div class="fw-bold fs-5 text-primary">Rp {{ number_format($openingSubtotal / 100, 0, ',', '.') }}</div></div></div></div>
        <div class="col-xl-3 col-sm-6"><div class="card border-0 shadow-sm h-100"><div class="card-body"><small class="text-muted">Total penerimaan</small><div class="fw-bold fs-5 text-success">Rp {{ number_format($recap['totalIncome'] / 100, 0, ',', '.') }}</div></div></div></div>
        <div class="col-xl-3 col-sm-6"><div class="card border-0 shadow-sm h-100"><div class="card-body"><small class="text-muted">Total pengeluaran</small><div class="fw-bold fs-5 text-danger">Rp {{ number_format($recap['totalExpense'] / 100, 0, ',', '.') }}</div></div></div></div>
        <div class="col-xl-3 col-sm-6"><div class="card border-0 shadow-sm h-100"><div class="card-body"><small class="text-muted">Saldo akhir</small><div class="fw-bold fs-5 text-dark">Rp {{ number_format($recap['totalBalance'] / 100, 0, ',', '.') }}</div></div></div></div>
    </div>

    <div class="card shadow-sm border-0 rounded-3" style="border: 1px solid #ebf1f6;">
        <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2"><i class="ti ti-list" style="color: #5D87FF;"></i>Rincian Rekap Bulanan</h5>
            <div class="d-flex flex-wrap gap-2 small">
                <span class="badge {{ $recap['cashReport']?->ditutup_pada ? 'bg-light-secondary text-secondary' : ($recap['cashReport'] ? 'bg-light-success text-success' : 'bg-light-warning text-warning') }}">Kas Tunai: {{ $recap['cashReport'] ? ($recap['cashReport']->ditutup_pada ? 'Tutup buku' : 'Terbuka') : 'Belum ada' }}</span>
                <span class="badge {{ $recap['bankReport']?->ditutup_pada ? 'bg-light-secondary text-secondary' : ($recap['bankReport'] ? 'bg-light-success text-success' : 'bg-light-warning text-warning') }}">Buku Bank: {{ $recap['bankReport'] ? ($recap['bankReport']->ditutup_pada ? 'Tutup buku' : 'Terbuka') : 'Belum ada' }}</span>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle small mb-0">
                    <thead style="background: #f8fafc; border-bottom: 2px solid #ebf1f6;">
                        <tr><th class="ps-3" style="width:60px">No</th><th>Uraian</th><th>Sumber</th><th class="text-end">Jumlah</th></tr>
                    </thead>
                    <tbody>
                        @php($number = 1)
                        @foreach($recap['sections'] as $section)
                            <tr class="table-primary"><th colspan="4" class="ps-3 fw-bold">{{ $section['title'] }}</th></tr>
                            @foreach($section['items'] as $item)
                                <tr class="table-light"><td colspan="4" class="ps-3 fw-semibold">{{ $item['title'] }}</td></tr>
                                @foreach($item['rows'] as $row)
                                    <tr>
                                        <td class="ps-3 text-muted">{{ $number++ }}</td>
                                        <td>{{ $row['label'] }}</td>
                                        <td><small class="text-muted">{{ $row['source'] }}</small></td>
                                        <td class="text-end text-nowrap">Rp {{ number_format($row['amount'] / 100, 0, ',', '.') }}</td>
                                    </tr>
                                @endforeach
                                <tr class="fw-semibold"><td colspan="3" class="text-end">{{ $item['title'] }} — Subtotal</td><td class="text-end text-nowrap">Rp {{ number_format($item['subtotal'] / 100, 0, ',', '.') }}</td></tr>
                            @endforeach
                            <tr class="table-{{ $section['title'] === 'I. PENERIMAAN' ? 'success' : 'danger' }} fw-bold"><td colspan="3" class="ps-3">{{ $section['totalLabel'] }}</td><td class="text-end text-nowrap">Rp {{ number_format($section['total'] / 100, 0, ',', '.') }}</td></tr>
                        @endforeach
                        <tr class="table-primary fw-bold fs-6"><td colspan="3" class="ps-3">TOTAL SALDO (Penerimaan − Pengeluaran)</td><td class="text-end text-nowrap">Rp {{ number_format($recap['totalBalance'] / 100, 0, ',', '.') }}</td></tr>
                        <tr class="table-primary"><th colspan="4" class="ps-3 fw-bold">III. RINCIAN SALDO</th></tr>
                        @foreach($recap['balanceRows'] as $row)
                            <tr>
                                <td class="ps-3 text-muted">{{ $number++ }}</td>
                                <td>{{ $row['label'] }}</td>
                                <td><small class="text-muted">{{ $row['source'] }}</small></td>
                                <td class="text-end text-nowrap">Rp {{ number_format($row['amount'] / 100, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                        <tr class="table-success fw-bold"><td colspan="3" class="ps-3">TOTAL SALDO</td><td class="text-end text-nowrap">Rp {{ number_format($recap['balanceTotal'] / 100, 0, ',', '.') }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
