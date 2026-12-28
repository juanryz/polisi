<?php

namespace App\Services\Ingesti;

use App\Models\Pengaturan;
use DomainException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PengaturanAi
{
    private const KUNCI = 'ai.klasifikasi';

    private const PRESET = ['openai' => 'OpenAI (GPT)', 'deepseek' => 'Autonomus', 'groq' => 'Groq', 'gemini' => 'Google Gemini'];

    private const GROQ_DEFAULT_MODEL = 'openai/gpt-oss-20b';

    public function aktif(): ?array
    {
        $nilai = Pengaturan::find(self::KUNCI)?->nilai;
        if (! $this->pengaturanUiTersimpan($nilai)) {
            return $this->cadanganGroqEnv();
        }

        $provider = $nilai['provider'] ?? null;
        $model = $nilai['model'] ?? null;
        if (! ($nilai['enabled'] ?? false) || ! is_string($provider) || ! is_string($model) || $model === '') {
            return null;
        }

        $apiKey = $this->bukaKunci($nilai['api_key'] ?? null);
        if ($apiKey === null) {
            return null;
        }

        $konfigurasi = ['provider' => $provider, 'model' => $model, 'api_key' => $apiKey];
        if (isset(self::PRESET[$provider])) {
            return $konfigurasi;
        }

        $endpoint = $nilai['providers'][$provider]['endpoint'] ?? null;

        return is_string($endpoint) ? $konfigurasi + ['endpoint' => $endpoint] : null;
    }

    /** Alasan klasifikasi autonomus tidak berjalan di proses ini, atau null bila aktif. */
    public function alasanNonaktif(): ?string
    {
        $nilai = Pengaturan::find(self::KUNCI)?->nilai;
        if (! $this->pengaturanUiTersimpan($nilai)) {
            return $this->cadanganGroqEnv() !== null ? null : 'belum diaktifkan di Sistem › Autonomus';
        }
        if (! ($nilai['enabled'] ?? false) || ! is_string($nilai['provider'] ?? null) || ! is_string($nilai['model'] ?? null) || $nilai['model'] === '') {
            return 'belum diaktifkan di Sistem › Autonomus';
        }
        if (! is_string($nilai['api_key'] ?? null)) {
            return 'kunci belum diisi';
        }

        return $this->aktif() === null ? 'kunci tidak bisa dibuka (POLISI_AI_ENCRYPTION_KEY belum diisi atau berbeda)' : null;
    }

    /** Sumber konfigurasi aktif saat ini tanpa membuka kunci: ui, env, atau null. */
    public function sumberAktif(): ?string
    {
        $nilai = Pengaturan::find(self::KUNCI)?->nilai;
        if (! $this->pengaturanUiTersimpan($nilai)) {
            return $this->cadanganGroqEnv() !== null ? 'env' : null;
        }

        return $this->aktif() !== null ? 'ui' : null;
    }

    public function untukForm(): array
    {
        $nilai = Pengaturan::find(self::KUNCI)?->nilai ?? [];
        $uiTersimpan = $this->pengaturanUiTersimpan($nilai);
        $groqEnv = $this->cadanganGroqEnv();
        $dipilih = $uiTersimpan ? ($nilai['provider'] ?? 'openai') : ($groqEnv !== null ? 'groq' : 'openai');
        $providers = self::PRESET;
        foreach ($nilai['providers'] ?? [] as $kode => $provider) {
            $providers[$kode] = $provider['name'];
        }

        $models = [];
        $keyProviders = [];
        foreach ($this->profil($nilai) as $kode => $profil) {
            $models[$kode] = $profil['model'];
            if ($this->bukaKunci($profil['api_key'] ?? null) !== null) {
                $keyProviders[] = $kode;
            }
        }
        if (! isset($models['groq']) && $groqEnv !== null) {
            $models['groq'] = $groqEnv['model'];
        }

        $aktif = $this->aktif();

        return [
            'enabled' => $uiTersimpan ? (bool) ($nilai['enabled'] ?? false) : ($groqEnv !== null),
            'provider' => $dipilih,
            'model' => $models[$dipilih] ?? '',
            'endpoint' => $nilai['providers'][$dipilih]['endpoint'] ?? null,
            'has_api_key' => in_array($dipilih, $keyProviders, true),
            'has_groq_env' => $groqEnv !== null,
            'ui_saved' => $uiTersimpan,
            'aktif_provider' => $aktif['provider'] ?? null,
            'aktif_model' => $aktif['model'] ?? null,
            'aktif_sumber' => $this->sumberAktif(),
            'alasan_nonaktif' => $this->alasanNonaktif(),
            'providers' => $providers,
            'models' => $models,
            'key_providers' => $keyProviders,
        ];
    }

    private function pengaturanUiTersimpan(mixed $nilai): bool
    {
        return is_array($nilai) && array_key_exists('enabled', $nilai);
    }

    /** @return array{provider: string, model: string, api_key: string}|null */
    private function cadanganGroqEnv(): ?array
    {
        $key = config('services.ai.groq_key');
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        return ['provider' => 'groq', 'model' => self::GROQ_DEFAULT_MODEL, 'api_key' => trim($key)];
    }

    public function simpan(array $input, ?int $diubahOleh = null): array
    {
        return DB::transaction(function () use ($input, $diubahOleh) {
            Pengaturan::firstOrCreate(['kunci' => self::KUNCI], ['nilai' => []]);
            $pengaturan = Pengaturan::query()->lockForUpdate()->findOrFail(self::KUNCI);

            return $this->perbarui($pengaturan, $input, $diubahOleh);
        });
    }

    private function perbarui(Pengaturan $pengaturan, array $input, ?int $diubahOleh): array
    {
        $sebelum = $pengaturan->nilai;
        $profiles = $this->profil($sebelum);
        $providers = $sebelum['providers'] ?? [];
        $provider = $input['provider'];
        if ($provider === 'custom') {
            $endpoint = trim($input['endpoint'] ?? '');
            if (KlasifikasiAi::hostEndpointKustom($endpoint) === null) {
                throw new DomainException('Isi alamat lengkap penyedia, diawali https://.');
            }
            $provider = 'custom-'.Str::uuid();
            $providers[$provider] = ['name' => trim($input['provider_name']), 'endpoint' => $endpoint];
        } elseif (! isset(self::PRESET[$provider]) && ! isset($providers[$provider])) {
            throw new DomainException('Penyedia autonomus tidak dikenal.');
        }

        $apiKey = trim($input['api_key'] ?? '');
        $storedKey = $profiles[$provider]['api_key'] ?? null;
        $encrypted = match (true) {
            $input['hapus_kunci'] ?? false => null,
            $apiKey !== '' => $this->encrypter()->encryptString($apiKey),
            $this->bukaKunci($storedKey) !== null => $storedKey,
            default => null,
        };

        if ($input['enabled'] && ! $encrypted) {
            throw new DomainException('Isi API key dulu untuk mengaktifkan Autonomus.');
        }

        unset($profiles[$provider]);
        $ringkasan = ['enabled' => (bool) $input['enabled'], 'provider' => $provider, 'model' => trim($input['model'])];
        $nilai = $ringkasan + ['api_key' => $encrypted, 'providers' => $providers, 'profiles' => $profiles];
        $pengaturan->update(['nilai' => $nilai, 'diubah_oleh' => $diubahOleh]);

        return $ringkasan + ['has_api_key' => $encrypted !== null];
    }

    private function profil(array $nilai): array
    {
        $profiles = $nilai['profiles'] ?? [];
        if (isset($nilai['provider'])) {
            $profiles[$nilai['provider']] = ['model' => $nilai['model'] ?? '', 'api_key' => $nilai['api_key'] ?? null];
        }

        return $profiles;
    }

    private function bukaKunci(mixed $ciphertext): ?string
    {
        if (! is_string($ciphertext)) {
            return null;
        }

        try {
            $apiKey = $this->encrypter()->decryptString($ciphertext);

            return $apiKey === '' ? null : $apiKey;
        } catch (\Throwable) {
            return null;
        }
    }

    private function encrypter(): Encrypter
    {
        $key = config('services.ai.encryption_key');
        $key = is_string($key) ? trim($key) : '';
        $encoded = str_starts_with($key, 'base64:') ? substr($key, 7) : $key;
        $decoded = base64_decode($encoded, true);
        if (! is_string($decoded) || strlen($decoded) !== 32) {
            throw new DomainException('Kunci pengaman autonomus belum dipasang di server. Minta pengelola server mengisi POLISI_AI_ENCRYPTION_KEY dengan kunci acak 32 byte (format base64:...), lalu memuat ulang aplikasi.');
        }

        return new Encrypter($decoded, 'AES-256-CBC');
    }
}
