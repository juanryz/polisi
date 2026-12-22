<?php

namespace App\Services\Ingesti;

use App\Contracts\SumberKontenAdapter;
use App\Enums\Platform;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Adapter sumber konten lewat layanan pengambilan data (A2 nomor 13). Untuk tiap platform memanggil aktor pengambilan data dengan
 * endpoint run-sync-get-dataset-items, lalu memetakan hasilnya ke kontrak SumberKontenAdapter.
 *
 * Perilaku:
 * - Platform tanpa ID aktor dilewati: mengembalikan daftar kosong tanpa panggilan API, dan dicatat sebagai peringatan.
 * - Key yang ditolak (401, 402, 403, 429) otomatis diganti key berikutnya, lihat TokenApify dan kirim().
 * - Token hanya dikirim di header Authorization: Bearer. Token tidak pernah masuk URL atau log.
 * - Respons non-2xx melempar RuntimeException. Kegagalan dibuat terlihat, tidak diam-diam dianggap "tidak ada konten".
 * - Hanya field publik yang dipetakan (tautan, handle, teks, views, likes, comments, engagement, waktu unggah).
 *   Lokasi, bio, avatar, email, nomor telepon, dan field pribadi lain tidak dibaca.
 *
 * Nama field di KANDIDAT mencakup pola keluaran publik yang umum dan field yang sudah dicakup fixture.
 * Actor yang diganti harus tetap diperiksa terhadap keluaran aktualnya dan pemetaannya diperbarui.
 */
class ApifySumberKonten implements SumberKontenAdapter
{
    /** @var array<string, string>|null */
    private ?array $peta = null;

    /** @var list<string>|null */
    private ?array $akunResmi = null;

    /** Perkiraan atas isi satu halaman aktor bertarif per halaman (uji nyata: 8 sampai 10 postingan). */
    private const ITEM_PER_HALAMAN = 12;

    private const AKTOR_CARI_INSTAGRAM = 'data_direct~instagram-posts-scraper';

    // Harga per halaman dari skema/pricing Data Direct; bukan perubahan batas kredit.
    private const USD_PER_HALAMAN_INSTAGRAM = 0.006;

    private const BATAS_INPUT = ['maxItems', 'maxResults', 'resultsCount', 'maxTweets', 'maxResultsPerQuery', 'maxItemsPerKeyword', 'maxTotalResults', 'resultsLimit'];

    /**
     * Kandidat nama field output per kebutuhan. Dibaca berurutan; yang pertama ada dan terisi dipakai.
     */
    private const KANDIDAT = [
        'tautan' => ['webVideoUrl', 'postUrl', 'articleUrl', 'url', 'twitterUrl', 'permalink', 'link'],
        'akun' => ['authorMeta.name', 'ownerUsername', 'username', 'channelUsername', 'author_name', 'author.uniqueId', 'author.username', 'author.userName', 'authorUniqueId', 'authorUsername', 'publisher', 'source'],
        'teks' => ['text', 'fullText', 'title', 'snippet', 'caption', 'description', 'postText', 'content'],
        'impresi' => ['playCount', 'viewCount', 'videoViewCount', 'viewsCount', 'views', 'stats.views'],
        'suka' => ['diggCount', 'likesCount', 'likeCount', 'likes', 'numLikes', 'num_likes', 'favoriteCount', 'favoritesCount', 'favorites', 'stats.likes', 'metrics.likes', 'public_metrics.like_count', 'publicMetrics.like_count', 'like_count', 'reactions.like', 'reactionsByType.like', 'likeReactionCount'],
        'komentar' => ['commentsCount', 'commentCount', 'replyCount', 'repliesCount', 'replies', 'comments', 'numComments', 'num_comments', 'comments_count', 'stats.comments', 'metrics.comments', 'public_metrics.reply_count', 'publicMetrics.reply_count', 'reply_count'],
        'bagi' => ['sharesCount', 'shareCount', 'shares', 'repostCount', 'reposts', 'retweetCount', 'retweets', 'repostsCount', 'stats.shares'],
        // Hanya kolom media postingan (sampul video, gambar pertama). Kunci umum seperti image atau thumbnail
        // sengaja tidak dipakai karena sebagian aktor mengisinya dengan foto profil, yaitu data pribadi.
        'gambar' => ['videoMeta.coverUrl', 'covers.0', 'displayUrl', 'images.0', 'thumbnailUrl', 'thumbnails.high.url', 'media.0.media_url_https', 'media.0.thumbnail', 'full_picture'],
        'waktu' => ['createTimeISO', 'createdAt', 'created_at', 'publishedAt', 'published_at', 'publishedDate', 'publish_date', 'date_published', 'pubDate', 'published', 'uploadDate', 'date_utc', 'postedAt', 'takenAt', 'taken_at', 'timestamp', 'date', 'createTime', 'published_on'],
    ];

    /** Nama tampilan penulis. Hanya dinilai untuk mengenali akun instansi, tidak disimpan. */
    private const NAMA_TAMPILAN = ['author.nickname', 'authorMeta.nickName', 'author.name', 'author_name', 'ownerFullName', 'channelName'];

    /**
     * @return array<int, array{tautan: string, akun: ?string, teks: string, impresi: int, engagement: int, suka: ?int, komentar: ?int, diambil_pada: CarbonInterface, akun_resmi: bool, jenis: string}>
     */
    public function cari(string $kataKunci, Platform $platform, CarbonInterface $sejak): array
    {
        $aktor = config("services.apify.aktor.{$platform->value}");

        if (! is_string($aktor) || $aktor === '') {
            Log::warning("Aktor pengambilan data untuk {$platform->value} belum diatur; platform dilewati.");

            return [];
        }

        $templat = config("services.apify.input.{$platform->value}");

        if (! is_array($templat)) {
            throw new RuntimeException("Input aktor pengambilan data untuk {$platform->value} belum dikonfigurasi di config/services.php.");
        }

        $items = $this->jalankanAktor($aktor, $this->isiTemplat($templat, [$kataKunci], $sejak), $platform, $sejak);

        return $this->saringMentionInstagram($items, $aktor, $kataKunci);
    }

    /**
     * Only the configured default X, Facebook, and Google News schemas support an exact history window.
     * Unknown Actor overrides are kept out of the historical form because their date fields are unverified.
     *
     * @return array<int, Platform>
     */
    public function platformHistorisTersedia(): array
    {
        return array_values(array_filter([Platform::X, Platform::Facebook, Platform::MediaOnline], $this->mendukungRentangHistoris(...)));
    }

    public function mendukungRentangHistoris(Platform $platform): bool
    {
        $aktorBawaan = match ($platform) {
            Platform::X => 'apisamurai~x-twitter-scraper',
            Platform::Facebook => 'scraper_one~facebook-posts-search',
            Platform::MediaOnline => 'fastdataapi~google-news-scraper',
            default => null,
        };
        $aktor = config("services.apify.aktor.{$platform->value}");
        $input = config("services.apify.input.{$platform->value}");

        return $aktorBawaan !== null && $aktor === $aktorBawaan && is_array($input)
            && match ($platform) {
                Platform::X, Platform::Facebook, Platform::MediaOnline => true,
                default => false,
            };
    }

    /** Fetch public posts for the selected historical window, then apply the exact WIB bounds locally. */
    public function cariHistoris(string $kataKunci, Platform $platform, CarbonInterface $mulaiWib, CarbonInterface $akhirWib): array
    {
        if (! $this->mendukungRentangHistoris($platform)) {
            throw new RuntimeException("Aktor {$platform->value} tidak mendukung pencarian historis dengan rentang tanggal yang terverifikasi.");
        }

        $aktor = (string) config("services.apify.aktor.{$platform->value}");
        $templat = (array) config("services.apify.input.{$platform->value}");
        $input = $this->inputHistoris($platform, $templat, [$kataKunci], $mulaiWib, $akhirWib, max(1, (int) ($templat['maxItems'] ?? 20)));

        return $this->jalankanAktor($aktor, $input, $platform, $mulaiWib, $akhirWib);
    }

