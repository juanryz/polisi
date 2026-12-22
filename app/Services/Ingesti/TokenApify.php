<?php

namespace App\Services\Ingesti;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Daftar API key Apify dari APIFY_TOKEN (dipisah koma), tanpa batas jumlah. Key dipakai menurut urutannya. Key yang
 * baru ditolak diistirahatkan: pindah ke urutan belakang, tidak dibuang, jadi tetap dicoba bila key lain juga tidak bisa.
 * Isi key tidak pernah ditulis ke log, cache, atau basis data; yang disimpan hanya sidiknya (hash).
 */
final class TokenApify
{
    /** Status HTTP yang berarti key atau akunnya yang bermasalah, jadi layak dicoba dengan key lain. Nilai: lama istirahat (detik). */
    private const ISTIRAHAT = [
        401 => 3600, // key salah atau sudah dicabut
        402 => 900,  // kredit atau kuota akun habis
        403 => 0,    // tidak punya izin untuk Actor ini saja; key tetap boleh dipakai untuk Actor lain
        429 => 60,   // terlalu banyak permintaan
    ];

    public const ISTIRAHAT_KREDIT_HABIS = 3600;

    /** @return list<string> */
    public static function semua(): array
    {
        return array_values((array) config('services.apify.tokens', []));
    }

    public static function ada(): bool
    {
        return self::semua() !== [];
    }

    /**
     * Urutan percobaan: key yang siap dulu, lalu key yang sedang istirahat.
     *
     * @param  list<string>  $kecuali  key yang sudah dicoba untuk permintaan ini
     * @return list<string>
     */
    public static function urutan(array $kecuali = []): array
    {
        $siap = $istirahat = [];
        foreach (array_diff(self::semua(), $kecuali) as $token) {
            Cache::store('database')->has(self::kunci($token)) ? $istirahat[] = $token : $siap[] = $token;
        }

        return [...$siap, ...$istirahat];
    }

    /** Key pertama yang siap; galat bila belum ada satu pun key. */
    public static function utama(): string
    {
        return self::urutan()[0] ?? throw new RuntimeException('APIFY_TOKEN belum diatur.');
    }

    public static function bisaDialihkan(int $http): bool
    {
        return array_key_exists($http, self::ISTIRAHAT);
    }

    public static function istirahatkan(string $token, int $detik): void
    {
        if ($detik > 0) {
            Cache::store('database')->put(self::kunci($token), true, $detik);
        }
    }

    public static function tolak(string $token, int $http): void
    {
        self::istirahatkan($token, self::ISTIRAHAT[$http] ?? 0);
    }

    /** Nomor urut key (mulai 1), untuk log dan pesan tanpa menampilkan isinya. */
    public static function nomor(string $token): int
    {
        return (int) array_search($token, self::semua(), true) + 1;
    }

    public static function sidik(string $token): string
    {
        return substr(hash('sha256', $token), 0, 16);
    }

    private static function kunci(string $token): string
    {
        return 'apify:istirahat:'.self::sidik($token);
    }
}
