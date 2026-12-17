<?php

namespace App\Services;

use App\Models\KeuanganBukuBank;
use App\Models\KeuanganBukuKasTunai;
use Illuminate\Support\Collection;

class KeuanganRekapBulananService
{
    private const OFFICE_EXPENSES = [
        'Honorarium Staff',
        'THR',
        'Belanja Kebutuhan Rumah Tangga (Dapur dan Alat Kebersihan)',
        'Konsumsi Harian dan Rapat',
        'Transport Rapat',
        'Trasnport Lokal Operasional Kantor',
        'Tagihan Telepon, Internet, Website, Zoom Meeting dan Privy',
        'ATK, Foto copy, Pos/Jasa Pengantaran',
        'Cetak Buku, Kalender, Proposal dan Laporan',
        'Pembayaran Beban Pajak',
        'Pembelian Peralatan Penunjang Kantor',
        'Perawatan Peralatan Penunjang Kantor',
        'Perawatan dan Perbaikan Kendaraan/Servis Berkala',
        'Perawatan dan Perbaikan Gedung',
        'Tagihan Listrik',
        'Pengelolaan Website, Data dan Media Publikasi',
        'Pembayaran Biaya Administrasi',
        'Iuran Kebersihan',
        'Bantuan/Santunan/Karangan Bunga',
        'Operasional Distribusi Badan Hukum',
        'Pembayaran Biaya Jasa',
    ];

