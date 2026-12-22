<?php

namespace App\Services\Ingesti;

use App\Enums\Platform;
use App\Models\PengambilanLog;
use App\Models\Pengaturan;
use App\Models\Pengguna;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;

/**
 * Jeda (dibaca dari tabel pengaturan, kunci ingest.jeda) dan izin per sumber (blueprint hlm 17–18). Disimpan di tabel pengaturan supaya
 * berlaku juga untuk pengambilan yang berjalan di proses lain (GitHub Actions).
 *
 * shortcut: sumber tanpa catatan izin dianggap aktif agar pengambilan yang sudah berjalan tidak
 * berhenti. Blueprint meminta bawaan nonaktif; balik bawaannya setelah matriks izin disahkan.
 */
class KendaliPengambilan
{
    private const JEDA = 'ingest.jeda';

    private const IZIN = 'ingest.izin_sumber';

    public function __construct(private readonly AuditLogger $audit) {}

    public function dijedaSampai(): ?CarbonImmutable
    {
        $sampai = Pengaturan::find(self::JEDA)?->nilai['sampai'] ?? null;
        $sampai = $sampai === null ? null : CarbonImmutable::parse($sampai);

        return $sampai?->isAfter(now()) ? $sampai : null;
    }

    /** @return array<string, array{aktif: bool, rujukan: ?string, berlaku_sampai: ?string, catatan: ?string}> */
    public function daftarIzin(): array
    {
        $tersimpan = Pengaturan::find(self::IZIN)?->nilai ?? [];

        return collect(Platform::urutan())->mapWithKeys(fn (Platform $p) => [
            $p->value => ($tersimpan[$p->value] ?? []) + ['aktif' => true, 'rujukan' => null, 'berlaku_sampai' => null, 'catatan' => null],
        ])->all();
    }

    /** Aktif dan izinnya belum kedaluwarsa (tanggal terakhir masih berlaku, waktu WIB). */
    public function aktif(Platform $platform): bool
    {
        return $this->aktifMenurut($this->daftarIzin(), $platform);
    }

    /** Seperti aktif(), dengan daftarIzin() yang sudah dibaca (satu kueri untuk banyak sumber). */
    public function aktifMenurut(array $daftarIzin, Platform $platform): bool
    {
        $izin = $daftarIzin[$platform->value];

        return $izin['aktif']
            && ($izin['berlaku_sampai'] === null || $izin['berlaku_sampai'] >= now('Asia/Jakarta')->toDateString());
    }

    public function ubahIzin(Platform $platform, bool $aktif, ?string $rujukan, ?string $berlakuSampai, Pengguna $admin): void
    {
        $this->simpanIzin($platform, ['aktif' => $aktif, 'rujukan' => $rujukan, 'berlaku_sampai' => $berlakuSampai, 'catatan' => null], $admin);
    }

    /** Penyedia menjawab 401 atau 403: hentikan sumber ini sampai ditinjau Super Admin. */
    public function nonaktifkanKarenaDitolak(Platform $platform, int $kode): void
    {
        $this->simpanIzin($platform, [
            'aktif' => false,
            'catatan' => "Ditolak penyedia (HTTP {$kode}) pada ".now('Asia/Jakarta')->format('d/m/Y H:i').' WIB. Periksa izin atau kunci aksesnya.',
        ] + $this->daftarIzin()[$platform->value], null);
    }

