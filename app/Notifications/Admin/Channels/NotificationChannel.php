<?php

namespace App\Notifications\Admin\Channels;

use App\Notifications\Admin\AdminNotification;

interface NotificationChannel
{
    public function name(): string;

    public function isConfigured(): bool;

    public function send(AdminNotification $notification): void;
}
