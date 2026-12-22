<?php

namespace App\Notifications\Admin;

final class AdminNotification
{
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly array $fields = [],
        public readonly ?string $body = null,
        public readonly ?string $url = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'event' => $this->event,
            'title' => $this->title,
            'fields' => $this->fields,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }
}