    /**
     * Alasan angka nol sebuah sumber tidak boleh dibaca sebagai "tidak ada konten". Null bila
     * pengambilan terakhirnya berhasil.
     *
     * @return array<string, ?string>
     */
    public function catatanSumber(): array
    {
        $riwayat = PengambilanLog::query()->whereNotNull('per_platform')->orderByDesc('id')->limit(30)->get(['per_platform']);
        $izin = $this->daftarIzin();

        return collect(Platform::urutan())->mapWithKeys(function (Platform $p) use ($riwayat, $izin) {
            if (! $this->aktifMenurut($izin, $p)) {
                return [$p->value => 'Sumber dinonaktifkan'];
            }

            $terakhir = $riwayat->map(fn (PengambilanLog $log) => $log->per_platform[$p->value] ?? null)
                ->first(fn (?array $hasil) => ($hasil['berhasil'] ?? 0) + ($hasil['gagal'] ?? 0) + ($hasil['dilewati_kuota'] ?? 0) > 0);

            return [$p->value => match (true) {
                $terakhir === null => 'Belum ada pengambilan',
                ($terakhir['berhasil'] ?? 0) === 0 && ($terakhir['gagal'] ?? 0) === 0 && ($terakhir['dilewati_kuota'] ?? 0) > 0 => 'Menunggu jatah kredit',
                ($terakhir['berhasil'] ?? 0) === 0 => 'Pengambilan terakhir gagal',
                default => null,
            }];
        })->all();
    }

    /**
     * Rincian status tiap sumber dari 30 siklus terakhir. Siklus tanpa percobaan untuk sebuah sumber dilewati.
     * status: ok | gagal | nonaktif | tidak_dikonfigurasi | belum.
     *
     * @return array<string, array{status: string, terakhir_berhasil: ?CarbonImmutable, gagal_berturut: int, gagal_sejak: ?CarbonImmutable, galat: ?string}>
     */
    public function statusSumber(): array
    {
        $riwayat = PengambilanLog::query()->whereNotNull('per_platform')->orderByDesc('id')->limit(30)->get(['per_platform', 'mulai', 'selesai']);
        $izin = $this->daftarIzin();

        return collect(Platform::urutan())->mapWithKeys(function (Platform $p) use ($riwayat, $izin) {
            $waktu = fn (PengambilanLog $log) => CarbonImmutable::instance($log->selesai ?? $log->mulai);
            $percobaan = $riwayat->map(fn (PengambilanLog $log) => [$log->per_platform[$p->value] ?? null, $log])
                ->filter(fn (array $baris) => ($baris[0]['berhasil'] ?? 0) + ($baris[0]['gagal'] ?? 0) > 0)->values();
            $berhasil = $percobaan->first(fn (array $baris) => $baris[0]['berhasil'] > 0);
            $gagal = $percobaan->takeUntil(fn (array $baris) => $baris[0]['berhasil'] > 0);

            return [$p->value => [
                'status' => match (true) {
                    ! $this->aktifMenurut($izin, $p) => 'nonaktif',
                    ! $this->dikonfigurasi($p) => 'tidak_dikonfigurasi',
                    $percobaan->isEmpty() => 'belum',
                    $gagal->isNotEmpty() => 'gagal',
                    default => 'ok',
                },
                'terakhir_berhasil' => $berhasil ? $waktu($berhasil[1]) : null,
                'gagal_berturut' => $gagal->count(),
                'gagal_sejak' => $gagal->isNotEmpty() ? $waktu($gagal->last()[1]) : null,
                'galat' => $gagal->first()[0]['galat'] ?? null,
            ]];
        })->all();
    }

    /**
     * Driver pengambilan data butuh aktor per platform. Token tidak diperiksa di sini: pengambilan dijalankan workflow GitHub
     * yang memegang API key Apify, sedangkan proses web (Vercel) tidak memilikinya. Galat token tetap tercatat di log.
     */
    private function dikonfigurasi(Platform $platform): bool
    {
        return config('ews.sumber.driver') !== 'apify'
            || filled(config("services.apify.aktor.{$platform->value}"));
    }

    private function simpanIzin(Platform $platform, array $izin, ?Pengguna $admin): void
    {
        $semua = $this->daftarIzin();
        $sebelum = $semua[$platform->value];
        $semua[$platform->value] = $izin;

        Pengaturan::updateOrCreate(['kunci' => self::IZIN], ['nilai' => $semua, 'diubah_oleh' => $admin?->id]);
        $this->audit->catat($admin, 'ingest.izin_sumber', 'pengaturan', null,
            ['platform' => $platform->value] + $sebelum, ['platform' => $platform->value] + $izin);
    }
}
