<?php

namespace App\Services\Ingesti;

use App\Console\Commands\IngestKontenCommand;
use App\Models\PengambilanLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Scrap Now: menjalankan satu siklus pengambilan (termasuk hitung sentimen) langsung setelah respons web
 * terkirim, tanpa menunggu run terjadwal. Container web tidak punya scheduler, jadi siklus dijalankan di
 * proses permintaan itu sendiri, di belakang respons.
 */
class PenarikanSegera
{
    /** Penanda dibuang paling lambat setelah ini, supaya tombol tidak terkunci bila proses terhenti. */
    public const BATAS_MENIT = 10;

    /** Permintaan yang belum dijalankan siklus mana pun setelah ini dianggap basi (mis. workflow-nya dibatalkan). */
    public const BASI_MENIT = 15;

    public const KUNCI_DENYUT = 'ews.ingest.denyut';

    /** Aksi audit yang dihitung sebagai satu ambil manual: semua bentuk Ambil data sekarang, tidak termasuk jadwal per jam. */
    public const AKSI_MANUAL = ['ingest.scrap_now', 'ingest.cepat.mulai'];

    /**
     * Sisa ambil manual hari ini (hari WIB), gabungan semua bentuk dan semua pengguna, karena kreditnya satu.
     * Nol juga bila jatah kredit manual hari ini habis, supaya permintaan ditolak di pintu masuk, bukan di tengah jalan.
     */
    public function sisaHariIni(): int
    {
        if (self::kreditHabis()) {
            return 0;
        }
        $dipakai = \App\Models\AuditLog::whereIn('aksi', self::AKSI_MANUAL)
            ->where('waktu', '>=', now('Asia/Jakarta')->startOfDay()->utc())->count();

        return max(0, (int) config('ews.scrap_manual_per_hari') - $dipakai);
    }

    public static function pesanHabis(): string
    {
        return self::kreditHabis() ? ApifyBudget::PESAN_MANUAL_HABIS : 'Ambil data sekarang sudah dipakai '.(int) config('ews.scrap_manual_per_hari').' kali hari ini. Coba lagi besok; pengambilan otomatis per jam tetap berjalan.';
    }

    private static function kreditHabis(): bool
    {
        // Hanya run yang sudah selesai: cadangan sesi yang sedang berjalan tidak boleh terbaca "habis sampai besok".
        return config('ews.sumber.driver') === 'apify' && ApifyBudget::sisaManualUsd(selesaiSaja: true) < 0.01;
    }

    /** Hanya bila server web punya API key Apify; tanpa itu permintaan diteruskan ke workflow yang memilikinya. */
    public function langsung(): bool
    {
        return config('ews.penarikan_langsung') && TokenApify::ada();
    }

    /** Ada permintaan menunggu yang belum basi, atau siklus sedang berjalan. */
    public function sibuk(): bool
    {
        return $this->adaYangBerjalan() || (Cache::has(IngestKontenCommand::KUNCI_MANUAL) && ! $this->permintaanBasi());
    }

    /**
     * Permintaan Sekali ambil menunggu atau sedang berjalan. Hanya ini yang berujung dialog laporan: ambil cepat dan
     * putaran terjadwal punya tampilan hasil sendiri, dan tanpa waktu permintaan laporannya selalu 0.
     */
    public function manual(): bool
    {
        return ! $this->digantikan() && ((Cache::has(IngestKontenCommand::KUNCI_MANUAL) && ! $this->permintaanBasi())
            || $this->logBerjalan()->where('pemicu', 'manual')->exists());
    }

    /**
     * Dipanggil siklus selagi bekerja. Satu putaran bisa jauh lebih lama dari BATAS_MENIT; tanda ini yang membedakannya dari
     * proses mati, yang tetap dikenali BATAS_MENIT setelah tanda terakhirnya. Terikat ke id log supaya siklus lain yang hidup
     * tidak menghidupkan baris "berjalan" yang tertinggal.
     */
    public static function denyut(): void
    {
        if (PengambilanLog::$berjalan !== null) {
            Cache::put(self::KUNCI_DENYUT, PengambilanLog::$berjalan, now()->addMinutes(self::BATAS_MENIT));
        }
    }

    /** Log "berjalan" yang masih hidup: mulai dalam BATAS_MENIT terakhir, atau siklusnya masih memberi tanda hidup. */
    public function logBerjalan(): Builder
    {
        $hidup = Cache::get(self::KUNCI_DENYUT);

        return PengambilanLog::where('status', 'berjalan')
            ->where(fn (Builder $q) => $q->where('mulai', '>', now()->subMinutes(self::BATAS_MENIT))->when($hidup, fn (Builder $q) => $q->orWhere('id', $hidup)));
    }

    /**
     * Ambil cepat dimulai setelah permintaan Sekali ambil terakhir: putaran itu dipotong (AmbilCepat::mulai) dan laporannya
     * tidak ditampilkan; yang tampil hasil ambil cepat. Dibandingkan dengan waktu sesi, bukan penanda potong: Sekali ambil
     * sendiri memotong tepat sebelum mencatat waktunya.
     */
    public function digantikan(): bool
    {
        $diminta = Cache::get(IngestKontenCommand::KUNCI_MANUAL);
        $diminta = is_string($diminta) ? $diminta : (Cache::get(IngestKontenCommand::KUNCI_MANUAL_DIMINTA)['waktu'] ?? null);
        $sesi = app(AmbilCepat::class)->sesi();

        try {
            return $diminta !== null && $sesi !== null && \Illuminate\Support\Carbon::parse($sesi['mulai'])->gt(\Illuminate\Support\Carbon::parse($diminta));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Penanda permintaan menyimpan waktu dibuat. Bila lewat BASI_MENIT tanpa satu siklus pun mulai, permintaan itu
     * tidak akan dijalankan (workflow dibatalkan atau tergeser), jadi banner berhenti dan tombol bisa dipakai lagi.
     */
    public function permintaanBasi(): bool
    {
        $diminta = Cache::get(IngestKontenCommand::KUNCI_MANUAL);
        if (! is_string($diminta) || $this->adaYangBerjalan()) {
            return false;
        }

        try {
            return \Illuminate\Support\Carbon::parse($diminta)->lt(now()->subMinutes(self::BASI_MENIT));
        } catch (Throwable) {
            return false;
        }
    }

    private function adaYangBerjalan(): bool
    {
        // Ambil cepat bisa lebih lama dari BATAS_MENIT; sesinya punya batas kedaluwarsa sendiri.
        return app(AmbilCepat::class)->aktif() || $this->logBerjalan()->exists();
    }

    /** Jalankan siklus manual sekarang. Bila dilewati (siklus lain berjalan atau dijeda), permintaan tetap menunggu. */
    public function jalankan(): void
    {
        $this->perintah(['--rutin' => true, '--manual' => true]);
    }

    /** Jalankan sesi ambil cepat yang sudah dibuat AmbilCepat::mulai(). */
    public function jalankanCepat(string $sesiId): void
    {
        $this->perintah(['--cepat' => $sesiId]);
    }

    private function perintah(array $opsi): void
    {
        ignore_user_abort(true);
        set_time_limit(0);

        try {
            // Tulisan ingest milik mesin, bukan perubahan oleh pengguna yang menekan tombol (tombolnya sudah tercatat sendiri).
            \App\Services\Audit\AuditOtomatis::tanpa(fn () => Artisan::call('ews:ingest', $opsi + ['--no-interaction' => true]));
        } catch (Throwable $galat) {
            report($galat);
        }
    }
}
