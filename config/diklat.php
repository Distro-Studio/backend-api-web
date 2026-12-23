<?php

return [
    // false: diklat yang sama sekali belum punya data presensi tetap memberi sertifikat ke semua peserta (cara lama).
    // Ubah ke true setelah absen QR dipakai di frontend.
    'wajib_presensi' => (bool) env('DIKLAT_WAJIB_PRESENSI', false),
];
