<?php

namespace App\Services\Sentimen;

/** Membandingkan jawaban satu penilai sentimen dengan label contoh. Penilainya bebas: kamus sekarang, autonomus bila nanti perlu diukur. */
class UjiKetepatan
{
    public const LABEL = ['positif', 'netral', 'negatif', 'lain'];

    /**
     * @param  list<array{label: string, aturan: string, teks: string}>  $contoh
     * @param  callable(string): string  $penilai  teks => label
     * @return array{total: int, benar: int, matriks: array<string, array<string, int>>, salah: array<int, string>} matriks[label seharusnya][jawaban]; salah: urutan contoh => jawaban yang keliru
     */
    public function hitung(array $contoh, callable $penilai): array
    {
        $matriks = array_fill_keys(self::LABEL, array_fill_keys(self::LABEL, 0));
        $salah = [];
        foreach ($contoh as $i => $c) {
            $jawaban = $penilai($c['teks']);
            $matriks[$c['label']][$jawaban]++;
            if ($jawaban !== $c['label']) {
                $salah[$i] = $jawaban;
            }
        }

        return ['total' => count($contoh), 'benar' => count($contoh) - count($salah), 'matriks' => $matriks, 'salah' => $salah];
    }
}
