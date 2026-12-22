<?php

namespace App\Services\Ingesti;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/** Enforces a shared monthly spend ceiling before any data-collection Actor is started. */
class ApifyBudget
{
    /** Cadangan run yang tidak dicatat selesai setelah sekian menit dianggap sudah berakhir (mis. proses terhenti saat deploy). */
    private const SEGAR_MENIT = 20;

    public const PESAN_MANUAL_HABIS = 'Jatah kredit Ambil data sekarang hari ini sudah habis. Coba lagi besok; pengambilan otomatis per jam tetap berjalan.';

    private static bool $manual = false;

    /** Tanda proses PHP ini di buku_kredit, untuk membedakan run sendiri dari run proses lain. */
    private static ?string $proses = null;

    /** Pos anggaran yang sedang meminta izin: konten (bawaan), pantau, atau komentar. Lihat config ews.anggaran. */
    private static string $pos = 'konten';

    /** @var array<string, float>|null Jatah kredit konten per platform (USD) untuk siklus yang sedang berjalan. */
    private static ?array $jatahPlatform = null;

    private static ?CarbonInterface $mulaiSiklus = null;

    /**
     * Pasang (atau lepas dengan null) jatah kredit per platform untuk satu siklus pengambilan. Pemakaian platform
     * dihitung dari buku_kredit sejak jatah dipasang.
     *
     * @param  array<string, float>|null  $usd
     */
    public static function jatahPerPlatform(?array $usd): void
    {
        self::$jatahPlatform = $usd;
        self::$mulaiSiklus = now();
    }

    /** Bagian pengambilan data dari batas harian terjadwal: dikurangi porsi biaya autonomus (config ews.anggaran_ai). */
    public static function batasHarianUsd(): float
    {
        return self::batasTerjadwalUsd() * (1 - min(1.0, max(0.0, (float) config('ews.anggaran_ai.porsi'))));
    }

    /** Batas harian pengambilan terjadwal berikut autonomusnya: batas harian dikurangi jatah manual. */
    public static function batasTerjadwalUsd(): float
    {
        return self::batasHarianTotalUsd() - self::batasManualUsd();
    }

    /**
     * Jatah harian Ambil data sekarang dan sesi 5/10/15 menit, pengambilan data dan autonomusnya (keputusan 10 Des 2026):
     * satu jatah nasional, terpisah dari jatah terjadwal, jadi keduanya tidak bisa saling memakai.
     */
    public static function batasManualUsd(): float
    {
        return self::batasHarianTotalUsd() * min(1.0, max(0.0, (float) config('ews.anggaran_manual')));
    }

    /** Sisa jatah manual hari ini (WIB), sudah dikurangi run manual yang masih berjalan kecuali $selesaiSaja. */
    public static function sisaManualUsd(bool $selesaiSaja = false): float
    {
        $hariIni = self::buku(true, now('Asia/Jakarta')->startOfDay());

        return self::batasManualUsd() - ($selesaiSaja ? (float) $hariIni->sum('riil_usd') : self::jumlah($hariIni));
    }

    /**
     * Cadangkan biaya satu panggilan autonomus dari jatah manual sebelum panggilan dikirim. Null bila jatahnya habis
     * atau cadangan itu tidak muat. Dicadangkan dulu baru dibandingkan, tanpa kunci: pemanggil bisa berada di dalam transaksi DB.
     */
    public static function cadangkanManual(float $usd): ?int
    {
        $buku = DB::table('buku_kredit')->insertGetId(['pos' => 'manual', 'platform' => 'autonomus', 'proses' => self::proses(), 'cadangan_usd' => $usd, 'dibuat_pada' => now()]);
        $sisa = self::sisaManualUsd();
        if ($sisa < 0 || $sisa + $usd <= 0) {
            DB::table('buku_kredit')->where('id', $buku)->delete();

            return null;
        }

        return $buku;
    }

    /** Biaya autonomus selama Ambil data sekarang masuk jatah manual: menutup cadangannya, atau baris baru bila tanpa cadangan. */
    public static function catatManual(float $usd, ?int $buku = null): void
    {
        $buku === null
            ? DB::table('buku_kredit')->insert(['pos' => 'manual', 'platform' => 'autonomus', 'proses' => self::proses(), 'cadangan_usd' => $usd, 'riil_usd' => $usd, 'dibuat_pada' => now()])
            : DB::table('buku_kredit')->where('id', $buku)->update(['riil_usd' => $usd]);
    }

