<?php

namespace App\Services\Ingesti;

use RuntimeException;

/** Satu akun Apify tidak bisa dipakai (key ditolak atau batas bulanannya habis). Key berikutnya masih boleh dicoba. */
class AkunApifyTidakSiap extends RuntimeException {}
