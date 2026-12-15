<?php

namespace App\Console\Commands;

use App\Services\WebPushService;
use Illuminate\Console\Command;

class GenerateVapidKeys extends Command
{
    protected $signature = 'webpush:vapid {--show : Tampilkan kunci yang dihasilkan untuk disalin ke .env}';

    protected $description = 'Membuat atau memastikan pasangan kunci VAPID tersedia untuk Web Push PWA';

    public function handle(WebPushService $webPushService): int
    {
        $keys = $webPushService->getVapidKeys();

        $this->info('Kunci VAPID Web Push siap digunakan.');
        if ($this->option('show')) {
            $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
            $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);
            $this->line('VAPID_SUBJECT=' . $keys['subject']);
        }

        return self::SUCCESS;
    }
}
