<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Notifications\Admin\AdminNotification;
use App\Services\AdminNotifier;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(private readonly AdminNotifier $notifier)
    {
    }

    public function status()
    {
        return response()->json($this->notifier->status());
    }

    public function test(Request $request)
    {
        $validated = $request->validate([
            'message' => 'nullable|string|max:1000',
        ]);

        $results = $this->notifier->notify(new AdminNotification(
            event: 'test',
            title: 'Тестовое уведомление',
            fields: ['Отправил' => $request->user()?->username],
            body: $validated['message'] ?? 'Канал уведомлений настроен и работает.',
        ), force: true);

        $sent = in_array('sent', $results, true);

        return response()->json([
            'message' => $sent ? 'Уведомление отправлено' : 'Ни один канал не отправил уведомление',
            'results' => $results,
        ], $sent ? 200 : 422);
    }
}
