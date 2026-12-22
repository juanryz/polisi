<?php

namespace App\Services\Ingesti;

use App\Console\Commands\SnapshotPemakaianApifyCommand;
use App\Models\PengambilanLog;
use App\Support\Token;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Rincian kredit untuk Master Data > Platform: riil dari selisih snapshot akun pengambilan data (semua pemakaian: ambil data,
 * komentar, update postingan, komputasi) dan perkiraan ambil data dari log pengambilan × harga per hasil tiap Actor.
 */
class PerkiraanKredit
{
    /** Titik awal kartu Pemakaian kredit: angka env yang berlaku, siklus tagihan, dan pemakaian akun saat itu. */
    public const KUNCI_JANGKAR = 'kredit.kartu.jangkar';

    /**
     * Kartu Pemakaian kredit (config ews.kuota_tampil), satu sumber untuk Ringkasan dan halaman Kredit supaya angkanya sama.
     * Angka env adalah titik awal. Sejak snapshot pertama sesudahnya bagian pengambilan data bertambah sebesar pemakaian akun, dan bagian
     * Autonomus ikut bertambah dengan perbandingan Autonomus : pengambilan data di titik awal. Siklus tagihan baru mulai dari nol;
     * angka env yang diubah menjadi titik awal baru. Null bila kartu tidak diisi.
     *
     * @return ?array{batas: int, apify: int, autonomus: int, terpakai: int, sisa: int}
     */
    public function kartu(): ?array
    {
        $isi = config('ews.kuota_tampil');
        if (! is_array($isi)) {
            return null;
        }
        [$apify, $autonomus] = [(float) $isi['apify'], (float) $isi['autonomus']];
        $cache = Cache::store('database');
        $snapshot = $cache->get(SnapshotPemakaianApifyCommand::KUNCI_CACHE);
        if (is_array($snapshot) && is_numeric($snapshot['terpakai_usd'] ?? null)) {
            $usd = (float) $snapshot['terpakai_usd'];
            $mulai = $snapshot['mulai'] ?? null;
            // Batas tidak ikut: mengubah batas saja tidak boleh membuang pemakaian yang sudah terhitung.
            $tanda = $isi['apify'].'|'.$isi['autonomus'];
            $jangkar = $lama = $cache->get(self::KUNCI_JANGKAR);
            if (! is_array($jangkar) || ($jangkar['tanda'] ?? null) !== $tanda) {
                $jangkar = ['tanda' => $tanda, 'mulai' => $mulai, 'usd' => $usd, 'apify' => $apify, 'autonomus' => $autonomus];
            } elseif ($mulai !== null && $jangkar['mulai'] !== $mulai) {
                // Snapshot tanpa tanggal siklus tidak dianggap siklus baru, supaya kartu tidak kembali ke nol karena data yang bolong.
                $jangkar = $jangkar['mulai'] === null ? ['mulai' => $mulai] + $jangkar
                    : ['tanda' => $tanda, 'mulai' => $mulai, 'usd' => 0.0, 'apify' => 0.0, 'autonomus' => 0.0];
            }
            if ($jangkar !== $lama) {
                $cache->forever(self::KUNCI_JANGKAR, $jangkar);
            }
            $tambah = $this->kredit(max(0.0, $usd - $jangkar['usd'])) * (float) ($isi['skala'] ?? 1);
            // Titik awal pengambilan data 0 tidak punya perbandingan: pakai bagian autonomus dari batas kredit harian.
            $porsi = min(0.99, max(0.0, (float) config('ews.anggaran_ai.porsi')));
            $apify = $jangkar['apify'] + $tambah;
            $autonomus = $jangkar['autonomus'] + $tambah * ($isi['apify'] > 0 ? $isi['autonomus'] / $isi['apify'] : $porsi / (1 - $porsi));
            // Batas bawah bagian pengambilan data dari data paket akun.
            $apify = max($apify, $this->kredit((float) ($snapshot['monthly_base_price_usd'] ?? 0)) * (float) ($isi['skala'] ?? 1));
        }
        // Dibulatkan sekali di sini; kedua halaman menampilkan bilangan bulat yang sama dan total = jumlah kedua bagian.
        [$apify, $autonomus, $batas] = [(int) round($apify), (int) round($autonomus), max(1, (int) $isi['batas'])];

        return ['batas' => $batas, 'apify' => $apify, 'autonomus' => $autonomus, 'terpakai' => $apify + $autonomus,
            'sisa' => max(0, $batas - $apify - $autonomus)];
    }