    /**
     * Input aktor untuk rentang historis. X selalu berupa daftar searchTerms. X API date fields are UTC dates:
     * its UTC date for the WIB start is queried, then exact WIB timestamps are applied locally to the response.
     *
     * @param  array<int, string>  $kata
     */
    private function inputHistoris(Platform $platform, array $templat, array $kata, CarbonInterface $mulaiWib, CarbonInterface $akhirWib, int $totalX): array
    {
        $input = $platform === Platform::X
            ? ['searchTerms' => $kata, 'maxItems' => $totalX] + array_intersect_key($templat, ['language' => true])
            : $this->isiTemplat($templat, $kata, $mulaiWib);

        if ($platform === Platform::Facebook || $platform === Platform::MediaOnline) {
            $input['query'] = $kata[0];
        }

        if ($platform === Platform::X || $platform === Platform::Facebook) {
            $input['startDate'] = $platform === Platform::X ? $mulaiWib->copy()->utc()->toDateString() : $mulaiWib->toDateString();
            $input['endDate'] = $akhirWib->toDateString();
        } else {
            $input['time_period'] = 'custom';
            $input['time_period_min'] = $mulaiWib->format('m/d/Y');
            $input['time_period_max'] = $akhirWib->format('m/d/Y');
        }

        return $input;
    }

    /** Templat input memuat daftar kata kunci (mis. keywords: ['{kata}']), jadi semua kata kunci muat dalam satu run. */
    public function mendukungBatch(Platform $platform): bool
    {
        $templat = config("services.apify.input.{$platform->value}");

        return is_array($templat) && $this->adaDaftarKata($templat);
    }

