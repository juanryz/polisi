<?php

namespace App\Http\Controllers\Web;

use App\Enums\Hak;
use App\Enums\PeranKode;
use App\Http\Controllers\Controller;
use App\Models\AkunMedsosSatuan;
use App\Models\KataKunci;
use App\Models\Pengguna;
use App\Models\Peran;
use App\Models\RekapBulanan;
use App\Models\Satuan;
use App\Models\SumberKonten;
use App\Services\Wilayah\CakupanTiket;
use App\Services\Audit\AuditLogger;
use App\Services\Konfigurasi\ParameterService;
use App\Services\Ews\SkorEws;
use App\Services\Akun\AkunService;
use App\Services\Konfigurasi\KonfigurasiService;
use App\Services\Rekap\RekapBulanan as LayananRekap;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Halaman admin Super Admin: akun, konfigurasi, dan rekap. Memakai layanan yang sama dengan API.
 */
class AdminController extends Controller
{
    private const JENIS_INDUK = [
        'polda' => ['mabes'],
        'polres' => ['polda'],
        'polresta' => ['polda'],
        'polrestabes' => ['polda'],
        'polsek' => ['polres', 'polresta', 'polrestabes'],
        'instansi' => ['polda', 'polres', 'polresta', 'polrestabes'],
    ];

    public function __construct(
        private readonly AkunService $akun,
        private readonly KonfigurasiService $konfigurasi,
        private readonly LayananRekap $rekap,
        private readonly AuditLogger $audit,
    ) {}