    public function build(?KeuanganBukuKasTunai $cashReport, ?KeuanganBukuBank $bankReport): array
    {
        $cashTransactions = collect($cashReport?->transaksi ?? []);
        $bankTransactions = collect($bankReport?->transaksi ?? []);

        $cashOpening = $this->openingCash($cashReport);
        $bankOpening = $this->openingBank($bankReport);
        $cashIncome = $cashTransactions->where('jenis_transaksi', 'pemasukan')->values();
        $cashExpense = $cashTransactions->where('jenis_transaksi', 'pengeluaran')->values();
        $bankIncome = $bankTransactions->where('jenis_transaksi', 'pemasukan')->values();
        $bankExpense = $bankTransactions->where('jenis_transaksi', 'pengeluaran')->values();

        // The template treats deposit balance separately from bank receipts and fees.
        $depositMovements = $this->takeMatching($bankIncome, $this->accountMatcher(['Saldo Deposito']));
        $depositMovements = $depositMovements->merge(
            $this->takeMatching($bankExpense, $this->accountMatcher(['Saldo Deposito']))
        );
        $depositBalance = $this->sumAmount($depositMovements);

        $receiptRows = [
            $this->row('Saldo Rekening BNI', $bankOpening, 'Buku Bank', 'Sisa saldo periode sebelumnya'),
            $this->row('Saldo Cash Brankas', $cashOpening, 'Buku Kas Tunai', 'Sisa saldo periode sebelumnya'),
            $this->row('Saldo Deposito', $depositBalance, 'Buku Bank', 'Transaksi dengan kode akun Saldo Deposito pada bulan yang sama'),
        ];
        $openingSubtotal = $this->sumRows($receiptRows);

        $bankReceiptRows = [];
        foreach ([
            ['Penarikan Deposito', ['Penarikan Deposito']],
            ['Administrasi BHPNU/OSS', ['Administrasi BHPNU/OSS']],
            ["I'anah", ["I'anah", 'Ianah']],
            ['Jasa Giro / Bunga', ['Jasa Giro / Bunga', 'Jasa Giro/Bunga']],
            ['Pengembalian pinjaman/piutang', ['Pengembalian pinjaman/piutang']],
            ['Pengembalian Sisa Dana Kegiatan', ['Pengembalian Sisa Dana Kegiatan']],
        ] as [$label, $aliases]) {
            $matched = $this->takeMatching($bankIncome, $this->accountMatcher($aliases));
            $bankReceiptRows[] = $this->row($label, $this->sumAmount($matched), 'Buku Bank');
        }

        $partnerAid = $this->takeMatching($bankIncome, $this->accountMatcher(['Bantuan Dana Lembaga Mitra']));
        array_push($bankReceiptRows, ...$this->activityRows($partnerAid, 'Buku Bank', 'Bantuan Dana Lembaga Mitra'));
        array_push($bankReceiptRows, ...$this->remainingRows($bankIncome, 'Buku Bank', 'Penerimaan bank lainnya'));
        $bankReceiptSubtotal = $this->sumRows($bankReceiptRows);

        $cashReceiptRows = [];
        $cashReceipts = $this->takeMatching($cashIncome, $this->accountMatcher(['Penerimaan Cash', 'Penerimaan Secara Cash']));
        $cashReceiptRows[] = $this->row('Penerimaan Secara Cash', $this->sumAmount($cashReceipts), 'Buku Kas Tunai');
        array_push($cashReceiptRows, ...$this->remainingRows($cashIncome, 'Buku Kas Tunai', 'Penerimaan tunai lainnya'));
        $cashReceiptSubtotal = $this->sumRows($cashReceiptRows);

        $totalIncome = $openingSubtotal + $bankReceiptSubtotal + $cashReceiptSubtotal;

        $officeRows = [];
        foreach (self::OFFICE_EXPENSES as $label) {
            $matched = $this->takeMatching($cashExpense, $this->accountMatcher([$label]));
            $officeRows[] = $this->row($label, $this->sumAmount($matched), 'Buku Kas Tunai');
        }
        $officeSubtotal = $this->sumRows($officeRows);

        $travel = $this->takeMatching($cashExpense, $this->accountMatcher(['OPERASIONAL PERJALANAN DAERAH']));
        $travelRows = [$this->row('Operasional Perjalanan Daerah', $this->sumAmount($travel), 'Buku Kas Tunai')];
        $travelSubtotal = $this->sumRows($travelRows);

        $program = $this->takeMatching($cashExpense, function ($transaction) {
            $account = $this->normalizeAccount($transaction->kode_akun ?? '');
            $rawAccount = trim((string) ($transaction->kode_akun ?? ''));
            return str_contains($account, 'biaya program/kegiatan')
                || preg_match('/^3(?:\.\d+)?[.\s]/', $rawAccount) === 1;
        });
        $programRows = $this->activityRows($program, 'Buku Kas Tunai', 'Biaya Program/Kegiatan');
        $programSubtotal = $this->sumRows($programRows);

        $otherBankRows = [];
        $otherBankRows[] = $this->row(
            'Auto Debet Biaya Cetak Buku Cek',
            $this->sumAmount($this->takeMatching($bankExpense, $this->accountMatcher(['Auto Debet Biaya Cetak Buku Cek'], ['cetak buku cek']))),
            'Buku Bank'
        );
        $otherBankRows[] = $this->row(
            'Auto Debet Biaya Cetak Rekening Koran',
            $this->sumAmount($this->takeMatching($bankExpense, $this->accountMatcher(['Auto Debet Biaya Cetak Rekening Koran'], ['cetak rekening koran']))),
            'Buku Bank'
        );
        foreach ([
            ['Biaya Administrasi Rekening', ['Biaya Administrasi Rekening']],
            ['PPH Rekening', ['PPH Rekening']],
        ] as [$label, $aliases]) {
            $matched = $this->takeMatching($bankExpense, $this->accountMatcher($aliases));
            $otherBankRows[] = $this->row($label, $this->sumAmount($matched), 'Buku Bank');
        }
        array_push($otherBankRows, ...$this->remainingRows($bankExpense, 'Buku Bank', 'Biaya bank lainnya'));
        $otherBankSubtotal = $this->sumRows($otherBankRows);

        $cashOtherRows = $this->remainingRows($cashExpense, 'Buku Kas Tunai', 'Pengeluaran kas tunai lainnya');
        $cashOtherSubtotal = $this->sumRows($cashOtherRows);
        $totalExpense = $officeSubtotal + $travelSubtotal + $programSubtotal + $otherBankSubtotal + $cashOtherSubtotal;
        $totalBalance = $totalIncome - $totalExpense;

        $cashClosing = $cashOpening
            + $this->sumAmount($cashTransactions->where('jenis_transaksi', 'pemasukan'))
            - $this->sumAmount($cashTransactions->where('jenis_transaksi', 'pengeluaran'));
        $otherBalanceOne = 0;
        $otherBalanceTwo = 0;
        $bankClosing = $totalBalance - $cashClosing - $depositBalance - $otherBalanceOne - $otherBalanceTwo;
        $balanceRows = [
            $this->row('Total Saldo Pada Rekening BNI', $bankClosing, 'Hasil perhitungan', 'Total saldo dikurangi kas tunai, deposito, dan saldo lain-lain'),
            $this->row('Total Saldo Cash di Brankas', $cashClosing, 'Buku Kas Tunai', 'Saldo awal ditambah pemasukan dikurangi pengeluaran bulan terpilih'),
            $this->row('Saldo Deposito', $depositBalance, 'Buku Bank', 'Transaksi berkode Saldo Deposito bulan terpilih'),
            $this->row('Lain-Lain', $otherBalanceOne, 'Belum diatur'),
            $this->row('Lain-Lain', $otherBalanceTwo, 'Belum diatur'),
        ];

        return [
            'sections' => [
                ['title' => 'I. PENERIMAAN', 'items' => [
                    ['title' => 'I.1 Sisa Saldo', 'rows' => $receiptRows, 'subtotal' => $openingSubtotal],
                    ['title' => 'I.2 Penerimaan Dalam Rekening Bank', 'rows' => $bankReceiptRows, 'subtotal' => $bankReceiptSubtotal],
                    ['title' => 'I.3 Penerimaan Secara Cash', 'rows' => $cashReceiptRows, 'subtotal' => $cashReceiptSubtotal],
                ], 'totalLabel' => 'Total Pemasukan', 'total' => $totalIncome],
                ['title' => 'II. PENGELUARAN', 'items' => [
                    ['title' => 'II.1 Operasional Kantor', 'rows' => $officeRows, 'subtotal' => $officeSubtotal],
                    ['title' => 'II.2 Operasional Perjalanan Daerah', 'rows' => $travelRows, 'subtotal' => $travelSubtotal],
                    ['title' => 'II.3 Biaya Program/Kegiatan', 'rows' => $programRows, 'subtotal' => $programSubtotal],
                    ['title' => 'II.4 Biaya Lain-Lain', 'rows' => $otherBankRows, 'subtotal' => $otherBankSubtotal],
                    ['title' => 'Pengeluaran Kas Tunai Lainnya', 'rows' => $cashOtherRows, 'subtotal' => $cashOtherSubtotal],
                ], 'totalLabel' => 'Total Pengeluaran', 'total' => $totalExpense],
            ],
            'totalIncome' => $totalIncome,
            'totalExpense' => $totalExpense,
            'totalBalance' => $totalBalance,
            'balanceRows' => $balanceRows,
            'balanceTotal' => array_sum(array_column($balanceRows, 'amount')),
            'hasData' => $cashReport !== null || $bankReport !== null,
            'cashReport' => $cashReport,
            'bankReport' => $bankReport,
        ];
    }