    /**
     * Sisa jatah pantau live sampai jam ini (WIB), sudah dikurangi run live yang masih berjalan. Jatahnya sendiri, di luar
     * jatah jam; bagian hariannya terbuka rata per jam supaya tidak habis sejak dini hari, dan yang belum terpakai ikut ke jam berikutnya.
     */
    public static function sisaLiveUsd(): float
    {
        $kini = now('Asia/Jakarta');

        return self::batasHarianUsd() * (float) config('ews.anggaran.live') * ($kini->hour + 1) / 24
            - self::jumlah(self::buku(false, $kini->copy()->startOfDay())->where('pos', 'live'));
    }

    /**
     * Angka kumulatif akun saat rentang dimulai. Hari ($dariSebelumnya): bacaan terakhir sebelum $mulai, jadi pemakaian
     * sebelum izin pertama hari itu ikut terhitung; tanpa bacaan sebelumnya, atau untuk jam, bacaan pertama di dalam rentang.
     * Jam tidak memakai bacaan sebelumnya: tagihan run jam lalu yang telat masuk akan terhitung dua kali (di buku jam lalu
     * dan di angka akun jam ini). Null bila rentang itu belum punya bacaan.
     * shortcut: tagihan run kemarin yang masuk setelah bacaan terakhir kemarin terhitung hari ini; ambil biaya per run dari API pengambilan data bila selisihnya berarti.
     */
    public static function titikAwal(CarbonInterface $mulai, bool $dariSebelumnya = true): ?float
    {
        $baca = fn (string $banding, string $arah) => DB::table('bacaan_akun')->where('dibaca_pada', $banding, $mulai->copy()->utc())
            ->orderBy('dibaca_pada', $arah)->orderBy('id', $arah)->value('terpakai_usd');
        $pertama = $baca('>=', 'asc');

        return $pertama === null ? null : (float) (($dariSebelumnya ? $baca('<', 'desc') : null) ?? $pertama);
    }

    /** Kenaikan angka akun sejak $mulai. Siklus tagihan baru menurunkan angka kumulatif: dihitung lagi dari nol. */
    private static function sejak(CarbonInterface $mulai, float $terpakaiUsd, bool $dariSebelumnya = true): float
    {
        $awal = self::titikAwal($mulai, $dariSebelumnya) ?? $terpakaiUsd;

        return $terpakaiUsd - ($terpakaiUsd < $awal ? 0.0 : $awal);
    }

    /**
     * Tutup cadangan satu izin begitu run-nya berakhir. $hasil = jumlah hasil mentah run; untuk run yang gagal atau
     * tidak terbaca, pemanggil mengisi jumlah hasil yang diizinkan (run dianggap sempat mengambil semuanya).
     * shortcut: biaya = jumlah hasil x harga per hasil di config, bukan tagihan run; angka akun pengambilan data tetap menjadi
     * batas bawah pemakaian terjadwal. Ambil biaya run dari API pengambilan data bila selisihnya berarti.
     */
    public static function selesai(?int $buku, int $hasil): void
    {
        if ($buku === null) {
            return;
        }
        $baris = DB::table('buku_kredit')->where('id', $buku)->whereNull('riil_usd')->first();
        if ($baris === null) {
            return;
        }
        $harga = $baris->pos === 'komentar'
            ? (float) config("ews.komentar.harga_per_1000_usd.{$baris->platform}", 0) / 1000
            : (float) config("services.apify.harga_per_hasil_usd.{$baris->platform}", 0);
        DB::table('buku_kredit')->where('id', $buku)->update([
            // Platform tanpa harga di config: seluruh cadangan dianggap terpakai.
            'riil_usd' => $harga <= 0 ? $baris->cadangan_usd : min((float) $baris->cadangan_usd, $hasil * $harga),
        ]);
    }

    /** Ambil data sekarang atau sesi 5/10/15 menit sedang berjalan: izin dan biaya autonomus memakai jatah manual. */
    public static function manual(): bool
    {
        return self::$manual;
    }

    /** Baris buku kredit jatah manual atau jatah terjadwal, sejak $sejak. */
    private static function buku(bool $manual, ?CarbonInterface $sejak = null): Builder
    {
        return DB::table('buku_kredit')->where('pos', $manual ? '=' : '<>', 'manual')
            ->when($sejak, fn (Builder $q) => $q->where('dibuat_pada', '>=', $sejak->copy()->utc()));
    }

