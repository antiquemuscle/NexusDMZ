<?php

namespace App\Http\Controllers\Console;

use App\Models\AccessRule;
use App\Services\ConsoleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Shared by the console read API controllers (docs/api/console.md). */
abstract class ConsoleController
{
    public const FORMAT_VERSION = '1';

    public const DEFAULT_LIMIT = 500;

    public const MAX_LIMIT = 1000;

    /**
     * The request's access: its console, narrowed by the "as" user's rule
     * when one is named. A named user with no rule sees nothing (403).
     */
    protected function access(Request $request): ConsoleAccess|JsonResponse
    {
        $console = $request->attributes->get('dmz_console');
        $as = $request->query('as');
        if ($as === null || $as === '') {
            return new ConsoleAccess($console);
        }
        $rule = AccessRule::where('user', mb_strtolower(trim((string) $as)))->first();
        if (! $rule) {
            return $this->error('no_access_rule', 403, ['user' => $as]);
        }

        return new ConsoleAccess($console, $rule);
    }

    /** @return array{0: int, 1: int} the "after" position or id, and the page size */
    protected function page(Request $request): array
    {
        $after = $request->query('after', '0');
        $limit = $request->query('limit', (string) self::DEFAULT_LIMIT);
        $after = ctype_digit((string) $after) ? (int) $after : 0;
        $limit = ctype_digit((string) $limit) ? max(1, min(self::MAX_LIMIT, (int) $limit)) : self::DEFAULT_LIMIT;

        return [$after, $limit];
    }

    protected function ok(array $body): JsonResponse
    {
        return response()->json(['format_version' => self::FORMAT_VERSION] + $body);
    }

    protected function error(string $code, int $status, array $more = []): JsonResponse
    {
        return response()->json(['format_version' => self::FORMAT_VERSION, 'error' => $code] + $more, $status);
    }

    /** A page of rows read by id: the rows, and "next" (the id to pass as after), or null at the end. */
    protected function list(Collection $rows, int $limit, callable $map): JsonResponse
    {
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return $this->ok([
            'data' => $rows->map($map)->values()->all(),
            'next' => $more ? $rows->last()->id : null,
        ]);
    }

    protected static function time(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->utc()->toIso8601ZuluString() : null;
    }
}
