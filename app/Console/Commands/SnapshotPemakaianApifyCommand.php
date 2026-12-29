<?php

namespace App\Console\Commands;

use App\Services\Ingesti\ApifyBudget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SnapshotPemakaianApifyCommand extends Command
{
    public const KUNCI_CACHE = 'apify.budget.account_snapshot';

    protected $signature = 'ews:pemakaian-apify';

    protected $description = 'Simpan snapshot pemakaian bulanan akun pengambilan data ke cache database bersama.';

    public function handle(ApifyBudget $budget): int
    {
        try {
            $pemakaian = $budget->pemakaianAkun();
            try {
                $hargaDasar = $budget->hargaDasarBulanan();
            } catch (\Throwable) {
                $hargaDasar = null;
            }
            $batas = (float) ($pemakaian['batas_usd'] ?? NAN);
            $terpakai = (float) ($pemakaian['terpakai_usd'] ?? NAN);
            if (! is_finite($batas) || ! is_finite($terpakai) || $batas <= 0 || $terpakai < 0) {
                throw new RuntimeException('Nilai pemakaian akun pengambilan data tidak valid.');
            }

            $snapshot = [
                'terpakai_usd' => round($terpakai, 4),
                'batas_usd' => round($batas, 4),
                'unit_komputasi' => is_numeric($pemakaian['unit_komputasi'] ?? null)
                    && is_finite((float) $pemakaian['unit_komputasi'])
                    ? round((float) $pemakaian['unit_komputasi'], 4)
                    : null,
                'mulai' => $pemakaian['mulai'] ?? null,
                'akhir' => $pemakaian['akhir'] ?? null,
                'monthly_base_price_usd' => $hargaDasar,
                'diambil_pada' => now()->toIso8601String(),
            ];
            // Riwayat 400 snapshot terakhir: selisihnya adalah pemakaian riil per jam (Master Data > Platform). Snapshot juga diambil
            // setelah tiap siklus pengambilan, jadi 400 titik tetap mencakup 24 jam pada jadwal 5 menit.
            $lama = Cache::store('database')->get(self::KUNCI_CACHE);
            // Kumulatif lintas siklus tagihan: siklus sama ditambah selisihnya, siklus baru ditambah pemakaian siklus itu.
            // shortcut: dihitung sejak snapshot pertama yang memuatnya (2 Des 2026, awal paket); paket baru perlu reset kunci ini.
            $snapshot['kumulatif_usd'] = round(isset($lama['kumulatif_usd'])
                ? $lama['kumulatif_usd'] + (($lama['mulai'] ?? null) === $snapshot['mulai'] ? max(0, $snapshot['terpakai_usd'] - $lama['terpakai_usd']) : $snapshot['terpakai_usd'])
                : $snapshot['terpakai_usd'], 4);
            $snapshot['riwayat'] = array_slice([...(array) ($lama['riwayat'] ?? []),
                ['t' => $snapshot['diambil_pada'], 'usd' => $snapshot['terpakai_usd'], 'mulai' => $snapshot['mulai']]], -400);

            // Explicit database store ensures Vercel and GitHub Actions use the shared DB.
            Cache::store('database')->forever(self::KUNCI_CACHE, $snapshot);
            // Batas kredit hanya membaca hari ini; seminggu disimpan untuk penelusuran.
            DB::table('bacaan_akun')->where('dibaca_pada', '<', now()->subDays(7))->delete();
            DB::table('buku_kredit')->where('dibuat_pada', '<', now()->subDays(7))->delete();
            DB::table('ai_token_harian')->where('tanggal', '<', now('Asia/Jakarta')->subDays(\App\Services\Ingesti\CatatTokenAi::RETENSI_HARI)->toDateString())->delete();
        } catch (\Throwable) {
            $this->error('Snapshot gagal diperbarui. Pemakaian sebelumnya tetap tersimpan; periksa koneksi akun dan coba lagi.');

            return self::FAILURE;
        }
        // Titik awal kartu Pemakaian kredit dipasang di snapshot pertama setelah angka env berubah, bukan saat halaman pertama dibuka.
        app(\App\Services\Ingesti\PerkiraanKredit::class)->kartu();

        $this->info(sprintf('Snapshot pemakaian pengambilan data tersimpan: $%.2f dari $%.2f.', $snapshot['terpakai_usd'], $snapshot['batas_usd']));

        return self::SUCCESS;
    }
}