    /** Run selesai dihitung sebesar biayanya, run yang masih berjalan sebesar cadangannya. */
    private static function jumlah(Builder $baris): float
    {
        return (float) $baris->selectRaw('coalesce(sum(case when riil_usd is not null then riil_usd when dibuat_pada >= ? then cadangan_usd else 0 end), 0) as n',
            [now()->subMinutes(self::SEGAR_MENIT)])->value('n');
    }

    /** Cadangan run yang masih berjalan, milik jatah manual atau jatah terjadwal; $sendiri: hanya milik proses ini (true) atau proses lain (false). */
    private static function terbukaUsd(bool $manual, ?bool $sendiri = null, ?string $pos = null): float
    {
        return self::jumlah(self::buku($manual, now()->subMinutes(self::SEGAR_MENIT))->whereNull('riil_usd')
            ->when($sendiri !== null, fn (Builder $q) => $q->where('proses', $sendiri ? '=' : '<>', self::proses()))
            ->when($pos, fn (Builder $q) => $q->where('pos', $pos)));
    }

    private static function proses(): string
    {
        return self::$proses ??= bin2hex(random_bytes(4));
    }

    /** Biaya run pengambilan data yang sudah selesai (tanpa autonomus) di rentang itu; $pos: hanya pos itu. */
    private static function selesaiUsd(bool $manual, CarbonInterface $sejak, ?CarbonInterface $sampai = null, ?string $pos = null): float
    {
        return (float) self::buku($manual, $sejak)->where('platform', '<>', 'autonomus')
            ->when($sampai, fn (Builder $q) => $q->where('dibuat_pada', '<', $sampai->copy()->utc()))
            ->when($pos, fn (Builder $q) => $q->where('pos', $pos))->sum('riil_usd');
    }

    /** Batas kredit harian (parameter apify_batas_harian_usd): pengambilan data dan autonomus, terjadwal dan manual. */
    public static function batasHarianTotalUsd(): float
    {
        $sendiri = (float) app(\App\Services\Konfigurasi\ParameterService::class)->nilai('apify_batas_harian_usd');
        // Kenaikan sementara satu tanggal WIB (config ews.batas_harian_sementara, "2026-12-10:15"): tidak pernah menurunkan batas
        // sendiri, dan lewat tanggalnya kembali ke batas sendiri.
        [$tanggal, $usd] = explode(':', (string) config('ews.batas_harian_sementara')) + [1 => null];

        return $tanggal === now('Asia/Jakarta')->toDateString() ? max($sendiri, (float) $usd) : $sendiri;
    }

    /**
     * Jatah kredit jam ini (WIB) = sisa batas harian saat jam ini dimulai, dibagi rata ke jam yang tersisa hari ini.
     * Jatah jam yang tidak terpakai ikut ke jam-jam berikutnya, jadi batas harian bisa terpakai penuh tanpa terlampaui.
     */
    public static function jatahJamUsd(): float
    {
        $harianUsd = self::batasHarianUsd();
        try {
            return self::jatahJam($harianUsd, app(self::class)->pemakaianAktif()['hitung_usd']);
        } catch (Throwable) {
            return $harianUsd / 24;
        }
    }

    private static function jatahJam(float $harianUsd, float $terpakaiUsd): float
    {
        $kini = now('Asia/Jakarta');
        // Rentang yang belum punya bacaan mulai dari angka sekarang; begitu juga bila siklus tagihan baru menurunkan angkanya.
        $awal = fn (CarbonInterface $mulai, bool $dariSebelumnya = true) => ($titik = self::titikAwal($mulai, $dariSebelumnya)) !== null && $titik <= $terpakaiUsd ? $titik : $terpakaiUsd;
        [$hari, $jam] = [$kini->copy()->startOfDay(), $kini->copy()->startOfHour()];
        // Angka akun memuat run manual dan pantau live, yang punya jatah sendiri di luar jatah jam: keduanya dikeluarkan.
        // Yang dijatah per jam = angka akun dikurangi keduanya, atau catatan buku bila tagihan akun telat.
        $liveUsd = self::selesaiUsd(false, $hari, $jam, 'live');
        $sebelumJamIni = max(0.0, $awal($jam, false) - $awal($hari) - self::selesaiUsd(true, $hari, $jam) - $liveUsd,
            self::selesaiUsd(false, $hari, $jam) - $liveUsd);

        return max(0.0, $harianUsd - $sebelumJamIni) / (24 - $kini->hour);
    }

