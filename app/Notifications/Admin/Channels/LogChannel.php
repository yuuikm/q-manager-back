<?php

namespace App\Notifications\Admin\Channels;

use App\Notifications\Admin\AdminNotification;
use Illuminate\Support\Facades\Log;

class LogChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'log';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(AdminNotification $notification): void
    {
        Log::info('Admin notification', $notification->toArray());
    }
}
