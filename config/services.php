<?php

return [

    'ai' => ['encryption_key' => env('POLISI_AI_ENCRYPTION_KEY')],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pengambilan data (sumber konten, A2 nomor 13)
    |--------------------------------------------------------------------------
    |
    | Token hanya dibaca dari .env dan tidak pernah ditulis ke konfigurasi kode.
    | ID default adalah nama Actor publik dan bisa diganti melalui .env.
    |
    | ID dan input default dipilih dari skema API Actor saat ini. Semuanya bisa diganti melalui
    | .env; adapter masih hanya aktif bila EWS_SUMBER_DRIVER=apify dan minimal satu API key tersedia.
    |
    */

    'apify' => [
        // Semua API key Apify dari APIFY_TOKEN, dipisah koma, tanpa batas jumlah. Dipakai menurut urutannya.
        'tokens' => array_values(array_unique(preg_split('/[\s,;]+/', (string) env('APIFY_TOKEN'), -1, PREG_SPLIT_NO_EMPTY))),
        'base_url' => 'https://api.apify.com/v2',
        // Batch satu run untuk banyak kata kunci bisa lebih dari 2 menit; 120 detik membuat TikTok gagal.
        'timeout' => 300,

        // Satu batas biaya untuk seluruh Actor dan platform di akun pengambilan data ini.
        // Kurs dibulatkan konservatif; batas akun pengambilan data harus sama atau lebih rendah dari batas aplikasi.
        'budget' => [
            'monthly_idr' => (int) env('APIFY_BUDGET_MONTHLY_IDR', 2000000),
            'idr_per_usd' => (float) env('APIFY_BUDGET_IDR_PER_USD', 20000),
            // Keputusan 3 Des 2026: 5 dolar per hari untuk pengambilan terjadwal, pantau viral, dan komentar; Scrap Now di luarnya.
            'daily_usd' => (float) env('APIFY_BUDGET_DAILY_USD', 5.0),
            'run_cap_usd' => (float) env('APIFY_BUDGET_RUN_CAP_USD', 1.0),
            'max_items' => (int) env('APIFY_BUDGET_MAX_ITEMS', 10),
        ],

        // Harga per hasil (USD) tiap Actor di config 'aktor', dari halaman harga penyedia Desember 2026. Instagram ditagih
        // $0,006 per permintaan yang memuat ±10 postingan, jadi dihitung per postingan. Dipakai Master Data > Platform.
        'harga_per_hasil_usd' => [
            'tiktok' => 0.002, 'instagram' => 0.0006, 'facebook' => 0.005, 'youtube' => 0.0009,
            'x' => 0.00025, 'threads' => 0.0015, 'media_online' => 0.00199,
        ],

        'aktor' => [
            'tiktok' => env('APIFY_ACTOR_TIKTOK') ?: 'coregent~tiktok-keyword-search-scraper',
            'instagram' => env('APIFY_ACTOR_INSTAGRAM') ?: 'data_direct~instagram-posts-scraper',
            'facebook' => env('APIFY_ACTOR_FACEBOOK') ?: 'scraper_one~facebook-posts-search',
            'threads' => env('APIFY_ACTOR_THREADS') ?: 'agenttoolworks~threads-scraper',
            'x' => env('APIFY_ACTOR_X') ?: 'apisamurai~x-twitter-scraper',
            'youtube' => env('APIFY_ACTOR_YOUTUBE') ?: 'wulfcare~youtube-scraper',
            'media_online' => env('APIFY_ACTOR_MEDIA_ONLINE') ?: 'fastdataapi~google-news-scraper',
        ],

        'input' => [
            'tiktok' => (env('APIFY_ACTOR_TIKTOK') ?: 'coregent~tiktok-keyword-search-scraper') === 'coregent~tiktok-keyword-search-scraper'
                ? ['keywords' => ['{kata}'], 'maxItemsPerKeyword' => 10, 'maxTotalResults' => 10, 'sort' => 'latest', 'datePosted' => 'last7Days', 'region' => 'ID']
                : ['mode' => 'SEARCH_VIDEOS', 'searchQueries' => ['{kata}'], 'maxResults' => 10, 'sortBy' => 'date', 'publishedAfter' => '{sejak}'],
            // Halaman per kata kunci, $0,006 per halaman (sekitar 8-10 postingan, dipakai seluruhnya). Bawaan tiga halaman
            // (keputusan 3 Des 2026: Instagram setara X dan Facebook): untuk 12 kata kunci tiap jam sekitar $155 per bulan,
            // satu halaman sekitar $52. Aktor ini tidak punya urutan "terbaru", jadi jumlah hanya bisa dinaikkan lewat halaman.
            'instagram' => ['query' => '{kata}', 'pages' => (int) env('APIFY_INSTAGRAM_HALAMAN', 3)],
            // Aktor scraper_one memakai resultsCount (bukan maxResults) untuk batas hasil.
            'facebook' => ['query' => '{kata}', 'resultsCount' => 10, 'searchType' => 'latest', 'startDate' => '{sejak}'],
            'threads' => (env('APIFY_ACTOR_THREADS') ?: 'agenttoolworks~threads-scraper') === 'agenttoolworks~threads-scraper'
                ? ['searchQueries' => ['{kata}'], 'maxItems' => 10]
                : ['scrapeType' => 'search', 'searchQueries' => ['{kata}'], 'maxResults' => 10],
            // APIFY_INPUT_X accepts JSON to support a different X actor without code changes.
            'x' => json_decode((string) env('APIFY_INPUT_X', ''), true)
                ?: ((env('APIFY_ACTOR_X') ?: 'apisamurai~x-twitter-scraper') === 'apisamurai~x-twitter-scraper'
                    // X menandai bahasa Indonesia sebagai "in" (diuji: "id" mengembalikan nol tweet). Tanpa filter ini
                    // kata seperti "sabu" ("semua" dalam bahasa Odia) menarik tweet luar negeri.
                    ? ['searchTerms' => ['{kata}'], 'maxItems' => 20, 'language' => 'in', 'startDate' => '{sejak}']
                    : ['searchTerms' => ['{kata}'], 'maxItems' => 20, 'sort' => 'Latest']),
            // Tanpa urutan dan batas tanggal, YouTube mengembalikan video paling relevan yang kebanyakan sudah lama,
            // lalu terbuang oleh jendela pengambilan. Nilai mengikuti skema Actor (sortingOrder, dateFilter, oldestPostDate).
            'youtube' => ['searchQueries' => ['{kata}'], 'maxResults' => 10, 'sortingOrder' => 'date', 'dateFilter' => 'week', 'oldestPostDate' => '{sejak}'],
            // The live Actor schema uses country and language names.
            // Resolves publisher URLs so each result can link to its original article.
            'media_online' => ['query' => '{kata}', 'maxItems' => 10, 'gl' => 'Indonesia', 'hl' => 'Indonesian', 'time_period' => 'last_day', 'resolveArticles' => true, 'embedThumbnails' => false],
        ],

        // Handle akun resmi Polda/Polres, dipisah koma. Akun di daftar ini ditandai akun_resmi = true.
        // Akun resmi Polda dan Polres (config/akun_resmi.php) ditambah APIFY_AKUN_RESMI dari .env bila ada.
        'akun_resmi' => array_values(array_unique(array_merge(
            (require __DIR__.'/akun_resmi.php')['handles'] ?? [],
            (require __DIR__.'/akun_resmi.php')['pusat']['instagram'] ?? [],
            array_filter(array_map('trim', explode(',', (string) env('APIFY_AKUN_RESMI', '')))),
        ))),
    ],

    // Pemicu workflow Scrap Now (boleh kosong). Token fine-grained dengan izin Actions: write pada repo ini saja.
    'github' => [
        'dispatch_token' => env('GITHUB_DISPATCH_TOKEN'),
        'repo' => env('GITHUB_REPO'),
        'ref' => env('GITHUB_REF_PEMICU', 'main'),
    ],

    // Pemicu terjadwal dari luar (mis. cron-job.org) untuk POST /api/cron/ingest. Kosong berarti nonaktif.
    'cron' => [
        'secret' => env('POLISI_CRON_SECRET'),
    ],

    // Nomor WA pimpinan untuk tombol "Kirim ringkasan" (mis. Pak Arika). Kosong berarti tombolnya tidak tampil.
    'wa_pimpinan' => [
        'nomor' => env('SAS_WA_PIMPINAN_NOMOR'),
    ],

    // Google News RSS (media_online). Hanya judul, cuplikan, dan tautan; isi artikel tidak diambil.
    'google_news' => [
        'timeout' => 30,
        'user_agent' => 'Polisi-EWS/1.0',
    ],

    // RSS terbuka media nasional, dibaca langsung (ews.sumber.rss_situs). Diuji dari server produksi 17 Des 2026: semua 200.
    // Kompas, Tribun, Liputan6, Suara, Merdeka, Jawa Pos, IDN Times tidak punya RSS terbuka atau menolak (403/404).
    'rss_berita' => [
        'timeout' => 10,
        'cache_menit' => 5,
        'feeds' => [
            ['nama' => 'ANTARA', 'url' => 'https://www.antaranews.com/rss/terkini.xml'],
            ['nama' => 'detikcom', 'url' => 'https://news.detik.com/rss'],
            ['nama' => 'CNN Indonesia', 'url' => 'https://www.cnnindonesia.com/rss'],
            ['nama' => 'Tempo', 'url' => 'https://rss.tempo.co/'],
            ['nama' => 'Republika', 'url' => 'https://www.republika.co.id/rss'],
            ['nama' => 'Okezone', 'url' => 'https://sindikasi.okezone.com/index.php/rss/0/RSS2.0'],
            ['nama' => 'SINDOnews', 'url' => 'https://www.sindonews.com/feed'],
            ['nama' => 'JPNN', 'url' => 'https://www.jpnn.com/index.php?mib=rss'],
            ['nama' => 'VIVA', 'url' => 'https://www.viva.co.id/get/all'],
            ['nama' => 'iNews', 'url' => 'https://www.inews.id/feed'],
            ['nama' => 'CNBC Indonesia', 'url' => 'https://www.cnbcindonesia.com/news/rss'],
            ['nama' => 'kumparan', 'url' => 'https://lapi.kumparan.com/v2.0/rss/'],
            ['nama' => 'RRI', 'url' => 'https://www.rri.co.id/rss'],
        ],
    ],

    // Web Push (notifikasi peramban saat tab di latar). Buat kunci dengan: php artisan webpush:kunci
    'webpush' => [
        'public' => env('WEBPUSH_PUBLIC_KEY'),
        'private' => env('WEBPUSH_PRIVATE_KEY'),
        'subjek' => env('WEBPUSH_SUBJECT'),
    ],

];