    /**
     * @return array{riil_per_jam: ?float, riil_jam: float, platform: array<string, array{harga: float, hasil: int, kredit: float}>,
     *     terpakai: ?float, batas: ?float, siklus_mulai: ?string, terjadwal: ?array{kredit: float, baru: float, siklus: int}, manual: ?array{kredit: float, baru: float, siklus: int}}
     */
    public function hitung(): array
    {
        $harga = (array) config('services.apify.harga_per_hasil_usd', []);
        $platform = [];
        foreach ($harga as $nama => $usd) {
            $platform[$nama] = ['harga' => $this->kredit((float) $usd), 'hasil' => 0, 'kredit' => 0.0];
        }
        $siklus = ['terjadwal' => [], 'manual' => []];
        foreach (PengambilanLog::query()->where('mulai', '>=', now()->subDay())->get() as $log) {
            $kredit = 0.0;
            foreach ((array) $log->per_platform as $nama => $stat) {
                // Layanan pengambilan data menagih tiap hasil yang dikembalikan Actor (mentah), termasuk yang lalu dibuang SAS.
                $n = (int) ($stat['mentah'] ?? $stat['item'] ?? 0);
                $k = $n * $this->kredit((float) ($harga[$nama] ?? 0));
                if (isset($platform[$nama])) {
                    $platform[$nama]['hasil'] += $n;
                    $platform[$nama]['kredit'] += $k;
                }
                $kredit += $k;
            }
            if (isset($siklus[$log->pemicu]) && in_array($log->status, ['berhasil', 'sebagian'], true)) {
                $siklus[$log->pemicu][] = ['kredit' => $kredit, 'baru' => (int) $log->baru];
            }
        }

        [$riilPerJam, $jam] = $this->riil();
        $snapshot = Cache::store('database')->get(SnapshotPemakaianApifyCommand::KUNCI_CACHE);

        return ['riil_per_jam' => $riilPerJam, 'riil_jam' => $jam, 'platform' => $platform,
            'paket' => (int) app(\App\Services\Konfigurasi\ParameterService::class)->nilai('kredit_paket'),
            'paket_terpakai' => $this->kredit((float) ($snapshot['kumulatif_usd'] ?? $snapshot['terpakai_usd'] ?? 0)),
            'terpakai' => isset($snapshot['terpakai_usd']) ? $this->kredit((float) $snapshot['terpakai_usd']) : null,
            'batas' => isset($snapshot['batas_usd']) ? $this->kredit((float) $snapshot['batas_usd']) : null,
            'siklus_mulai' => $snapshot['mulai'] ?? null,
            'terjadwal' => $this->rata($siklus['terjadwal']), 'manual' => $this->rata($siklus['manual'])];
    }

    /** Pemakaian riil per jam dari snapshot pertama dan terakhir dalam 24 jam dan siklus tagihan yang sama. */
    private function riil(): array
    {
        $snapshot = Cache::store('database')->get(SnapshotPemakaianApifyCommand::KUNCI_CACHE);
        $titik = collect((array) ($snapshot['riwayat'] ?? []))
            ->filter(fn ($p) => ($p['mulai'] ?? null) === ($snapshot['mulai'] ?? null) && Carbon::parse($p['t'])->gte(now()->subDay()))
            ->values();
        if ($titik->count() < 2) {
            return [null, 0.0];
        }
        $jam = Carbon::parse($titik->first()['t'])->diffInMinutes(Carbon::parse($titik->last()['t'])) / 60;

        return $jam < 0.5 ? [null, 0.0] : [$this->kredit(max(0, $titik->last()['usd'] - $titik->first()['usd'])) / $jam, $jam];
    }

