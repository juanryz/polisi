<?php

namespace Tests\Feature;

use App\Models\KamusSlang;
use App\Models\Pengaturan;
use App\Services\Konfigurasi\ParameterService;
use App\Services\Sentimen\UjiKetepatan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UjiSentimenTest extends TestCase
{
    use RefreshDatabase;

    private const CONTOH = [
        ['label' => 'positif', 'aturan' => '2', 'teks' => 'satu'],
        ['label' => 'negatif', 'aturan' => '1', 'teks' => 'dua'],
        ['label' => 'negatif', 'aturan' => 'b', 'teks' => 'tiga'],
    ];

    public function test_menghitung_yang_benar_per_label_dan_mencatat_yang_salah(): void
    {
        $jawaban = ['satu' => 'positif', 'dua' => 'netral', 'tiga' => 'negatif'];

        $hasil = (new UjiKetepatan)->hitung(self::CONTOH, fn (string $teks) => $jawaban[$teks]);

        $this->assertSame(3, $hasil['total']);
        $this->assertSame(2, $hasil['benar']);
        $this->assertSame(['positif' => 1, 'netral' => 0, 'negatif' => 0, 'lain' => 0], $hasil['matriks']['positif']);
        $this->assertSame(['positif' => 0, 'netral' => 1, 'negatif' => 1, 'lain' => 0], $hasil['matriks']['negatif']);
        $this->assertSame([1 => 'netral'], $hasil['salah']);
    }

    public function test_contoh_berlabel_sah_dan_tidak_ada_yang_ganda(): void
    {
        $contoh = require database_path('data/contoh_sentimen.php');

        foreach ($contoh as $c) {
            $this->assertContains($c['label'], UjiKetepatan::LABEL, $c['teks']);
            $this->assertContains($c['aturan'], ['1', 'a', 'b', 'c', '2', '3', '4'], $c['teks']);
            $this->assertNotSame('', trim($c['teks']));
        }
        $teks = array_map(fn (array $c) => mb_strtolower($c['teks']), $contoh);
        $this->assertSame($teks, array_values(array_unique($teks)));
        foreach (UjiKetepatan::LABEL as $label) {
            $this->assertGreaterThanOrEqual(10, count(array_filter($contoh, fn (array $c) => $c['label'] === $label)), $label);
        }
    }

    public function test_perintah_menampilkan_ketepatan_tanpa_memanggil_internet(): void
    {
        Http::fake();
        $jumlah = count(require database_path('data/contoh_sentimen.php'));

        $this->assertSame(0, Artisan::call('ews:uji-sentimen'));
        $keluaran = Artisan::output();

        $this->assertMatchesRegularExpression("/Kata dirapikan dulu: \d+ dari {$jumlah} benar/", $keluaran);
        $this->assertMatchesRegularExpression("/Teks asli: \d+ dari {$jumlah} benar/", $keluaran);
        Http::assertNothingSent();
    }

    public function test_perintah_memakai_kamus_tambahan_dan_batas_sentimen_yang_tersimpan(): void
    {
        Artisan::call('ews:uji-sentimen');
        $sebelum = Artisan::output();
        KamusSlang::create(['bentuk' => 'polisi', 'baku' => 'fitnah', 'aktif' => true]);
        KamusSlang::create(['bentuk' => 'pantai', 'baku' => 'fitnah', 'aktif' => false]);
        Pengaturan::create(['kunci' => 'param.sentimen_ambang_negatif', 'nilai' => ['v' => -2]]);
        // Batas skor diingat per proses; perintah di terminal selalu mulai dari proses baru.
        $this->app->forgetInstance(ParameterService::class);

        Artisan::call('ews:uji-sentimen');
        $keluaran = Artisan::output();

        $this->assertStringContainsString('negatif -1 ke bawah', $sebelum);
        $baris = fn (string $teks) => preg_match('/Kata dirapikan dulu: \d+/', $teks, $cocok) ? $cocok[0] : null;
        $this->assertNotSame($baris($sebelum), $baris($keluaran));
        $this->assertStringContainsString('negatif -2 ke bawah', $keluaran);
        $this->assertStringContainsString('1 kata tambahan', $keluaran);
    }

    public function test_perintah_memberi_petunjuk_bila_basis_data_belum_siap(): void
    {
        Schema::drop('kamus_slang');

        $this->assertSame(1, Artisan::call('ews:uji-sentimen'));
        $this->assertStringContainsString('Basis data belum bisa dibaca', Artisan::output());
    }
}