    private function openingCash(?KeuanganBukuKasTunai $report, array $seen = []): int
    {
        if (! $report) return 0;
        if (isset($seen[$report->id])) return $this->toCents($report->saldo_awal);
        $seen[$report->id] = true;
        if ($report->saldo_awal_sumber_id && ($source = $report->saldoAwalSumber)) {
            return $this->closingCash($source, $seen);
        }
        return $this->toCents($report->saldo_awal);
    }

    private function closingCash(KeuanganBukuKasTunai $report, array $seen = []): int
    {
        $opening = $this->openingCash($report, $seen);
        return $opening + $this->netAmount($report->transaksi);
    }

    private function openingBank(?KeuanganBukuBank $report, array $seen = []): int
    {
        if (! $report) return 0;
        if (isset($seen[$report->id])) return $this->toCents($report->saldo_awal);
        $seen[$report->id] = true;
        if ($report->saldo_awal_sumber_id && ($source = $report->saldoAwalSumber)) {
            return $this->closingBank($source, $seen);
        }
        return $this->toCents($report->saldo_awal);
    }

    private function closingBank(KeuanganBukuBank $report, array $seen = []): int
    {
        $opening = $this->openingBank($report, $seen);
        return $opening + $this->netAmount($report->transaksi);
    }

    private function netAmount(iterable $transactions): int
    {
        return collect($transactions)->sum(fn ($transaction) =>
            $this->toCents($transaction->jumlah) * ($transaction->jenis_transaksi === 'pemasukan' ? 1 : -1)
        );
    }

