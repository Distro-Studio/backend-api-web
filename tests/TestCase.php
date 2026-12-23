<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUpTraits()
    {
        // RefreshDatabase mengosongkan database, jadi tes hanya boleh jalan di SQLite in-memory
        if (config('database.connections.'.config('database.default').'.database') !== ':memory:') {
            throw new \RuntimeException('Tes dibatalkan: database tes harus SQLite in-memory. Cek phpunit.xml dan bootstrap/cache/config.php.');
        }

        // Tes tidak boleh menghubungi server storage, Firebase, atau layanan lain
        Http::preventStrayRequests();

        $uses = parent::setUpTraits();
        $this->tambahFungsiMysql();

        return $uses;
    }

    /** STR_TO_DATE hanya ada di MySQL, sedangkan banyak query aplikasi memakainya. */
    private function tambahFungsiMysql(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('STR_TO_DATE', function ($nilai, $format) {
            $format = strtr($format, ['%d' => 'd', '%m' => 'm', '%Y' => 'Y', '%H' => 'H', '%i' => 'i', '%s' => 's']);
            $tanggal = \DateTime::createFromFormat('!'.$format, (string) $nilai);

            return $tanggal && $tanggal->format($format) === $nilai
                ? $tanggal->format(str_contains($format, 'H') ? 'Y-m-d H:i:s' : 'Y-m-d')
                : null;
        }, 2);
    }
}