    public function akun(Request $request)
    {
        $this->pastikanSuperAdmin($request);

        $cari = $request->query('cari');
        $cari = is_string($cari) ? mb_substr(trim($cari), 0, 120) : '';
        $idSatuan = $request->query('satuan_id');
        $wilayah = is_string($idSatuan) && ctype_digit($idSatuan) && strlen($idSatuan) <= 18
            ? Satuan::find($idSatuan)
            : null;
        $query = Pengguna::with(['penugasanPeran.peran', 'penugasanPeran.cakupan', 'satuan']);
        if ($cari !== '') {
            $pola = '%'.strtr(mb_strtolower($cari), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(nama) like ? escape '!' or lower(email) like ? escape '!' or lower(nrp) like ? escape '!')",
                [$pola, $pola, $pola]);
        }
        if ($wilayah) {
            $turunan = Satuan::denganTurunan($wilayah)->select('id');
            $query->where(fn ($q) => $q->whereIn('satuan_id', $turunan)
                ->orWhereHas('penugasanPeran', fn ($tugas) => $tugas
                    ->whereIn('cakupan_satuan_id', $turunan)
                    ->where(fn ($masa) => $masa->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>', now()))));
        }
        $status = $request->query('status');
        $status = in_array($status, ['aktif', 'nonaktif'], true) ? $status : null;
        if ($status !== null) {
            $query->where('aktif', $status === 'aktif');
        }

        return view('admin.akun', [
            'jumlahAktif' => Pengguna::where('aktif', true)->count(),
            'jumlahNonaktif' => Pengguna::where('aktif', false)->count(),
            'jumlahPenugasan' => \App\Models\PenugasanPeran::count(),
            'pengguna' => $query->orderBy('nama')->orderBy('id')->paginate(20)->appends(array_filter([
                'cari' => $cari, 'satuan_id' => $wilayah?->id, 'status' => $status,
            ], fn ($nilai) => $nilai !== '' && $nilai !== null)),
            'cari' => $cari,
            'filterSatuan' => $wilayah?->id,
            'filterStatus' => $status,
            'satuan' => Satuan::orderBy('path')->get(['id', 'nama', 'jenis', 'path', 'kode', 'aktif']),
            'peran' => Peran::bisaDitugaskan(),
            'kataSandiBaru' => session('kata_sandi_baru'),
        ]);
    }

    /** Log aktivitas: semua buat/ubah/hapus yang tercatat di audit_log, seluruh Polda. Hanya Super Admin. */
    public function log(Request $request)
    {
        $this->pastikanSuperAdmin($request);

        $cari = mb_substr(trim($request->teks('cari')), 0, 120);
        $entitas = mb_substr($request->teks('entitas'), 0, 60);
        $tanggal = $request->teks('tanggal');
        $tanggal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) ? $tanggal : '';

        $query = \App\Models\AuditLog::with('pengguna.satuan')->orderByDesc('id');
        if ($cari !== '') {
            $query->where(fn ($q) => $q->whereMengandung('aksi', $cari)
                ->orWhereHas('pengguna', fn ($p) => $p->whereMengandung('nama', $cari)->orWhereMengandung('email', $cari)));
        }
        if ($entitas !== '') {
            $query->where('entitas', $entitas);
        }
        if ($tanggal !== '') {
            // Tanggal dibaca di zona waktu pengguna; kolom waktu disimpan UTC.
            $awal = \Illuminate\Support\Carbon::parse($tanggal, \App\Support\Zona::nama())->startOfDay()->utc();
            $query->whereBetween('waktu', [$awal, $awal->copy()->addDay()->subSecond()]);
        }

        return view('admin.log', [
            'log' => $query->paginate(50)->withQueryString(),
            'cari' => $cari,
            'filterEntitas' => $entitas,
            'filterTanggal' => $tanggal,
            'daftarEntitas' => \App\Models\AuditLog::query()->distinct()->orderBy('entitas')->pluck('entitas'),
        ]);
    }

    public function satuan(Request $request, CakupanTiket $cakupan)
    {
        $this->pastikanKelolaSatuan($request);
        $kata = $request->query('cari');
        $kata = is_string($kata) ? trim($kata) : '';
        $query = $this->satuanDikelola($request, $cakupan)->with(['induk:id,nama', 'kontak', 'akunMedsos'])->orderBy('path')->orderBy('nama');

        if ($kata !== '') {
            $query->where(fn ($q) => $q->whereMengandung('nama', $kata)->orWhereMengandung('kode', $kata));
        }
        // Saring per Polda (Polda itu dan seluruh jajarannya) dan per kesatuan, untuk memeriksa kelengkapan data satu Polda.
        $poldaPilihan = $this->satuanDikelola($request, $cakupan)->where('jenis', 'polda')->orderBy('nama')->get(['id', 'nama', 'path']);
        $poldaSaring = $poldaPilihan->firstWhere('id', $request->integer('polda'));
        $jenisSaring = in_array($request->query('jenis'), ['mabes', ...array_keys(self::JENIS_INDUK)], true) ? $request->query('jenis') : null;
        $query->when($poldaSaring, fn ($q, $p) => $q->denganTurunan($p))->when($jenisSaring, fn ($q, $j) => $q->where('jenis', $j));

        $indukPilihan = $this->satuanDikelola($request, $cakupan)->whereIn('jenis', ['mabes', 'polda', 'polres', 'polresta', 'polrestabes'])->where('aktif', true)->orderBy('path')->get(['id', 'nama', 'jenis']);
        // Hanya jenis yang induknya ada dalam cakupan (Polda tidak bisa menambah Polda).
        $jenisInduk = array_filter(self::JENIS_INDUK, fn (array $induk) => $indukPilihan->whereIn('jenis', $induk)->isNotEmpty());

        $superAdmin = $request->user()->punyaPeran(PeranKode::SuperAdmin);
        // Master Data kini hanya satuan (4 Des 2026). Tab lama diarahkan ke tempat barunya di Sistem.
        $pindah = ['kategori' => '/admin/konfigurasi', 'platform' => '/admin/pengambilan#pg-platform', 'kpi' => '/admin/parameter'];
        if ($superAdmin && isset($pindah[$request->query('tab')])) {
            return redirect($pindah[$request->query('tab')]);
        }

        return view('admin.satuan', [
            'satuan' => $query->paginate(30)->withQueryString(), 'kata' => $kata, 'jenisInduk' => $jenisInduk,
            'indukPilihan' => $indukPilihan, 'superAdmin' => $superAdmin,
            'poldaPilihan' => $poldaPilihan, 'poldaSaring' => $poldaSaring, 'jenisSaring' => $jenisSaring,
        ]);
    }

    public function buatSatuan(Request $request, CakupanTiket $cakupan): RedirectResponse
    {
        $this->pastikanKelolaSatuan($request);
        $kode = $request->input('kode');
        if (is_string($kode)) {
            $request->merge(['kode' => strtoupper(trim($kode))]);
        }
        $jenisInduk = self::JENIS_INDUK;
        $data = $request->validate([
            'jenis' => ['required', Rule::in(array_keys($jenisInduk))],
            'nama' => ['required', 'string', 'max:120'],
            'kode' => ['bail', 'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', 'unique:satuan,kode'],
            'parent_id' => ['required', 'integer', 'exists:satuan,id'],
            // Satuan baru wajib punya nomor WhatsApp piket (4 Des 2026); satuan lama boleh dilengkapi belakangan.
            'telepon' => array_merge(['required'], array_slice(self::ATURAN_KONTAK['telepon'], 1)),
            'nama_kontak' => ['nullable', 'string', 'max:80'],
        ] + self::ATURAN_KONTAK, [], ['jenis' => 'kesatuan', 'telepon' => 'nomor WhatsApp piket', 'nama_kontak' => 'nama kontak']);
        $this->pastikanKoordinatBerpasangan($data);

        $parent = $this->satuanDikelola($request, $cakupan)->find($data['parent_id']);
        if (! $parent || ! $parent->aktif || ! in_array($parent->jenis, $jenisInduk[$data['jenis']], true)) {
            throw ValidationException::withMessages(['parent_id' => 'Pilih induk yang sesuai dengan kesatuan.']);
        }

        DB::transaction(function () use ($data, $parent, $request) {
            $satuan = Satuan::create([
                'jenis' => $data['jenis'], 'nama' => trim($data['nama']), 'kode' => $data['kode'],
                'parent_id' => $parent->id, 'path' => '', 'aktif' => true,
                'alamat' => $data['alamat'] ?? null, 'telepon' => $data['telepon'] ?? null,
            ] + Arr::only($data, ['lintang', 'bujur']));
            $satuan->update(['path' => Satuan::pathUntuk($parent, $satuan->id)]);
            $satuan->kontak()->create(['nama' => filled($data['nama_kontak'] ?? null) ? trim($data['nama_kontak']) : null, 'telepon' => $data['telepon'], 'utama' => true]);
            $this->audit->catat($request->user(), 'satuan.buat', 'satuan', $satuan->id, null, [
                'jenis' => $satuan->jenis, 'nama' => $satuan->nama, 'kode' => $satuan->kode,
                'parent_id' => $satuan->parent_id, 'path' => $satuan->path,
                'alamat' => $satuan->alamat, 'telepon' => $satuan->telepon,
            ]);
        });

        return redirect('/admin/satuan')->with('status', 'Satuan ditambahkan.');
    }

    /** Ubah nama, lokasi, dan kontak satuan dalam cakupan. Jenis, kode, dan induk tetap. */
    public function ubahSatuan(Request $request, CakupanTiket $cakupan, int $id): RedirectResponse
    {
        $this->pastikanKelolaSatuan($request);
        $satuan = $this->satuanDikelola($request, $cakupan)->findOrFail($id);
        try {
            // Kode dipakai parameter wilayah dan akun: hanya Super Admin yang boleh mengubahnya, dan tidak untuk Mabes atau Polda.
            $kodeBisaDiubah = $request->user()->punyaPeran(PeranKode::SuperAdmin) && ! in_array($satuan->jenis, ['mabes', 'polda'], true) && $request->has('kode');
            if ($kodeBisaDiubah) {
                $request->merge(['kode' => strtoupper(trim($request->teks('kode')))]);
            }
            $data = $request->validate(['nama' => ['required', 'string', 'max:120']]
                + ($kodeBisaDiubah ? ['kode' => ['bail', 'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('satuan', 'kode')->ignore($satuan->id)]] : [])
                + Arr::except(self::ATURAN_KONTAK, 'telepon'));
            $this->pastikanKoordinatBerpasangan($data);
        } catch (ValidationException $e) {
            return $this->kembaliKeDialogSatuan($e, 'ubahSatuan', $satuan, $request->only(['nama', 'kode', 'alamat']));
        }
        $baru = [
            'nama' => trim($data['nama']), 'alamat' => $data['alamat'] ?? null,
        ] + Arr::only($data, ['kode', 'lintang', 'bujur']); // koordinat tidak lagi di form: hanya diubah bila dikirim

        DB::transaction(function () use ($request, $satuan, $baru) {
            $sebelum = $satuan->only(array_keys($baru));
            $satuan->update($baru);
            $this->audit->catat($request->user(), 'satuan.ubah', 'satuan', $satuan->id, $sebelum, $baru);
        });

        return redirect('/admin/satuan?cari='.rawurlencode($satuan->kode))->with('status', 'Satuan diperbarui.');
    }

    /** Aktifkan atau nonaktifkan satuan (Super Admin). Satuan nonaktif tidak muncul sebagai pilihan induk, akun, atau tujuan baru. */
    public function aktifkanSatuan(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);
        $satuan = Satuan::findOrFail($id);
        $aktif = $request->boolean('aktif');
        $kembali = redirect('/admin/satuan?cari='.rawurlencode($satuan->kode));

        if (! $aktif) {
            if ($satuan->jenis === 'mabes') {
                return $kembali->with('galat', 'Mabes tidak bisa dinonaktifkan.');
            }
            if (Satuan::where('parent_id', $satuan->id)->where('aktif', true)->exists()) {
                return $kembali->with('galat', 'Nonaktifkan dulu satuan di bawahnya.');
            }
            if (\App\Models\Tiket::where('satuan_tujuan_id', $satuan->id)->whereNotIn('status', \App\Enums\StatusTiket::nilaiSelesai())->exists()) {
                return $kembali->with('galat', 'Masih ada tiket yang belum selesai di satuan ini.');
            }
        } elseif ($satuan->parent_id && ! Satuan::whereKey($satuan->parent_id)->value('aktif')) {
            return $kembali->with('galat', 'Aktifkan dulu satuan induknya.');
        }

        $satuan->update(['aktif' => $aktif]);
        $this->audit->catat($request->user(), $aktif ? 'satuan.aktif' : 'satuan.nonaktif', 'satuan', $satuan->id, ['aktif' => ! $aktif], ['aktif' => $aktif]);

        return $kembali->with('status', $aktif ? 'Satuan diaktifkan.' : 'Satuan dinonaktifkan.');
    }

    /** Daftar kontak WhatsApp satuan disimpan utuh: baris kosong diabaikan, yang hilang dari daftar dihapus; baris bertanda Piket menjadi satuan.telepon. */
    public function simpanKontak(Request $request, CakupanTiket $cakupan, int $id): RedirectResponse
    {
        $this->pastikanKelolaSatuan($request);
        $satuan = $this->satuanDikelola($request, $cakupan)->findOrFail($id);
        $isian = array_filter((array) $request->input('kontak', []), 'is_array');
        $utamaKunci = (string) $request->input('utama', '');
        // Kunci baris dipertahankan supaya pesan galat muncul di baris yang benar.
        $kontak = collect($isian)->map(fn (array $k) => [
            'id' => filled($k['id'] ?? null) ? (int) $k['id'] : null,
            'nama' => trim((string) ($k['nama'] ?? '')) ?: null,
            'bagian' => trim((string) ($k['bagian'] ?? '')) ?: null,
            'telepon' => trim((string) ($k['telepon'] ?? '')),
        ])->filter(fn (array $k) => $k['nama'] !== null || $k['bagian'] !== null || $k['telepon'] !== '');
        try {
            validator(['kontak' => $kontak->all()], [
                'kontak' => ['array', 'max:100'],
                'kontak.*.nama' => ['nullable', 'string', 'max:80'],
                'kontak.*.bagian' => ['nullable', 'string', 'max:80'],
                'kontak.*.telepon' => array_merge(['required'], array_slice(self::ATURAN_KONTAK['telepon'], 1)),
            ], ['kontak.max' => 'Paling banyak 100 kontak per satuan.'], ['kontak.*.telepon' => 'nomor WhatsApp'])->validate();
            $galat = [];
            $terlihat = [];
            foreach ($kontak as $k => $baris) {
                $wa = Satuan::keNomorWa($baris['telepon']);
                if (isset($terlihat[$wa])) {
                    $galat["kontak.{$k}.telepon"] = 'Nomor ini tertulis dua kali.';
                }
                $terlihat[$wa] ??= $k;
            }
            if ($galat !== []) {
                throw ValidationException::withMessages($galat);
            }
        } catch (ValidationException $e) {
            return $this->kembaliKeDialogSatuan($e, 'kontakSatuan', $satuan, ['kontak' => $isian, 'utama' => $utamaKunci]);
        }
        // Tanpa penanda Piket yang sah, baris pertama menjadi Piket.
        $utama = $kontak->has($utamaKunci) ? $utamaKunci : $kontak->keys()->first();

        DB::transaction(function () use ($request, $satuan, $kontak, $utama) {
            $lama = $satuan->kontak()->get()->keyBy('id');
            $dipakai = [];
            foreach ($kontak as $k => $baris) {
                $data = ['nama' => $baris['nama'], 'bagian' => $baris['bagian'], 'telepon' => $baris['telepon'], 'utama' => (string) $k === (string) $utama];
                $ada = $baris['id'] ? $lama->get($baris['id']) : null;
                if ($ada) {
                    $dipakai[] = $ada->id;
                    $sebelum = $ada->only(['nama', 'bagian', 'telepon', 'utama']);
                    $ada->update($data);
                    if ($sebelum !== $ada->only(['nama', 'bagian', 'telepon', 'utama'])) {
                        $this->audit->catat($request->user(), 'satuan.kontak', 'satuan', $satuan->id, $sebelum, $data);
                    }
                } else {
                    $dipakai[] = $satuan->kontak()->create($data)->id;
                    $this->audit->catat($request->user(), 'satuan.kontak', 'satuan', $satuan->id, null, $data);
                }
            }
            foreach ($lama->except($dipakai) as $hapus) {
                $hapus->delete();
                $this->audit->catat($request->user(), 'satuan.kontak.hapus', 'satuan', $satuan->id, $hapus->only(['nama', 'bagian', 'telepon']), null);
            }
            $telepon = $kontak->get($utama)['telepon'] ?? null;
            if ($satuan->telepon !== $telepon) {
                $satuan->update(['telepon' => $telepon]);
            }
        });

        return redirect('/admin/satuan?cari='.rawurlencode($satuan->kode))->with('status', 'Kontak WhatsApp disimpan.');
    }

    /** Tambah akun media sosial resmi satuan; isian boleh @handle atau tautan profil. */
    /** Daftar akun media sosial satuan disimpan utuh: baris kosong diabaikan, yang dihapus dari daftar ikut dihapus. */
    public function simpanAkunMedsos(Request $request, CakupanTiket $cakupan, int $id): RedirectResponse
    {
        $this->pastikanKelolaSatuan($request);
        $satuan = $this->satuanDikelola($request, $cakupan)->findOrFail($id);
        $isian = array_filter((array) $request->input('akun', []), 'is_array');
        // Kunci baris dipertahankan supaya pesan galat muncul di baris yang benar.
        $akun = collect($isian)->filter(fn (array $a) => trim((string) ($a['handle'] ?? '')) !== '')
            ->map(fn (array $a) => ['platform' => (string) ($a['platform'] ?? ''), 'handle' => self::handleDariIsian((string) $a['handle'])]);
        try {
            validator(['akun' => $akun->all()], [
                'akun' => ['array', 'max:30'],
                'akun.*.platform' => ['required', Rule::in(self::PLATFORM_AKUN)],
                'akun.*.handle' => ['required', 'regex:/^[a-z0-9._-]{1,100}$/'],
            ], ['akun.max' => 'Paling banyak 30 akun per satuan.', 'akun.*.handle.regex' => 'Akun hanya boleh huruf, angka, titik, garis bawah, dan strip.'])->validate();
            $galat = [];
            foreach ($akun as $k => $a) {
                if ($akun->filter(fn ($b) => $b === $a)->keys()->first() !== $k) {
                    $galat["akun.{$k}.handle"] = 'Akun ini tertulis dua kali.';
                } elseif ($pemilik = AkunMedsosSatuan::query()->where($a)->where('satuan_id', '!=', $satuan->id)->with('satuan:id,nama')->first()) {
                    $galat["akun.{$k}.handle"] = "Akun ini sudah dipakai {$pemilik->satuan->nama}.";
                }
            }
            if ($galat !== []) {
                throw ValidationException::withMessages($galat);
            }
        } catch (ValidationException $e) {
            return $this->kembaliKeDialogSatuan($e, 'akunSatuan', $satuan, ['akun' => $isian]);
        }

        DB::transaction(function () use ($request, $satuan, $akun) {
            $kunci = fn ($a) => $a['platform'].':'.$a['handle'];
            $baru = $akun->keyBy($kunci);
            foreach ($satuan->akunMedsos as $lama) {
                if (! $baru->has($kunci($lama))) {
                    $lama->delete();
                    $this->audit->catat($request->user(), 'satuan.akun.hapus', 'satuan', $satuan->id, $lama->only(['platform', 'handle']), null);
                }
            }
            $ada = $satuan->akunMedsos->map($kunci)->all();
            foreach ($baru->except($ada) as $a) {
                $satuan->akunMedsos()->create($a);
                $this->audit->catat($request->user(), 'satuan.akun', 'satuan', $satuan->id, null, $a);
            }
        });

        return redirect('/admin/satuan?cari='.rawurlencode($satuan->kode))->with('status', 'Akun media sosial disimpan.');
    }

    public function hapusAkunMedsos(Request $request, CakupanTiket $cakupan, int $id, int $akun): RedirectResponse
    {
        $this->pastikanKelolaSatuan($request);
        $satuan = $this->satuanDikelola($request, $cakupan)->findOrFail($id);
        $baris = $satuan->akunMedsos()->findOrFail($akun);

        DB::transaction(function () use ($request, $satuan, $baris) {
            $baris->delete();
            $this->audit->catat($request->user(), 'satuan.akun.hapus', 'satuan', $satuan->id, $baris->only(['platform', 'handle']), null);
        });

        return redirect('/admin/satuan?cari='.rawurlencode($satuan->kode))->with('status', 'Akun media sosial dihapus.');
    }

    private const PLATFORM_AKUN = ['instagram', 'tiktok', 'facebook', 'threads', 'x', 'youtube'];

    /** Handle dari isian: buang spasi dan @, atau ambil dari tautan profil; huruf kecil. */
    private static function handleDariIsian(string $isian): string
    {
        $isian = trim($isian);
        if (preg_match('~^(?:https?://)?(?:www\.|m\.|mobile\.)?(?:instagram\.com|x\.com|twitter\.com|tiktok\.com|facebook\.com|youtube\.com|threads\.net|threads\.com)/@?([^/?#\s]+)~i', $isian, $m)) {
            $isian = $m[1];
        }

        return mb_strtolower(ltrim($isian, '@'));
    }

    /** Galat formulir di dialog Ubah satuan: dialog dibuka lagi dengan isian dan galat di sebelah kolomnya. */
    private function kembaliKeDialogSatuan(ValidationException $e, string $tas, Satuan $satuan, array $isian): RedirectResponse
    {
        return back()->withErrors($e->errors(), $tas)->with(['buka_satuan' => $satuan->id, 'isian_satuan' => $isian]);
    }

    private const ATURAN_KONTAK = [
        'lintang' => ['nullable', 'numeric', 'between:-90,90'],
        'bujur' => ['nullable', 'numeric', 'between:-180,180'],
        'alamat' => ['nullable', 'string', 'max:255'],
        'telepon' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 ()-]{5,18}$/'],
    ];

    private function pastikanKoordinatBerpasangan(array $data): void
    {
        if (($data['lintang'] ?? null) === null xor ($data['bujur'] ?? null) === null) {
            throw ValidationException::withMessages(['lintang' => 'Isi lintang dan bujur dua-duanya, atau kosongkan dua-duanya.']);
        }
    }

    /** Super Admin mengelola semua satuan; peran lain hanya satuan dalam cakupannya dan turunannya. */
    private function satuanDikelola(Request $request, CakupanTiket $cakupan): \Illuminate\Database\Eloquent\Builder
    {
        $pengguna = $request->user();

        return $pengguna->punyaPeran(PeranKode::SuperAdmin) ? Satuan::query() : $cakupan->satuan($pengguna);
    }

    public function buatAkun(Request $request): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        $data = $request->validate([
            'nama' => ['required', 'string', 'max:120'],
            'pangkat' => ['nullable', 'string', 'max:60'],
            'email' => ['required', 'email', 'max:255', 'unique:pengguna,email'],
            'nrp' => ['nullable', 'string', 'max:30', 'unique:pengguna,nrp'],
            'satuan_id' => ['required', 'integer', Rule::exists('satuan', 'id')->where('aktif', true)->whereNotIn('jenis', \App\Services\Tiket\TiketService::JENIS_POLRES)],
            'kode_peran' => ['required', Rule::in(Peran::bisaDitugaskan()->pluck('kode'))],
            'password' => $this->aturanSandi(['nullable', 'required_with:password_confirmation']),
        ]);

        $this->pastikanPeranSesuaiSatuan($data['kode_peran'], (string) Satuan::whereKey($data['satuan_id'])->value('jenis'));

        $hasil = $this->akun->buat($request->user(), [
            'nama' => $data['nama'],
            'email' => $data['email'],
            'nrp' => $data['nrp'] ?? null,
            'pangkat' => $data['pangkat'] ?? null,
            'satuan_id' => $data['satuan_id'],
            'peran' => [['kode' => $data['kode_peran'], 'cakupan_satuan_id' => $data['satuan_id']]],
        ], $data['password'] ?? null);

        if (isset($data['password'])) {
            return redirect('/admin/akun')->with('status', 'Akun dibuat. Pengguna wajib mengganti kata sandi saat masuk pertama kali.');
        }

        // Kata sandi otomatis hanya tampil sekali di halaman ini.
        return redirect('/admin/akun')->with('kata_sandi_baru', [
            'email' => $hasil['pengguna']->email,
            'kata_sandi' => $hasil['kata_sandi_awal'],
        ]);
    }

    public function hapusAkun(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        try {
            $this->akun->hapus($request->user(), Pengguna::findOrFail($id));
        } catch (DomainException $e) {
            return redirect($this->halamanAkun($request, $id))->with('galat', $e->getMessage());
        }

        return redirect(url()->query('/admin/akun', Arr::only($request->query(), ['cari', 'satuan_id', 'status', 'page'])))->with('status', 'Akun dihapus.');
    }

    public function aktif(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        $pengguna = $this->akun->setAktif($request->user(), Pengguna::findOrFail($id), ! $request->boolean('nonaktif'));

        $tujuan = $request->input('kembali_ke') === 'daftar'
            ? url()->query('/admin/akun', Arr::only($request->query(), ['cari', 'satuan_id', 'status', 'page']))
            : $this->halamanAkun($request, $id);

        return redirect($tujuan)->with('status', $pengguna->aktif ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.');
    }

    public function tambahPeran(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        $data = $request->validate([
            'kode_peran' => ['required', Rule::in(Peran::bisaDitugaskan()->pluck('kode'))],
            'cakupan_satuan_id' => ['required', 'integer', Rule::exists('satuan', 'id')->where('aktif', true)->whereNotIn('jenis', \App\Services\Tiket\TiketService::JENIS_POLRES)],
            'berlaku_sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Jakarta')->toDateString()],
        ]);

        $this->pastikanPeranSesuaiSatuan($data['kode_peran'], (string) Satuan::whereKey($data['cakupan_satuan_id'])->value('jenis'));

        // Berlaku sampai akhir hari yang dipilih (WIB).
        $sampai = isset($data['berlaku_sampai'])
            ? \Illuminate\Support\Carbon::parse($data['berlaku_sampai'], 'Asia/Jakarta')->endOfDay()->setTimezone(config('app.timezone'))
            : null;

        $tugas = $this->akun->tambahPeran($request->user(), Pengguna::findOrFail($id), $data['kode_peran'], $data['cakupan_satuan_id'], $sampai,
            ubahMasaBerlaku: array_key_exists('berlaku_sampai', $data));

        $halaman = $this->halamanAkun($request, $id).'#penugasan-peran';
        if ($tugas->berlaku_sampai?->isPast()) {
            return redirect($halaman)->with('galat', 'Peran ini sudah berakhir. Hapus peran yang lama dulu, lalu tambahkan lagi.');
        }

        if (! $tugas->wasRecentlyCreated && ! $tugas->wasChanged()) {
            return redirect($halaman)->with('galat', 'Akun ini sudah punya peran tersebut dengan wilayah yang sama.');
        }

        return redirect($halaman)->with('status', 'Peran disimpan.');
    }