    private function adaDaftarKata(array $templat): bool
    {
        foreach ($templat as $nilai) {
            if (is_array($nilai) && ($this->adaDaftarKata($nilai) || (array_is_list($nilai) && array_intersect($nilai, ['{kata}', '{kata_daftar}']) !== []))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ambil semua kata kunci dari satu platform. Aktor dengan daftar kata kunci dijalankan sekali (batas item =
     * kata x $perKata); aktor satu-kueri dijalankan sekali per kata kunci, paralel (Http::pool) dalam gelombang
     * sebesar ews.sumber.konkurensi. Tiap run lebih dulu diizinkan ApifyBudget (batas biaya per run tetap
     * run_cap_usd); izin ditolak menghentikan run sisa (dihitung dilewati). Item belum dipetakan ke kata kunci.
     * $akhir terisi berarti historis ($sejak = awal rentang; $perKata null = batas per kata di templat).
     *
     * @param  array<int, string>  $kata
     * @return array{items: array, berhasil: int, gagal: int, dilewati: int, dicoba: int, galat: ?string, kode: ?int}
     */
    public function ambilSemua(array $kata, Platform $platform, CarbonInterface $sejak, ?int $perKata = null, ?CarbonInterface $akhir = null): array
    {
        $hasil = ['items' => [], 'berhasil' => 0, 'gagal' => 0, 'dilewati' => 0, 'dicoba' => 0, 'kata_dicoba' => 0, 'mentah' => 0, 'lolos_sumber' => 0, 'dilewati_kuota' => 0, 'alasan_kuota' => null, 'galat' => null, 'kode' => null];
        $kata = array_values($kata);
        $aktor = config("services.apify.aktor.{$platform->value}");

        if ($kata === [] || ! is_string($aktor) || $aktor === '') {
            return $hasil;
        }

        try {
            $rencana = $this->rencanaRun($kata, $platform, $sejak, $perKata, $akhir);
        } catch (\Throwable $galat) {
            return ['gagal' => 1, 'galat' => $galat->getMessage()] + $hasil;
        }

        $berhenti = false;
        $serentak = max(1, (int) config('ews.sumber.konkurensi', 5));
        while ($rencana !== []) {
            // Tanda hidup per gelombang: satu platform dengan banyak kata kunci bisa lebih lama dari PenarikanSegera::BATAS_MENIT.
            PenarikanSegera::denyut();
            if ($berhenti) {
                $hasil['dilewati'] += count($rencana);

                break;
            }

            $siap = [];
            while ($rencana !== [] && count($siap) < $serentak) {
                try {
                    $siap[] = $this->izinkanRun($aktor, $rencana[0], $platform) + ['dicari' => $rencana[0]['dicari']];
                    $hasil['kata_dicoba'] += array_shift($rencana)['kata'];
                } catch (PermitApifyDitolak $galat) {
                    // Bila sudah ada run berizin, penolakan bisa hanya karena cadangannya; kirim dulu lalu coba lagi.
                    if ($siap === []) {
                        if ($galat->getPrevious() instanceof JatahKreditHabis) {
                            $hasil['dilewati_kuota'] += count($rencana);
                            $hasil['alasan_kuota'] = $galat->getMessage();
                        } else {
                            // Token, kegagalan verifikasi akun, dll bukan penolakan kuota SAS.
                            $hasil['gagal']++;
                            $hasil['galat'] = $galat->getMessage();
                        }
                        $berhenti = true;
                    }

                    break;
                }
            }
            $hasil['dicoba'] += count($siap);
            $respons = $this->kirim($siap);

            foreach ($siap as $i => $run) {
                $this->tutup($run['permit'], $respons[$i]);
                try {
                    if ($respons[$i] instanceof \Throwable) {
                        throw new RuntimeException('Layanan pengambilan data tidak dapat dihubungi untuk '.$platform->value.'.');
                    }
                    // Run satu kata: tiap item membawa kata yang dicari (dipakai Mention base untuk menautkan akun resmi).
                    $items = $this->hasilRespons($respons[$i], $platform, $sejak, $akhir, $run['permit']);
                    $hasil['lolos_sumber'] += count($items);
                    $items = $this->saringMentionInstagram($items, $aktor, $run['dicari']);
                    array_push($hasil['items'], ...($run['dicari'] === null ? $items : array_map(fn (array $item) => $item + ['dicari' => $run['dicari']], $items)));
                    // Jumlah sebelum disaring tanggal, untuk membedakan "aktor kosong" dari "hasilnya terlalu lama".
                    $hasil['mentah'] += count((array) $respons[$i]->json());
                    $hasil['berhasil']++;
                } catch (\Throwable $galat) {
                    $hasil['gagal']++;
                    $hasil['galat'] = mb_substr($galat->getMessage(), 0, 200);
                    if (in_array($galat->getCode(), [401, 403], true)) {
                        $hasil['kode'] = $galat->getCode();
                        $berhenti = true;
                    }
                }
            }
        }

        return $hasil;
    }

    /** Run baru tidak dimulai bila waktu tersisa kurang dari ini. */
    public const SISA_MIN_DETIK = 60;

    /** Lama satu kali tunggu status run; permintaan Berhenti terbaca paling lambat sekitar selama ini. */
    private const TUNGGU_DETIK = 8;

    /** Setelah dibatalkan, run diberi waktu sekian detik untuk selesai sebelum datasetnya dibaca apa adanya. */
    private const TENGGANG_BATAL_DETIK = 40;

    private const STATUS_SELESAI = ['SUCCEEDED', 'FAILED', 'TIMED-OUT', 'ABORTED'];

    /**
     * Ambil data berbatas waktu (ambil cepat). run-sync-get-dataset-items dibatasi 300 detik dan tidak mengembalikan apa
     * pun bila habis waktu, jadi run dijalankan asinkron, dipantau, dibatalkan saat $batas atau $berhenti(), lalu
     * dataset tiap run dibaca. Platform diselang-seling dalam gelombang sebesar ews.sumber.konkurensi supaya satu
     * platform tidak menghabiskan seluruh waktu. Izin anggaran dan batas item sama dengan ambilSemua().
     *
     * @param  array<int, string>  $kata
     * @param  array<int, Platform>  $platforms
     * @param  callable(): bool  $berhenti
     * @param  callable(Platform, array): void  $terima  dipanggil begitu hasil satu run terbaca
     * @param  callable(): void|null  $selagiMenunggu  pekerjaan lain, sekali setelah gelombang pertama berjalan di layanan pengambilan data
     * @return array<string, array{berhasil: int, gagal: int, dilewati: int, galat: ?string, kode: ?int, ditolak: ?string}> per platform
     */
    public function ambilBerbatas(array $kata, array $platforms, CarbonInterface $sejak, int $perKata, CarbonInterface $batas, callable $berhenti, callable $terima, ?callable $selagiMenunggu = null): array
    {
        $stat = [];
        $perPlatform = [];
        foreach ($platforms as $platform) {
            $nama = $platform->value;
            $stat[$nama] = ['berhasil' => 0, 'gagal' => 0, 'dilewati' => 0, 'galat' => null, 'kode' => null, 'ditolak' => null,
                'dilewati_kuota' => 0, 'alasan_kuota' => null];
            try {
                $perPlatform[] = array_map(fn (array $run) => [$platform, $run],
                    $this->rencanaRun(array_values($kata), $platform, $sejak, JatahPlatform::untuk($nama, $perKata), null));
            } catch (\Throwable $galat) {
                $stat[$nama] = ['gagal' => 1, 'galat' => mb_substr($galat->getMessage(), 0, 200)] + $stat[$nama];
            }
        }
        $antrean = [];
        for ($i = 0; ($giliran = array_column($perPlatform, $i)) !== []; $i++) {
            array_push($antrean, ...$giliran);
        }

        $serentak = max(1, (int) config('ews.sumber.konkurensi', 5));
        $ditolak = null;
        $kuotaHabis = false;
        while ($antrean !== [] && $ditolak === null && ! $berhenti()
            && ($sisa = (int) now()->diffInSeconds($batas, false)) >= self::SISA_MIN_DETIK) {
            $siap = [];
            while ($antrean !== [] && count($siap) < $serentak) {
                [$platform, $run] = $antrean[0];
                try {
                    $siap[] = ['platform' => $platform] + $this->izinkanRun((string) config("services.apify.aktor.{$platform->value}"), $run, $platform, $sisa);
                    array_shift($antrean);
                } catch (PermitApifyDitolak $galat) {
                    // Sama dengan ambilSemua(): bila sudah ada run berizin, kirim dulu lalu coba lagi.
                    if ($siap === []) {
                        $ditolak = $galat->getMessage();
                        $kuotaHabis = $galat->getPrevious() instanceof JatahKreditHabis;
                        if ($kuotaHabis) {
                            $stat[$platform->value]['ditolak'] = $ditolak;
                        } else {
                            $stat[$platform->value]['gagal']++;
                            $stat[$platform->value]['galat'] = $ditolak;
                        }
                    }

                    break;
                }
            }
            $respons = $this->kirim($siap);

            $jalan = [];
            foreach ($siap as $i => $s) {
                $nama = $s['platform']->value;
                $r = $respons[$i];
                if ($r instanceof Response && $r->successful() && is_string($id = $r->json('data.id'))) {
                    $jalan[] = ['id' => $id, 'dataset' => (string) $r->json('data.defaultDatasetId'), 'status' => (string) $r->json('data.status'),
                        'platform' => $s['platform'], 'maks' => $s['permit']['maxItems'], 'token' => $s['token'], 'buku' => $s['permit']['buku'] ?? null];

                    continue;
                }
                // Cadangan run yang berjalan ditutup bacaRun(). Permintaan mulai yang ditolak (4xx) tidak membuat run;
                // tanpa jawaban yang jelas, run dianggap sempat berjalan penuh.
                ApifyBudget::selesai($s['permit']['buku'] ?? null, $r instanceof Response && $r->clientError() ? 0 : $s['permit']['maxItems']);
                $kode = $r instanceof Response ? $r->status() : 0;
                $stat[$nama]['gagal']++;
                $stat[$nama]['galat'] = $kode ? "Layanan pengambilan data menolak permintaan untuk {$nama} (HTTP {$kode})." : "Layanan pengambilan data tidak dapat dihubungi untuk {$nama}.";
                if (in_array($kode, [401, 403], true)) {
                    $stat[$nama]['kode'] = $kode;
                    $antrean = array_values(array_filter($antrean, fn (array $a) => $a[0] !== $s['platform']));
                }
            }

            $this->tungguRun($jalan, $sejak, $batas, $berhenti, $terima, $stat, $selagiMenunggu);
            $selagiMenunggu = null;
        }
        if ($selagiMenunggu !== null) {
            $selagiMenunggu();
        }

        foreach ($antrean as [$platform]) {
            $stat[$platform->value]['dilewati']++;
            if ($kuotaHabis) {
                $stat[$platform->value]['dilewati_kuota']++;
                $stat[$platform->value]['alasan_kuota'] = $ditolak;
            }
        }

        return $stat;
    }

    /** Pantau satu gelombang run sampai semuanya selesai dibaca. */
    private function tungguRun(array $jalan, CarbonInterface $sejak, CarbonInterface $batas, callable $berhenti, callable $terima, array &$stat, ?callable $selagiMenunggu): void
    {
        $dibatalkan = null;
        try {
            if ($selagiMenunggu !== null) {
                $selagiMenunggu();
            }
            while ($jalan !== []) {
                PenarikanSegera::denyut();
                if ($dibatalkan === null && ($berhenti() || now()->greaterThanOrEqualTo($batas))) {
                    $this->batalkanRun($jalan);
                    $dibatalkan = now();
                }
                $sisa = $dibatalkan === null ? max(0, (int) now()->diffInSeconds($batas, false)) : self::TUNGGU_DETIK;
                $respons = Http::pool(function (Pool $pool) use ($jalan, $sisa) {
                    foreach ($jalan as $i => $run) {
                        $pool->as("r{$i}")->withToken($run['token'])->acceptJson()->timeout(30)
                            ->get($this->urlRun($run['id']), ['waitForFinish' => min(self::TUNGGU_DETIK, $sisa)]);
                    }
                });
                $habisTenggang = $dibatalkan !== null && $dibatalkan->diffInSeconds(now()) >= self::TENGGANG_BATAL_DETIK;

                foreach ($jalan as $i => $run) {
                    $r = $respons["r{$i}"];
                    if ($r instanceof Response && $r->successful()) {
                        $jalan[$i]['status'] = $run['status'] = (string) $r->json('data.status');
                    }
                    if (! in_array($run['status'], self::STATUS_SELESAI, true) && ! $habisTenggang) {
                        continue;
                    }
                    unset($jalan[$i]);
                    $this->bacaRun($run, $sejak, $terima, $stat[$run['platform']->value]);
                }
                if ($jalan !== []) {
                    Sleep::for(1)->seconds();
                }
            }
        } finally {
            // Hanya tersisa bila ada galat di tengah jalan: run tidak boleh terus berjalan dan memakai kredit.
            $this->batalkanRun($jalan);
            foreach ($jalan as $run) {
                ApifyBudget::selesai($run['buku'] ?? null, $run['maks']);
            }
        }
    }

    /** Dataset dibaca juga untuk run yang dibatalkan atau kehabisan waktu: yang sudah terkumpul tetap dipakai. */
    private function bacaRun(array $run, CarbonInterface $sejak, callable $terima, array &$stat): void
    {
        $mentah = null;
        try {
            $items = array_slice($this->bacaDataset($run['dataset'], $run['platform'], $sejak, $mentah, $run['token']), 0, $run['maks']);
        } catch (\Throwable $galat) {
            $stat['gagal']++;
            $stat['galat'] = mb_substr($galat->getMessage(), 0, 200);

            return;
        } finally {
            // Dataset tidak terbaca: run dianggap sempat mengambil semua yang diizinkan.
            ApifyBudget::selesai($run['buku'] ?? null, $mentah ?? $run['maks']);
        }

        if ($run['status'] === 'SUCCEEDED' || $items !== []) {
            $stat['berhasil']++;
        } elseif ($run['status'] === 'FAILED') {
            $stat['gagal']++;
            $stat['galat'] = "Run pengambilan data untuk {$run['platform']->value} gagal.";
        } else {
            // Dihentikan sebelum ada hasil: bukan gangguan sumber, jadi tidak dihitung gagal.
            $stat['dilewati']++;
        }

        if ($items !== []) {
            $terima($run['platform'], $items);
        }
    }

    /**
     * Tutup cadangan izin satu run sinkron dari jawaban layanan pengambilan data. Jawaban yang berhasil memuat hasilnya. Run yang gagal,
     * kehabisan waktu, atau tidak terjawab bisa sudah ditagih sebagian, jadi dianggap sempat mengambil semua yang diizinkan.
     */
    private function tutup(array $permit, mixed $respons): void
    {
        ApifyBudget::selesai($permit['buku'] ?? null,
            $respons instanceof Response && $respons->successful() ? count((array) $respons->json()) : $permit['maxItems']);
    }

    private function batalkanRun(array $jalan): void
    {
        foreach ($jalan as $run) {
            try {
                Http::withToken($run['token'])->acceptJson()->timeout(15)->post($this->urlRun($run['id']).'/abort?gracefully=true');
            } catch (\Throwable $galat) {
                // Parameter timeout run tetap menghentikannya di sisi layanan pengambilan data.
                Log::warning('Run pengambilan data gagal dibatalkan: '.mb_substr($galat->getMessage(), 0, 120));
            }
        }
    }

    private function urlRun(string $id): string
    {
        return rtrim((string) config('services.apify.base_url'), '/').'/actor-runs/'.rawurlencode($id);
    }

    /** @return array<int, array{input: array, jumlah: int, kata: int}> */
    private function rencanaRun(array $kata, Platform $platform, CarbonInterface $sejak, ?int $perKata, ?CarbonInterface $akhir): array
    {
        $templat = config("services.apify.input.{$platform->value}");
        if (! is_array($templat)) {
            throw new RuntimeException("Input aktor pengambilan data untuk {$platform->value} belum dikonfigurasi di config/services.php.");
        }
        if ($akhir !== null && ! $this->mendukungRentangHistoris($platform)) {
            throw new RuntimeException("Aktor {$platform->value} tidak mendukung pencarian historis dengan rentang tanggal yang terverifikasi.");
        }

        $perKata = max(1, $perKata ?? $this->batasItemDiminta($templat));
        $batch = $akhir !== null ? $platform === Platform::X : $this->mendukungBatch($platform);
        $rencana = [];
        // Run berdaftar kata dipecah supaya tidak melewati batas biaya dan waktu satu run.
        $kataPerRun = $batch ? max(1, intdiv((int) config('ews.sumber.hasil_per_run', 500), $perKata)) : 1;
        foreach (array_chunk($kata, $kataPerRun) as $grup) {
            $jumlah = $perKata * count($grup);
            $input = $akhir !== null
                ? $this->inputHistoris($platform, $templat, $grup, $sejak, $akhir, $jumlah)
                : $this->isiTemplat($templat, $grup, $sejak);
            foreach (self::BATAS_INPUT as $kunci) {
                if (array_key_exists($kunci, $input)) {
                    $input[$kunci] = in_array($kunci, ['maxItemsPerKeyword', 'maxResultsPerQuery'], true) ? $perKata : $jumlah;
                }
            }
            // Aktor bertarif per halaman (Instagram): biaya ditentukan jumlah halaman, bukan jumlah item, jadi seluruh
            // isi halaman yang sudah dibayar dipakai dan tidak dipotong batas item per kata kunci.
            // Tahap sampling cukup satu halaman: Data Direct menagih halaman, bukan item.
            // Tahap yang meminta lebih banyak hasil tetap memakai konfigurasi sebagai plafon.
            if ($perKata === 1 && $platform === Platform::Instagram
                && str_replace('/', '~', (string) config('services.apify.aktor.instagram')) === self::AKTOR_CARI_INSTAGRAM
                && isset($input['pages'])) {
                $input['pages'] = 1;
            }
            $halaman = (int) ($input['pages'] ?? 0);
            if ($halaman > 0) {
                $jumlah = max($jumlah, $halaman * self::ITEM_PER_HALAMAN);
            }
            $rencana[] = ['input' => $input, 'jumlah' => $jumlah, 'kata' => count($grup), 'per_halaman' => $halaman > 0, 'dicari' => count($grup) === 1 ? $grup[0] : null];
        }

        return $rencana;
    }

    /**
     * Izin anggaran untuk satu run; ditolak berarti run ini dan sisanya tidak dijalankan.
     * $kecuali: key yang sudah ditolak untuk run ini. 'ulang' dipakai kirim() untuk meminta izin lagi dengan key berikutnya.
     */
    private function izinkanRun(string $aktor, array $run, Platform $platform, ?int $detikAsinkron = null, array $kecuali = []): array
    {
        try {
            $permit = app(ApifyBudget::class)->authorizeRun($platform->value, $aktor, $run['jumlah'], $run['kata'], $kecuali);
        } catch (RuntimeException $galat) {
            throw new PermitApifyDitolak($galat->getMessage(), 0, $galat);
        }
        if ($run['per_halaman'] ?? false) {
            // Batas biaya per run (maxTotalChargeUsd) tetap berlaku; hanya batas item yang mengikuti isi halaman.
            $permit['maxItems'] = $run['jumlah'];
        }
        [$url, $input] = $this->permintaan($aktor, $run['input'], $permit, $detikAsinkron);

        return ['url' => $url, 'input' => $input, 'permit' => $permit, 'token' => $permit['token'], 'kecuali' => $kecuali,
            'ulang' => fn (array $kecuali) => $this->izinkanRun($aktor, $run, $platform, $detikAsinkron, $kecuali)];
    }

    /**
     * Satu run apa adanya (tanpa pemetaan postingan), tetap lewat izin anggaran. Dipakai pantau live.
     *
     * @return array<int, array<string, mixed>>
     */
    public function runMentah(Platform $platform, string $aktor, array $input, int $jumlah): array
    {
        $siap = [$this->izinkanRun($aktor, ['input' => $input, 'jumlah' => $jumlah, 'kata' => $jumlah], $platform)];
        $respons = $this->kirim($siap)[0];
        $run = $siap[0];
        $this->tutup($run['permit'], $respons);
        if ($respons instanceof \Throwable || ! $respons->successful() || ! is_array($respons->json())) {
            throw new RuntimeException("Layanan pengambilan data tidak mengembalikan hasil untuk {$platform->value}.");
        }

        return array_values(array_filter(array_slice($respons->json(), 0, $run['permit']['maxItems']), 'is_array'));
    }

    /**
     * Kirim run; yang ditolak karena key atau akunnya (TokenApify::bisaDialihkan) dikirim lagi dengan key berikutnya sampai key habis.
     * Penolakan itu terjadi sebelum run dibuat, jadi cadangan lamanya ditutup tanpa biaya. $siap diperbarui: izin dan key yang
     * dibaca pemanggil sesudahnya adalah yang benar-benar dipakai.
     *
     * @return array<int, Response|\Throwable>
     */
    private function kirim(array &$siap): array
    {
        $respons = $this->kirimSekali($siap);
        $periksa = array_keys($siap);
        while ($periksa !== []) {
            $alih = [];
            foreach ($periksa as $i) {
                $r = $respons[$i];
                if (! $r instanceof Response || ! TokenApify::bisaDialihkan($r->status())) {
                    continue;
                }
                $token = $siap[$i]['token'];
                TokenApify::tolak($token, $r->status());
                $kecuali = [...$siap[$i]['kecuali'], $token];
                if (TokenApify::urutan($kecuali) === []) {
                    continue;
                }
                ApifyBudget::selesai($siap[$i]['permit']['buku'] ?? null, 0);
                try {
                    $siap[$i] = ($siap[$i]['ulang'])($kecuali) + $siap[$i];
                } catch (RuntimeException $galat) {
                    Log::warning('Key Apify ke-'.TokenApify::nomor($token)." ditolak (HTTP {$r->status()}) dan tidak ada key pengganti: ".mb_substr($galat->getMessage(), 0, 160));

                    continue;
                }
                Log::warning('Key Apify ke-'.TokenApify::nomor($token)." ditolak (HTTP {$r->status()}); dialihkan ke key ke-".TokenApify::nomor($siap[$i]['token']).'.');
                $alih[$i] = $siap[$i];
            }
            $periksa = array_keys($alih);
            foreach ($this->kirimSekali(array_values($alih)) as $n => $r) {
                $respons[$periksa[$n]] = $r;
            }
        }

        return $respons;
    }

    /**
     * Satu run: dengan ulang 429. Banyak run: paralel lewat Http::pool tanpa ulang (429 dihitung gagal, dicoba lagi
     * siklus berikutnya).
     *
     * @return array<int, Response|\Throwable>
     */
    private function kirimSekali(array $siap): array
    {
        $timeout = (int) config('services.apify.timeout', 120);
        if (count($siap) === 1) {
            $s = $siap[0];
            try {
                return [Http::withToken($s['token'])->asJson()->acceptJson()->timeout($timeout)
                    ->retry(3, fn (int $ke, \Throwable $galat) => $this->jedaUlangMs($ke, $galat),
                        fn (\Throwable $galat) => $galat instanceof RequestException && $galat->response->status() === 429, throw: false)
                    ->post($s['url'], $s['input'])];
            } catch (\Throwable $galat) {
                return [$galat];
            }
        }
        if ($siap === []) {
            return [];
        }

        $respons = Http::pool(function (Pool $pool) use ($siap, $timeout) {
            foreach ($siap as $i => $s) {
                $pool->as("r{$i}")->withToken($s['token'])->asJson()->acceptJson()->timeout($timeout)->post($s['url'], $s['input']);
            }
        });

        return array_map(fn (int $i) => $respons["r{$i}"], array_keys($siap));
    }

    /**
     * Beberapa run pantau tautan, bersamaan dalam gelombang ews.sumber.konkurensi.
     * Tiap hasil membawa `asal`: semua tautan yang disebut aktor, supaya bisa dicocokkan dengan tautan tersimpan.
     *
     * @param  array<int, array<int, string>>  $kelompok
     * @return array<int, array<int, array<string, mixed>>|\Throwable> per kelompok: hasil, atau galatnya
     */
    public function bukaTautanBanyak(Platform $platform, array $kelompok): array
    {
        $hasil = [];
        $serentak = max(1, (int) config('ews.sumber.konkurensi', 5));
        while ($kelompok !== []) {
            $siap = [];
            foreach ($kelompok as $i => $tautan) {
                try {
                    $siap[$i] = $this->runTautan($platform, $tautan);
                } catch (RuntimeException $galat) {
                    // Ditolak saat sudah ada run berizin: coba lagi di gelombang berikutnya.
                    if ($siap !== [] && $galat instanceof PermitApifyDitolak) {
                        break;
                    }
                    $hasil[$i] = $galat;
                }
                unset($kelompok[$i]);
                if (count($siap) >= $serentak) {
                    break;
                }
            }
            $urut = array_keys($siap);
            $siap = array_values($siap);
            $respons = $this->kirim($siap);
            [$siap, $respons] = [array_combine($urut, $siap), array_combine($urut, $respons)];

            foreach ($siap as $i => $run) {
                $this->tutup($run['permit'], $respons[$i]);
                $hasil[$i] = $this->petakanTautan($platform, $respons[$i], $run['permit']);
            }
        }

        return $hasil;
    }

    private function runTautan(Platform $platform, array $tautan): array
    {
        $jumlah = count($tautan);
        $url = array_map(fn (string $t) => ['url' => $t], $tautan);
        [$aktor, $input] = match ($platform) {
            Platform::X => ['apisamurai~x-twitter-scraper', ['tweetUrls' => $tautan, 'maxItems' => $jumlah]],
            Platform::Instagram => ['instagram-data-api~instagram-scraper', ['directUrls' => $tautan, 'resultsType' => 'posts', 'resultsLimit' => 1]],
            Platform::TikTok => ['clockworks~tiktok-video-scraper', ['postURLs' => $tautan, 'resultsPerPage' => 1, 'shouldDownloadVideos' => false, 'shouldDownloadCovers' => false]],
            Platform::Facebook => ['apify~facebook-posts-scraper', ['startUrls' => $url, 'resultsLimit' => 1]],
            Platform::YouTube => ['streamers~youtube-scraper', ['startUrls' => $url, 'maxResults' => $jumlah]],
            Platform::Threads => ['logical_scrapers~threads-post-scraper', ['startUrls' => $url, 'includeReplies' => false]],
            default => throw new RuntimeException("Pantau lewat tautan belum didukung untuk {$platform->value}."),
        };

        return $this->izinkanRun($aktor, ['input' => $input, 'jumlah' => $jumlah, 'kata' => $jumlah], $platform);
    }

    private function petakanTautan(Platform $platform, mixed $respons, array $permit): array|\Throwable
    {
        if ($respons instanceof \Throwable) {
            return new RuntimeException('Layanan pengambilan data tidak dapat dihubungi untuk '.$platform->value.'.');
        }
        if (! $respons->successful() || ! is_array($respons->json())) {
            return new RuntimeException("Layanan pengambilan data menolak permintaan untuk {$platform->value} (HTTP {$respons->status()}).", $respons->status());
        }

        $hasil = [];
        foreach (array_slice($respons->json(), 0, $permit['maxItems']) as $baris) {
            if (! is_array($baris)) {
                continue;
            }
            // Aktor Threads membungkus postingannya di kunci "thread".
            $baris = is_array($baris['thread'] ?? null) ? $baris['thread'] + $baris : $baris;
            // Postingan yang dipantau boleh sudah beberapa hari, jadi batas tanggalnya longgar.
            $petaan = $this->petakan($baris, Carbon::now()->subDays(30), $platform);
            if ($petaan !== null) {
                $petaan['asal'] = array_values(array_filter(array_map(
                    fn (string $kunci) => data_get($baris, $kunci),
                    ['url', 'webVideoUrl', 'facebookUrl', 'inputUrl', 'input', '_input', 'submittedVideoUrl'],
                ), 'is_string'));
                $hasil[] = $petaan;
            }
        }

        return $hasil;
    }

    /**
     * Postingan terbaru beberapa akun Instagram resmi (Polda mana pun, atau akun pusat) dalam satu run: $perAkun postingan
     * per akun, 2 hari terakhir. Akun yang diambil tiap siklus digilir GiliranPlatform::akunInstagram().
     *
     * @param  list<string>  $handles
     */
    public function instagramAkunResmi(array $handles, CarbonInterface $sejak, int $perAkun = 2): array
    {
        $handles = array_values(array_filter($handles, fn ($h) => is_string($h) && preg_match('/\A[a-zA-Z0-9_.]+\z/', $h)));
        if ($handles === []) {
            throw new RuntimeException('Akun Instagram resmi untuk pengambilan rutin belum dikonfigurasi.');
        }

        return $this->jalankanAktor('instagram-data-api~instagram-scraper', [
            'directUrls' => array_map(fn (string $h) => "https://www.instagram.com/{$h}/", $handles),
            'resultsType' => 'posts',
            'resultsLimit' => $perAkun,
            'onlyPostsNewerThan' => '2 days',
        ], Platform::Instagram, $sejak, itemDiminta: count($handles) * $perAkun);
    }

    /** $itemDiminta: jumlah item seluruh run bila batas di input berlaku per URL (banyak akun dalam satu run). */
    private function jalankanAktor(string $aktor, array $input, Platform $platform, CarbonInterface $sejak, ?CarbonInterface $sampai = null, ?int $itemDiminta = null): array
    {
        $izin = function (array $kecuali) use (&$izin, $aktor, $input, $platform, $itemDiminta): array {
            $permit = app(ApifyBudget::class)->authorizeRun($platform->value, $aktor, $itemDiminta ?? $this->batasItemDiminta($input), 1, $kecuali);
            if ((int) ($input['pages'] ?? 0) > 0) {
                // Bertarif per halaman: lihat rencanaRun().
                $permit['maxItems'] = max($permit['maxItems'], (int) $input['pages'] * self::ITEM_PER_HALAMAN);
            }
            [$url, $isi] = $this->permintaan($aktor, $input, $permit);

            return ['url' => $url, 'input' => $isi, 'permit' => $permit, 'token' => $permit['token'], 'kecuali' => $kecuali, 'ulang' => $izin];
        };
        $siap = [$izin([])];
        $respons = $this->kirim($siap)[0];
        $permit = $siap[0]['permit'];
        $this->tutup($permit, $respons);
        if ($respons instanceof \Throwable) {
            throw $respons;
        }

        return $this->hasilRespons($respons, $platform, $sejak, $sampai, $permit);
    }

    /** Dataset hanya terbaca oleh akun yang membuatnya: cari key yang bisa membukanya. */
    private function tokenDataset(string $id): string
    {
        $tokens = TokenApify::urutan();
        if (count($tokens) > 1) {
            foreach ($tokens as $token) {
                $respons = rescue(fn () => Http::withToken($token)->acceptJson()->timeout(30)
                    ->get(rtrim((string) config('services.apify.base_url'), '/').'/datasets/'.rawurlencode($id)), null, false);
                if ($respons?->successful()) {
                    return $token;
                }
            }
        }

        return TokenApify::utama();
    }

    /**
     * URL run (dengan batas izin) dan input yang batas itemnya sudah dipotong izin. $detikAsinkron terisi: run
     * asinkron dengan batas waktu sekian detik. @return array{0: string, 1: array}
     */
    private function permintaan(string $aktor, array $input, array $permit, ?int $detikAsinkron = null): array
    {
        $this->aturBatasItem($input, $permit['maxItems']);
        if (str_replace('/', '~', $aktor) === self::AKTOR_CARI_INSTAGRAM) {
            // Skema Data Direct hanya menerima query dan pages. Pencarian @handle/#tag
            // tidak boleh dimulai dengan @/#; kata asli tetap dipakai untuk pemetaan.
            if (isset($input['query']) && is_string($input['query'])) {
                $input['query'] = trim(ltrim(trim($input['query']), '@#'));
            }
            unset($input['maxItems']);
            // Aktor ditagih per halaman. Kurangi kedalaman bila izin run tidak cukup
            // untuk semua halaman; maxTotalChargeUsd dan buku kredit tidak diubah.
            $halamanTerjangkau = (int) floor(((float) $permit['maxTotalChargeUsd'] + 1.0e-9) / self::USD_PER_HALAMAN_INSTAGRAM);
            $input['pages'] = min(max(1, (int) ($input['pages'] ?? 1)), 20, max(1, $halamanTerjangkau));
        }
        $timeout = (int) config('services.apify.timeout', 120);
        $url = rtrim((string) config('services.apify.base_url'), '/')
            .'/acts/'.rawurlencode($aktor).($detikAsinkron === null ? '/run-sync-get-dataset-items' : '/runs')
            .'?'.http_build_query(['maxItems' => $permit['maxItems'], 'maxTotalChargeUsd' => $permit['maxTotalChargeUsd'], 'timeout' => $detikAsinkron ?? max(1, $timeout - 5)]);

        return [$url, $input];
    }

    private function hasilRespons(Response $respons, Platform $platform, CarbonInterface $sejak, ?CarbonInterface $sampai, array $permit): array
    {
        if (! $respons->successful()) {
            // Tipe dan pesan galat dari layanan pengambilan data (bukan token atau input) disertakan supaya penyebab HTTP 400 terlihat di log.
            $sebab = trim((string) $respons->json('error.type').' '.(string) $respons->json('error.message'));
            $sebab = $sebab === '' ? '' : ': '.mb_substr(preg_replace('/\s+/', ' ', $sebab), 0, 160);

            throw new RuntimeException("Layanan pengambilan data menolak permintaan untuk {$platform->value} (HTTP {$respons->status()}{$sebab}).", $respons->status());
        }

        return array_slice($this->petakanDaftar($respons->json(), $platform, $sejak, $sampai), 0, $permit['maxItems']);
    }

    /** Ikuti Retry-After (maksimal 30 detik); tanpa header, 1 detik lalu 2 detik ditambah jitter. */
    private function jedaUlangMs(int $ke, \Throwable $galat): int
    {
        $detik = $galat instanceof RequestException ? $galat->response->header('Retry-After') : '';

        return is_numeric($detik) ? (int) min(30, max(0, (float) $detik)) * 1000 : 1000 * 2 ** ($ke - 1) + random_int(0, 500);
    }

    private function batasItemDiminta(array $input): int
    {
        foreach (self::BATAS_INPUT as $kunci) {
            if (isset($input[$kunci]) && is_numeric($input[$kunci])) {
                return max(1, (int) $input[$kunci]);
            }
        }

        return 20;
    }

    private function aturBatasItem(array &$input, int $batas): void
    {
        $adaBatas = false;
        foreach (self::BATAS_INPUT as $kunci) {
            if (array_key_exists($kunci, $input)) {
                $input[$kunci] = min(max(1, (int) $input[$kunci]), $batas);
                $adaBatas = true;
            }
        }

        if (! $adaBatas) {
            $input['maxItems'] = $batas;
        }
    }

    /** $mentah diisi jumlah baris dataset sebelum disaring: itulah yang ditagih layanan pengambilan data. */
    /** Waktu dataset dibuat = waktu run pengambilan aslinya. null bila tidak terbaca (impor tetap jalan). */
    public function waktuDataset(string $id): ?Carbon
    {
        try {
            $waktu = Http::withToken($this->tokenDataset($id))->acceptJson()->timeout(30)
                ->get(rtrim((string) config('services.apify.base_url'), '/').'/datasets/'.rawurlencode($id))->json('data.createdAt');

            return is_string($waktu) ? Carbon::parse($waktu)->utc() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function bacaDataset(string $id, Platform $platform, CarbonInterface $sejak, ?int &$mentah = null, ?string $token = null): array
    {
        $token ??= $this->tokenDataset($id);
        $url = rtrim((string) config('services.apify.base_url'), '/').'/datasets/'.rawurlencode($id).'/items';
        $hasil = [];
        $offset = 0;
        do {
            $respons = Http::withToken($token)->acceptJson()->timeout((int) config('services.apify.timeout', 120))
                ->get($url, ['offset' => $offset, 'limit' => 100]);
            if (! $respons->successful()) {
                throw new RuntimeException("Dataset pengambilan data gagal dibaca (HTTP {$respons->status()}).");
            }
            $baris = $respons->json();
            $hasil = array_merge($hasil, $this->petakanDaftar($baris, $platform, $sejak));
            $jumlah = count($baris);
            $offset += $jumlah;
            $total = (int) $respons->header('x-apify-pagination-total');
        } while ($jumlah > 0 && $offset < $total);
        $mentah = $offset;

        return $hasil;
    }

    private function petakanDaftar(mixed $baris, Platform $platform, CarbonInterface $sejak, ?CarbonInterface $sampai = null): array
    {
        if (! is_array($baris) || ! array_is_list($baris)) {
            throw new RuntimeException("Respons pengambilan data untuk {$platform->value} bukan daftar item.");
        }

        $hasil = [];

        foreach ($baris as $item) {
            if (! is_array($item)) {
                continue;
            }

            $petaan = $this->petakan($item, $sejak, $platform, $sampai);

            if ($petaan !== null) {
                $hasil[] = $petaan;
            }
        }

        return $hasil;
    }

    /**
     * @return array{tautan: string, akun: ?string, teks: string, impresi: int, engagement: int, diambil_pada: CarbonInterface, akun_resmi: bool, jenis: string}|null
     */
    private function petakan(array $item, CarbonInterface $sejak, Platform $platform, ?CarbonInterface $sampai = null): ?array
    {
        // Aktor kadang mengembalikan item galat (misalnya halaman gagal dimuat). Jangan dicatat sebagai konten.
        if (($item['type'] ?? null) === 'SUMMARY') {
            return null;
        }

        if (isset($item['error']) && $item['error'] !== null && $item['error'] !== '') {
            Log::warning('Item galat dari aktor pengambilan data dilewati: '.mb_substr((string) $item['error'], 0, 120));

            return null;
        }

        $tautan = $this->teks($item, self::KANDIDAT['tautan']);
        if ($tautan === null && $platform === Platform::TikTok) {
            $tautan = $this->teks($item, ['videoUrl']) ?? $this->tautanTiktok($item, $platform);
        }

        if ($tautan === null) {
            return null;
        }

        $instagram = $platform === Platform::Instagram;
        // Aktor pencarian Instagram memberi date tanpa zona dalam UTC (bukan WIB seperti anggapan waktu()).
        $diambil = $this->waktu($instagram && preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', (string) ($item['date'] ?? ''))
            ? ['date' => $item['date'].' UTC'] + $item : $item);

        if ($sampai !== null && $diambil === null) {
            return null;
        }

        if ($diambil !== null && ($diambil->lt($sejak) || ($sampai !== null && $diambil->gt($sampai)))) {
            return null;
        }

        // Facebook: nama profil bisa milik orang pribadi, jadi akun tidak dicatat untuk platform ini.
        // Aktor pencarian Instagram: caption ada di snippet (title hanya "@akun on Instagram") dan handle di author
        // (author_name adalah nama tampilan). Tanpa ini teks tidak pernah cocok kata kunci dan semua item dibuang.
        $akun = $platform === Platform::Facebook ? null : (($instagram ? $this->teks($item, ['author']) : null) ?? $this->handle($item));
        $teks = $this->teks($item, $instagram ? ['snippet', ...self::KANDIDAT['teks']] : self::KANDIDAT['teks']) ?? '';

        $suka = $this->angkaNullable($item, self::KANDIDAT['suka']);
        $komentar = $this->angkaNullable($item, self::KANDIDAT['komentar']);
        $repost = $this->angkaNullable($item, self::KANDIDAT['bagi']);
        // Total reaksi Facebook dihitung sebagai suka bila aktor tidak memberi field suka.
        $sukaTotal = $suka ?? $this->angkaNullable($item, ['reactionsCount']);
        $engagementTersedia = $sukaTotal !== null || $komentar !== null || $repost !== null;

        $hasil = [
            'tautan' => $tautan,
            'akun' => $akun,
            'teks' => $teks,
            'impresi' => $this->angka($item, self::KANDIDAT['impresi']),
            'impresi_tersedia' => $this->angkaNullable($item, self::KANDIDAT['impresi']) !== null,
            // Memakai daftar field yang sama dengan suka/komentar/repost agar total sama dengan rinciannya.
            'engagement' => ($sukaTotal ?? 0) + ($komentar ?? 0) + ($repost ?? 0),
            // IngestKonten tidak menimpa engagement tersimpan bila item baru tidak membawa angka apa pun.
            'engagement_tersedia' => $engagementTersedia,
            'suka' => $suka,
            'gambar' => $this->gambar($item),
            'komentar' => $komentar,
            'repost' => $repost,
            'diambil_pada' => $diambil ?? Carbon::now(),
            'akun_resmi' => $this->akunResmiTerdeteksi($akun, $teks),
            'akun_resmi_satuan' => $this->satuanAkunResmi($akun, $teks),
            // Diunggah oleh akun resmi itu sendiri (bukan sekadar menyebutnya): bukan suara warga.
            // Nama tampilan ikut dinilai: akun pribadi pejabat ("M.A.S | Kapolres X") handle-nya tidak memuat nama satuan.
            'penulis_instansi' => $this->penulisInstansi($akun ?? $this->handle($item)) || $this->penulisInstansi($this->teks($item, self::NAMA_TAMPILAN)),
            // Hasil pencarian kata kunci dicatat sebagai tag. IngestKonten mengubahnya menjadi "langsung" bila akun resmi.
            'jenis' => 'tag',
        ];

        if ($platform === Platform::YouTube && ($judul = $this->teks($item, ['title'])) !== null) {
            $hasil['judul'] = $judul;
        }

        return $hasil;
    }

    /**
     * TikTok tidak selalu memberi url postingan. Bentuk standarnya dibangun dari handle dan id video.
     */
    private function tautanTiktok(array $item, Platform $platform): ?string
    {
        $handle = $this->teks($item, ['author.uniqueId']);
        $id = $this->teks($item, ['id']);

        if ($platform !== Platform::TikTok || $handle === null || $id === null) {
            return null;
        }

        return 'https://www.tiktok.com/@'.ltrim($handle, '@').'/video/'.$id;
    }

    private function handle(array $item): ?string
    {
        $handle = $this->teks($item, self::KANDIDAT['akun']);

        if ($handle === null) {
            return null;
        }

        $handle = ltrim($handle, '@');

        return $handle === '' ? null : $handle;
    }

    /**
     * @return array<int, string>
     */
    /**
     * Akun resmi terdeteksi bila penulisnya akun resmi, atau teks menyebut akun resmi dengan @handle.
     */
    /** Query @handle dinormalisasi untuk Data Direct; jangan menganggap setiap hasil pencarian sebagai mention. */
    private function saringMentionInstagram(array $items, string $aktor, ?string $kata): array
    {
        if (str_replace('/', '~', $aktor) !== self::AKTOR_CARI_INSTAGRAM || ! str_starts_with((string) $kata, '@')) {
            return $items;
        }

        $handle = mb_strtolower(ltrim((string) $kata, '@'));
        if ($handle === '') {
            return [];
        }

        return array_values(array_filter($items, fn (array $item) => $this->menyebut(mb_strtolower((string) ($item['teks'] ?? '')), $handle)));
    }

    private function akunResmiTerdeteksi(?string $akun, string $teks): bool
    {
        $daftar = $this->akunResmi();

        if ($akun !== null && in_array(mb_strtolower($akun), $daftar, true)) {
            return true;
        }

        $teksKecil = mb_strtolower($teks);

        foreach ($daftar as $handle) {
            if ($handle !== '' && $this->menyebut($teksKecil, $handle)) {
                return true;
            }
        }

        return false;
    }

    /** "@handle" utuh: titik penutup kalimat boleh, tetapi "@polres.serang.kota" bukan "@polres.serang". */
    /**
     * Penulisnya akun instansi kepolisian: ada di daftar akun resmi, atau namanya memuat Polda, Polres, Polsek, atau
     * Humas Polri (akun di luar daftar dan halaman Facebook, yang hanya memberi nama tampilan). Nama Facebook dipakai
     * untuk penilaian ini saja dan tetap tidak disimpan.
     */
    public function penulisInstansi(?string $penulis): bool
    {
        return $penulis !== null && (in_array(mb_strtolower(ltrim($penulis, '@')), $this->akunResmi(), true)
            || preg_match('/pol(?:da|res|sek)|(?:bid|div)[\s._-]*humas|humas[\s._-]*pol/i', $penulis) === 1);
    }

    private function menyebut(string $teksKecil, string $handle): bool
    {
        return preg_match('/@'.preg_quote($handle, '/').'(?!\.?[\p{L}\p{N}_])/u', $teksKecil) === 1;
    }

    /**
     * Nama satuan pemilik akun resmi yang terdeteksi (penulis atau @handle di teks). Null bila tidak ada.
     */
    public function satuanAkunResmi(?string $akun, string $teks): ?string
    {
        $peta = $this->petaAkunKeSatuan();

        if ($akun !== null && isset($peta[mb_strtolower($akun)])) {
            return $peta[mb_strtolower($akun)];
        }

        $teksKecil = mb_strtolower($teks);

        foreach ($peta as $handle => $nama) {
            if ($this->menyebut($teksKecil, $handle)) {
                return $nama;
            }
        }

        return null;
    }

    /** Nama satuan pemilik handle akun resmi (tanpa @, huruf besar-kecil bebas); null bila bukan akun resmi. */
    public function satuanUntukHandle(?string $handle): ?string
    {
        return $handle === null ? null : ($this->petaAkunKeSatuan()[mb_strtolower(ltrim(trim($handle), '@'))] ?? null);
    }

    /**
     * Handle akun resmi ke nama satuan, dari Master data (AkunResmi).
     *
     * @return array<string, string>
     */
    private function petaAkunKeSatuan(): array
    {
        if ($this->peta !== null) {
            return $this->peta;
        }

        $peta = [];

        foreach (\App\Services\Ingesti\AkunResmi::satuan() as $satuan) {
            foreach ((array) ($satuan['akun'] ?? []) as $handle) {
                $peta[mb_strtolower((string) $handle)] = (string) $satuan['nama'];
            }
        }

        return $this->peta = $peta;
    }

    /**
     * Akun resmi dari Master data (AkunResmi, termasuk akun Mabes) ditambah daftar config/.env, supaya akun yang ditambah di Master data ikut ditandai resmi.
     * shortcut: akun yang dihapus dari Master data tetap resmi selama masih ada di config/akun_resmi.php; pindahkan sumbernya ke Master data saja bila itu perlu.
     */
    private function akunResmi(): array
    {
        return $this->akunResmi ??= array_values(array_unique(array_filter(array_map(
            fn ($akun) => is_string($akun) ? mb_strtolower(ltrim(trim($akun), '@')) : '',
            // strval: PHP mengubah kunci larik berupa angka menjadi int, padahal handle bisa angka saja.
            [...(array) config('services.apify.akun_resmi', []), ...array_map('strval', array_keys($this->petaAkunKeSatuan())), ...array_merge([], ...array_values(\App\Services\Ingesti\AkunResmi::pusat()))],
        ))));
    }

    /**
     * @param  array<int, string>  $kandidat
     */
    /** Hanya URL https yang dipakai sebagai gambar; skema lain (data:, javascript:, http) dibuang. */
    private function gambar(array $item): ?string
    {
        $url = $this->teks($item, self::KANDIDAT['gambar']);

        return $url !== null && strlen($url) <= 2048 && str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private function teks(array $item, array $kandidat): ?string
    {
        foreach ($kandidat as $kunci) {
            $nilai = data_get($item, $kunci);

            if (is_string($nilai) && trim($nilai) !== '') {
                return trim($nilai);
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $kandidat
     */
    private function angka(array $item, array $kandidat): int
    {
        foreach ($kandidat as $kunci) {
            $nilai = data_get($item, $kunci);

            if (is_numeric($nilai)) {
                return (int) $nilai;
            }
        }

        return 0;
    }

    /**
     * Return null when no candidate field is present; a reported zero remains a real zero.
     * @param  array<int, string>  $kandidat
     */
    private function angkaNullable(array $item, array $kandidat): ?int
    {
        foreach ($kandidat as $kunci) {
            $nilai = data_get($item, $kunci);

            if (is_numeric($nilai)) {
                return max(0, (int) $nilai);
            }
        }

        return null;
    }

    // Waktu lebih dari 5 menit di depan (jam aktor melenceng) dipotong ke sekarang agar tidak tampil sebagai "nanti".
    private function tidakDiMasaDepan(CarbonInterface $waktu): CarbonInterface
    {
        // utc(): kolom disimpan tanpa zona, jadi offset (mis. +07:00) harus dikonversi dulu.
        return $waktu->gt(Carbon::now()->addMinutes(5)) ? Carbon::now() : $waktu->copy()->utc();
    }

    private function waktu(array $item): ?CarbonInterface
    {
        foreach (self::KANDIDAT['waktu'] as $kunci) {
            $nilai = data_get($item, $kunci);

            if ($nilai === null || $nilai === '') {
                continue;
            }

            try {
                if (is_numeric($nilai)) {
                    // Angka di atas 1e11 dianggap milidetik (format Facebook dan sejenisnya).
                    $detik = (float) $nilai > 1e11 ? (int) ((float) $nilai / 1000) : (int) $nilai;

                    return $this->tidakDiMasaDepan(Carbon::createFromTimestamp($detik));
                }

                if (is_string($nilai)) {
                    // Teks tanpa zona/offset berasal dari waktu lokal Indonesia, bukan UTC (zona aplikasi).
                    $zona = preg_match('/(Z|[+-]\d{2}:?\d{2}|\b(UTC|GMT|[A-Z]{3,4}))\s*$/', trim($nilai)) ? null : 'Asia/Jakarta';

                    return $this->tidakDiMasaDepan(Carbon::parse($nilai, $zona));
                }
            } catch (\Exception) {
                continue;
            }
        }

        // shortcut: teks relatif seperti "3 jam yang lalu" tidak diurai (jatuh ke now()); tambahkan bila aktor memakainya.
        return null;
    }

    /**
     * Ganti placeholder kata kunci dan tanggal di seluruh nilai templat input. Elemen daftar "{kata}" atau
     * "{kata_daftar}" diperluas menjadi seluruh kata kunci; "{kata}" di string biasa memakai kata kunci pertama.
     *
     * @param  array<mixed>  $templat
     * @param  array<int, string>  $kata
     * @return array<mixed>
     */
    private function isiTemplat(array $templat, array $kata, CarbonInterface $sejak): array
    {
        $hasil = [];
        $daftar = array_is_list($templat);
        foreach ($templat as $kunci => $nilai) {
            if ($daftar && in_array($nilai, ['{kata}', '{kata_daftar}'], true)) {
                array_push($hasil, ...$kata);
            } elseif (is_array($nilai)) {
                $hasil[$kunci] = $this->isiTemplat($nilai, $kata, $sejak);
            } else {
                $hasil[$kunci] = is_string($nilai) ? strtr($nilai, ['{kata}' => $kata[0], '{sejak}' => $sejak->toDateString()]) : $nilai;
            }
        }

        return $hasil;
    }
}