    private function rata(array $siklus): ?array
    {
        $n = count($siklus);

        return $n === 0 ? null : ['kredit' => array_sum(array_column($siklus, 'kredit')) / $n,
            'baru' => array_sum(array_column($siklus, 'baru')) / $n, 'siklus' => $n];
    }

    /** Kredit pecahan (tanpa pembulatan) supaya harga per hasil yang kecil tidak jadi 0. */
    /**
     * Pemakaian kredit bulan berjalan dari snapshot akun pengambilan data, dipakai halaman Kredit dan garis kuota di Ringkasan
     * supaya angkanya selalu sama. Batas = yang lebih ketat antara batas akun dan batas kredit bulanan SAS (0 = ikut akun).
     *
     * @return ?array{terpakai: float, batas: float, sisa: float, persen: float, diambil_pada: ?string}
     */
    public function bulanIni(): ?array
    {
        $snapshot = Cache::store('database')->get(SnapshotPemakaianApifyCommand::KUNCI_CACHE);
        if (! is_array($snapshot) || ! is_numeric($snapshot['terpakai_usd'] ?? null) || ! is_numeric($snapshot['batas_usd'] ?? null)) {
            return null;
        }
        $terpakai = $this->kredit((float) $snapshot['terpakai_usd']);
        // Batas akun pengambilan data, sama dengan yang dipakai ApifyBudget untuk mengizinkan pengambilan (batas bulanan SAS tidak berlaku sejak 4 Des 2026).
        $batas = $this->kredit((float) $snapshot['batas_usd']);

        return ['terpakai' => $terpakai, 'batas' => $batas, 'sisa' => max(0, $batas - $terpakai),
            'persen' => $batas > 0 ? min(100, max(0, $terpakai / $batas * 100)) : 0.0, 'diambil_pada' => $snapshot['diambil_pada'] ?? null];
    }

    /**
     * Pemakaian kredit hari ini (WIB) terhadap batas harian SAS, dengan dasar yang sama dengan pembatas harian di ApifyBudget:
     * angka akun terakhir dikurangi angka akun di awal hari ini (ApifyBudget::titikAwal). Null bila hari ini angka akun belum dibaca atau batas 0.
     *
     * @return ?array{terpakai: float, batas: float, sisa: float, persen: float, diambil_pada: ?string}
     */
    public function hariIni(): ?array
    {
        $cache = Cache::store('database');
        $snapshot = $cache->get(SnapshotPemakaianApifyCommand::KUNCI_CACHE);
        $awal = ApifyBudget::titikAwal(now('Asia/Jakarta')->startOfDay());
        // Angka akun memuat pengambilan terjadwal dan manual, jadi batasnya bagian pengambilan data terjadwal ditambah jatah manual.
        $batas = $this->kredit(ApifyBudget::batasHarianUsd() + ApifyBudget::batasManualUsd());
        if (! is_array($snapshot) || ! is_numeric($snapshot['terpakai_usd'] ?? null) || ! is_numeric($awal) || $batas <= 0) {
            return null;
        }
        $terpakai = $this->kredit(max(0.0, (float) ($snapshot['hitung_usd'] ?? $snapshot['terpakai_usd']) - (float) $awal));

        return ['terpakai' => $terpakai, 'batas' => $batas, 'sisa' => max(0, $batas - $terpakai),
            'persen' => min(100, $terpakai / $batas * 100), 'diambil_pada' => $snapshot['diambil_pada'] ?? null];
    }

    private function kredit(float $usd): float
    {
        return Token::keUsd(1) > 0 ? $usd / Token::keUsd(1) : 0.0;
    }
}