    public function hapusPeran(Request $request, int $id, int $penugasan): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        $item = \App\Models\PenugasanPeran::where('pengguna_id', $id)->whereKey($penugasan)->firstOrFail();
        $this->akun->hapusPeran($request->user(), $item);

        return redirect($this->halamanAkun($request, $id).'#penugasan-peran')->with('status', 'Peran dihapus.');
    }

    public function resetSandi(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);

        $target = Pengguna::findOrFail($id);
        $kataSandi = $this->akun->resetKataSandi($request->user(), $target);

        // Sama dengan akun baru: kata sandi sementara hanya tampil sekali.
        return redirect($this->halamanAkun($request, $id).'#sandi-akun')->with('kata_sandi_baru', ['email' => $target->email, 'kata_sandi' => $kataSandi]);
    }

    public function ubahIdentitasAkun(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);
        $target = Pengguna::findOrFail($id);
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:120'],
            'pangkat' => ['nullable', 'string', 'max:60'],
            'email' => ['required', 'email', 'max:255', Rule::unique('pengguna', 'email')->ignore($target)],
        ]);

        $this->akun->ubahIdentitas($request->user(), $target, $data);

        return redirect($this->halamanAkun($request, $id))->with('status', 'Nama dan username akun disimpan.');
    }

    public function aturSandiAkun(Request $request, int $id): RedirectResponse
    {
        $this->pastikanSuperAdmin($request);
        $target = Pengguna::findOrFail($id);
        $sendiri = $target->is($request->user());
        $aturan = ['password' => $this->aturanSandi(['required'])];
        if ($sendiri) {
            $aturan['current_password'] = ['required', 'string', 'current_password'];
        }
        $data = $request->validate($aturan);
        $halaman = $this->halamanAkun($request, $id);

        if ($sendiri) {
            try {
                $this->akun->gantiKataSandi($request->user(), $data['current_password'], $data['password']);
            } catch (DomainException $e) {
                throw ValidationException::withMessages(['password' => $e->getMessage()]);
            }

            return redirect($halaman)->with('status', 'Kata sandi sudah diganti.');
        }

        $this->akun->resetKataSandi($request->user(), $target, $data['password'], wajibGanti: false);

        return redirect($halaman)->with('status', 'Kata sandi akun disimpan. Pengguna dapat langsung masuk dengan kata sandi baru.');
    }

    private function aturanSandi(array $keharusan): array
    {
        return ['bail', ...$keharusan, 'string', 'min:10', 'confirmed', function ($atribut, $nilai, $gagal): void {
            if (strlen($nilai) > 72 || str_contains($nilai, "\0")) {
                $gagal('Kata sandi maksimal 72 byte dan tidak boleh mengandung karakter null.');
            }
        }];
    }

    private function halamanAkun(Request $request, int $id): string
    {
        return url()->query("/admin/hak-akses/akun/{$id}", Arr::only($request->query(), ['cari', 'satuan_id', 'status', 'page']));
    }

    /** Sistem › Alert: langkah 1 bobot skor, langkah 2 aturan level, langkah 3 bobot urutan. */
    public function parameter(Request $request)
    {
        $this->pastikanHak($request, Hak::AdminParameter);

        // Ambang interaksi lama ikut tampil di sini (bagian penilaian alert) bagi yang boleh mengubahnya.
        $ambang = $request->user()->punyaHak(Hak::AdminKonfigurasi) ? [
            'ambang' => app(SkorEws::class)->ambangAktif(),
            'isuPerLevel' => \App\Models\Isu::query()->selectRaw('level, count(*) as jumlah')->groupBy('level')->pluck('jumlah', 'level'),
        ] : [];

        $parameter = app(\App\Services\Konfigurasi\ParameterService::class);

        return view('admin.parameter', ['parameter' => $parameter->daftar(), 'bobotSkor' => SkorEws::bobot(),
            'urutan' => $parameter->aturan('urutan'), 'kriteria' => \App\Services\Keputusan\Saw::KRITERIA, 'saran' => session('saran_aturan')] + $ambang);
    }

    public function ubahParameter(Request $request, string $kunci): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminParameter);
        $data = $request->validate(['nilai' => ['required', 'string', 'max:1000']], ['nilai.required' => 'Nilainya wajib diisi. Perubahan tidak disimpan.']);

        try {
            app(\App\Services\Konfigurasi\ParameterService::class)->ubah($request->user(), $kunci, $data['nilai']);
        } catch (\DomainException|\InvalidArgumentException $e) {
            return back()->withErrors(['parameter' => $e->getMessage()]);
        }

        return back()->with('status', in_array($kunci, \App\Services\Konfigurasi\ParameterService::KUNCI_HITUNG_ULANG, true)
            ? 'Setelan disimpan. Level semua sentimen sedang dihitung ulang dan selesai dalam beberapa menit.' : 'Setelan disimpan.');
    }

    /** Simulasi: level semua alert seandainya bobot diganti, ditambah penilaian autonomus. Tidak menyimpan apa pun. */
    public function dampakBobot(Request $request, ParameterService $parameter, \App\Services\Ews\LevelOtomatis $level, \App\Services\Ingesti\PengaturanAi $pengaturanAi, \App\Services\Ingesti\KlasifikasiAi $ai): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminParameter);

        try {
            $persen = $parameter->validasiBobot($request->input('bobot'));
        } catch (DomainException $e) {
            return redirect('/admin/parameter#grup-bobot')->withInput()->withErrors(['parameter' => $e->getMessage()]);
        }

        $dampak = $this->hitungDampakBobot($parameter, $level, $persen);
        if (is_string($dampak)) {
            return redirect('/admin/parameter#grup-bobot')->withInput()->withErrors(['parameter' => $dampak]);
        }
        $konfigurasi = $pengaturanAi->aktif();
        $dampak['rekomendasi'] = $konfigurasi === null ? null : $ai->rekomendasiBobot($konfigurasi, \Illuminate\Support\Arr::except($dampak, ['contoh', 'data_pada']));
        $dampak['ai_aktif'] = $konfigurasi !== null;

        return redirect('/admin/parameter#grup-bobot')->withInput()->with('dampak_bobot', $dampak);
    }

    /** Pratinjau dampak yang dimuat ulang tiap bobot diketik (tanpa autonomus, supaya cepat dan tidak menghabiskan kuota). */
    public function pratinjauBobot(Request $request, ParameterService $parameter, \App\Services\Ews\LevelOtomatis $level, \App\Services\Ingesti\PengaturanAi $pengaturanAi)
    {
        $this->pastikanHak($request, Hak::AdminParameter);

        try {
            $persen = $parameter->validasiBobot($request->input('bobot'));
        } catch (DomainException $e) {
            return response($e->getMessage(), 422);
        }

        $dampak = $this->hitungDampakBobot($parameter, $level, $persen);
        if (is_string($dampak)) {
            // 202: halaman mencoba lagi sebentar kemudian.
            return response()->view('admin._bobot-menunggu', ['pesan' => $dampak], 202);
        }

        return view('admin._dampak-bobot', ['dampak' => $dampak + ['rekomendasi' => null, 'ai_aktif' => $pengaturanAi->aktif() !== null, 'langsung' => true]]);
    }

    /**
     * Analisis bobot yang berlaku (cakupan data, aturan di luar bobot, akibat menggeser tiap bobot 10 poin), dimuat setelah
     * halaman terbuka. Dihitung dari bahan yang disiapkan di antrean (BahanBobot), disimpan 10 menit per bobot dan bahan.
     */
    public function analisisBobot(Request $request, ParameterService $parameter, \App\Services\Ews\LevelOtomatis $level, \App\Services\Ews\BahanBobot $bahanBobot)
    {
        $this->pastikanHak($request, Hak::AdminParameter);
        $sekarang = array_map(fn (float $b) => (int) round($b * 100), $parameter->bobotSkor());
        $hasil = $this->denganBahanBobot($bahanBobot, fn (array $siap) => \Illuminate\Support\Facades\Cache::remember(
            'bobot-analisis:'.md5(json_encode([$sekarang, $siap['token']])), 600, fn () => $level->analisisBobot($sekarang, $bahanBobot->potongan($siap))));
        if (is_string($hasil)) {
            return response()->view('admin._bobot-menunggu', ['pesan' => $hasil], 202);
        }

        return view('admin._analisis-bobot', ['analisis' => $hasil, 'sekarang' => $sekarang]);
    }

    /** @return array<string, mixed>|string dampak, atau kalimat untuk admin bila bahannya belum siap */
    private function hitungDampakBobot(ParameterService $parameter, \App\Services\Ews\LevelOtomatis $level, array $persen): array|string
    {
        $bahanBobot = app(\App\Services\Ews\BahanBobot::class);

        return $this->denganBahanBobot($bahanBobot, fn (array $siap) => ['bobot_baru' => $persen, 'bobot_lama' => array_map(fn (float $b) => (int) round($b * 100), $parameter->bobotSkor()),
            'data_pada' => $siap['dibuat']] + $level->simulasiBobot($persen, $bahanBobot->potongan($siap)));
    }

    /**
     * Jalankan $fn dengan bahan bobot yang sudah siap. Bila belum, mulai menyiapkannya di antrean dan kembalikan kalimat
     * untuk admin; halaman mencoba lagi sebentar kemudian.
     */
    private function denganBahanBobot(\App\Services\Ews\BahanBobot $bahanBobot, callable $fn): mixed
    {
        $angka = fn ($n) => number_format((int) $n, 0, ',', '.');
        if ($bahanBobot->hitungUlangBerjalan()) {
            $hitung = \App\Jobs\HitungUlangLevel::status();

            return 'Level semua sentimen sedang dihitung ulang ('.$angka($hitung['diproses']).' sentimen selesai). Dampak bobot muncul setelah selesai.';
        }

        // Dibaca sebelum mulai(), yang memulai ulang pembangunan yang tidak bergerak.
        $sebelum = $bahanBobot->status();
        $macet = $sebelum && $sebelum['keadaan'] !== 'selesai'
            && \Illuminate\Support\Carbon::parse($sebelum['diperbarui'])->lt(now()->subMinutes(\App\Services\Ews\BahanBobot::MACET_MENIT));

        for ($coba = 0; $coba < 2; $coba++) {
            $siap = $bahanBobot->siap();
            if ($siap === null) {
                // Antrean sync (lokal dan pengujian) langsung menyelesaikannya; di server worker yang mengerjakan.
                $bahanBobot->mulai();
                $siap = $bahanBobot->siap();
            }
            if ($siap === null) {
                break;
            }
            try {
                return $fn($siap);
            } catch (\App\Services\Ews\BahanHilang) {
                continue;
            }
        }

        if ($macet) {
            return 'Data dampak belum bisa disiapkan. Proses di server sepertinya berhenti. Minta admin server memeriksanya.';
        }

        return 'Menyiapkan data dampak dari semua sentimen ('.$angka($bahanBobot->status()['diproses'] ?? 0).' sentimen selesai)…';
    }

    public function ubahBobot(Request $request, ParameterService $parameter): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminParameter);

        try {
            $parameter->ubahBobotSkor($request->user(), $request->input('bobot'));
        } catch (DomainException $e) {
            return redirect('/admin/parameter#grup-bobot')->withInput()->withErrors(['parameter' => $e->getMessage()]);
        }

        return redirect('/admin/parameter#grup-bobot')->with('status', 'Bobot skor diperbarui. Level semua sentimen sedang dihitung ulang dan selesai dalam beberapa menit.');
    }

    public function konfigurasi(Request $request, \App\Services\Ingesti\RekomendasiKataKunci $rekomendasi, \App\Services\Ingesti\KesehatanKataKunci $kesehatan)
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);

        return view('admin.konfigurasi', [
            // Kata nonaktif tidak ditampilkan; mengetik ulang kata yang sama mengaktifkannya lagi.
            'kataKunci' => KataKunci::query()->where('aktif', true)->orderBy('kata')->orderBy('kelompok')->get(),
            'kodeKategori' => \App\Services\Ingesti\RekomendasiKataKunci::kodeTopik(),
            // Pilihan kolom Topik: hanya dua belas kategori, urut seperti config.
            'pilihanKategori' => array_intersect_key(\App\Support\Kategori::semua(), config('kategori.topik')),
            'rekomendasi' => $rekomendasi->daftar(\Carbon\CarbonImmutable::now()),
            'kesehatan' => $kesehatan->semua(\Carbon\CarbonImmutable::now()),
            'jadwalTema' => app(\App\Services\Ingesti\JadwalTema::class)->untukForm(),
            'kataTema' => app(\App\Services\Ingesti\JadwalTema::class)->daftarPerTema(),
        ]);
    }

    /** Jadwal tema per jam: inti + tema + varian. Kosongkan semua jam untuk kembali ke 12 kata kunci aktif. */
    public function simpanJadwalTema(Request $request, \App\Services\Ingesti\JadwalTema $jadwalTema): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);
        $data = $request->validate([
            'inti' => ['nullable', 'string', 'max:1000'],
            'tema' => ['nullable', 'string', 'max:20000'],
            'varian' => ['nullable', 'string', 'max:20000'],
            'wajib' => ['nullable', 'string', 'max:5000'],
            'jadwal' => ['nullable', 'array'],
            'jadwal.*' => ['nullable', 'string', 'max:80'],
            'kategori_baru' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(config('kategori.topik', [])))],
        ]);

        $this->jalankan(fn () => $jadwalTema->simpan((string) ($data['inti'] ?? ''), (string) ($data['tema'] ?? ''),
            (string) ($data['varian'] ?? ''), (array) ($data['jadwal'] ?? []), $request->user(), (string) ($data['wajib'] ?? ''), $data['kategori_baru'] ?? null), '', 'jadwal_tema');

        return redirect('/admin/konfigurasi#jadwal-tema')->with('status', 'Jadwal tema disimpan. Berlaku mulai putaran pengambilan terjadwal berikutnya.');
    }

    public function tambahRekomendasi(Request $request): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);
        $data = $request->validate([
            'kata' => ['required', 'string', 'min:2', 'max:120'],
            'topik' => ['required', 'string', Rule::in(\App\Services\Ingesti\RekomendasiKataKunci::kodeTopik()->all())],
            'ganti_id' => ['nullable', 'integer', Rule::exists('kata_kunci', 'id')->where('aktif', true)],
        ], ['ganti_id.exists' => 'Kata yang diganti harus kata yang sedang aktif.']);

        $kata = Str::lower(trim($data['kata']));
        $baru = ['kelompok' => 'utama', 'kata' => $kata, 'topik' => $data['topik'], 'aktif' => true];
        $lama = isset($data['ganti_id']) ? KataKunci::findOrFail($data['ganti_id']) : null;
        $perubahan = $lama ? [['kelompok' => $lama->kelompok, 'kata' => $lama->kata, 'aktif' => false], $baru] : [$baru];
        $this->jalankan(fn () => $this->konfigurasi->ubahKataKunci($request->user(), $perubahan), '');

        return redirect('/admin/konfigurasi#rekomendasi')->with('status', $lama
            ? "‘{$kata}’ menggantikan ‘{$lama->kata}’. Berlaku mulai putaran pengambilan berikutnya."
            : 'Kata kunci ditambahkan. Mulai dipakai di putaran pengambilan berikutnya.');
    }

    public function abaikanRekomendasi(Request $request): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);
        $data = $request->validate(['kata' => ['required', 'string', 'min:2', 'max:120']]);

        $this->jalankan(fn () => $this->konfigurasi->abaikanRekomendasi($request->user(), Str::lower(trim($data['kata']))), '');

        return redirect('/admin/konfigurasi#rekomendasi')->with('status', 'Usulan diabaikan.');
    }

    public function konfigurasiAi(Request $request, \App\Services\Ingesti\PengaturanAi $ai)
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);

        // Semua Polda sekaligus: satu kueri terkelompok atas postingan 7 hari terakhir yang pernah dicek ulang.
        $cekUlang = SumberKonten::query()->whereNotNull('cek_ulang')->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('cek_ulang, count(*) as jumlah, sum(case when cek_ulang_berubah then 1 else 0 end) as berubah')
            ->groupBy('cek_ulang')->get()->keyBy('cek_ulang');

        $hariIni = now('Asia/Jakarta')->startOfDay();
        $barisToken = DB::table('ai_token_harian')
            ->where('tanggal', '>=', $hariIni->copy()->subDays(13)->toDateString())
            ->orderBy('tanggal')->orderBy('provider')->orderBy('model')
            ->get();

        $trenToken = [];
        for ($i = 13; $i >= 0; $i--) {
            $trenToken[$hariIni->copy()->subDays($i)->toDateString()] = ['masuk' => 0, 'keluar' => 0, 'total' => 0, 'panggilan' => 0, 'rincian' => []];
        }
        $perModel = [];
        $totalMasuk = 0;
        $totalKeluar = 0;
        $totalPanggilan = 0;
        foreach ($barisToken as $baris) {
            $tgl = substr((string) $baris->tanggal, 0, 10);
            $masuk = (int) $baris->token_masuk;
            $keluar = (int) $baris->token_keluar;
            $panggilan = (int) $baris->panggilan;
            $total = $masuk + $keluar;
            if (isset($trenToken[$tgl])) {
                $trenToken[$tgl]['masuk'] += $masuk;
                $trenToken[$tgl]['keluar'] += $keluar;
                $trenToken[$tgl]['total'] += $total;
                $trenToken[$tgl]['panggilan'] += $panggilan;
                $trenToken[$tgl]['rincian'][] = [
                    'provider' => $baris->provider,
                    'model' => $baris->model,
                    'masuk' => $masuk,
                    'keluar' => $keluar,
                    'total' => $total,
                    'panggilan' => $panggilan,
                ];
            }
            $kunciModel = $baris->provider.'|'.$baris->model;
            $perModel[$kunciModel] ??= ['provider' => $baris->provider, 'model' => $baris->model, 'masuk' => 0, 'keluar' => 0, 'total' => 0, 'panggilan' => 0];
            $perModel[$kunciModel]['masuk'] += $masuk;
            $perModel[$kunciModel]['keluar'] += $keluar;
            $perModel[$kunciModel]['total'] += $total;
            $perModel[$kunciModel]['panggilan'] += $panggilan;
            $totalMasuk += $masuk;
            $totalKeluar += $keluar;
            $totalPanggilan += $panggilan;
        }
        uasort($perModel, fn (array $a, array $b) => $b['total'] <=> $a['total']);

        $kuotaAi = app(\App\Services\Ingesti\KuotaAi::class);
        $pemakaianHariIni = $kuotaAi->pemakaianHariIni();
        $batasPanggilan = $kuotaAi->kuota();
        $biayaHariIniUsd = $kuotaAi->biayaHariIniUsd();
        $batasBiayaUsd = $kuotaAi->batasBiayaUsd();

        return view('admin.konfigurasi-ai', [
            'ai' => $ai->untukForm(),
            'statusKuota' => [
                'terpakai' => $pemakaianHariIni,
                'kuota' => $batasPanggilan,
                'panggilan_habis' => $batasPanggilan > 0 && $pemakaianHariIni >= $batasPanggilan,
                'biaya_kredit' => \App\Support\Token::dariUsd($biayaHariIniUsd),
                'batas_biaya_kredit' => \App\Support\Token::dariUsd($batasBiayaUsd),
                'biaya_habis' => $batasBiayaUsd > 0 && $biayaHariIniUsd >= $batasBiayaUsd,
            ],
            'gangguanAi' => \App\Services\Ingesti\KlasifikasiAi::gangguanTerakhir(),
            'cadanganAi' => \App\Services\Ingesti\KlasifikasiAi::cadanganTerakhir(),
            'cekUlang' => $cekUlang,
            'koreksi' => \App\Models\KoreksiSentimen::ringkasan(),
            'tokenAi' => [
                'tren' => $trenToken,
                'maks' => max(1, max(array_column($trenToken, 'total'))),
                'masuk' => $totalMasuk,
                'keluar' => $totalKeluar,
                'total' => $totalMasuk + $totalKeluar,
                'panggilan' => $totalPanggilan,
                'per_model' => array_values($perModel),
            ],
            'parameter' => $request->user()->punyaHak(Hak::AdminParameter) ? app(ParameterService::class)->daftar() : [],
        ]);
    }

    public function simpanKonfigurasiAi(Request $request, \App\Services\Ingesti\PengaturanAi $ai): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);
        $apiKey = $request->input('api_key');
        $fallbackApiKey = $request->input('fallback_api_key');
        $request->merge(['api_key' => null, 'fallback_api_key' => null]);
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'provider' => ['required', 'string', 'max:50'],
            // ID model API, bukan nama tampilan: nama berspasi seperti "Model V4.1 Flash" membuat semua panggilan ditolak HTTP 400.
            'model' => ['required_if_accepted:enabled', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/'],
            'provider_name' => ['required_if:provider,custom', 'nullable', 'string', 'max:80'],
            'endpoint' => ['required_if:provider,custom', 'nullable', 'string', 'max:2048'],
            'hapus_kunci' => ['nullable', 'boolean'],
            'fallback_provider' => ['nullable', 'string', 'max:50'],
            'fallback_model' => ['nullable', 'required_with:fallback_provider', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/'],
            'fallback_hapus_kunci' => ['nullable', 'boolean'],
        ], [
            'model.regex' => 'Isi ID model dari penyedia, bukan nama tampilannya: tanpa spasi, misalnya gpt-4.1-mini.',
            'fallback_model.regex' => 'Isi ID model cadangan dari penyedia, bukan nama tampilannya: tanpa spasi, misalnya gemini-2.5-flash.',
        ]);
        validator([
            'api_key' => $apiKey,
            'fallback_api_key' => $fallbackApiKey,
        ], [
            'api_key' => ['nullable', 'string', 'max:500'],
            'fallback_api_key' => ['nullable', 'string', 'max:500'],
        ])->validate();
        $data['api_key'] = $apiKey;
        $data['model'] ??= '';
        $data['fallback_api_key'] = $fallbackApiKey;
        $data['fallback_provider'] ??= '';
        $data['fallback_model'] ??= '';

        try {
            $hasil = $ai->simpan($data + [
                'enabled' => $request->boolean('enabled'),
                'hapus_kunci' => $request->boolean('hapus_kunci'),
                'fallback_hapus_kunci' => $request->boolean('fallback_hapus_kunci'),
            ], $request->user()->id);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ai' => $e->getMessage()]);
        }

        $this->audit->catat($request->user(), 'ai.klasifikasi.ubah', 'pengaturan', null, null, $hasil);

        return redirect('/admin/konfigurasi/ai')->with('status', 'Pengaturan Autonomus disimpan.');
    }

    /** Coba satu teks: hasil autonomus (bila aktif) dibandingkan kamus. Tidak menyimpan apa pun. */
    public function tesAi(Request $request, \App\Services\Ingesti\UjiKlasifikasi $uji): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);
        $data = $request->validate(['teks' => ['required', 'string', 'max:2500']]);

        return redirect('/admin/konfigurasi/ai#tes-ai')->withInput()->with('hasil_tes', $uji->jalankan($data['teks']));
    }

    public function ubahKataKunci(Request $request): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);

        $data = $request->validate(['baris' => ['required', 'string', 'max:20000']]);

        $perubahan = collect(preg_split('/\r\n|\r|\n/', $data['baris']))
            ->map(fn (string $baris) => trim($baris))
            ->filter()
            ->map(function (string $baris) {
                $kolom = array_map('trim', explode(';', $baris));
                if (count($kolom) < 3 || ! in_array($kolom[0], ['utama', 'lanjutan'], true)) {
                    throw ValidationException::withMessages(['baris' => "Baris ini salah tulis: {$baris}. Tulis seperti ini: kelompok;kata;aktif;topik. Topik boleh dikosongkan."]);
                }

                if (count($kolom) > 4 || $kolom[1] === '' || mb_strlen($kolom[1]) > 120 || mb_strlen($kolom[3] ?? '') > 60) {
                    throw ValidationException::withMessages(['baris' => 'Isi kata kunci dan periksa panjang kata serta topik.']);
                }

                return [
                    'kelompok' => $kolom[0],
                    'kata' => Str::lower($kolom[1]),
                    'aktif' => in_array(strtolower($kolom[2]), ['1', 'ya', 'true', 'aktif'], true),
                    'topik' => isset($kolom[3]) ? ($kolom[3] !== '' ? $kolom[3] : 'umum') : null,
                ];
            })
            ->values()
            ->all();

        return $this->jalankan(fn () => $this->konfigurasi->ubahKataKunci($request->user(), $perubahan), 'Kata kunci diperbarui. Berlaku mulai putaran pengambilan berikutnya.');
    }

    public function ubahKategori(Request $request): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);

        $data = $request->validate([
            'kategori' => ['required', 'array'],
            'kategori.*.label' => ['required', 'string', 'max:60'],
            'kategori.*.jenis' => ['nullable', 'in:internal,eksternal'],
        ]);

        return $this->jalankan(fn () => $this->konfigurasi->ubahKategori($request->user(), $data['kategori']), 'Kategori diperbarui.');
    }

    public function ubahAmbang(Request $request): RedirectResponse
    {
        $this->pastikanHak($request, Hak::AdminKonfigurasi);

        // Rendah selalu 0 (kolom tersembunyi); level yang bisa diisi mulai dari 1, sama dengan min di formulir.
        $data = $request->validate([
            'ambang' => ['required', 'array'],
            'ambang.rendah' => ['required', 'integer', 'min:0', 'max:0'],
            'ambang.sedang' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'ambang.tinggi' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'ambang.kritis' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);

        return $this->jalankan(fn () => $this->konfigurasi->ubahAmbang($request->user(), $data['ambang']), 'Batas disimpan. Level semua sentimen sedang dihitung ulang dan selesai dalam beberapa menit.', 'ambang');
    }

    public function rekap(Request $request)
    {
        $this->pastikanRekap($request);

        return view('admin.rekap', ['rekap' => RekapBulanan::orderByDesc('periode')->get()]);
    }

    public function buatRekap(Request $request): RedirectResponse
    {
        $this->pastikanRekap($request);
        $data = $request->validate(['periode' => ['required', 'regex:/^\d{4}-\d{2}$/']]);

        try {
            $this->rekap->buat($data['periode'], $request->user());
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['periode' => $e->getMessage()]);
        }

        return redirect('/admin/rekap')->with('status', 'Rekap '.$data['periode'].' dibuat.');
    }

    public function unduhRekap(Request $request, string $periode)
    {
        abort_unless(\App\Services\Rekap\RekapBulanan::bolehLihat($request->user()), 403, 'Peran Anda tidak bisa membuka rekap nasional.');

        $rekap = RekapBulanan::where('periode', $periode)->whereNull('satuan_id')->firstOrFail();
        $isi = Storage::disk(config('filesystems.default'))->get($rekap->berkas_path);

        if (! is_string($isi) || hash('sha256', $isi) !== $rekap->sha256) {
            $pesan = "Berkas PDF rekap {$periode} hilang atau tidak cocok dengan kode keaslian (SHA-256) yang tercatat, jadi tidak diunduh.";

            return \App\Services\Rekap\RekapBulanan::bolehSusun($request->user())
                ? redirect(url()->query('/admin/rekap', ['periode' => $periode]))->with('galat', $pesan.' Klik "Susun rekap" untuk menyusun ulang periode ini.')
                : back(fallback: '/laporan')->with('galat', $pesan.' Minta Operator atau Super Admin menyusun ulang rekap periode ini.');
        }

        return response($isi, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rekap-'.$periode.'.pdf"',
        ]);
    }

    private function jalankan(callable $aksi, string $pesanSukses, string $kunciGalat = 'konfigurasi'): RedirectResponse
    {
        try {
            $aksi();
        } catch (DomainException $e) {
            throw ValidationException::withMessages([$kunciGalat => $e->getMessage()]);
        }

        return back()->with('status', $pesanSukses);
    }

    /**
     * Rekap disusun Operator (PRD 10.2) dan dapat dilihat Super Admin.
     */
    private function pastikanRekap(Request $request): void
    {
        abort_unless(
            \App\Services\Rekap\RekapBulanan::bolehSusun($request->user()),
            403,
            'Hanya Operator atau Super Admin.',
        );
    }

    /** Peran berdasar Command Center hanya di Mabes (sama dengan AkunService); peran lain di satuan mana pun. */
    private function pastikanPeranSesuaiSatuan(string $kode, string $jenisSatuan): void
    {
        $peran = Peran::where('kode', $kode)->first();
        if ($peran?->dasar === PeranKode::CommandCenter && $jenisSatuan !== 'mabes') {
            throw ValidationException::withMessages(['kode_peran' => $peran->nama.' hanya ditugaskan di satuan tingkat Mabes.']);
        }
    }

    private function pastikanKelolaSatuan(Request $request): void
    {
        abort_unless($request->user()->punyaHak(Hak::AdminSatuan) || $request->user()->punyaHak(Hak::SatuanKelola), 403, 'Peran Anda tidak punya hak akses ke bagian ini.');
    }

    private function pastikanHak(Request $request, Hak $hak): void
    {
        abort_unless($request->user()->punyaHak($hak), 403, 'Peran Anda tidak punya hak akses ke bagian ini.');
    }

    private function pastikanSuperAdmin(Request $request): void
    {
        abort_unless($request->user()->punyaPeran(PeranKode::SuperAdmin), 403, 'Hanya Super Admin yang boleh melakukan ini.');
    }
}
