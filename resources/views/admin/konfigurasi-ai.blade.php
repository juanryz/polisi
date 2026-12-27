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
  <section class="card panel">
  <h3>Token AI per hari</h3>
  @foreach (DB::table('ai_token')->selectRaw('date(created_at) tgl, sum(token) total')->groupBy('tgl')->orderByDesc('tgl')->limit(7)->get() as $h)
    <div>{{ $h->tgl }}: {{ number_format($h->total, 0, ',', '.') }} / 200.000</div>
    <progress max="200000" value="{{ $h->total }}" style="width:100%"></progress>
  @endforeach
  </section>
  @if (! empty($parameter))@include('admin._parameter-grup', ['kodeGrup' => ['autonomus']])@endif
</div>
@endsection
