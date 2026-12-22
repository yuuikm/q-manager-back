<?php

namespace App\Notifications\Admin\Channels;

use App\Notifications\Admin\AdminNotification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelegramChannel implements NotificationChannel
{
    private const MESSAGE_LIMIT = 4000;

    public function name(): string
    {
        return 'telegram';
    }

    public function isConfigured(): bool
    {
        return filled(config('admin_notifications.telegram.bot_token'))
            && !empty(config('admin_notifications.telegram.chat_ids'));
    }

    public function send(AdminNotification $notification): void
    {
        $config = config('admin_notifications.telegram');
        $endpoint = rtrim($config['api_url'], '/') . '/bot' . $config['bot_token'] . '/sendMessage';
        $text = $this->format($notification);

        foreach ($config['chat_ids'] as $chatId) {
            $response = Http::timeout($config['timeout'])->asJson()->post($endpoint, [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            if (!$response->successful()) {
                throw new RuntimeException("Telegram API error for chat {$chatId}: " . $response->body());
            }
        }
    }

    public function format(AdminNotification $notification): string
    {
        $lines = ['<b>' . e($notification->title) . '</b>', ''];

        foreach ($notification->fields as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $lines[] = '<b>' . e($label) . ':</b> ' . e((string) $value);
        }

        if ($notification->body) {
            $lines[] = '';
            $lines[] = e($notification->body);
        }

        if ($notification->url) {
            $lines[] = '';
            $lines[] = '<a href="' . e($notification->url) . '">Открыть в админке</a>';
        }

        return mb_substr(implode("\n", $lines), 0, self::MESSAGE_LIMIT);
    }
}
