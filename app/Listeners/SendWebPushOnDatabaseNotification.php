<?php

namespace App\Listeners;

use App\Models\User\User;
use App\Notifications\PengajuanNotification;
use App\Services\WebPushService;
use Illuminate\Notifications\Events\NotificationSent;

class SendWebPushOnDatabaseNotification
{
    public function __construct(private readonly WebPushService $webPushService)
    {
    }

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database') {
            return;
        }

        if (!($event->notification instanceof PengajuanNotification)) {
            return;
        }

        if (!($event->notifiable instanceof User)) {
            return;
        }

        $meta = $event->notification->meta;
        if (is_object($event->response) && isset($event->response->id)) {
            $meta['notification_id'] = (string) $event->response->id;
        }

        $this->webPushService->sendToUser(
            $event->notifiable,
            $event->notification->title,
            $event->notification->body,
            $meta
        );
    }
}
