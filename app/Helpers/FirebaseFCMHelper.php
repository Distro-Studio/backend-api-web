<?php

namespace App\Helpers;

use App\Models\Notifikasi;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Services\FirebaseAccessTokenService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Push lewat FCM HTTP v1. Kegagalan Firebase hanya dicatat di log dan tidak pernah
 * menggagalkan proses pemanggil, misalnya login.
 */
class FirebaseFCMHelper
{
	public static function sendWelcomeMessage(User $user): void
	{
		self::kirimKeUser([$user->id], 'Selamat datang', "Selamat datang di SIKA, {$user->nama}!", ['user_id' => $user->id]);
	}

	/** Membuat notifikasi di database lalu mengirim push ke perangkat penerimanya. */
	public static function createNotification(array $data): Notifikasi
	{
		$notifikasi = Notifikasi::create($data);
		self::kirimKeUser([$notifikasi->user_id], 'Notifikasi Baru', $notifikasi->message, [
			'notifikasi_id' => $notifikasi->id,
			'kategori_notifikasi_id' => $notifikasi->kategori_notifikasi_id,
		]);

		return $notifikasi;
	}

	/** @return int jumlah perangkat yang berhasil dikirimi */
	public static function kirimKeUser(iterable $userIds, string $judul, string $isi, array $data = [], ?string $link = null): int
	{
		$terkirim = 0;
		try {
			$tokens = UserDeviceToken::whereIn('user_id', collect($userIds))->distinct()->pluck('device_token');
			if ($tokens->isEmpty()) {
				return 0;
			}
			$akses = self::getAccessToken();
			foreach ($tokens as $token) {
				$terkirim += self::kirimSatu($akses, $token, $judul, $isi, $data, $link) ? 1 : 0;
			}
		} catch (\Throwable $e) {
			Log::error('| FCM | - Push gagal: ' . $e->getMessage());
		}

		return $terkirim;
	}

	/** FCM v1 hanya menerima satu token per pesan. */
	private static function kirimSatu(string $akses, string $token, string $judul, string $isi, array $data, ?string $link): bool
	{
		$pesan = [
			'token' => $token,
			'notification' => ['title' => $judul, 'body' => mb_strimwidth($isi, 0, 500, '...')],
		];
		if ($data) {
			$pesan['data'] = array_map('strval', $data); // FCM menolak nilai selain teks
		}
		if ($link && str_starts_with($link, 'https://')) {
			$pesan['webpush'] = ['fcm_options' => ['link' => $link]];
		}

		try {
			$respons = Http::withToken($akses)->timeout(10)
				->post('https://fcm.googleapis.com/v1/projects/' . config('firebase.project_id') . '/messages:send', ['message' => $pesan]);
		} catch (\Throwable $e) {
			Log::error('| FCM | - Push gagal: ' . $e->getMessage());
			return false;
		}

		if ($respons->successful()) {
			return true;
		}
		// UNREGISTERED: aplikasi dihapus atau izin notifikasi dicabut
		if (collect($respons->json('error.details'))->contains('errorCode', 'UNREGISTERED')) {
			UserDeviceToken::where('device_token', $token)->delete();
		} else {
			Log::error('| FCM | - Push ditolak: ' . $respons->status() . ' ' . $respons->json('error.message'));
		}

		return false;
	}

	private static function getAccessToken(): string
	{
		// Token Google berlaku 60 menit
		return Cache::remember('fcm_access_token', now()->addMinutes(50), fn () => app(FirebaseAccessTokenService::class)->getAccessToken());
	}
}
