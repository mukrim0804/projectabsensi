<?php

use App\Services\EphemeralVaultService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('attendance:purge-expired', function (EphemeralVaultService $vault) {
    $result = $vault->purgeExpired();
    $this->info("Auto-purge 10 menit selesai: {$result['deleted_files']} file .enc & {$result['purged_records']} record dibersihkan.");
})->purpose('Hapus otomatis foto absensi terenkripsi yang melewati batas 10 menit');

Schedule::command('attendance:purge-expired')->everyMinute();
