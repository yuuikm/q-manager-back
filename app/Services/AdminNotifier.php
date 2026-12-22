<?php

namespace App\Services;

use App\Models\CourseEnrollment;
use App\Models\DocumentPurchase;
use App\Models\Lead;
use App\Notifications\Admin\AdminNotification;
use App\Notifications\Admin\Channels\LogChannel;
use App\Notifications\Admin\Channels\NotificationChannel;
use App\Notifications\Admin\Channels\TelegramChannel;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminNotifier
{
    private const CHANNELS = [
        'telegram' => TelegramChannel::class,
        'log' => LogChannel::class,
    ];

    public function enabled(): bool
    {
        return (bool) config('admin_notifications.enabled');
    }

    public function eventEnabled(string $event): bool
    {
        return (bool) config("admin_notifications.events.{$event}", false);
    }

    /** @return NotificationChannel[] */
    public function channels(): array
    {
        return collect(config('admin_notifications.channels', []))
            ->filter(fn ($name) => isset(self::CHANNELS[$name]))
            ->map(fn ($name) => app(self::CHANNELS[$name]))
            ->values()
            ->all();
    }

    public function status(): array
    {
        return [
            'enabled' => $this->enabled(),
            'channels' => collect(self::CHANNELS)->map(fn ($class, $name) => [
                'name' => $name,
                'active' => in_array($name, config('admin_notifications.channels', []), true),
                'configured' => app($class)->isConfigured(),
            ])->values(),
            'events' => config('admin_notifications.events'),
        ];
    }

    public function notify(AdminNotification $notification, bool $force = false): array
    {
        if (!$force && (!$this->enabled() || !$this->eventEnabled($notification->event))) {
            return [];
        }

        $results = [];
        foreach ($this->channels() as $channel) {
            if (!$channel->isConfigured()) {
                $results[$channel->name()] = 'not_configured';
                continue;
            }
            try {
                $channel->send($notification);
                $results[$channel->name()] = 'sent';
            } catch (Throwable $e) {
                $results[$channel->name()] = 'failed';
                Log::warning('Admin notification failed', ['channel' => $channel->name(), 'event' => $notification->event, 'error' => $e->getMessage()]);
            }
        }

        return $results;
    }

    public function notifyAfterResponse(AdminNotification $notification): void
    {
        if (!$this->enabled() || !$this->eventEnabled($notification->event)) {
            return;
        }

        app()->terminating(fn () => $this->notify($notification));
    }

    public function forLead(Lead $lead): AdminNotification
    {
        $isQuestion = $lead->type === 'question';

        return new AdminNotification(
            event: $isQuestion ? 'question' : 'lead',
            title: $isQuestion ? 'Новый вопрос из чата' : 'Новая заявка с сайта',
            fields: [
                'Имя' => $lead->name,
                'Телефон' => $lead->phone,
                'Email' => $lead->email,
                'Источник' => $lead->source,
                'Контекст' => $lead->context,
            ],
            body: $lead->question,
            url: $this->adminUrl('leads'),
        );
    }

    public function forEnrollment(CourseEnrollment $enrollment): AdminNotification
    {
        $enrollment->loadMissing('course:id,title,price');

        return new AdminNotification(
            event: 'course_enrollment',
            title: 'Новая заявка на обучение',
            fields: [
                'Курс' => $enrollment->course?->title,
                'Стоимость' => $enrollment->course?->price ? number_format((float) $enrollment->course->price, 0, '.', ' ') . ' ₸' : null,
                'Имя' => trim("{$enrollment->first_name} {$enrollment->last_name}"),
                'Телефон' => $enrollment->phone,
                'Email' => $enrollment->email,
                'Компания' => $enrollment->company,
            ],
            body: $enrollment->notes,
            url: $this->adminUrl('applications'),
        );
    }

    public function forDocumentPurchase(DocumentPurchase $purchase): AdminNotification
    {
        $purchase->loadMissing('document:id,title');

        return new AdminNotification(
            event: 'document_purchase',
            title: 'Новый заказ документа',
            fields: [
                'Документ' => $purchase->document?->title,
                'Стоимость' => $purchase->price_paid ? number_format((float) $purchase->price_paid, 0, '.', ' ') . ' ₸' : null,
                'Имя' => trim("{$purchase->first_name} {$purchase->last_name}"),
                'Телефон' => $purchase->phone,
                'Email' => $purchase->email,
                'Компания' => $purchase->company,
            ],
            body: $purchase->notes,
            url: $this->adminUrl('applications'),
        );
    }

    private function adminUrl(string $path): ?string
    {
        $base = config('admin_notifications.admin_url');

        return $base ? rtrim($base, '/') . '/' . ltrim($path, '/') : null;
    }
}
