<?php

namespace App\Http\Requests;

use Illuminate\Http\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreLemburKaryawanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'jadwal_id' => 'nullable|integer|exists:jadwals,id',
            'tgl_pengajuan' => 'nullable|required_if:tipe_lembur,luar_jadwal|date_format:d-m-Y',
            // 'kompensasi_lembur_id' => 'required|integer|exists:kategori_kompensasis,id',
            'tipe_lembur' => 'nullable|in:terjadwal,luar_jadwal',
            'jam_mulai' => 'nullable|required_if:tipe_lembur,luar_jadwal|date_format:H:i,H:i:s',
            'jam_selesai' => 'nullable|required_if:tipe_lembur,luar_jadwal|date_format:H:i,H:i:s|different:jam_mulai',
            'durasi' => ['exclude_if:tipe_lembur,luar_jadwal', 'required', 'regex:/^\d{1,2}:\d{2}:\d{2}$/'], // luar_jadwal dihitung dari jam
            'catatan' => 'required|string',
            // 'status_lembur_id' => 'required|integer|exists:status_lemburs,id',
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.required' => 'Silahkan pilih karyawan yang tersedia terlebih dahulu.',
            'user_id.integer' => 'Data pengguna yang valid adalah berupa satuan angka.',
            'user_id.exists' => 'Data pengguna yang terdipilih tidak tersedia.',
            // 'jadwal_id.required' => 'Silahkan pilih jadwal yang tersedia terlebih dahulu.',
            'jadwal_id.integer' => 'Data jadwal yang valid adalah berupa satuan angka.',
            'jadwal_id.exists' => 'Data jadwal yang terdipilih tidak tersedia.',
            // 'tgl_pengajuan.required' => 'Silahkan pilih tanggal pengajuan terlebih dahulu.',
            // 'kompensasi_lembur_id.required' => 'Silahkan pilih kompensasi lembur yang tersedia terlebih dahulu.',
            // 'kompensasi_lembur_id.integer' => 'Data kompensasi lembur yang valid adalah berupa satuan angka.',
            // 'kompensasi_lembur_id.exists' => 'Data kompensasi lembur yang terdipilih tidak tersedia.',
            'durasi.required' => 'Durasi lembur karyawan tidak diperbolehkan kosong.',
            'durasi.regex' => 'Durasi lembur karyawan harus berformat jam:menit:detik.',
            'tipe_lembur.in' => 'Tipe lembur harus terjadwal atau luar_jadwal.',
            'tgl_pengajuan.required_if' => 'Tanggal wajib diisi untuk lembur di luar jadwal.',
            'jam_mulai.required_if' => 'Jam mulai wajib diisi untuk lembur di luar jadwal.',
            'jam_selesai.required_if' => 'Jam selesai wajib diisi untuk lembur di luar jadwal.',
            'jam_selesai.different' => 'Jam selesai tidak boleh sama dengan jam mulai.',
            'date_format' => 'Format tanggal harus dd-mm-yyyy dan jam harus jj:mm.',
            'catatan.required' => 'Catatan lembur karyawan tidak diperbolehkan kosong.',
            'catatan.string' => 'Catatan lembur karyawan tidak diperbolehkan mengandung angka atau karakter lainnya.',
            // 'status_lembur_id.required' => 'Silahkan pilih status lembur yang tersedia terlebih dahulu.',
            // 'status_lembur_id.integer' => 'Data status lembur yang valid adalah berupa satuan angka.',
            // 'status_lembur_id.exists' => 'Data status lembur yang terdipilih tidak tersedia.',
        ];
    }

    public function failedValidation(Validator $validator)
    {
        $messages = implode(' ', $validator->errors()->all());
        $reponse = [
            'status' => Response::HTTP_BAD_REQUEST,
            'message' => $messages
        ];

        throw new HttpResponseException(response()->json($reponse, Response::HTTP_BAD_REQUEST));
    }
}
