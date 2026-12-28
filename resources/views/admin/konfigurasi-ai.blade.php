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
