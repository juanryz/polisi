<?php

/*
 * Contoh postingan berlabel untuk mengukur ketepatan penilai sentimen (php artisan ews:uji-sentimen).
 * Semua teks karangan, bukan postingan asli dan tidak menyebut orang atau kejadian nyata.
 *
 * Label mengikuti KlasifikasiAi::DEFINISI_SENTIMEN, BUKAN keluaran kamus. Bila kamus berbeda dengan label,
 * yang diperbaiki kamusnya; label hanya diubah bila memang keliru menurut definisi itu.
 * Kolom aturan menunjuk butir definisi yang menjadi dasar label:
 *   1 = menyudutkan Polri, a = korban karena tindakan aparat, b = kejahatan atau gangguan keamanan, c = musibah,
 *   2 = prestasi atau pujian, 3 = kegiatan harian atau informasi biasa, 4 = tidak membahas Polri.
 */

return [
    // Positif: keberhasilan, pujian, terima kasih.
    ['label' => 'positif', 'aturan' => 'b', 'teks' => 'Polisi tangkap pelaku pembunuhan ibu rumah tangga, kurang dari 24 jam setelah kejadian'],
    ['label' => 'positif', 'aturan' => 'b', 'teks' => 'Polres berhasil mengungkap kasus pencurian motor lintas kota, 12 unit motor dikembalikan ke pemiliknya'],
    ['label' => 'positif', 'aturan' => 'b', 'teks' => 'Satreskrim ringkus komplotan begal yang meresahkan warga, empat pelaku diamankan'],
    ['label' => 'positif', 'aturan' => 'b', 'teks' => 'Polda bongkar jaringan penipuan online, puluhan korban akhirnya bisa bernapas lega'],
    ['label' => 'positif', 'aturan' => 'b', 'teks' => 'Polsek gagalkan aksi tawuran, belasan senjata tajam disita sebelum ada korban'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Terima kasih pak polisi yang sudah bantu dorong mobil saya yang mogok di tengah hujan'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Salut sama bapak polisi di perempatan ini, tiap pagi sabar menyeberangkan anak sekolah'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Pelayanan SIM di Polres sekarang mantul, gercep dan petugasnya ramah bgt'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Bhabinkamtibmas raih penghargaan setelah merintis perpustakaan keliling untuk anak desa'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Warga memuji polisi yang mengembalikan dompet berisi uang jutaan rupiah kepada pemiliknya'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Keren, laporan kehilangan saya di Polsek selesai lima belas menit dan tidak dipungut biaya'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Polwan ini hebat, juara satu lomba menembak tingkat nasional'],
    ['label' => 'positif', 'aturan' => 'c', 'teks' => 'Aksi sigap anggota Brimob menyelamatkan balita yang terjebak banjir menuai pujian'],
    ['label' => 'positif', 'aturan' => 'c', 'teks' => 'Polisi berhasil menolong nelayan yang tenggelam, keluarga menyampaikan rasa syukur dan terima kasih'],
    ['label' => 'positif', 'aturan' => '2', 'teks' => 'Aku bangga sama polisi yang rela begadang jaga mudik, sehat selalu pak'],

    // Netral: kegiatan harian, informasi biasa, musibah yang ditangani apa adanya.
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Polsek melaksanakan patroli malam di kawasan pertokoan dan terminal'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Kapolres memimpin apel pagi di halaman Mapolres hari Senin'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Satlantas menggelar sosialisasi tertib berlalu lintas di SMA negeri'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Polri membuka pendaftaran bintara mulai bulan depan, simak syaratnya'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Polisi bersama warga kerja bakti membersihkan sampah di bantaran sungai'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Kapolda menghadiri rapat koordinasi persiapan pengamanan pemilu bersama TNI'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Jadwal SIM keliling Polrestabes hari ini ada di dua lokasi, buka pukul 08.00 sampai 12.00'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Seorang warga melapor ke Polsek karena kehilangan sepeda motor, laporan sedang dipelajari petugas'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Polisi mengimbau warga waspada hoaks dan memeriksa kebenaran kabar sebelum menyebarkannya'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Polres menerima audiensi mahasiswa dan mencatat masukan mereka'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Rekayasa lalu lintas diberlakukan polisi selama pawai budaya berlangsung'],
    ['label' => 'netral', 'aturan' => 'c', 'teks' => 'Kecelakaan truk dan motor di jalan lintas, satu orang tewas, polisi mengevakuasi korban ke rumah sakit'],
    ['label' => 'netral', 'aturan' => 'c', 'teks' => 'Polisi membenarkan kebakaran gudang semalam, penyebabnya masih diselidiki'],
    ['label' => 'netral', 'aturan' => 'c', 'teks' => 'Longsor menimpa tiga rumah, anggota Polsek dan BPBD mendata warga yang mengungsi'],
    ['label' => 'netral', 'aturan' => '3', 'teks' => 'Ada yang tahu jam buka pelayanan SKCK di Polres hari Sabtu?'],

    // Negatif: menyudutkan Polri, tindakan aparat, kejahatan, dan gangguan keamanan.
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Sudah tiga bulan lapor kehilangan motor, polisi tidak ada kabar sama sekali'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Percuma lapor polisi, ujung-ujungnya disuruh cari sendiri'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Kena tilang malah ditawari damai di tempat, wani piro katanya'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Mantap pak polisi, yang lapor malah jadi tersangka'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Hebat ya polisi kita, kasus rakyat kecil jalan di tempat, kasus pejabat langsung beres'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Urus surat di Polsek ribet, dilempar ke sana ke mari dari pagi'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Copot Kapolres sekarang juga, sudah gagal melindungi warganya'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Oknum polisi diduga minta uang ke sopir truk, videonya viral'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'Pelayanan SKCK lemot bgt, petugasnya jutek, kecewa sama Polres ini'],
    ['label' => 'negatif', 'aturan' => '1', 'teks' => 'P0lisi kok gitu, ngomongnya kasar ke ibu-ibu penjual sayur'],
    ['label' => 'negatif', 'aturan' => 'a', 'teks' => 'Keluarga menuntut keadilan setelah anaknya meninggal di tahanan Polres dengan tubuh penuh lebam'],
    ['label' => 'negatif', 'aturan' => 'a', 'teks' => 'Korban salah tangkap mengaku dipukuli polisi agar mengakui perbuatan yang tidak dilakukannya'],
    ['label' => 'negatif', 'aturan' => 'a', 'teks' => 'Mahasiswa luka di kepala dipukul aparat saat demo, polisi belum memberi penjelasan'],
    ['label' => 'negatif', 'aturan' => 'b', 'teks' => 'Seorang pedagang ditemukan tewas dibunuh di rumahnya, pelaku masih buron'],
    ['label' => 'negatif', 'aturan' => 'b', 'teks' => 'Bentrok dua kelompok pemuda pecah semalam, beberapa rumah rusak dilempari batu'],
    ['label' => 'negatif', 'aturan' => 'b', 'teks' => 'Begal kembali beraksi di jalan sepi, motor korban dibawa kabur'],
    ['label' => 'negatif', 'aturan' => 'b', 'teks' => 'Kelompok bersenjata menembaki warga di pegunungan, dua orang meninggal'],
    ['label' => 'negatif', 'aturan' => 'c', 'teks' => 'Ambulans telat gara-gara macet, polisi di lokasi cuma menonton dan tidak mengatur jalan'],

    // Lain: tidak membahas Polri dan tidak memuat kejahatan.
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Pantai ini lagi ramai, tiket masuknya cuma sepuluh ribu'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Konser semalam mantap, penyanyinya ramah sama penonton'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Bupati meresmikan jembatan baru penghubung dua kecamatan'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Kampus membuka beasiswa untuk mahasiswa baru tahun depan'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Resep sambal bawang yang awet seminggu di kulkas'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Paket belanja online datangnya lambat, kecewa sama kurirnya'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Harga cabai di pasar naik lagi, ibu-ibu mengeluh'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Timnas menang dua gol tanpa balas, suporter bersorak'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Jalan depan rumah rusak parah, semoga dinas PU cepat memperbaiki'],
    ['label' => 'lain', 'aturan' => '4', 'teks' => 'Film horor terbaru ini buruk, ceritanya mudah ditebak'],
    ['label' => 'lain', 'aturan' => 'c', 'teks' => 'Gempa terasa pelan di kota kami tadi subuh, tidak ada kerusakan'],
];
