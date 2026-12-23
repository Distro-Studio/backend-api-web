<?php

namespace App\Helpers;

use Carbon\Carbon;
use App\Helpers\RandomHelper;
use App\Services\Payroll\Pph21Calculator;
use App\Services\Payroll\PremiCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CalculateHelper
{
    public static function calculatedTHR($dataKaryawan)
    {
        $thr = 0;
        // $tglMulaiKerja = Carbon::parse($dataKaryawan->tgl_masuk);
        $tglMulaiKerja = Carbon::parse(RandomHelper::convertToDateString($dataKaryawan->tgl_masuk));
        $masaKerja = $tglMulaiKerja->diffInMonths(Carbon::now('Asia/Jakarta'));

        if ($dataKaryawan->status_karyawan == "Tetap") {
            if ($masaKerja <= 12) {
                $thr = ($masaKerja / 12) * $dataKaryawan->gaji_pokok;
            } else {
                $thr = $dataKaryawan->gaji_pokok;
            }
        }
        Log::info("Karyawan dengan masa kerja: $masaKerja dari {$tglMulaiKerja}, dengan thr $thr");

        return $thr;
    }

    // public static function calculatedPremi($data_karyawan_id, $penghasilanBruto, $gajiPokok)
    // {
    //     // Ambil data premi yang dipilih untuk karyawan ini dari tabel pengurang_gajis
    //     $premis = DB::table('pengurang_gajis')
    //         ->join('premis', 'pengurang_gajis.premi_id', '=', 'premis.id')
    //         ->where('pengurang_gajis.data_karyawan_id', $data_karyawan_id)
    //         ->select('premis.*')
    //         ->get();

    //     $totalPremi = 0;

    //     foreach ($premis as $premi) {
    //         $premiAmount = 0;
    //         $basisGaji = $penghasilanBruto;
    //         if ($premi->kategori_potongan_id == 2) { // gaji pokok
    //             $basisPengkali = $gajiPokok;
    //         } else {
    //             $basisPengkali = $basisGaji;
    //         }

    //         // Terapkan minimal maksimal rate jika ada
    //         if (!is_null($premi->minimal_rate)) {
    //             $basisPengkaliRate = max($basisPengkali, $premi->minimal_rate);
    //             Log::info("Minimal rate: {$premi->minimal_rate} premi ID: {$premi->id} sumber potongan: {$basisPengkali}");
    //         }
    //         if (!is_null($premi->maksimal_rate)) {
    //             $basisPengkaliRate = min($basisPengkali, $premi->maksimal_rate);
    //             Log::info("Maksimal rate: {$premi->maksimal_rate} premi ID: {$premi->id} sumber potongan: {$basisPengkali}");
    //         }

    //         if ($premi->id == 1) { // BPJS Kesehatan
    //             // Ambil keluarga yang terdaftar BPJS
    //             $dataKeluargas = DB::table('data_keluargas')
    //                 ->where('data_karyawan_id', $data_karyawan_id)
    //                 ->where('is_bpjs', 1)
    //                 ->get();

    //             // Keluarga Inti
    //             $keluargaInti = $dataKeluargas->whereIn('hubungan', ['Suami', 'Istri', 'Anak Ke-1', 'Anak Ke-2', 'Anak Ke-3']);
    //             $keluargaLainnya = $dataKeluargas->whereIn('hubungan', ['Anak Ke-4', 'Anak Ke-5', 'Bapak', 'Ibu', 'Bapak Mertua', 'Ibu Mertua']);

    //             // Hitung premi untuk karyawan
    //             $premi_bpjs_kes = ($premi->besaran_premi / 100) * $basisPengkaliRate;

    //             // Premi keluarga inti hanya dihitung sekali, tidak perlu hitung untuk setiap anggota
    //             $totalPremiKeluargaInti = $keluargaInti->isNotEmpty() ? $premi_bpjs_kes : 0;

    //             // Hitung premi untuk keluarga lainnya (1% untuk setiap anggota keluarga lainnya)
    //             $totalPremiKeluargaLainnya = $premi_bpjs_kes * $keluargaLainnya->count();

    //             // Jika karyawan tidak memiliki keluarga BPJS, hanya hitung premi untuk karyawan saja
    //             if ($dataKeluargas->isEmpty()) {
    //                 $premiAmount = $premi_bpjs_kes;
    //                 Log::info("Calculated BPJS Kesehatan premi: {$premiAmount} untuk karyawan ID: {$data_karyawan_id} tanpa keluarga BPJS.");
    //             } else {
    //                 $premiAmount = $premi_bpjs_kes + $totalPremiKeluargaInti + $totalPremiKeluargaLainnya;
    //                 Log::info("Calculated BPJS Kesehatan premi: {$premiAmount} untuk karyawan ID: {$data_karyawan_id}, Total premi keluarga inti: {$totalPremiKeluargaInti}, Total premi keluarga lainnya: {$totalPremiKeluargaLainnya}");
    //             }
    //         } else {
    //             // Cek has_custom_formula true
    //             if ($premi->has_custom_formula) {
    //                 if ($premi->jenis_premi == 0) { // Persentase
    //                     $premiAmount = ($premi->besaran_premi / 100) * $basisPengkaliRate;
    //                 } else {
    //                     $premiAmount = $premi->besaran_premi;
    //                 }
    //                 Log::info("Calculated custom premi: {$premiAmount} premi ID: {$premi->id}");
    //             } else {
    //                 if ($premi->jenis_premi == 0) { // Persentase
    //                     $premiAmount = ($premi->besaran_premi / 100) * $basisPengkali;
    //                 } else {
    //                     $premiAmount = $premi->besaran_premi;
    //                 }
    //                 Log::info("Calculated premi: {$premiAmount} premi ID: {$premi->id}");
    //             }
    //         }
    //         $totalPremi += $premiAmount;
    //     }

    //     return $totalPremi;
    // }
    public static function calculatedPremi($data_karyawan_id, $penghasilanBruto, $penghasilanBrutoTotal, $gajiPokok)
    {
        return (new PremiCalculator())->untukKaryawan($data_karyawan_id, $penghasilanBruto, $penghasilanBrutoTotal, $gajiPokok)->sum('besaran');
    }

    public static function calculatedTagihanPotongan($dataKaryawan)
    {
        $totalPotonganPerBulan = 0;
        $potonganDetails = [];

        $tagihanPotongans = DB::table('tagihan_potongans')
            ->where('data_karyawan_id', $dataKaryawan)
            ->where(function ($query) {
                $query->where('sisa_tagihan', '>', 0)
                    ->orWhereNull('sisa_tagihan');
            })
            ->get();

        // Loop untuk menghitung potongan per bulan dan sisa tagihan
        foreach ($tagihanPotongans as $tagihan) {
            $sisaTenor = $tagihan->sisa_tenor ?? $tagihan->tenor;

            // Case untuk tagihan dengan sisa_tagihan
            if ($tagihan->sisa_tagihan > 0) {
                // Jika sisa tenor lebih dari 1, bagi sisa tagihan dengan sisa tenor
                if ($sisaTenor > 1) {
                    $potonganPerBulan = round($tagihan->sisa_tagihan / $sisaTenor);
                    $totalPotonganPerBulan += $potonganPerBulan;

                    Log::info("Potongan per bulan untuk tagihan ID {$tagihan->id} (dari sisa tagihan): {$potonganPerBulan}");

                    // Hitung sisa tagihan setelah pengurangan potongan per bulan
                    $sisaTagihan = round($tagihan->sisa_tagihan - $potonganPerBulan);

                    // Jika sisa tagihan adalah 0, simpan null
                    if ($sisaTagihan <= 0) {
                        $sisaTagihan = null;
                    }

                    $sisaTenor--;
                    if ($sisaTenor <= 0) {
                        $sisaTenor = null;
                    }

                    // Update sisa_tagihan dan sisa_tenor ke database
                    DB::table('tagihan_potongans')
                        ->where('id', $tagihan->id)
                        ->update([
                            'sisa_tagihan' => $sisaTagihan,
                            'sisa_tenor' => $sisaTenor
                        ]);

                    Log::info("Sisa tagihan untuk tagihan ID {$tagihan->id} setelah update: " . ($sisaTagihan ?? 'null'));
                } else {
                    // Jika tenor kurang dari atau sama dengan 1, ambil langsung nilai sisa_tagihan
                    $potonganPerBulan = $tagihan->sisa_tagihan;
                    $totalPotonganPerBulan += $potonganPerBulan;

                    // Set sisa_tagihan ke null jika tagihan lunas
                    DB::table('tagihan_potongans')
                        ->where('id', $tagihan->id)
                        ->update([
                            'sisa_tagihan' => null,
                            'sisa_tenor' => null
                        ]);

                    Log::info("Tagihan ID {$tagihan->id} telah lunas, sisa_tagihan diset menjadi null.");
                }
            }
            // Case untuk tagihan baru (tanpa sisa_tagihan)
            else {
                // Jika tenor lebih dari 1, bagi besaran dengan tenor
                if ($sisaTenor > 1) {
                    $potonganPerBulan = round($tagihan->besaran / $tagihan->tenor);
                    $totalPotonganPerBulan += $potonganPerBulan;

                    // Hitung sisa tagihan setelah pengurangan potongan per bulan
                    $sisaTagihan = round($tagihan->besaran - $potonganPerBulan);

                    // Jika sisa tagihan adalah 0, simpan null
                    if ($sisaTagihan <= 0) {
                        $sisaTagihan = null;
                        Log::info("Tagihan ID {$tagihan->id} telah lunas, sisa_tagihan diset menjadi null.");
                    }

                    $sisaTenor--;
                    if ($sisaTenor <= 0) {
                        $sisaTenor = null;
                    }

                    // Update sisa_tagihan dan sisa_tenor ke database
                    DB::table('tagihan_potongans')
                        ->where('id', $tagihan->id)
                        ->update([
                            'sisa_tagihan' => $sisaTagihan,
                            'sisa_tenor' => $sisaTenor
                        ]);

                    Log::info("Sisa tagihan untuk tagihan ID {$tagihan->id} setelah update: " . ($sisaTagihan ?? 'null'));
                } else {
                    // Jika tenor kurang dari atau sama dengan 1, ambil langsung nilai besaran
                    $potonganPerBulan = $tagihan->besaran;
                    $totalPotonganPerBulan += $potonganPerBulan;

                    // Set sisa_tagihan ke null jika tagihan lunas
                    DB::table('tagihan_potongans')
                        ->where('id', $tagihan->id)
                        ->update([
                            'sisa_tagihan' => null,
                            'sisa_tenor' => null
                        ]);

                    Log::info("Tagihan ID {$tagihan->id} telah lunas, sisa_tagihan diset menjadi null.");
                }
            }

            Log::info("Total potongan per bulan untuk karyawan ID {$dataKaryawan->data_karyawan_id}: {$totalPotonganPerBulan}");

            // Simpan detail potongan untuk setiap tagihan
            if ($tagihan->kategori_tagihan_id == 1 || $tagihan->kategori_tagihan_id == 2) {
                $namaDetail = $tagihan->kategori_tagihan_id == 1 ? 'Obat' : 'Koperasi';
                $potonganDetails[] = [
                    'nama_detail' => $namaDetail,
                    'besaran' => $potonganPerBulan
                ];
            }
        }

        return [
            'total_potongan_per_bulan' => $totalPotonganPerBulan,
            'potongan_detail_gaji' => $potonganDetails
        ];
    }

    // buat itung detail gajis
    public static function calculatedPPH21ForMonths($brutoTotal, $ptkp_id)
    {
        return (new Pph21Calculator())->bulanan($brutoTotal, $ptkp_id);
    }

    public static function calculatedPPH21ForDecember($dataKaryawan, $brutoTotal, $totalPremi, $ptkp_id)
    {
        return (new Pph21Calculator())->desember($dataKaryawan, $brutoTotal, $totalPremi, $ptkp_id);
    }

    public static function calculatedRewardBOR($data_karyawan_id, $sertakan_bor)
    {
        $totalBOR = 0;
        if ($sertakan_bor) {
            $dataKaryawan = DB::table('data_karyawans')
                ->join('kompetensis', 'data_karyawans.kompetensi_id', '=', 'kompetensis.id')
                ->select('kompetensis.nilai_bor')
                ->where('data_karyawans.id', $data_karyawan_id)
                ->first();
            if (!$dataKaryawan) {
                Log::warning("Data karyawan dengan ID {$data_karyawan_id} tidak ditemukan.");
                return 0;
            }

            $totalBOR = $dataKaryawan->nilai_bor;
        }

        return $totalBOR;
    }

    public static function calculatedPenghasilanBrutoTotal($reward, $gaji_pokok, $tunjangan_jabatan, $tunjangan_fungsional, $tunjangan_khusus, $tunjangan_lainnya, $thr, $uang_makan)
    {
        return $gaji_pokok
            + $reward
            + $thr
            + $tunjangan_jabatan
            + $tunjangan_fungsional
            + $tunjangan_khusus
            + $tunjangan_lainnya
            + $uang_makan;
    }

    public static function calculatedPenghasilanBruto($dataKaryawan)
    {
        return $dataKaryawan->gaji_pokok
            + $dataKaryawan->tunjangan_jabatan
            + $dataKaryawan->tunjangan_fungsional
            + $dataKaryawan->tunjangan_khusus
            + $dataKaryawan->tunjangan_lainnya;
    }

    public static function calculatedTotalTunjangan($dataKaryawan)
    {
        return $dataKaryawan->tunjangan_jabatan
            + $dataKaryawan->tunjangan_fungsional
            + $dataKaryawan->tunjangan_khusus
            + $dataKaryawan->tunjangan_lainnya;
    }

    public static function calculatedPenghasilanKenaPajak($penghasilanKenaPajak)
    {
        return Pph21Calculator::pajakProgresif($penghasilanKenaPajak);
    }
}
