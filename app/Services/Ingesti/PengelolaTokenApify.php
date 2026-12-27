<?php

namespace App\Services\Ingesti;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PengelolaTokenApify
{
    public function pilih(): void
    {
        foreach (config('services.apify.tokens') as $token) {
            $d = rescue(fn () => Http::withToken($token)->timeout(20)
                ->get(config('services.apify.base_url').'/users/me/limits')->json('data'), report: false);

            if (($d['limits']['maxMonthlyUsageUsd'] ?? 0) - ($d['current']['monthlyUsageUsd'] ?? 0) >= 0.05) {
                $this->aktifkan($token);

                return;
            }
        }
    }

    private function aktifkan(string $token): void
    {
        config(['services.apify.token' => $token]);

        if (Cache::get('apify.aktif') !== hash('sha256', $token)) {
            DB::table('bacaan_akun')->delete();
            Cache::forever('apify.aktif', hash('sha256', $token));
        }
    }
}