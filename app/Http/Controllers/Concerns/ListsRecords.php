<?php

namespace App\Http\Controllers\Concerns;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait ListsRecords
{
    public const PUBLIC_AUTHOR = 'author:id,username,first_name,last_name';

    protected function perPage(Request $request, int $default = 15, int $max = 100): int
    {
        $value = (int) $request->query('per_page', $default);

        return max(1, min($value ?: $default, $max));
    }

    protected function isAdminRequest(Request $request): bool
    {
        return $request->is('api/admin/*');
    }

    protected function applySearch(Builder $query, ?string $search, array $columns): Builder
    {
        $search = trim((string) $search);
        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search, $columns) {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', "%{$search}%");
            }
        });
    }

    protected function applySort(Builder $query, ?string $sort, array $allowed, string $default): Builder
    {
        $sort = $sort && isset($allowed[$sort]) ? $sort : $default;
        [$column, $direction] = $allowed[$sort];

        return $query->orderBy($column, $direction)->orderBy($query->getModel()->getQualifiedKeyName(), 'desc');
    }

    protected function optionalUser(Request $request): ?User
    {
        if ($request->user()) {
            return $request->user();
        }

        $token = $request->bearerToken();
        if (!$token) {
            return null;
        }

        $accessToken = PersonalAccessToken::where('token', hash('sha256', $token))->first();
        if (!$accessToken || ($accessToken->expires_at && $accessToken->expires_at->isPast())) {
            return null;
        }

        return $accessToken->tokenable instanceof User ? $accessToken->tokenable : null;
    }

    protected function excerpt(?string $html, int $length = 220): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html))));

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length)) . '…' : $text;
    }
}