    /**
     * Return data-collection run limits for the next actor call, or fail closed.
     *
     * The data-collection account's monthly limit is the hard ceiling that also covers
     * spend outside this application. The live usage endpoint must be available
     * so a stale local estimate can never authorize a run by itself.
     *
     * Tiap izin dicatat di buku_kredit dengan cadangan biayanya. Run yang masih berjalan, di proses ini atau proses lain
     * (pantau viral, live, komentar), belum tertagih di akun, jadi cadangannya dikurangkan dari sisa. Pemanggil wajib
     * memanggil selesai() begitu run berakhir.
     * maxItems dibatasi apify_maks_item per kata kunci dalam run ($jumlahKata), agar run yang memuat banyak kata
     * kunci tidak dipotong menjadi satu batas untuk semua kata.
     *
     * Key dicoba menurut TokenApify::urutan(); akun yang ditolak atau habis batas bulanannya dilewati ke key berikutnya.
     * Run wajib dikirim dengan 'token' yang dikembalikan, karena batas biayanya dihitung dari akun key itu.
     *
     * @param  list<string>  $kecuali  key yang sudah ditolak untuk run ini
     * @return array{maxItems: int, maxTotalChargeUsd: float, buku: int, token: string}
     */
    public function authorizeRun(string $platform, string $actorId, int $requestedItems, int $jumlahKata = 1, array $kecuali = []): array
    {
        // Limits are editable in Admin > Parameter; .env values are only the fallback.
        $parameter = app(\App\Services\Konfigurasi\ParameterService::class);
        $monthlyIdr = (float) $parameter->nilai('apify_anggaran_bulanan_idr');
        $idrPerUsd = (float) $parameter->nilai('apify_kurs_idr_per_usd');
        $runCapUsd = (float) $parameter->nilai('apify_batas_per_run_usd');
        $maxItems = (int) $parameter->nilai('apify_maks_item');
        $harianUsd = self::batasHarianUsd();

        if ($harianUsd <= 0 || $monthlyIdr <= 0 || $idrPerUsd <= 0 || $runCapUsd <= 0 || $maxItems <= 0 || $requestedItems <= 0) {
            throw new RuntimeException('Setelan batas kredit pengambilan salah. Pengambilan tidak dijalankan.');
        }

        // Cek akun (HTTP) di luar kunci; hitung dan catat izin di dalamnya, supaya dua proses tidak sama-sama mengambil sisa yang sama.
        $tokens = TokenApify::urutan($kecuali);
        if ($tokens === []) {
            throw new RuntimeException('APIFY_TOKEN belum diatur.');
        }
        $bacaan = [];
        $tenggat = now()->addSeconds((int) config('services.apify.timeout', 120) + 5);
        while (true) {
            try {
                return $this->izinKeyPertama($tokens, $bacaan, fn (array $pemakaian) => Cache::store('database')->lock('apify:buku', 15)->block(10,
                    fn () => $this->izin($platform, $requestedItems, $jumlahKata, $pemakaian, $harianUsd, $runCapUsd, $maxItems)));
            } catch (LockTimeoutException) {
                throw new RuntimeException('Buku kredit sedang dipakai proses lain. Pengambilan tidak dijalankan.');
            } catch (RuntimeException $tolak) {
                // Ditolak selagi run proses lain (pantau viral, live, komentar) masih berjalan: cadangannya lepas begitu
                // run itu selesai, jadi tunggu dulu daripada mengakhiri putaran jam ini. Bila proses ini sendiri masih
                // memegang izin yang belum dikirim, langsung tolak supaya pemanggil mengirim gelombangnya dulu.
                // Tidak satu pun akun terbaca: menunggu run lain tidak akan menolong.
                if (array_filter($bacaan, 'is_array') === [] || self::terbukaUsd(self::$manual, true) >= 0.01 || self::terbukaUsd(self::$manual, false) < 0.01 || now()->greaterThanOrEqualTo($tenggat)) {
                    throw $tolak;
                }
                Sleep::for(3)->seconds();
            }
        }
    }

    /**
     * Izin dari key pertama yang akunnya masih bisa dipakai. $bacaan menyimpan hasil cek tiap akun, supaya percobaan ulang tidak
     * memanggil layanan lagi. Penolakan jatah SAS (harian, jam, platform) berlaku untuk semua key, jadi langsung diteruskan.
     *
     * @param  list<string>  $tokens
     * @param  array<string, array|AkunApifyTidakSiap>  $bacaan
     */
    private function izinKeyPertama(array $tokens, array &$bacaan, callable $izin): array
    {
        $tolak = null;
        foreach ($tokens as $token) {
            try {
                $bacaan[$token] ??= $this->pemakaianAkun($token);
            } catch (AkunApifyTidakSiap $galat) {
                $bacaan[$token] = $galat;
            }
            if ($bacaan[$token] instanceof AkunApifyTidakSiap) {
                $tolak ??= $bacaan[$token];

                continue;
            }
            try {
                return $izin($bacaan[$token]) + ['token' => $token];
            } catch (AkunApifyTidakSiap $galat) {
                $tolak = $galat;
                // Benar-benar habis, bukan hanya tertahan cadangan run yang sedang berjalan.
                if ($bacaan[$token]['batas_usd'] - $bacaan[$token]['terpakai_usd'] < 0.01) {
                    TokenApify::istirahatkan($token, TokenApify::ISTIRAHAT_KREDIT_HABIS);
                }
            }
        }

        throw $tolak;
    }

