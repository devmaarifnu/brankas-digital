<?php
namespace App\Http\Controllers;
use App\Exports\BukuKasTunaiExport;
use App\Exports\BukuBankExport;
use App\Models\KeuanganPengajuan;
use App\Models\KeuanganDokumen;
use App\Models\KeuanganRekapTahunan;
use App\Models\KeuanganBukuKasTunai;
use App\Models\KeuanganBukuBank;
use App\Models\KeuanganBukuKasTunaiTransaksi;
use App\Models\KeuanganBukuBankTransaksi;
use App\Models\KeuanganBukuKasTunaiAkun;
use App\Models\KeuanganBukuBankAkun;
use App\Services\KeuanganRekapBulananService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class KeuanganController extends Controller {
    public function pengajuan() {
        $data = KeuanganPengajuan::orderBy('created_at','desc')->get();
        return view('keuangan.pengajuan', compact('data'))->with('title', 'Pengajuan Keuangan');
    }
    public function storePengajuan(Request $request) {
        if (auth()->user()->isViewer()) {
            return back()->with('error', 'Akses ditolak: Viewer tidak diizinkan membuat pengajuan.');
        }
        $request->validate(['judul' => 'required|string']);
        $d = $request->except('file_bukti');
        if ($request->hasFile('file_bukti')) {
            $f = $request->file('file_bukti');
            $fname = time().'_'.preg_replace('/[^a-zA-Z0-9._-]/', '', $f->getClientOriginalName());
            $destDir = storage_path('app/uploads/keuangan');
            if (!file_exists($destDir)) {
                @mkdir($destDir, 0755, true);
            }
            $f->move($destDir, $fname);
            $d['file_bukti'] = 'uploads/keuangan/'.$fname;
        }
        $d['status'] = 'Menunggu';
        KeuanganPengajuan::create($d);
        return back()->with('success','Pengajuan berhasil disimpan.');
    }

    public function approvePengajuan($id) {
        if (!auth()->user()->isAproval() && !auth()->user()->isSuperAdmin()) {
            return back()->with('error', 'Akses ditolak: Hanya role Aproval dan Super Admin yang berhak menyetujui.');
        }
        $item = KeuanganPengajuan::findOrFail($id);
        $item->status = 'Disetujui';
        $item->save();
        return back()->with('success', 'Pengajuan dana berhasil disetujui.');
    }

    public function rejectPengajuan($id) {
        if (!auth()->user()->isAproval() && !auth()->user()->isSuperAdmin()) {
            return back()->with('error', 'Akses ditolak: Hanya role Aproval dan Super Admin yang berhak menolak.');
        }
        $item = KeuanganPengajuan::findOrFail($id);
        $item->status = 'Ditolak';
        $item->save();
        return back()->with('success', 'Pengajuan dana telah ditolak.');
    }

    private function dokumenView(string $jenis, string $title, string $viewName) {
        $data = KeuanganDokumen::where('jenis', $jenis)->orderBy('created_at','desc')->get();
        return view($viewName, compact('data'))->with('title', $title);
    }
    public function rekeningKoran(Request $request)
    {
        $allData = KeuanganDokumen::where('jenis', 'rekening_koran')->get();
        $selectedMonth = $request->query('bulan');
        $selectedYear = $request->query('tahun');
        $periodData = $allData->map(function ($item) {
            $parts = $this->parsePeriode($item->periode);
            $item->periode_bulan = $parts['month'];
            $item->periode_tahun = $parts['year'];
            $item->periode_label = $parts['month'] && $parts['year']
                ? Carbon::createFromDate($parts['year'], $parts['month'], 1)->locale('id')->translatedFormat('F Y')
                : $item->periode;

            return $item;
        });

        $years = collect($periodData->map(fn ($item) => $item->periode_tahun)
            ->filter()->unique()->sortDesc()->values()->all());

        $filteredData = $periodData
            ->when($selectedMonth, fn ($items) => $items->where('periode_bulan', (int) $selectedMonth))
            ->when($selectedYear, fn ($items) => $items->where('periode_tahun', (int) $selectedYear))
            ->sortByDesc(fn ($item) => sprintf('%04d-%02d-%010d', $item->periode_tahun ?? 0, $item->periode_bulan ?? 0, $item->id))
            ->values();

        $perPage = 15;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $data = new LengthAwarePaginator(
            $filteredData->forPage($currentPage, $perPage)->values(),
            $filteredData->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $inputYears = range(2000, max(2031, now()->year + 1));

        return view('keuangan.rekening-koran', [
            'data' => $data,
            'years' => $years,
            'inputYears' => array_reverse($inputYears),
            'selectedMonth' => $selectedMonth,
            'selectedYear' => $selectedYear,
            'isSuperAdmin' => auth()->user()->isSuperAdmin(),
        ])->with('title', 'Rekening Koran');
    }

    private function parsePeriode(?string $periode): array
    {
        $value = trim((string) $periode);
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $value, $matches)) {
            return ['year' => (int) $matches[1], 'month' => (int) $matches[2]];
        }
        if (preg_match('/^(\d{1,2})[\/-](\d{4})$/', $value, $matches)) {
            return ['year' => (int) $matches[2], 'month' => (int) $matches[1]];
        }

        $months = [
            'januari' => 1, 'january' => 1, 'jan' => 1,
            'februari' => 2, 'february' => 2, 'feb' => 2,
            'maret' => 3, 'march' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'june' => 6, 'jun' => 6,
            'juli' => 7, 'july' => 7, 'jul' => 7,
            'agustus' => 8, 'agu' => 8, 'august' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9,
            'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11,
            'desember' => 12, 'december' => 12, 'des' => 12, 'dec' => 12,
        ];
        if (preg_match('/^([[:alpha:]]+)\s+(\d{4})$/u', $value, $matches)) {
            $month = $months[mb_strtolower($matches[1])] ?? null;
            if ($month) {
                return ['year' => (int) $matches[2], 'month' => $month];
            }
        }

        return ['year' => null, 'month' => null];
    }
    public function bukuBank(Request $request)
    {
        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $query = KeuanganBukuBank::query()
            ->withSum(['transaksi as total_pemasukan' => fn ($query) => $query->where('jenis_transaksi', 'pemasukan')], 'jumlah')
            ->withSum(['transaksi as total_pengeluaran' => fn ($query) => $query->where('jenis_transaksi', 'pengeluaran')], 'jumlah');
        if ($request->filled('bulan')) {
            $query->where('bulan', $request->integer('bulan'));
        }
        if ($request->filled('tahun')) {
            $query->where('tahun', $request->integer('tahun'));
        }
        if ($request->filled('q')) {
            $search = mb_strtolower(trim($request->query('q')));
            $matchingMonths = array_keys(array_filter($months, fn ($monthName) => str_contains(mb_strtolower($monthName), $search)));
            if (ctype_digit($search) && (int) $search >= 1 && (int) $search <= 12) {
                $matchingMonths[] = (int) $search;
            }
            $query->where(function ($builder) use ($search, $matchingMonths) {
                $builder->where('tahun', 'like', '%'.$search.'%')
                    ->orWhere('judul', 'like', '%'.$search.'%')
                    ->orWhere('keterangan', 'like', '%'.$search.'%');
                if ($matchingMonths) {
                    $builder->orWhereIn('bulan', array_unique($matchingMonths));
                }
            });
        }
        $data = $query->orderByDesc('tahun')->orderByDesc('bulan')->paginate(15)->withQueryString();
        $years = KeuanganBukuBank::query()->distinct()->orderByDesc('tahun')->pluck('tahun');
        $inputYears = array_reverse(range(2000, max(2031, now()->year + 1)));

        $data->getCollection()->transform(function ($item) {
            $item->total_pemasukan = (float) ($item->total_pemasukan ?? 0);
            $item->total_pengeluaran = (float) ($item->total_pengeluaran ?? 0);
            $item->saldo_akhir = (float) $item->saldo_awal + $item->total_pemasukan - $item->total_pengeluaran;

            return $item;
        });

        return view('keuangan.buku-bank-ledger', [
            'data' => $data,
            'months' => $months,
            'years' => $years,
            'inputYears' => $inputYears,
            'search' => $request->query('q'),
            'selectedMonth' => $request->query('bulan'),
            'selectedYear' => $request->query('tahun'),
        ])->with('title', 'Buku Bank');
    }

    public function storeBukuBank(Request $request)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat membuat laporan Buku Bank.');

        $validated = $request->validate([
            'bulan' => 'required|integer|between:1,12',
            'tahun' => 'required|integer|between:2000,2100',
            'judul' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string|max:5000',
            'saldo_awal' => 'nullable|numeric|min:0|max:9999999999999.99',
            'saldo_awal_lampiran' => 'nullable|array',
            'saldo_awal_lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $exists = KeuanganBukuBank::where('bulan', $validated['bulan'])
            ->where('tahun', $validated['tahun'])->exists();
        if ($exists) {
            return back()->withErrors(['bulan' => 'Laporan untuk bulan dan tahun tersebut sudah tersedia.'])->withInput();
        }

        $files = $request->file('saldo_awal_lampiran', []);
        unset($validated['saldo_awal_lampiran']);
        $validated['saldo_awal'] = $validated['saldo_awal'] ?? 0;
        $report = KeuanganBukuBank::create($validated);
        foreach ($files as $file) {
            $report->lampiranSaldoAwal()->create(['file_path' => $this->storeBukuBankLampiran($file)]);
        }

        return redirect()->route('keuangan.buku-bank')->with('success', 'Laporan Buku Bank berhasil dibuat.');
    }

    public function showBukuBank(KeuanganBukuBank $bukuBank)
    {
        return $this->bukuBankDetail($bukuBank, false, request());
    }

    public function editBukuBank(Request $request, KeuanganBukuBank $bukuBank)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        return $this->bukuBankDetail($bukuBank, true, $request);
    }

    private function bukuBankDetail(KeuanganBukuBank $report, bool $canManage, Request $request)
    {
        $report->load(['lampiranSaldoAwal', 'saldoAwalSumber']);
        $allTransactions = $report->transaksi()->with('lampiranFiles')->orderBy('tanggal')->orderBy('id')->get();
        $totalPemasukan = 0.0;
        $totalPengeluaran = 0.0;
        $runningBalanceCents = (int) round((float) $report->saldo_awal * 100);

        foreach ($allTransactions as $transaction) {
            $amountCents = (int) round((float) $transaction->jumlah * 100);
            if ($transaction->jenis_transaksi === 'pemasukan') {
                $totalPemasukan += (float) $transaction->jumlah;
                $runningBalanceCents += $amountCents;
            } else {
                $totalPengeluaran += (float) $transaction->jumlah;
                $runningBalanceCents -= $amountCents;
            }
            $transaction->saldo_berjalan = $runningBalanceCents / 100;
        }

        $accountCodes = KeuanganBukuBankAkun::sortForDisplay(KeuanganBukuBankAkun::all());
        $filteredTransactions = $allTransactions
            ->when($request->filled('kode_akun'), fn ($rows) => $rows->where('kode_akun', $request->query('kode_akun')))
            ->when($request->filled('q'), function ($rows) use ($request) {
                $needle = mb_strtolower(trim($request->query('q')));
                return $rows->filter(fn ($row) => str_contains(mb_strtolower($row->transaksi), $needle)
                    || str_contains(mb_strtolower($row->kode_akun), $needle));
            })
            ->values();

        $totalPemasukanBulanBerjalan = $totalPemasukan;
        $totalFilteredPemasukan = (float) $report->saldo_awal + $filteredTransactions->where('jenis_transaksi', 'pemasukan')->sum(fn ($item) => (float) $item->jumlah);
        $totalFilteredPengeluaran = $filteredTransactions->where('jenis_transaksi', 'pengeluaran')->sum(fn ($item) => (float) $item->jumlah);
        $previousPeriod = Carbon::create((int) $report->tahun, (int) $report->bulan, 1)->subMonthNoOverflow();
        $previousReport = KeuanganBukuBank::where('tahun', $previousPeriod->year)
            ->where('bulan', $previousPeriod->month)
            ->first();
        $previousClosingBalance = $previousReport ? $this->calculateBukuBankClosingBalance($previousReport) : null;

        return view('keuangan.buku-bank-detail', [
            'report' => $report,
            'transactions' => $filteredTransactions,
            'accountCodes' => $accountCodes,
            'canManage' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canAddTransaction' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canEditTransaction' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canDeleteTransaction' => auth()->user()->isSuperAdmin() && ! $report->ditutup_pada,
            'canMutate' => auth()->user()->isAdmin() || auth()->user()->isAproval(),
            'canCloseBook' => auth()->user()->isAproval(),
            'canVerify' => auth()->user()->isAproval() || auth()->user()->isSuperAdmin(),
            'previousReport' => $previousReport,
            'previousClosingBalance' => $previousClosingBalance,
            'totalPemasukan' => (float) $report->saldo_awal + $totalPemasukanBulanBerjalan,
            'totalPengeluaran' => $totalPengeluaran,
            'saldoAkhir' => (float) $report->saldo_awal + $totalPemasukan - $totalPengeluaran,
            'totalFilteredPemasukan' => $totalFilteredPemasukan,
            'totalFilteredPengeluaran' => $totalFilteredPengeluaran,
            'selectedAccountCode' => $request->query('kode_akun'),
            'search' => $request->query('q'),
        ])->with('title', 'Buku Bank - '.$report->bulan.'/'.$report->tahun);
    }

    public function storeBukuBankTransaksi(Request $request, KeuanganBukuBank $bukuBank)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat menambah transaksi.');
        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');

        $validated = $request->validate([
            'tanggal' => 'required|date_format:Y-m-d',
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'kode_akun' => 'required|string|max:100',
            'transaksi' => 'required|string|max:255',
            'jumlah' => 'required|numeric|gt:0|max:9999999999999.99',
            'lampiran' => 'nullable|array',
            'lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $accountExists = KeuanganBukuBankAkun::where('nama', $validated['kode_akun'])
            ->where('jenis_transaksi', $validated['jenis_transaksi'])->exists();
        if (! $accountExists) {
            return back()->withErrors(['kode_akun' => 'Pilih kode akun yang sesuai dengan jenis transaksi.'])->withInput();
        }

        $tanggal = Carbon::createFromFormat('Y-m-d', $validated['tanggal']);
        if ((int) $tanggal->month !== (int) $bukuBank->bulan || (int) $tanggal->year !== (int) $bukuBank->tahun) {
            return back()->withErrors(['tanggal' => 'Tanggal transaksi harus berada pada bulan dan tahun laporan ini.'])->withInput();
        }

        $files = $request->file('lampiran', []);
        unset($validated['lampiran']);
        $transaction = $bukuBank->transaksi()->create($validated);
        foreach ($files as $file) {
            $transaction->lampiranFiles()->create([
                'buku_bank_id' => $bukuBank->id,
                'file_path' => $this->storeBukuBankLampiran($file),
            ]);
        }

        return back()->with('success', 'Transaksi berhasil ditambahkan dan saldo telah dihitung ulang.');
    }

    public function toggleBukuBankTransaksi(KeuanganBukuBank $bukuBank, KeuanganBukuBankTransaksi $transaksi)
    {
        if (! auth()->user()->isAproval() && ! auth()->user()->isSuperAdmin()) {
            abort(403, 'Hanya Approval dan Super Admin yang dapat memverifikasi transaksi.');
        }

        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup.');
        abort_unless($transaksi->buku_bank_id === $bukuBank->id, 404);
        $transaksi->update(['terverifikasi' => ! $transaksi->terverifikasi]);

        return back()->with('success', 'Status transaksi diperbarui.');
    }

    public function destroyBukuBankTransaksi(KeuanganBukuBank $bukuBank, KeuanganBukuBankTransaksi $transaksi)
    {
        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');
        abort_unless(auth()->user()->isSuperAdmin(), 403, 'Hanya Super Admin yang dapat menghapus transaksi.');

        abort_unless($transaksi->buku_bank_id === $bukuBank->id, 404);
        abort_if($transaksi->terverifikasi, 403, 'Transaksi yang sudah diverifikasi tidak dapat dihapus.');
        $transaksi->delete();

        return back()->with('success', 'Transaksi dihapus dan saldo telah dihitung ulang.');
    }

    public function updateBukuBankTransaksi(Request $request, KeuanganBukuBank $bukuBank, KeuanganBukuBankTransaksi $transaksi)
    {
        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');
        abort_unless($transaksi->buku_bank_id === $bukuBank->id, 404);
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin dan Super Admin yang dapat mengedit transaksi.');
        abort_if($transaksi->terverifikasi, 403, 'Transaksi yang sudah diverifikasi tidak dapat diedit.');

        $validated = $request->validate([
            'tanggal' => 'required|date_format:Y-m-d',
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'kode_akun' => 'required|string|max:100',
            'transaksi' => 'required|string|max:255',
            'jumlah' => 'required|numeric|gt:0|max:9999999999999.99',
            'lampiran' => 'nullable|array',
            'lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $accountExists = KeuanganBukuBankAkun::where('nama', $validated['kode_akun'])->where('jenis_transaksi', $validated['jenis_transaksi'])->exists();
        if (! $accountExists) return back()->withErrors(['kode_akun' => 'Pilih kode akun yang sesuai dengan jenis transaksi.'])->withInput();
        $tanggal = Carbon::createFromFormat('Y-m-d', $validated['tanggal']);
        if ((int) $tanggal->month !== (int) $bukuBank->bulan || (int) $tanggal->year !== (int) $bukuBank->tahun) {
            return back()->withErrors(['tanggal' => 'Tanggal transaksi harus berada pada bulan dan tahun laporan ini.'])->withInput();
        }
        $files = $request->file('lampiran', []);
        unset($validated['lampiran']);
        $transaksi->update($validated);
        foreach ($files as $file) {
            $transaksi->lampiranFiles()->create([
                'buku_bank_id' => $bukuBank->id,
                'file_path' => $this->storeBukuBankLampiran($file),
            ]);
        }
        return back()->with('success', 'Transaksi berhasil diperbarui.');
    }

    public function storeBukuBankSaldoAwalLampiran(Request $request, KeuanganBukuBank $bukuBank)
    {
        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah lampiran.');
        abort_unless(auth()->user()->isAdmin(), 403);
        $request->validate([
            'saldo_awal_lampiran' => 'nullable|array',
            'saldo_awal_lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $files = $request->file('saldo_awal_lampiran', []);
        if (! $files) {
            return back()->with('error', 'Pilih bukti lampiran terlebih dahulu.');
        }
        foreach ($files as $file) {
            $bukuBank->lampiranSaldoAwal()->create(['file_path' => $this->storeBukuBankLampiran($file)]);
        }
        return back()->with('success', 'Lampiran saldo awal berhasil ditambahkan.');
    }

    public function ambilSaldoBukuBankBulanSebelumnya(KeuanganBukuBank $bukuBank)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat mengubah saldo awal.');
        abort_if($bukuBank->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah saldo awal.');

        $previousPeriod = Carbon::create((int) $bukuBank->tahun, (int) $bukuBank->bulan, 1)->subMonthNoOverflow();
        $previousReport = KeuanganBukuBank::where('tahun', $previousPeriod->year)
            ->where('bulan', $previousPeriod->month)
            ->first();

        if (! $previousReport) {
            return back()->with('error', 'Laporan bulan sebelumnya belum tersedia.');
        }

        $bukuBank->update([
            'saldo_awal' => $this->calculateBukuBankClosingBalance($previousReport),
            'saldo_awal_sumber_id' => $previousReport->id,
        ]);

        return back()->with('success', 'Saldo awal berhasil ditautkan ke saldo akhir bulan sebelumnya.');
    }

    private function calculateBukuBankClosingBalance(KeuanganBukuBank $report): float
    {
        $openingBalance = (float) $report->saldo_awal;
        if ($report->saldo_awal_sumber_id && ($source = $report->saldoAwalSumber()->first())) {
            $openingBalance = $this->calculateBukuBankClosingBalance($source);
        }
        $balanceCents = (int) round($openingBalance * 100);

        foreach ($report->transaksi()->get(['jenis_transaksi', 'jumlah']) as $transaction) {
            $amountCents = (int) round((float) $transaction->jumlah * 100);
            $balanceCents += $transaction->jenis_transaksi === 'pemasukan' ? $amountCents : -$amountCents;
        }

        return $balanceCents / 100;
    }

    private function storeBukuBankLampiran($file): string
    {
        $path = Storage::disk('uploads')->putFile('buku-bank', $file);

        if (! $path) {
            throw new \RuntimeException('Lampiran Buku Bank gagal disimpan.');
        }

        return 'uploads/'.$path;
    }

    public function toggleStatusBukuBank(KeuanganBukuBank $bukuBank)
    {
        abort_unless(auth()->user()->isAproval(), 403, 'Hanya Approval dan Super Admin yang dapat menutup atau membuka buku.');
        $bukuBank->update(['ditutup_pada' => $bukuBank->ditutup_pada ? null : now()]);
        return back()->with('success', $bukuBank->ditutup_pada ? 'Buku berhasil ditutup.' : 'Buku berhasil dibuka kembali.');
    }

    public function destroyBukuBank(KeuanganBukuBank $bukuBank)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403, 'Hanya Super Admin yang dapat menghapus laporan.');
        abort_if($bukuBank->ditutup_pada, 403, 'Buka buku terlebih dahulu sebelum menghapus laporan.');

        $bukuBank->delete();

        return redirect()->route('keuangan.buku-bank')->with('success', 'Laporan dan seluruh transaksinya berhasil dihapus.');
    }

    public function exportBukuBank(KeuanganBukuBank $bukuBank)
    {
        $filename = sprintf('buku-bank-%04d-%02d.xlsx', $bukuBank->tahun, $bukuBank->bulan);

        return Excel::download(new BukuBankExport($bukuBank), $filename);
    }

    public function bukuBankAkun()
    {
        abort_if(auth()->user()->isViewer(), 403);

        $accounts = KeuanganBukuBankAkun::sortForDisplay(
            KeuanganBukuBankAkun::withCount('transaksi')->get()
        );

        return view('keuangan.buku-bank-akun', compact('accounts'))->with('title', 'Pengaturan Kode Akun Buku Bank');
    }

    public function storeBukuBankAkun(Request $request)
    {
        if (auth()->user()->isViewer()) {
            abort(403);
        }

        $validated = $request->validate([
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'nama' => 'required|string|max:100|unique:keuangan_buku_bank_akun,nama',
        ]);
        KeuanganBukuBankAkun::create($validated);

        return back()->with('success', 'Kode akun berhasil ditambahkan.');
    }

    public function destroyBukuBankAkun(KeuanganBukuBankAkun $akun)
    {
        if (auth()->user()->isViewer()) {
            abort(403);
        }
        if ($akun->transaksi()->exists()) {
            return back()->with('error', 'Kode akun tidak dapat dihapus karena sudah digunakan pada transaksi.');
        }

        $akun->delete();

        return back()->with('success', 'Kode akun berhasil dihapus.');
    }
    public function bukuKasTunai(Request $request)
    {
        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $query = KeuanganBukuKasTunai::query()
            ->withSum(['transaksi as total_pemasukan' => fn ($query) => $query->where('jenis_transaksi', 'pemasukan')], 'jumlah')
            ->withSum(['transaksi as total_pengeluaran' => fn ($query) => $query->where('jenis_transaksi', 'pengeluaran')], 'jumlah');
        if ($request->filled('bulan')) {
            $query->where('bulan', $request->integer('bulan'));
        }
        if ($request->filled('tahun')) {
            $query->where('tahun', $request->integer('tahun'));
        }
        if ($request->filled('q')) {
            $search = mb_strtolower(trim($request->query('q')));
            $matchingMonths = array_keys(array_filter($months, fn ($monthName) => str_contains(mb_strtolower($monthName), $search)));
            if (ctype_digit($search) && (int) $search >= 1 && (int) $search <= 12) {
                $matchingMonths[] = (int) $search;
            }
            $query->where(function ($builder) use ($search, $matchingMonths) {
                $builder->where('tahun', 'like', '%'.$search.'%')
                    ->orWhere('judul', 'like', '%'.$search.'%')
                    ->orWhere('keterangan', 'like', '%'.$search.'%');
                if ($matchingMonths) {
                    $builder->orWhereIn('bulan', array_unique($matchingMonths));
                }
            });
        }
        $data = $query->orderByDesc('tahun')->orderByDesc('bulan')->paginate(15)->withQueryString();
        $years = KeuanganBukuKasTunai::query()->distinct()->orderByDesc('tahun')->pluck('tahun');
        $inputYears = array_reverse(range(2000, max(2031, now()->year + 1)));

        $data->getCollection()->transform(function ($item) {
            $item->total_pemasukan = (float) ($item->total_pemasukan ?? 0);
            $item->total_pengeluaran = (float) ($item->total_pengeluaran ?? 0);
            $item->saldo_akhir = (float) $item->saldo_awal + $item->total_pemasukan - $item->total_pengeluaran;

            return $item;
        });

        return view('keuangan.buku-kas-tunai', [
            'data' => $data,
            'months' => $months,
            'years' => $years,
            'inputYears' => $inputYears,
            'search' => $request->query('q'),
            'selectedMonth' => $request->query('bulan'),
            'selectedYear' => $request->query('tahun'),
        ])->with('title', 'Buku Kas Tunai');
    }

    public function storeBukuKasTunai(Request $request)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat membuat laporan Buku Kas Tunai.');

        $validated = $request->validate([
            'bulan' => 'required|integer|between:1,12',
            'tahun' => 'required|integer|between:2000,2100',
            'judul' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string|max:5000',
            'saldo_awal' => 'nullable|numeric|min:0|max:9999999999999.99',
            'saldo_awal_lampiran' => 'nullable|array',
            'saldo_awal_lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $exists = KeuanganBukuKasTunai::where('bulan', $validated['bulan'])
            ->where('tahun', $validated['tahun'])->exists();
        if ($exists) {
            return back()->withErrors(['bulan' => 'Laporan untuk bulan dan tahun tersebut sudah tersedia.'])->withInput();
        }

        $files = $request->file('saldo_awal_lampiran', []);
        unset($validated['saldo_awal_lampiran']);
        $validated['saldo_awal'] = $validated['saldo_awal'] ?? 0;
        $report = KeuanganBukuKasTunai::create($validated);
        foreach ($files as $file) {
            $report->lampiranSaldoAwal()->create(['file_path' => $this->storeBukuKasTunaiLampiran($file)]);
        }

        return redirect()->route('keuangan.buku-kas-tunai')->with('success', 'Laporan Buku Kas Tunai berhasil dibuat.');
    }

    public function showBukuKasTunai(KeuanganBukuKasTunai $bukuKasTunai)
    {
        return $this->bukuKasTunaiDetail($bukuKasTunai, false, request());
    }

    public function editBukuKasTunai(Request $request, KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        return $this->bukuKasTunaiDetail($bukuKasTunai, true, $request);
    }

    private function bukuKasTunaiDetail(KeuanganBukuKasTunai $report, bool $canManage, Request $request)
    {
        $report->load(['lampiranSaldoAwal', 'saldoAwalSumber']);
        $allTransactions = $report->transaksi()->with('lampiranFiles')->orderBy('tanggal')->orderBy('id')->get();
        $totalPemasukan = 0.0;
        $totalPengeluaran = 0.0;
        $runningBalanceCents = (int) round((float) $report->saldo_awal * 100);

        foreach ($allTransactions as $transaction) {
            $amountCents = (int) round((float) $transaction->jumlah * 100);
            if ($transaction->jenis_transaksi === 'pemasukan') {
                $totalPemasukan += (float) $transaction->jumlah;
                $runningBalanceCents += $amountCents;
            } else {
                $totalPengeluaran += (float) $transaction->jumlah;
                $runningBalanceCents -= $amountCents;
            }
            $transaction->saldo_berjalan = $runningBalanceCents / 100;
        }

        $accountCodes = KeuanganBukuKasTunaiAkun::sortForDisplay(KeuanganBukuKasTunaiAkun::all());
        $filteredTransactions = $allTransactions
            ->when($request->filled('kode_akun'), fn ($rows) => $rows->where('kode_akun', $request->query('kode_akun')))
            ->when($request->filled('q'), function ($rows) use ($request) {
                $needle = mb_strtolower(trim($request->query('q')));
                return $rows->filter(fn ($row) => str_contains(mb_strtolower($row->transaksi), $needle)
                    || str_contains(mb_strtolower($row->kode_akun), $needle));
            })
            ->values();

        $totalPemasukanBulanBerjalan = $totalPemasukan;
        $totalFilteredPemasukan = (float) $report->saldo_awal + $filteredTransactions->where('jenis_transaksi', 'pemasukan')->sum(fn ($item) => (float) $item->jumlah);
        $totalFilteredPengeluaran = $filteredTransactions->where('jenis_transaksi', 'pengeluaran')->sum(fn ($item) => (float) $item->jumlah);
        $previousPeriod = Carbon::create((int) $report->tahun, (int) $report->bulan, 1)->subMonthNoOverflow();
        $previousReport = KeuanganBukuKasTunai::where('tahun', $previousPeriod->year)
            ->where('bulan', $previousPeriod->month)
            ->first();
        $previousClosingBalance = $previousReport ? $this->calculateBukuKasTunaiClosingBalance($previousReport) : null;

        return view('keuangan.buku-kas-tunai-detail', [
            'report' => $report,
            'transactions' => $filteredTransactions,
            'accountCodes' => $accountCodes,
            'canManage' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canAddTransaction' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canEditTransaction' => auth()->user()->isAdmin() && ! $report->ditutup_pada,
            'canDeleteTransaction' => auth()->user()->isSuperAdmin() && ! $report->ditutup_pada,
            'canMutate' => auth()->user()->isAdmin() || auth()->user()->isAproval(),
            'canCloseBook' => auth()->user()->isAproval(),
            'canVerify' => auth()->user()->isAproval() || auth()->user()->isSuperAdmin(),
            'previousReport' => $previousReport,
            'previousClosingBalance' => $previousClosingBalance,
            'totalPemasukan' => (float) $report->saldo_awal + $totalPemasukanBulanBerjalan,
            'totalPengeluaran' => $totalPengeluaran,
            'saldoAkhir' => (float) $report->saldo_awal + $totalPemasukan - $totalPengeluaran,
            'totalFilteredPemasukan' => $totalFilteredPemasukan,
            'totalFilteredPengeluaran' => $totalFilteredPengeluaran,
            'selectedAccountCode' => $request->query('kode_akun'),
            'search' => $request->query('q'),
        ])->with('title', 'Buku Kas Tunai - '.$report->bulan.'/'.$report->tahun);
    }

    public function storeBukuKasTunaiTransaksi(Request $request, KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat menambah transaksi.');
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');

        $validated = $request->validate([
            'tanggal' => 'required|date_format:Y-m-d',
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'kode_akun' => 'required|string|max:100',
            'transaksi' => 'required|string|max:255',
            'jumlah' => 'required|numeric|gt:0|max:9999999999999.99',
            'lampiran' => 'nullable|array',
            'lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $accountExists = KeuanganBukuKasTunaiAkun::where('nama', $validated['kode_akun'])
            ->where('jenis_transaksi', $validated['jenis_transaksi'])->exists();
        if (! $accountExists) {
            return back()->withErrors(['kode_akun' => 'Pilih kode akun yang sesuai dengan jenis transaksi.'])->withInput();
        }

        $tanggal = Carbon::createFromFormat('Y-m-d', $validated['tanggal']);
        if ((int) $tanggal->month !== (int) $bukuKasTunai->bulan || (int) $tanggal->year !== (int) $bukuKasTunai->tahun) {
            return back()->withErrors(['tanggal' => 'Tanggal transaksi harus berada pada bulan dan tahun laporan ini.'])->withInput();
        }

        $files = $request->file('lampiran', []);
        unset($validated['lampiran']);
        $transaction = $bukuKasTunai->transaksi()->create($validated);
        foreach ($files as $file) {
            $transaction->lampiranFiles()->create([
                'buku_kas_tunai_id' => $bukuKasTunai->id,
                'file_path' => $this->storeBukuKasTunaiLampiran($file),
            ]);
        }

        return back()->with('success', 'Transaksi berhasil ditambahkan dan saldo telah dihitung ulang.');
    }

    public function toggleBukuKasTunaiTransaksi(KeuanganBukuKasTunai $bukuKasTunai, KeuanganBukuKasTunaiTransaksi $transaksi)
    {
        if (! auth()->user()->isAproval() && ! auth()->user()->isSuperAdmin()) {
            abort(403, 'Hanya Approval dan Super Admin yang dapat memverifikasi transaksi.');
        }

        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup.');
        abort_unless($transaksi->buku_kas_tunai_id === $bukuKasTunai->id, 404);
        $transaksi->update(['terverifikasi' => ! $transaksi->terverifikasi]);

        return back()->with('success', 'Status transaksi diperbarui.');
    }

    public function destroyBukuKasTunaiTransaksi(KeuanganBukuKasTunai $bukuKasTunai, KeuanganBukuKasTunaiTransaksi $transaksi)
    {
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');
        abort_unless(auth()->user()->isSuperAdmin(), 403, 'Hanya Super Admin yang dapat menghapus transaksi.');

        abort_unless($transaksi->buku_kas_tunai_id === $bukuKasTunai->id, 404);
        abort_if($transaksi->terverifikasi, 403, 'Transaksi yang sudah diverifikasi tidak dapat dihapus.');
        $transaksi->delete();

        return back()->with('success', 'Transaksi dihapus dan saldo telah dihitung ulang.');
    }

    public function updateBukuKasTunaiTransaksi(Request $request, KeuanganBukuKasTunai $bukuKasTunai, KeuanganBukuKasTunaiTransaksi $transaksi)
    {
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah transaksi.');
        abort_unless($transaksi->buku_kas_tunai_id === $bukuKasTunai->id, 404);
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin dan Super Admin yang dapat mengedit transaksi.');
        abort_if($transaksi->terverifikasi, 403, 'Transaksi yang sudah diverifikasi tidak dapat diedit.');

        $validated = $request->validate([
            'tanggal' => 'required|date_format:Y-m-d',
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'kode_akun' => 'required|string|max:100',
            'transaksi' => 'required|string|max:255',
            'jumlah' => 'required|numeric|gt:0|max:9999999999999.99',
            'lampiran' => 'nullable|array',
            'lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $accountExists = KeuanganBukuKasTunaiAkun::where('nama', $validated['kode_akun'])->where('jenis_transaksi', $validated['jenis_transaksi'])->exists();
        if (! $accountExists) return back()->withErrors(['kode_akun' => 'Pilih kode akun yang sesuai dengan jenis transaksi.'])->withInput();
        $tanggal = Carbon::createFromFormat('Y-m-d', $validated['tanggal']);
        if ((int) $tanggal->month !== (int) $bukuKasTunai->bulan || (int) $tanggal->year !== (int) $bukuKasTunai->tahun) {
            return back()->withErrors(['tanggal' => 'Tanggal transaksi harus berada pada bulan dan tahun laporan ini.'])->withInput();
        }
        $files = $request->file('lampiran', []);
        unset($validated['lampiran']);
        $transaksi->update($validated);
        foreach ($files as $file) {
            $transaksi->lampiranFiles()->create([
                'buku_kas_tunai_id' => $bukuKasTunai->id,
                'file_path' => $this->storeBukuKasTunaiLampiran($file),
            ]);
        }
        return back()->with('success', 'Transaksi berhasil diperbarui.');
    }

    public function storeBukuKasTunaiSaldoAwalLampiran(Request $request, KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah lampiran.');
        abort_unless(auth()->user()->isAdmin(), 403);
        $request->validate([
            'saldo_awal_lampiran' => 'nullable|array',
            'saldo_awal_lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $files = $request->file('saldo_awal_lampiran', []);
        if (! $files) {
            return back()->with('error', 'Pilih bukti lampiran terlebih dahulu.');
        }
        foreach ($files as $file) {
            $bukuKasTunai->lampiranSaldoAwal()->create(['file_path' => $this->storeBukuKasTunaiLampiran($file)]);
        }
        return back()->with('success', 'Lampiran saldo awal berhasil ditambahkan.');
    }

    public function ambilSaldoBukuKasTunaiBulanSebelumnya(KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Hanya Admin yang dapat mengubah saldo awal.');
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buku sudah ditutup. Buka buku terlebih dahulu untuk mengubah saldo awal.');

        $previousPeriod = Carbon::create((int) $bukuKasTunai->tahun, (int) $bukuKasTunai->bulan, 1)->subMonthNoOverflow();
        $previousReport = KeuanganBukuKasTunai::where('tahun', $previousPeriod->year)
            ->where('bulan', $previousPeriod->month)
            ->first();

        if (! $previousReport) {
            return back()->with('error', 'Laporan bulan sebelumnya belum tersedia.');
        }

        $bukuKasTunai->update([
            'saldo_awal' => $this->calculateBukuKasTunaiClosingBalance($previousReport),
            'saldo_awal_sumber_id' => $previousReport->id,
        ]);

        return back()->with('success', 'Saldo awal berhasil ditautkan ke saldo akhir bulan sebelumnya.');
    }

    private function calculateBukuKasTunaiClosingBalance(KeuanganBukuKasTunai $report): float
    {
        $openingBalance = (float) $report->saldo_awal;
        if ($report->saldo_awal_sumber_id && ($source = $report->saldoAwalSumber()->first())) {
            $openingBalance = $this->calculateBukuKasTunaiClosingBalance($source);
        }
        $balanceCents = (int) round($openingBalance * 100);

        foreach ($report->transaksi()->get(['jenis_transaksi', 'jumlah']) as $transaction) {
            $amountCents = (int) round((float) $transaction->jumlah * 100);
            $balanceCents += $transaction->jenis_transaksi === 'pemasukan' ? $amountCents : -$amountCents;
        }

        return $balanceCents / 100;
    }

    private function storeBukuKasTunaiLampiran($file): string
    {
        $path = Storage::disk('uploads')->putFile('buku-kas-tunai', $file);

        if (! $path) {
            throw new \RuntimeException('Lampiran Buku Kas Tunai gagal disimpan.');
        }

        return 'uploads/'.$path;
    }

    public function toggleStatusBukuKasTunai(KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_unless(auth()->user()->isAproval(), 403, 'Hanya Approval dan Super Admin yang dapat menutup atau membuka buku.');
        $bukuKasTunai->update(['ditutup_pada' => $bukuKasTunai->ditutup_pada ? null : now()]);
        return back()->with('success', $bukuKasTunai->ditutup_pada ? 'Buku berhasil ditutup.' : 'Buku berhasil dibuka kembali.');
    }

    public function destroyBukuKasTunai(KeuanganBukuKasTunai $bukuKasTunai)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403, 'Hanya Super Admin yang dapat menghapus laporan.');
        abort_if($bukuKasTunai->ditutup_pada, 403, 'Buka buku terlebih dahulu sebelum menghapus laporan.');

        $bukuKasTunai->delete();

        return redirect()->route('keuangan.buku-kas-tunai')->with('success', 'Laporan dan seluruh transaksinya berhasil dihapus.');
    }

    public function exportBukuKasTunai(KeuanganBukuKasTunai $bukuKasTunai)
    {
        $filename = sprintf('buku-kas-tunai-%04d-%02d.xlsx', $bukuKasTunai->tahun, $bukuKasTunai->bulan);

        return Excel::download(new BukuKasTunaiExport($bukuKasTunai), $filename);
    }

    public function bukuKasTunaiAkun()
    {
        abort_if(auth()->user()->isViewer(), 403);

        $accounts = KeuanganBukuKasTunaiAkun::sortForDisplay(
            KeuanganBukuKasTunaiAkun::withCount('transaksi')->get()
        );

        return view('keuangan.buku-kas-tunai-akun', compact('accounts'))->with('title', 'Pengaturan Kode Akun Buku Kas Tunai');
    }

    public function storeBukuKasTunaiAkun(Request $request)
    {
        if (auth()->user()->isViewer()) {
            abort(403);
        }

        $validated = $request->validate([
            'jenis_transaksi' => 'required|in:pemasukan,pengeluaran',
            'nama' => 'required|string|max:100|unique:keuangan_buku_kas_tunai_akun,nama',
        ]);
        KeuanganBukuKasTunaiAkun::create($validated);

        return back()->with('success', 'Kode akun berhasil ditambahkan.');
    }

    public function destroyBukuKasTunaiAkun(KeuanganBukuKasTunaiAkun $akun)
    {
        if (auth()->user()->isViewer()) {
            abort(403);
        }
        if ($akun->transaksi()->exists()) {
            return back()->with('error', 'Kode akun tidak dapat dihapus karena sudah digunakan pada transaksi.');
        }

        $akun->delete();

        return back()->with('success', 'Kode akun berhasil dihapus.');
    }
    public function bukuKasUmum(Request $request)
    {
        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $cashPeriods = KeuanganBukuKasTunai::query()->get(['bulan', 'tahun']);
        $bankPeriods = KeuanganBukuBank::query()->get(['bulan', 'tahun']);
        $periods = $cashPeriods->concat($bankPeriods)
            ->unique(fn ($item) => $item->tahun.'-'.$item->bulan)
            ->sortByDesc(fn ($item) => $item->tahun * 100 + $item->bulan)
            ->values();
        $selectedMonth = $request->query('bulan');
        $selectedYear = $request->query('tahun');
        $search = trim((string) $request->query('q', ''));
        $data = $periods->filter(function ($period) use ($selectedMonth, $selectedYear, $search, $months) {
            if ($selectedMonth && (int) $period->bulan !== (int) $selectedMonth) return false;
            if ($selectedYear && (int) $period->tahun !== (int) $selectedYear) return false;
            if ($search !== '') {
                $label = mb_strtolower(($months[$period->bulan] ?? $period->bulan).' '.$period->tahun);
                if (!str_contains($label, mb_strtolower($search))) return false;
            }
            return true;
        })->map(function ($period) {
            $period->kas_tunai = KeuanganBukuKasTunai::withSum(['transaksi as total_pemasukan' => fn ($query) => $query->where('jenis_transaksi', 'pemasukan')], 'jumlah')
                ->withSum(['transaksi as total_pengeluaran' => fn ($query) => $query->where('jenis_transaksi', 'pengeluaran')], 'jumlah')
                ->where('bulan', $period->bulan)->where('tahun', $period->tahun)->first();
            $period->bank = KeuanganBukuBank::withSum(['transaksi as total_pemasukan' => fn ($query) => $query->where('jenis_transaksi', 'pemasukan')], 'jumlah')
                ->withSum(['transaksi as total_pengeluaran' => fn ($query) => $query->where('jenis_transaksi', 'pengeluaran')], 'jumlah')
                ->where('bulan', $period->bulan)->where('tahun', $period->tahun)->first();
            $cashOpeningBalance = (float) ($period->kas_tunai->saldo_awal ?? 0);
            if ($period->kas_tunai?->saldo_awal_sumber_id && ($source = $period->kas_tunai->saldoAwalSumber()->first())) {
                $cashOpeningBalance = $this->calculateBukuKasTunaiClosingBalance($source);
            }
            $bankOpeningBalance = (float) ($period->bank->saldo_awal ?? 0);
            if ($period->bank?->saldo_awal_sumber_id && ($source = $period->bank->saldoAwalSumber()->first())) {
                $bankOpeningBalance = $this->calculateBukuBankClosingBalance($source);
            }
            $period->saldo_awal = $cashOpeningBalance + $bankOpeningBalance;
            $period->pemasukan = $period->saldo_awal
                + (float) ($period->kas_tunai->total_pemasukan ?? 0)
                + (float) ($period->bank->total_pemasukan ?? 0);
            $period->pengeluaran = (float) ($period->kas_tunai->total_pengeluaran ?? 0) + (float) ($period->bank->total_pengeluaran ?? 0);
            $period->saldo_akhir = $period->pemasukan - $period->pengeluaran;
            return $period;
        })->values();
        $availableYears = $periods->pluck('tahun')->unique()->sortDesc()->values();

        return view('keuangan.buku-kas-umum', compact('months', 'data', 'availableYears', 'selectedMonth', 'selectedYear', 'search'))
            ->with('title', 'Buku Kas Umum');
    }

    public function showBukuKasUmum(Request $request, int $tahun, int $bulan)
    {
        abort_unless($bulan >= 1 && $bulan <= 12 && $tahun >= 2000 && $tahun <= 2100, 404);
        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $periods = KeuanganBukuKasTunai::query()->get(['bulan', 'tahun'])->concat(KeuanganBukuBank::query()->get(['bulan', 'tahun']));
        $availableYears = $periods->pluck('tahun')->unique()->sortDesc()->values();
        $selectedMonth = $bulan;
        $selectedYear = $tahun;
        abort_unless($selectedMonth >= 1 && $selectedMonth <= 12 && $selectedYear >= 2000 && $selectedYear <= 2100, 404);

        $cashReport = KeuanganBukuKasTunai::with(['transaksi.lampiranFiles'])->where('bulan', $selectedMonth)->where('tahun', $selectedYear)->first();
        $bankReport = KeuanganBukuBank::with(['transaksi.lampiranFiles'])->where('bulan', $selectedMonth)->where('tahun', $selectedYear)->first();
        $entries = collect();
        $openingBalanceCents = 0;
        $openingCashCents = 0;
        $openingBankCents = 0;

        foreach ([['report' => $cashReport, 'source' => 'Kas Tunai'], ['report' => $bankReport, 'source' => 'Bank']] as $book) {
            $report = $book['report'];
            if (!$report) {
                continue;
            }

            $openingBalance = (float) $report->saldo_awal;
            if ($report->saldo_awal_sumber_id && ($sourceReport = $report->saldoAwalSumber()->first())) {
                $openingBalance = $book['source'] === 'Kas Tunai'
                    ? $this->calculateBukuKasTunaiClosingBalance($sourceReport)
                    : $this->calculateBukuBankClosingBalance($sourceReport);
            }

            $openingCents = (int) round($openingBalance * 100);
            $openingBalanceCents += $openingCents;
            if ($book['source'] === 'Kas Tunai') {
                $openingCashCents = $openingCents;
            } else {
                $openingBankCents = $openingCents;
            }
            $entries->push([
                'tanggal' => Carbon::createFromDate($selectedYear, $selectedMonth, 1),
                'source' => $book['source'],
                'kode_akun' => '—',
                'transaksi' => 'Sisa Saldo Bulan Sebelumnya',
                'pemasukan' => $openingBalance,
                'pengeluaran' => null,
                'saldo' => null,
                'terverifikasi' => true,
                'lampiran' => $report->lampiranSaldoAwal()->get(),
                'report_url' => $book['source'] === 'Kas Tunai'
                    ? route('keuangan.buku-kas-tunai.show', $report)
                    : route('keuangan.buku-bank.show', $report),
                'sort' => '0000-'.$book['source'],
            ]);

            foreach ($report->transaksi as $transaction) {
                $entries->push([
                    'tanggal' => $transaction->tanggal,
                    'source' => $book['source'],
                    'kode_akun' => $transaction->kode_akun ?: '—',
                    'transaksi' => $transaction->transaksi,
                    'pemasukan' => $transaction->jenis_transaksi === 'pemasukan' ? (float) $transaction->jumlah : null,
                    'pengeluaran' => $transaction->jenis_transaksi === 'pengeluaran' ? (float) $transaction->jumlah : null,
                    'saldo' => null,
                    'terverifikasi' => (bool) $transaction->terverifikasi,
                    'lampiran' => $transaction->lampiranFiles,
                    'report_url' => $book['source'] === 'Kas Tunai'
                        ? route('keuangan.buku-kas-tunai.show', $report)
                        : route('keuangan.buku-bank.show', $report),
                    'sort' => $transaction->tanggal->format('Y-m-d').'-'.str_pad((string) $transaction->id, 12, '0', STR_PAD_LEFT),
                ]);
            }
        }

        $sourceFilter = $request->query('sumber', 'semua');
        $search = trim((string) $request->query('q', ''));
        if (in_array($sourceFilter, ['Kas Tunai', 'Bank'], true)) {
            $entries = $entries->where('source', $sourceFilter);
        }
        $entries = $entries->sortBy('sort')->values();
        $displayOpeningBalanceCents = $sourceFilter === 'Kas Tunai'
            ? $openingCashCents
            : ($sourceFilter === 'Bank' ? $openingBankCents : $openingBalanceCents);
        // Opening balances are represented as rows in the combined ledger, so
        // start from zero and apply each book's opening amount exactly once.
        $runningBalanceCents = 0;
        foreach ($entries as $index => $entry) {
            $runningBalanceCents += (int) round(((float) ($entry['pemasukan'] ?? 0) - (float) ($entry['pengeluaran'] ?? 0)) * 100);
            $entry['saldo'] = $runningBalanceCents / 100;
            $entries[$index] = $entry;
        }

        // Keep the totals tied to the selected period/source, not to the text
        // search result currently visible in the table.
        $transactionEntries = $entries->reject(fn ($entry) => $entry['transaksi'] === 'Sisa Saldo Bulan Sebelumnya');
        $totalPemasukan = ($displayOpeningBalanceCents / 100)
            + $transactionEntries->sum(fn ($entry) => (float) ($entry['pemasukan'] ?? 0));
        $totalPengeluaran = $transactionEntries->sum(fn ($entry) => (float) ($entry['pengeluaran'] ?? 0));

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $entries = $entries->filter(fn ($entry) => str_contains(mb_strtolower(implode(' ', [$entry['source'], $entry['kode_akun'], $entry['transaksi']])), $needle))->values();
        }
        $availableYears = $periods->pluck('tahun')->unique()->sortDesc()->values();

        return view('keuangan.buku-kas-umum-detail', compact(
            'months', 'periods', 'selectedMonth', 'selectedYear', 'availableYears', 'cashReport', 'bankReport',
            'entries', 'sourceFilter', 'search', 'totalPemasukan', 'totalPengeluaran', 'openingBalanceCents', 'displayOpeningBalanceCents'
        ))->with('title', 'Buku Kas Umum');
    }
    public function rekapBulanan(Request $request, KeuanganRekapBulananService $recapService)
    {
        $validated = $request->validate([
            'bulan' => 'nullable|integer|between:1,12',
            'tahun' => 'nullable|integer|between:2000,2100',
            'q' => 'nullable|string|max:100',
        ]);

        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $cashReports = KeuanganBukuKasTunai::with('transaksi')->get()
            ->keyBy(fn ($report) => sprintf('%04d-%02d', $report->tahun, $report->bulan));
        $bankReports = KeuanganBukuBank::with('transaksi')->get()
            ->keyBy(fn ($report) => sprintf('%04d-%02d', $report->tahun, $report->bulan));
        $availableYears = $cashReports->pluck('tahun')->merge($bankReports->pluck('tahun'))->unique()->sortDesc()->values();
        $periodKeys = $cashReports->keys()->merge($bankReports->keys())->unique()->sortDesc()->values();
        $search = trim((string) ($validated['q'] ?? ''));

        $data = $periodKeys->map(function ($periodKey) use ($cashReports, $bankReports, $recapService) {
            [$year, $month] = array_map('intval', explode('-', $periodKey));
            $cashReport = $cashReports->get($periodKey);
            $bankReport = $bankReports->get($periodKey);
            $recap = $recapService->build($cashReport, $bankReport);

            return (object) [
                'bulan' => $month,
                'tahun' => $year,
                'kas_tunai' => $cashReport,
                'bank' => $bankReport,
                'pemasukan' => $recap['totalIncome'] / 100,
                'pengeluaran' => $recap['totalExpense'] / 100,
                'saldo_akhir' => $recap['totalBalance'] / 100,
            ];
        });

        if (!empty($validated['bulan'])) {
            $data = $data->where('bulan', (int) $validated['bulan']);
        }
        if (!empty($validated['tahun'])) {
            $data = $data->where('tahun', (int) $validated['tahun']);
        }
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $data = $data->filter(fn ($period) => str_contains(mb_strtolower(($months[$period->bulan] ?? '').' '.$period->tahun), $needle));
        }
        $data = $data->values();
        $selectedMonth = $validated['bulan'] ?? '';
        $selectedYear = $validated['tahun'] ?? '';

        return view('keuangan.rekap-bulanan', compact(
            'months', 'availableYears', 'data', 'selectedMonth', 'selectedYear', 'search'
        ))->with('title', 'Rekap Bulanan');
    }

    public function showRekapBulanan(int $tahun, int $bulan, KeuanganRekapBulananService $recapService)
    {
        abort_unless($bulan >= 1 && $bulan <= 12 && $tahun >= 2000 && $tahun <= 2100, 404);

        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $availableYears = KeuanganBukuKasTunai::query()->pluck('tahun')
            ->merge(KeuanganBukuBank::query()->pluck('tahun'))
            ->unique()->sortDesc()->values();
        $selectedYear = $tahun;
        $selectedMonth = $bulan;
        $cashReport = KeuanganBukuKasTunai::with('transaksi')->where('bulan', $bulan)->where('tahun', $tahun)->first();
        $bankReport = KeuanganBukuBank::with('transaksi')->where('bulan', $bulan)->where('tahun', $tahun)->first();
        abort_unless($cashReport || $bankReport, 404);
        $recap = $recapService->build($cashReport, $bankReport);

        return view('keuangan.rekap-bulanan-detail', compact(
            'months', 'availableYears', 'selectedMonth', 'selectedYear', 'recap'
        ))->with('title', 'Rekap Bulanan');
    }
    public function rekapTahunan() {
        $data = KeuanganRekapTahunan::orderBy('tahun','desc')->get();
        return view('keuangan.rekap-tahunan', compact('data'))->with('title','Rekap Tahunan');
    }
    public function storeDokumen(Request $request) {
        if (auth()->user()->isViewer()) {
            return back()->with('error', 'Akses ditolak: Viewer tidak diizinkan mengunggah dokumen.');
        }
        $rules = [
            'jenis' => 'required|in:rekening_koran,buku_bank,buku_kas_tunai,buku_kas_umum',
            'file_path' => 'required|file|mimes:pdf,jpg,jpeg,png|max:51200',
            'judul' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string',
        ];
        if ($request->input('jenis') === 'rekening_koran') {
            $rules['bulan'] = 'required|integer|between:1,12';
            $rules['tahun'] = 'required|integer|between:2000,2100';
        } else {
            $rules['periode'] = 'required|string|max:100';
        }
        $request->validate($rules);
        $f = $request->file('file_path');
        $fname = time().'_'.preg_replace('/[^a-zA-Z0-9._-]/', '', $f->getClientOriginalName());
        $destDir = storage_path('app/uploads/keuangan');
        if (!file_exists($destDir)) {
            @mkdir($destDir, 0755, true);
        }
        $f->move($destDir, $fname);
        $periode = $request->input('jenis') === 'rekening_koran'
            ? sprintf('%04d-%02d', $request->integer('tahun'), $request->integer('bulan'))
            : $request->input('periode');
        KeuanganDokumen::create(['jenis'=>$request->jenis,'periode'=>$periode,'file_path'=>'uploads/keuangan/'.$fname,'judul'=>$request->judul,'keterangan'=>$request->keterangan]);
        return back()->with('success','Dokumen berhasil diunggah.');
    }

    public function updateRekeningKoran(Request $request, int $id)
    {
        if (!auth()->user()->isSuperAdmin()) {
            abort(403, 'Hanya Super Admin yang dapat mengubah teks rekening koran.');
        }

        $validated = $request->validate([
            'judul' => 'nullable|string|max:255',
            'keterangan' => 'nullable|string',
        ]);

        $document = KeuanganDokumen::where('jenis', 'rekening_koran')->findOrFail($id);
        $document->update($validated);

        return back()->with('success', 'Judul dan keterangan rekening koran berhasil diperbarui.');
    }

    public function destroyRekeningKoran(int $id)
    {
        if (!auth()->user()->isSuperAdmin()) {
            abort(403, 'Hanya Super Admin yang dapat menghapus dokumen rekening koran.');
        }

        $document = KeuanganDokumen::where('jenis', 'rekening_koran')->findOrFail($id);
        $filename = basename($document->file_path);
        $storedFile = storage_path('app/uploads/keuangan/'.$filename);
        $publicFile = public_path('uploads/keuangan/'.$filename);

        if (is_file($storedFile)) {
            @unlink($storedFile);
        } elseif (is_file($publicFile)) {
            @unlink($publicFile);
        }

        $document->delete();

        return back()->with('success', 'Dokumen Rekening Koran berhasil dihapus.');
    }
}
