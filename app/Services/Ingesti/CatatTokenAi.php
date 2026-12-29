<?php

namespace App\Services\Ingesti;

use Illuminate\Support\Facades\DB;

/**
 * Pencatat agregat token harian (WIB) per provider dan model dari `usage` respons sukses.
 * Terpisah dari KuotaAi agar perhitungan kuota dan cadangan biaya tidak berubah.
 */
class CatatTokenAi
{
    public const RETENSI_HARI = 60;

    public function catat(string $provider, string $model, mixed $usage): void
    {
        if (! is_array($usage)) {
            return;
        }

        $masuk = $usage['prompt_tokens'] ?? null;
        $keluar = $usage['completion_tokens'] ?? null;
        if (! is_int($masuk) || ! is_int($keluar) || $masuk < 0 || $keluar < 0) {
            return;
        }

        $provider = substr(trim($provider), 0, 50);
        $model = substr(trim($model), 0, 120);
        if ($provider === '' || $model === '') {
            return;
        }

        $kunci = [
            'tanggal' => now('Asia/Jakarta')->toDateString(),
            'provider' => $provider,
            'model' => $model,
        ];
        $waktu = now();

        DB::table('ai_token_harian')->insertOrIgnore($kunci + [
            'panggilan' => 0,
            'token_masuk' => 0,
            'token_keluar' => 0,
            'updated_at' => $waktu,
        ]);

        DB::table('ai_token_harian')->where($kunci)->incrementEach([
            'panggilan' => 1,
            'token_masuk' => $masuk,
            'token_keluar' => $keluar,
        ], ['updated_at' => $waktu]);
    }
}