    /** @param  array{batas_usd: float, terpakai_usd: float, hitung_usd: float}  $pemakaian */
    private function izin(string $platform, int $requestedItems, int $jumlahKata, array $pemakaian, float $harianUsd, float $runCapUsd, int $maxItems): array
    {
        // Jatah harian dan jam memakai angka gabungan semua akun; batas bulanan memakai angka akun key ini sendiri.
        $monthlyUsageUsd = $pemakaian['hitung_usd'];
        $terbukaUsd = self::terbukaUsd(self::$manual);
        $terbukaLainUsd = self::terbukaUsd(! self::$manual);

        // Batas bulanan yang berlaku adalah batas akun pengambilan data; batas bulanan SAS tidak menghentikan pengambilan (permintaan 4 Des 2026).
        // Buku tidak mencatat key tiap run, jadi seluruh cadangan yang masih terbuka dianggap milik akun ini (lebih hati-hati).
        $remainingUsd = $pemakaian['batas_usd'] - $pemakaian['terpakai_usd'] - $terbukaUsd - $terbukaLainUsd;
        if ($remainingUsd < 0.01) {
            throw new AkunApifyTidakSiap('Batas kredit bulanan akun pengambilan data sudah tercapai. Pengambilan tidak dijalankan.');
        }

        $kini = now('Asia/Jakarta');
        [$hari, $jam] = [$kini->copy()->startOfDay(), $kini->copy()->startOfHour()];
        $akunHariUsd = self::sejak($hari, $monthlyUsageUsd);
        if (self::$manual) {
            // Ambil data sekarang dan sesi 5/10/15 menit: jatah manual sendiri, tanpa jatah per jam.
            $sisaManualUsd = self::sisaManualUsd();
            if ($sisaManualUsd < 0.01) {
                throw new JatahKreditHabis(self::PESAN_MANUAL_HABIS);
            }
            // Buku mencatat perkiraan biaya; bila tagihan akun ternyata lebih besar, seluruh bagian pengambilan data hari ini tetap tidak terlewati.
            $sisaHarianUsd = $harianUsd + self::batasManualUsd() - $akunHariUsd - $terbukaUsd - $terbukaLainUsd;
            if ($sisaHarianUsd < 0.01) {
                throw new JatahKreditHabis('Batas kredit harian SAS sudah tercapai. Pengambilan dilanjutkan besok.');
            }
            $remainingUsd = min($remainingUsd, $sisaManualUsd, $sisaHarianUsd);
        } else {
            // Pemakaian terjadwal = angka akun dikurangi run manual, atau catatan buku bila tagihan akun telat; mana yang lebih besar.
            $sisaHarianUsd = $harianUsd - max($akunHariUsd - self::selesaiUsd(true, $hari), self::selesaiUsd(false, $hari)) - $terbukaUsd;
            if ($sisaHarianUsd < 0.01) {
                throw new JatahKreditHabis('Batas kredit harian SAS sudah tercapai. Pengambilan dilanjutkan besok.');
            }
            $remainingUsd = min($remainingUsd, $sisaHarianUsd);
            // Pengambilan terjadwal (menit ke-15) tidak boleh menghabiskan jatah jam: sebagian dicadangkan untuk pantau viral
            // (menit ke-40), yang sebelumnya selalu ditolak. Komentar dibatasi per hari oleh KomentarNegatif, bukan per jam.
            if (self::$pos === 'live') {
                // Pantau live (tiap 5 menit) punya jatah harian sendiri, supaya tidak memakan jatah jam pengambilan dan pantau viral.
                $sisaLiveUsd = self::sisaLiveUsd();
                if ($sisaLiveUsd < 0.01) {
                    throw new JatahKreditHabis('Jatah kredit pantau live sampai jam ini sudah habis. Pemantauan dilanjutkan jam berikutnya.');
                }
                $remainingUsd = min($remainingUsd, $sisaLiveUsd);
            } elseif (self::$pos !== 'komentar') {
                $porsi = (float) config('ews.anggaran.konten') + (self::$pos === 'pantau' ? (float) config('ews.anggaran.pantau') : 0);
                // Run pantau live tidak ikut dihitung di sini, baik yang sudah selesai maupun yang masih berjalan.
                $liveUsd = self::selesaiUsd(false, $jam, null, 'live');
                $terpakaiJamUsd = max(self::sejak($jam, $monthlyUsageUsd, false) - self::selesaiUsd(true, $jam) - $liveUsd, self::selesaiUsd(false, $jam) - $liveUsd);
                $sisaJamUsd = self::jatahJam($harianUsd, $monthlyUsageUsd) * $porsi - $terpakaiJamUsd - ($terbukaUsd - self::terbukaUsd(false, null, 'live'));
                if ($sisaJamUsd < 0.01) {
                    throw new JatahKreditHabis('Jatah kredit jam ini sudah habis. Pengambilan dilanjutkan jam berikutnya.');
                }
                $remainingUsd = min($remainingUsd, $sisaJamUsd);
            }
            if (self::$pos === 'konten' && isset(self::$jatahPlatform[$platform])) {
                $sisaPlatformUsd = self::$jatahPlatform[$platform]
                    - self::jumlah(self::buku(false, self::$mulaiSiklus)->where('pos', 'konten')->where('platform', $platform));
                if ($sisaPlatformUsd < 0.01) {
                    throw new JatahKreditHabis('Jatah kredit platform ini untuk jam ini sudah habis. Pengambilan dilanjutkan jam berikutnya.');
                }
                $remainingUsd = min($remainingUsd, $sisaPlatformUsd);
            }
        }

        // Keep a per-run ceiling small. The data-collection account's hard limit remains the
        // final protection against concurrent jobs and external account usage.
        $runChargeCap = floor((min($runCapUsd, $remainingUsd) + 1.0e-9) * 100) / 100;
        if ($runChargeCap < 0.01) {
            throw new RuntimeException('Sisa kredit bulanan kurang dari minimum satu pengambilan.');
        }

        return [
            // Batas per kata mengikuti jatah platformnya (media sosial menerima jatah yang dipotong dari media online dan YouTube).
            'maxItems' => min($requestedItems, (int) JatahPlatform::untuk($platform, $maxItems) * max(1, $jumlahKata)),
            'maxTotalChargeUsd' => $runChargeCap,
            'buku' => DB::table('buku_kredit')->insertGetId(['pos' => self::$manual ? 'manual' : self::$pos, 'platform' => $platform,
                'proses' => self::proses(), 'cadangan_usd' => $runChargeCap, 'dibuat_pada' => now()]),
        ];
    }