    private function sumAmount(iterable $transactions): int
    {
        return collect($transactions)->sum(fn ($transaction) => $this->toCents($transaction->jumlah));
    }

    private function toCents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function row(string $label, int $amount, string $source, ?string $note = null): array
    {
        return compact('label', 'amount', 'source', 'note');
    }

    private function sumRows(array $rows): int
    {
        return array_sum(array_column($rows, 'amount'));
    }

    private function takeMatching(Collection &$pool, callable $matcher): Collection
    {
        $matched = $pool->filter($matcher)->values();
        $matchedIds = $matched->pluck('id')->all();
        $pool = $pool->reject(fn ($transaction) => in_array($transaction->id, $matchedIds, true))->values();

        return $matched;
    }

    private function accountMatcher(array $accountAliases, array $descriptionAliases = []): callable
    {
        $accounts = array_map(fn ($alias) => $this->normalizeAccount($alias), $accountAliases);
        $descriptions = array_map(fn ($alias) => mb_strtolower(trim($alias)), $descriptionAliases);

        return function ($transaction) use ($accounts, $descriptions) {
            $account = $this->normalizeAccount($transaction->kode_akun ?? '');
            $description = mb_strtolower(trim((string) ($transaction->transaksi ?? '')));

            foreach ($accounts as $alias) {
                if ($account === $alias || str_starts_with($account, $alias.' (')) return true;
            }
            foreach ($descriptions as $alias) {
                if (str_contains($description, $alias)) return true;
            }

            return false;
        };
    }

    private function normalizeAccount(string $account): string
    {
        $account = preg_replace('/^\s*\d+(?:\.\d+)*\.?\s*/u', '', trim($account));
        $account = preg_replace('/\s+/u', ' ', (string) $account);

        return mb_strtolower(trim($account, " .\t\n\r\0\x0B"));
    }

    private function activityRows(Collection $transactions, string $source, string $fallbackLabel): array
    {
        return $transactions->groupBy(function ($transaction) use ($fallbackLabel) {
            $account = trim((string) ($transaction->kode_akun ?? ''));
            if ($account !== '') {
                return 'account:'.mb_strtolower((string) preg_replace('/\s+/u', ' ', $account));
            }

            $description = trim((string) ($transaction->transaksi ?? ''));
            return 'description:'.mb_strtolower($description !== '' ? $description : $fallbackLabel);
        })->map(function (Collection $group) use ($source, $fallbackLabel) {
            $first = $group->first();
            $account = trim((string) ($first->kode_akun ?? ''));
            $label = $account !== '' ? $account : (trim((string) ($first->transaksi ?? '')) ?: $fallbackLabel);

            return $this->row($label, $this->sumAmount($group), $source);
        })->values()->all();
    }

    private function remainingRows(Collection $transactions, string $source, string $fallbackLabel): array
    {
        return $transactions->groupBy(function ($transaction) use ($fallbackLabel) {
            $account = trim((string) ($transaction->kode_akun ?? ''));
            return $account !== '' ? $account : $fallbackLabel;
        })->map(fn (Collection $group, string $account) =>
            $this->row($account === $fallbackLabel ? $fallbackLabel : $fallbackLabel.' · '.$account, $this->sumAmount($group), $source)
        )->values()->all();
    }
}
