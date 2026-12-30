<?php

namespace App\Console\Commands;

use App\Models\KamusSlang;
use App\Services\Konfigurasi\ParameterService;
use App\Services\Sentimen\SentimenLeksikon;
use App\Services\Sentimen\UjiKetepatan;
use App\Services\Teks\NormalisasiSlang;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Mengukur ketepatan kamus sentimen terhadap contoh berlabel (database/data/contoh_sentimen.php).
 * Hanya membaca: tidak memanggil autonomus, tidak memakai kredit, dan tidak menyimpan apa pun.
 */
class UjiSentimenCommand extends Command
{
    protected $signature = 'ews:uji-sentimen';

    protected $description = 'Ukur berapa contoh postingan yang dinilai benar oleh kamus sentimen, tanpa autonomus dan tanpa biaya.';

    public function handle(UjiKetepatan $uji, SentimenLeksikon $kamus, NormalisasiSlang $slang, ParameterService $parameter): int
    {
        $contoh = require database_path('data/contoh_sentimen.php');
        // Kamus tambahan dan batas skor yang tersimpan ikut dipakai, supaya hasilnya sama dengan yang berlaku di aplikasi ini.
        try {
            $tambahan = KamusSlang::where('aktif', true)->pluck('baku', 'bentuk');
        } catch (QueryException) {
            $this->error('Basis data belum bisa dibaca. Periksa DB_CONNECTION dan DB_DATABASE, lalu jalankan php artisan migrate.');

            return self::FAILURE;
        }
        $slang->muat($tambahan);

        // Aplikasi memakai kamus dengan dua cara, jadi keduanya diukur.
        $rapi = $uji->hitung($contoh, fn (string $teks) => $kamus->nilai($slang->normalisasi($teks))['label']);
        $asli = $uji->hitung($contoh, fn (string $teks) => $kamus->nilai($teks)['label']);

        $this->info('Uji ketepatan kamus sentimen (tanpa autonomus, tanpa biaya)');
        $this->line('Batas skor: positif '.$parameter->nilai('sentimen_ambang_positif').' ke atas, negatif '.$parameter->nilai('sentimen_ambang_negatif').' ke bawah. Kamus: bawaan dan '.$tambahan->count().' kata tambahan.');
        $this->tampilkan('Kata dirapikan dulu', 'data contoh dan komentar postingan', $rapi);
        $this->tampilkan('Teks asli', 'komentar live dan pembanding autonomus', $asli);

        $salah = array_filter($contoh, fn (int $i) => isset($rapi['salah'][$i]) || isset($asli['salah'][$i]), ARRAY_FILTER_USE_KEY);
        if ($salah !== []) {
            $this->newLine();
            $this->line('Contoh yang dinilai salah ('.count($salah).'):');
            foreach ($salah as $i => $c) {
                $this->line('- '.$c['teks']);
                $this->line("  seharusnya {$c['label']} (aturan {$c['aturan']}); dirapikan: ".($rapi['salah'][$i] ?? 'benar').'; teks asli: '.($asli['salah'][$i] ?? 'benar'));
            }
        }

        return self::SUCCESS;
    }

    /** @param  array{total: int, benar: int, matriks: array<string, array<string, int>>}  $hasil */
    private function tampilkan(string $nama, string $dipakai, array $hasil): void
    {
        $this->newLine();
        $this->line("{$nama}: {$hasil['benar']} dari {$hasil['total']} benar (".round($hasil['benar'] / max(1, $hasil['total']) * 100)."%). Dipakai untuk {$dipakai}.");
        $this->table(['Seharusnya', ...array_map(fn (string $l) => 'Dinilai '.$l, UjiKetepatan::LABEL), 'Benar'],
            array_map(fn (string $l) => [$l, ...array_values($hasil['matriks'][$l]), $hasil['matriks'][$l][$l].' dari '.array_sum($hasil['matriks'][$l])], UjiKetepatan::LABEL));
    }
}