    /** Jalankan $kerja sebagai pos anggaran 'pantau' atau 'komentar'; izin di dalamnya memakai jatah pos itu. */
    public static function sebagai(string $pos, callable $kerja): mixed
    {
        $sebelum = self::$pos;
        self::$pos = $pos;
        try {
            return $kerja();
        } finally {
            self::$pos = $sebelum;
        }
    }

    /** Jalankan Ambil data sekarang atau sesi 5/10/15 menit: izin dan biaya autonomus di dalamnya memakai jatah manual, bukan jatah terjadwal. */
    public function sebagaiManual(callable $siklus): mixed
    {
        self::$manual = true;
        try {
            return $siklus();
        } finally {
            self::$manual = false;
        }
    }

    /** Pemakaian akun dari key pertama yang terbaca. */
    public function pemakaianAktif(): array
    {
        $tolak = null;
        foreach (TokenApify::urutan() as $token) {
            try {
                return $this->pemakaianAkun($token);
            } catch (AkunApifyTidakSiap $galat) {
                $tolak ??= $galat;
            }
        }

        throw $tolak ?? new RuntimeException('APIFY_TOKEN belum diatur.');
    }

    /**
     * Pemakaian gabungan semua key, untuk snapshot. Beberapa key dari akun yang sama dihitung satu kali. Tanggal siklus mengikuti key
     * pertama (null bila key itu tidak terbaca). Key yang tidak terbaca dilewati dan tercatat di 'rincian'; galat hanya bila semuanya gagal.
     */
    public function pemakaianSemua(): array
    {
        $akun = $rincian = [];
        $hitung = 0.0;
        $utama = $tolak = null;
        foreach (TokenApify::semua() as $i => $token) {
            $nomor = $i + 1;
            try {
                $baca = $this->pemakaianAkun($token);
            } catch (RuntimeException $galat) {
                $tolak ??= $galat;
                $rincian[] = "Key ke-{$nomor}: GAGAL. {$galat->getMessage()}";

                continue;
            }
            $utama = $i === 0 ? $baca : $utama;
            $hitung = max($hitung, $baca['hitung_usd']);
            $rincian[] = sprintf('Key ke-%d: terpakai $%.2f dari $%.2f%s', $nomor, $baca['terpakai_usd'], $baca['batas_usd'],
                isset($akun[$baca['akun']]) ? ' (akun yang sama dengan key sebelumnya, tidak menambah kuota)' : '');
            $akun[$baca['akun']] ??= $baca + ['harga' => rescue(fn () => $this->hargaDasarBulanan($token), null, false)];
        }
        if ($akun === []) {
            throw $tolak ?? new RuntimeException('APIFY_TOKEN belum diatur.');
        }
        $jumlah = fn (string $kolom) => ($isi = array_filter(array_column($akun, $kolom), 'is_numeric')) === [] ? null : (float) array_sum($isi);

        return ['batas_usd' => $jumlah('batas_usd'), 'terpakai_usd' => $jumlah('terpakai_usd'), 'hitung_usd' => $hitung,
            'unit_komputasi' => $jumlah('unit_komputasi'), 'harga_dasar_usd' => $jumlah('harga'),
            'mulai' => $utama['mulai'] ?? null, 'akhir' => $utama['akhir'] ?? null, 'rincian' => $rincian];
    }

