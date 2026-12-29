@extends('layouts.app')
@section('galat-lokal', '1')

@section('gaya-c', '1')
@section('judul', 'Autonomus')
@section('petunjuk', 'Autonomus membaca sentimen, topik, dan wilayah tiap konten baru. Bila nonaktif atau gagal, sistem memakai kamus kata.')

@push('kepala-akhir')
<link rel="stylesheet" href="/assets/css/admin-c.css?v={{ filemtime(public_path('assets/css/admin-c.css')) }}">
@endpush

@section('isi')
<div class="pg-admin-config pg-ai-settings adc-rapat">
  @if ($errors->any())
    <div class="callout bad config-errors" role="alert">{{ $errors->first() }}</div>
  @endif

  @php
    $namaProviderAktif = $ai['aktif_provider'] ? ($ai['providers'][$ai['aktif_provider']] ?? $ai['aktif_provider']) : null;
    $namaFallback = $ai['fallback_provider'] ? ($ai['providers'][$ai['fallback_provider']] ?? $ai['fallback_provider']) : null;
    $waktuGangguan = is_string($gangguanAi['waktu'] ?? null) ? \App\Support\Zona::waktu(\Illuminate\Support\Carbon::parse($gangguanAi['waktu'])) : null;
    $waktuCadangan = is_string($cadanganAi['waktu'] ?? null) ? \App\Support\Zona::waktu(\Illuminate\Support\Carbon::parse($cadanganAi['waktu'])) : null;
    $sumberLabel = match ($ai['aktif_sumber'] ?? null) {
        'ui' => 'Pengaturan UI',
        'env' => 'Cadangan env (GROQ_API_KEY)',
        default => 'Nonaktif',
    };
    $persenKuota = $statusKuota['kuota'] > 0 ? min(100, (int) round($statusKuota['terpakai'] / $statusKuota['kuota'] * 100)) : null;
    $hasilTes = session('hasil_tes');
  @endphp

  @if ($cadanganAi)
    <div class="callout warn ai-peringatan" id="info-cadangan-ai" role="status">
      <strong>Panggilan terakhir dilayani provider cadangan.</strong>
      <span>
        Cadangan: {{ $ai['providers'][$cadanganAi['provider'] ?? ''] ?? ($cadanganAi['provider'] ?? '—') }}
        (<code>{{ $cadanganAi['model'] ?? '—' }}</code>) menggantikan provider utama
        {{ $ai['providers'][$cadanganAi['utama_provider'] ?? ''] ?? ($cadanganAi['utama_provider'] ?? '—') }}
        (<code>{{ $cadanganAi['utama_model'] ?? '—' }}</code>) karena
        @if (($cadanganAi['penyebab'] ?? null) === 'rate_limit')
          kuota / batas laju (HTTP {{ $cadanganAi['status_http'] ?? 429 }})
        @else
          kuota harian lokal habis
        @endif
        @if ($waktuCadangan) · {{ $waktuCadangan }}@endif.
        Penanda ini otomatis hilang setelah provider utama berhasil lagi.
      </span>
    </div>
  @endif

  @if ($gangguanAi)
    <div class="callout bad ai-peringatan" id="peringatan-kuota-ai" role="alert">
      <strong>
        @if (($gangguanAi['jenis'] ?? null) === 'rate_limit')
          Penyedia AI menolak karena kuota / batas laju (HTTP {{ $gangguanAi['status_http'] ?? 429 }}).
        @else
          Kuota harian lokal Autonomus telah habis.
        @endif
      </strong>
      <span>
        Provider: {{ $ai['providers'][$gangguanAi['provider'] ?? ''] ?? ($gangguanAi['provider'] ?? '—') }}
        ({{ $gangguanAi['model'] ?? '—' }})@if ($waktuGangguan) · Kejadian terakhir: {{ $waktuGangguan }}@endif.
        Peringatan ini otomatis hilang setelah panggilan berikutnya berhasil.
      </span>
    </div>
  @elseif ($statusKuota['panggilan_habis'] || $statusKuota['biaya_habis'])
    <div class="callout bad ai-peringatan" id="peringatan-kuota-ai" role="alert">
      <strong>Kuota harian Autonomus sudah mencapai batas hari ini.</strong>
      <span>Penilaian sementara memakai kamus kata sampai batas harian dibuka kembali besok (WIB).</span>
    </div>
  @endif

  <section class="card panel" id="status-ai" aria-labelledby="judul-status-ai">
    <div class="panel-head">
      <div>
        <h3 id="judul-status-ai">Status layanan &amp; kuota hari ini</h3>
        <p class="sub">Ringkasan provider aktif dan pemakaian kuota harian (WIB). Selama gangguan atau kuota habis, sistem memakai kamus kata.</p>
      </div>
      <span class="pg-status {{ $ai['aktif_provider'] && ! $statusKuota['panggilan_habis'] && ! $statusKuota['biaya_habis'] && ! $gangguanAi ? 'ok' : 'warn' }}">
        <span class="pg-dot" aria-hidden="true"></span>
        {{ $ai['aktif_provider'] ? ($gangguanAi ? 'Terkendala kuota' : 'Aktif') : 'Nonaktif' }}
      </span>
    </div>
    <dl class="ai-ringkas">
      <div>
        <dt>Provider &amp; model aktif</dt>
        <dd>
          @if ($ai['aktif_provider'])
            {{ $namaProviderAktif }} · <code>{{ $ai['aktif_model'] }}</code>
          @else
            Tidak aktif @if ($ai['alasan_nonaktif'])<small class="ai-muted">({{ $ai['alasan_nonaktif'] }})</small>@endif
          @endif
        </dd>
      </div>
      <div>
        <dt>Sumber konfigurasi</dt>
        <dd>{{ $sumberLabel }}</dd>
      </div>
      <div>
        <dt>Provider cadangan</dt>
        <dd>
          @if ($ai['fallback_provider'] && $ai['has_fallback_api_key'])
            {{ $namaFallback }} · <code>{{ $ai['fallback_model'] }}</code>
          @elseif ($ai['fallback_provider'])
            {{ $namaFallback }} <small class="ai-muted">(kunci belum tersedia)</small>
          @else
            <small class="ai-muted">Tidak dipasang</small>
          @endif
        </dd>
      </div>
      <div>
        <dt>Panggilan hari ini (WIB)</dt>
        <dd>
          {{ number_format($statusKuota['terpakai'], 0, ',', '.') }}
          @if ($statusKuota['kuota'] > 0)
            / {{ number_format($statusKuota['kuota'], 0, ',', '.') }} ({{ $persenKuota }}%)
          @else
            <small class="ai-muted">(tanpa batas panggilan)</small>
          @endif
        </dd>
      </div>
      <div>
        <dt>Kredit biaya terjadwal hari ini</dt>
        <dd>
          @if ($statusKuota['batas_biaya_kredit'] > 0)
            {{ \App\Support\Token::format($statusKuota['biaya_kredit']) }} / {{ \App\Support\Token::format($statusKuota['batas_biaya_kredit']) }}
          @else
            <small class="ai-muted">(tidak dibatasi biaya)</small>
          @endif
        </dd>
      </div>
    </dl>
  </section>

  <section class="card panel" id="pengaturan-ai" aria-labelledby="judul-pengaturan-ai">
    <div class="panel-head">
      <div>
        <h3 id="judul-pengaturan-ai">Pengaturan provider &amp; model</h3>
        <p class="sub">Pengaturan yang disimpan di sini selalu diprioritaskan di atas cadangan env (<code>GROQ_API_KEY</code>). API key disimpan terenkripsi dan tidak pernah ditampilkan kembali.</p>
      </div>
    </div>
    <form method="post" action="/admin/konfigurasi/ai" class="adc-form is-dua ai-config-form" autocomplete="off">
      @csrf
      <label class="is-penuh ai-toggle-label">
        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $ai['enabled']))>
        <span>Aktifkan penilaian Autonomus</span>
      </label>

      <div class="ai-field">
        <label for="ai-provider">Provider</label>
        <select id="ai-provider" name="provider" required>
          @foreach ($ai['providers'] as $kode => $label)
            <option value="{{ $kode }}" @selected(old('provider', $ai['provider']) === $kode)>{{ $label }}</option>
          @endforeach
        </select>
      </div>

      <div class="ai-field">
        <label for="ai-model">ID Model</label>
        <input id="ai-model" type="text" name="model" value="{{ old('model', $ai['model']) }}" maxlength="120" placeholder="mis. gemini-2.5-flash atau openai/gpt-oss-20b" pattern="[A-Za-z0-9][A-Za-z0-9._:/-]*" autocomplete="off">
        <span class="adc-bantu">Gunakan ID model API tanpa spasi, misalnya <code>gemini-2.5-flash</code>, <code>openai/gpt-oss-20b</code>, <code>gpt-4.1-mini</code>, atau <code>deepseek-chat</code>.</span>
      </div>

      <div class="ai-field is-penuh">
        <label for="ai-api-key">API Key</label>
        <input id="ai-api-key" type="password" name="api_key" value="" maxlength="500" placeholder="Kosongkan untuk mempertahankan kunci lama" autocomplete="new-password" spellcheck="false">
        <span class="adc-bantu" id="ai-key-status">
          @if ($ai['has_api_key'])
            Kunci tersimpan untuk provider ini. Kosongkan kolom bila tidak ingin menggantinya.
          @elseif ($ai['provider'] === 'groq' && $ai['has_groq_env'] && ! $ai['ui_saved'])
            Saat ini memakai cadangan env <code>GROQ_API_KEY</code>. Isi kolom ini untuk beralih ke kunci tersimpan di UI.
          @else
            Belum ada kunci tersimpan untuk provider ini.
          @endif
        </span>
      </div>

      @if ($ai['has_api_key'])
        <label class="is-penuh ai-toggle-label">
          <input type="checkbox" name="hapus_kunci" value="1">
          <span>Hapus kunci tersimpan untuk provider terpilih</span>
        </label>
      @endif

      <div class="is-penuh ai-subbagian">
        <h4>Provider cadangan otomatis (opsional)</h4>
        <p class="adc-bantu">Dipakai satu kali bila provider utama gagal karena HTTP 429 atau kuota lokal habis. Kegagalan lain (400, 5xx, timeout) tidak memicu cadangan. Kosongkan untuk mematikan.</p>
      </div>

      <div class="ai-field">
        <label for="ai-fallback-provider">Provider cadangan</label>
        <select id="ai-fallback-provider" name="fallback_provider">
          <option value="" @selected(old('fallback_provider', $ai['fallback_provider']) === '')>— Tidak ada (cadangan nonaktif) —</option>
          @foreach ($ai['providers'] as $kode => $label)
            <option value="{{ $kode }}" @selected(old('fallback_provider', $ai['fallback_provider']) === $kode)>{{ $label }}</option>
          @endforeach
        </select>
      </div>

      <div class="ai-field">
        <label for="ai-fallback-model">ID Model cadangan</label>
        <input id="ai-fallback-model" type="text" name="fallback_model" value="{{ old('fallback_model', $ai['fallback_model']) }}" maxlength="120" placeholder="mis. gemini-2.5-flash" pattern="[A-Za-z0-9][A-Za-z0-9._:/-]*" autocomplete="off">
      </div>

      <div class="ai-field is-penuh">
        <label for="ai-fallback-api-key">API Key cadangan</label>
        <input id="ai-fallback-api-key" type="password" name="fallback_api_key" value="" maxlength="500" placeholder="Kosongkan untuk mempertahankan kunci cadangan lama" autocomplete="new-password" spellcheck="false">
        <span class="adc-bantu" id="ai-fallback-key-status">
          @if ($ai['has_fallback_api_key'])
            Kunci cadangan tersimpan. Kosongkan kolom bila tidak ingin menggantinya.
          @else
            Belum ada kunci cadangan tersimpan.
          @endif
        </span>
      </div>

      @if ($ai['has_fallback_api_key'])
        <label class="is-penuh ai-toggle-label">
          <input type="checkbox" name="fallback_hapus_kunci" value="1">
          <span>Hapus kunci tersimpan untuk provider cadangan</span>
        </label>
      @endif

      <div class="is-penuh ai-form-actions">
        <button class="fd-btn fd-btn-primary" type="submit">Simpan pengaturan</button>
      </div>
    </form>
  </section>

  <section class="card panel" id="tes-ai" aria-labelledby="judul-tes-ai">
    <div class="panel-head">
      <div>
        <h3 id="judul-tes-ai">Tes penilaian teks</h3>
        <p class="sub">Uji satu teks menggunakan konfigurasi aktif saat ini dan bandingkan dengan kamus kata. Tidak menyimpan postingan apa pun.</p>
      </div>
    </div>
    <form method="post" action="/admin/konfigurasi/ai/tes" class="adc-form">
      @csrf
      <div class="ai-field">
        <label for="ai-tes-teks">Teks contoh</label>
        <textarea id="ai-tes-teks" name="teks" rows="3" maxlength="2500" required placeholder="Tulis contoh judul atau isi postingan…">{{ old('teks') }}</textarea>
      </div>
      <div class="ai-form-actions">
        <button class="fd-btn" type="submit">Tes Autonomus</button>
      </div>
    </form>
    @if (is_array($hasilTes))
      <div class="ai-tes-hasil">
        <p class="callout {{ ($hasilTes['status'] ?? '') === 'ai' ? 'info' : 'warn' }}">
          @if (($hasilTes['status'] ?? '') === 'ai')
            Hasil dari Autonomus berhasil diterima.
          @elseif (($hasilTes['status'] ?? '') === 'nonaktif')
            Autonomus sedang nonaktif; hasil memakai kamus kata.
          @else
            Panggilan ke penyedia AI gagal atau ditolak; hasil memakai kamus kata.
          @endif
        </p>
        <div class="table-wrap">
          <table class="tix pg-tbl">
            <thead>
              <tr>
                <th scope="col">Aspek</th>
                <th scope="col">Autonomus</th>
                <th scope="col">Kamus</th>
                <th scope="col">Dipakai</th>
              </tr>
            </thead>
            <tbody>
              @foreach ($hasilTes['baris'] ?? [] as $baris)
                <tr>
                  <td>{{ $baris['nama'] }}</td>
                  <td>{{ $baris['ai'] ?? '—' }}</td>
                  <td>{{ $baris['kamus'] ?? '—' }}</td>
                  <td><strong>{{ $baris['dipakai'] ?? '—' }}</strong></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    @endif
  </section>

  <script>
  (() => {
    const providerEl = document.getElementById('ai-provider');
    const modelEl = document.getElementById('ai-model');
    const statusEl = document.getElementById('ai-key-status');
    if (!providerEl || !modelEl || !statusEl) return;
    // Hanya memuat nama model dan daftar kode provider (tanpa API key).
    const models = @json($ai['models']);
    const keyProviders = new Set(@json($ai['key_providers']));
    const hasGroqEnv = @json((bool) $ai['has_groq_env']);
    const uiSaved = @json((bool) $ai['ui_saved']);
    const fbProviderEl = document.getElementById('ai-fallback-provider');
    const fbStatusEl = document.getElementById('ai-fallback-key-status');
    const savedFbProvider = @json($ai['fallback_provider']);
    const hasFbKey = @json((bool) $ai['has_fallback_api_key']);
    providerEl.addEventListener('change', () => {
      const p = providerEl.value;
      modelEl.value = models[p] || '';
      if (keyProviders.has(p)) {
        statusEl.textContent = 'Kunci tersimpan untuk provider ini. Kosongkan kolom bila tidak ingin menggantinya.';
      } else if (p === 'groq' && hasGroqEnv && !uiSaved) {
        statusEl.textContent = 'Saat ini memakai cadangan env GROQ_API_KEY. Isi kolom ini untuk beralih ke kunci tersimpan di UI.';
      } else {
        statusEl.textContent = 'Belum ada kunci tersimpan untuk provider ini.';
      }
    });
    if (fbProviderEl && fbStatusEl) {
      fbProviderEl.addEventListener('change', () => {
        if (fbProviderEl.value && fbProviderEl.value === savedFbProvider && hasFbKey) {
          fbStatusEl.textContent = 'Kunci cadangan tersimpan. Kosongkan kolom bila tidak ingin menggantinya.';
        } else if (!fbProviderEl.value) {
          fbStatusEl.textContent = 'Provider cadangan nonaktif.';
        } else {
          fbStatusEl.textContent = 'Isi API key cadangan untuk provider yang dipilih.';
        }
      });
    }
  })();
  </script>

  @php
    $totalCek = (int) $cekUlang->sum('jumlah');
    $totalUbah = (int) $cekUlang->sum('berubah');
    $namaPemicu = ['negatif_berat' => 'Negatif berat', 'ragu' => 'Ragu', 'sampel' => 'Sampel acak', 'berisiko' => 'Netral berisiko'];
  @endphp
  <section class="card panel" id="cek-ulang-ai" aria-labelledby="judul-cek-ulang">
    <div class="panel-head"><div><h3 id="judul-cek-ulang">Penilaian kedua Autonomus (7 hari)</h3><p class="sub">Penilaian kedua Autonomus memeriksa postingan negatif berat, yang meragukan, sampel acak, dan netral atau positif yang berisiko (hari ini). Semua Polda dihitung.</p></div></div>
    <dl class="ai-ringkas">
      <div><dt>Dicek ulang</dt><dd>{{ number_format($totalCek, 0, ',', '.') }}</dd></div>
      <div><dt>Berubah</dt><dd>{{ number_format($totalUbah, 0, ',', '.') }}@if ($totalCek > 0) ({{ round($totalUbah / $totalCek * 100) }}%)@endif</dd></div>
      @foreach ($namaPemicu as $kode => $nama)
        @php $baris = $cekUlang->get($kode); @endphp
        <div><dt>{{ $nama }}</dt><dd>{{ number_format((int) ($baris->jumlah ?? 0), 0, ',', '.') }} dicek, {{ number_format((int) ($baris->berubah ?? 0), 0, ',', '.') }} berubah</dd></div>
      @endforeach
      <div><dt>Koreksi manual ke negatif</dt><dd>{{ number_format($koreksi['tujuh_hari'], 0, ',', '.') }} dalam 7 hari, {{ number_format($koreksi['semua'], 0, ',', '.') }} seluruhnya (dari belum dinilai {{ $koreksi['per_asal']['belum_dinilai'] }}, netral {{ $koreksi['per_asal']['netral'] }}, positif {{ $koreksi['per_asal']['positif'] }})</dd></div>
    </dl>
  </section>

  <section class="card panel" id="token-ai" aria-labelledby="judul-token-ai">
    @php
      $formatRingkas = fn (int $n): string => match (true) {
          $n >= 1_000_000 => rtrim(rtrim(number_format($n / 1_000_000, 1, ',', '.'), '0'), ',').' jt',
          $n >= 1_000 => rtrim(rtrim(number_format($n / 1_000, 1, ',', '.'), '0'), ',').' rb',
          default => number_format($n, 0, ',', '.'),
      };
      $labelHari = fn (string $tgl) => \Illuminate\Support\Carbon::parse($tgl, 'Asia/Jakarta')->locale('id')->translatedFormat('l, j M Y');
    @endphp
    <div class="panel-head">
      <div>
        <h3 id="judul-token-ai">Pemakaian token AI (14 hari)</h3>
        <p class="sub">Akumulasi token masuk dan keluar harian (WIB) dari respons sukses yang membawa data usage.</p>
      </div>
      <span class="sub">total {{ number_format($tokenAi['total'], 0, ',', '.') }} · {{ number_format($tokenAi['panggilan'], 0, ',', '.') }} panggilan</span>
    </div>
    <div class="ai-token-legenda" aria-hidden="true">
      <span><i class="is-masuk"></i>Token masuk: {{ number_format($tokenAi['masuk'], 0, ',', '.') }}</span>
      <span><i class="is-keluar"></i>Token keluar: {{ number_format($tokenAi['keluar'], 0, ',', '.') }}</span>
    </div>
    <div class="pg-chart">
      <div class="pg-cols empat-belas">
        @foreach ($tokenAi['tren'] as $tanggal => $hari)
          @php
            $tMasuk = $hari['masuk'] / $tokenAi['maks'] * 85;
            $tKeluar = $hari['keluar'] / $tokenAi['maks'] * 85;
          @endphp
          <div class="pg-col ai-tok-col" tabindex="0" aria-label="{{ $labelHari($tanggal) }}: {{ number_format($hari['total'], 0, ',', '.') }} token (masuk {{ number_format($hari['masuk'], 0, ',', '.') }}, keluar {{ number_format($hari['keluar'], 0, ',', '.') }}, {{ number_format($hari['panggilan'], 0, ',', '.') }} panggilan)">
            <span class="pg-info" role="tooltip">
              <b>{{ $labelHari($tanggal) }}</b>
              <span><em>Masuk</em>{{ number_format($hari['masuk'], 0, ',', '.') }}</span>
              <span><em>Keluar</em>{{ number_format($hari['keluar'], 0, ',', '.') }}</span>
              <span><em>Total</em>{{ number_format($hari['total'], 0, ',', '.') }}</span>
              <span><em>Panggilan</em>{{ number_format($hari['panggilan'], 0, ',', '.') }}</span>
              @if ($hari['rincian'] !== [])
                <small class="ai-tok-tip-sep">Per provider / model</small>
                @foreach ($hari['rincian'] as $r)
                  <span><em>{{ $r['provider'] }} / {{ $r['model'] }}</em>{{ number_format($r['total'], 0, ',', '.') }}</span>
                @endforeach
              @else
                <small>Tidak ada pemakaian token</small>
              @endif
            </span>
            <span class="n">{{ $hari['total'] > 0 ? $formatRingkas($hari['total']) : '0' }}</span>
            <div class="ai-tok-bar">
              @if ($hari['keluar'] > 0)<i class="is-keluar" style="height: {{ max(0.5, $tKeluar) }}%"></i>@endif
              @if ($hari['masuk'] > 0)<i class="is-masuk" style="height: {{ max(0.5, $tMasuk) }}%"></i>@endif
              @if ($hari['total'] === 0)<i class="is-kosong"></i>@endif
            </div>
          </div>
        @endforeach
      </div>
      <div class="pg-xlabels empat-belas" aria-hidden="true">
        @foreach ($tokenAi['tren'] as $tanggal => $hari)
          <div><b>{{ \Illuminate\Support\Carbon::parse($tanggal, 'Asia/Jakarta')->locale('id')->isoFormat('D MMM') }}</b></div>
        @endforeach
      </div>
    </div>
    @if ($tokenAi['total'] === 0)
      <p class="pg-empty">Belum ada pemakaian token tercatat dalam 14 hari terakhir.</p>
    @else
      <div class="table-wrap ai-tok-table">
        <table class="tix pg-tbl">
          <thead>
            <tr>
              <th scope="col">Provider</th>
              <th scope="col">Model</th>
              <th scope="col" class="num">Panggilan</th>
              <th scope="col" class="num">Token masuk</th>
              <th scope="col" class="num">Token keluar</th>
              <th scope="col" class="num">Total</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($tokenAi['per_model'] as $m)
              <tr>
                <td>{{ $m['provider'] }}</td>
                <td><code>{{ $m['model'] }}</code></td>
                <td class="num">{{ number_format($m['panggilan'], 0, ',', '.') }}</td>
                <td class="num">{{ number_format($m['masuk'], 0, ',', '.') }}</td>
                <td class="num">{{ number_format($m['keluar'], 0, ',', '.') }}</td>
                <td class="num">{{ number_format($m['total'], 0, ',', '.') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </section>

  @if (! empty($parameter))@include('admin._parameter-grup', ['kodeGrup' => ['autonomus']])@endif
</div>
@endsection