    /**
     * terpakai_usd = angka akun key ini; hitung_usd = hitungan gabungan semua akun (lihat hitunganGabungan).
     *
     * @return array{akun: string, batas_usd: float, terpakai_usd: float, hitung_usd: float, unit_komputasi: ?float, mulai: ?string, akhir: ?string}
     */
    public function pemakaianAkun(string $token): array
    {
        $baseUrl = rtrim((string) config('services.apify.base_url'), '/');
        if ($token === '' || $baseUrl === '') {
            throw new RuntimeException('Pemakaian kredit tidak bisa dicek. Token atau alamat layanan pengambilan data belum tersedia.');
        }

        // Cek batas dibuat singkat: dengan timeout run aktor (300 detik) satu cek yang macet menggagalkan seluruh putaran (9 Des 2026).
        // Galat koneksi dijadikan RuntimeException supaya ditangani sebagai izin ditolak per platform, tetap fail closed.
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(20)
                ->retry(2, 500, fn (Throwable $e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                ->get($baseUrl.'/users/me/limits');
        } catch (ConnectionException) {
            throw new RuntimeException('Batas dan pemakaian bulanan pengambilan data tidak bisa dicek.');
        }

        if ($response->clientError()) {
            // Key ini ditolak; key lain mungkin masih bisa. Gangguan jaringan atau server (5xx) mengenai semua key, jadi tidak dialihkan.
            TokenApify::tolak($token, $response->status());

            throw new AkunApifyTidakSiap("Batas dan pemakaian bulanan pengambilan data tidak bisa dicek (HTTP {$response->status()}).");
        }
        if (! $response->successful()) {
            throw new RuntimeException('Batas dan pemakaian bulanan pengambilan data tidak bisa dicek.');
        }

        $data = $response->json('data');
        $accountCeilingUsd = data_get($data, 'limits.maxMonthlyUsageUsd');
        $monthlyUsageUsd = data_get($data, 'current.monthlyUsageUsd');

        if (! is_numeric($accountCeilingUsd) || ! is_numeric($monthlyUsageUsd)) {
            throw new RuntimeException('Jawaban layanan pengambilan data tentang batas bulanan tidak lengkap. Pengambilan tidak dijalankan.');
        }

        if ((float) $accountCeilingUsd <= 0 || (float) $monthlyUsageUsd < 0) {
            throw new RuntimeException('Angka batas atau pemakaian bulanan pengambilan data tidak bisa dibaca.');
        }

        if (! is_finite((float) $accountCeilingUsd) || ! is_finite((float) $monthlyUsageUsd)) {
            throw new RuntimeException('Angka batas atau pemakaian bulanan pengambilan data tidak bisa dibaca.');
        }

        $mulai = $this->tanggalAman(data_get($data, 'monthlyUsageCycle.startAt'));
        $akun = $this->idAkun($token);

        return [
            'akun' => $akun,
            'hitung_usd' => $this->hitunganGabungan($akun, (float) $monthlyUsageUsd, $mulai),
            'batas_usd' => (float) $accountCeilingUsd,
            'terpakai_usd' => (float) $monthlyUsageUsd,
            'unit_komputasi' => is_numeric(data_get($data, 'current.monthlyActorComputeUnits'))
                && is_finite((float) data_get($data, 'current.monthlyActorComputeUnits'))
                ? (float) data_get($data, 'current.monthlyActorComputeUnits')
                : null,
            'mulai' => $mulai,
            'akhir' => $this->tanggalAman(data_get($data, 'monthlyUsageCycle.endAt')),
        ];
    }

    /**
     * Hitungan pemakaian gabungan semua akun yang hanya naik: tiap bacaan menambah selisihnya dari bacaan terakhir akun yang sama.
     * Pindah key atau siklus tagihan baru jadi tidak terbaca sebagai lonjakan atau penurunan. Key baru mulai dari 0 tambahan, karena
     * pemakaian sebelum key itu dipasang bukan pemakaian aplikasi hari ini.
     */
    private function hitunganGabungan(string $akun, float $terpakaiUsd, ?string $mulai): float
    {
        $cache = Cache::store('database');
        try {
            return $cache->lock('apify:hitungan-kunci', 10)->block(5, function () use ($cache, $akun, $terpakaiUsd, $mulai) {
                $isi = $cache->get('apify:hitungan');
                if (! is_array($isi)) {
                    // Pertama kali, atau cache dikosongkan: lanjut dari bacaan terakhir di basis data.
                    $terakhir = DB::table('bacaan_akun')->orderByDesc('dibaca_pada')->orderByDesc('id')->value('terpakai_usd');
                    $isi = ['total' => max((float) $terakhir, $terpakaiUsd), 'akun' => []];
                }
                $lama = $isi['akun'][$akun] ?? null;
                if ($lama !== null) {
                    // Bacaan proses lain bisa sampai terbalik urutannya; dalam siklus yang sama angka lama yang lebih besar dipertahankan.
                    $isi['total'] += $lama['mulai'] === $mulai ? max(0.0, $terpakaiUsd - $lama['usd']) : $terpakaiUsd;
                }
                $isi['akun'][$akun] = ['mulai' => $mulai, 'usd' => $lama !== null && $lama['mulai'] === $mulai ? max($lama['usd'], $terpakaiUsd) : $terpakaiUsd];
                $cache->forever('apify:hitungan', $isi);
                // Tiap bacaan disimpan, juga yang berujung penolakan: titik awal jam dan hari dihitung dari sini (titikAwal).
                DB::table('bacaan_akun')->insert(['terpakai_usd' => $isi['total'], 'dibaca_pada' => now()]);

                return (float) $isi['total'];
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException('Hitungan kredit sedang dipakai proses lain. Pengambilan tidak dijalankan.');
        }
    }

    /** ID akun Apify pemilik key, supaya beberapa key dari akun yang sama tidak dihitung ganda. Tidak terbaca: dianggap akun sendiri. */
    private function idAkun(string $token): string
    {
        $kunci = 'apify:id-akun:'.TokenApify::sidik($token);
        $id = Cache::store('database')->get($kunci);
        if (! is_string($id)) {
            $id = rescue(fn () => Http::withToken($token)->acceptJson()->timeout(20)
                ->get(rtrim((string) config('services.apify.base_url'), '/').'/users/me')->json('data.id'), null, false);
            if (! is_string($id) || $id === '') {
                return 'key:'.TokenApify::sidik($token);
            }
            Cache::store('database')->put($kunci, $id, now()->addDays(30));
        }

        return $id;
    }

    public function hargaDasarBulanan(string $token): float
    {
        $baseUrl = rtrim((string) config('services.apify.base_url'), '/');
        if ($token === '' || $baseUrl === '') {
            throw new RuntimeException('Paket akun pengambilan data tidak bisa dicek.');
        }

        $response = Http::withToken($token)->acceptJson()
            ->timeout((int) config('services.apify.timeout', 120))
            ->get($baseUrl.'/users/me');
        $harga = $response->json('data.plan.monthlyBasePriceUsd');

        if (! $response->successful() || ! is_numeric($harga) || ! is_finite((float) $harga) || (float) $harga < 0) {
            throw new RuntimeException('Paket akun pengambilan data tidak bisa dicek.');
        }

        return (float) $harga;
    }

    private function tanggalAman(mixed $tanggal): ?string
    {
        if (! is_string($tanggal) || trim($tanggal) === '') {
            return null;
        }

        try {
            return Carbon::parse($tanggal)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
