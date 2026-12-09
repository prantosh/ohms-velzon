<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\File;

/**
 * The sandbox's bookkeeping, kept in a small JSON file on disk (not in a
 * database -- it must be readable whichever database is in use and while
 * the sandbox's own tables are being dropped and recreated):
 *   - last_refreshed_at   when the copy last completed;
 *   - baseline            highest invoices/daily_transactions id copied, so
 *                         everything above it is activity made IN the
 *                         sandbox (what the pre-refresh export saves);
 *   - refreshing          set while a refresh runs, with a heartbeat so a
 *                         refresh killed half-way doesn't block test users
 *                         forever;
 *   - last_error          message of the last failed refresh.
 */
class SandboxState
{
    /** A refresh whose heartbeat is older than this is treated as dead. */
    private const STALE_AFTER_MINUTES = 30;

    public static function dir(): string
    {
        return storage_path('app/sandbox');
    }

    public static function exportsDir(): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . 'exports';
    }

    private static function path(): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . 'state.json';
    }

    public static function all(): array
    {
        $path = self::path();

        if (!File::exists($path)) {
            return [];
        }

        return json_decode((string) File::get($path), true) ?: [];
    }

    public static function merge(array $values): void
    {
        File::ensureDirectoryExists(self::dir());

        // LOCK_EX: the refresh (after-response) and the status page can
        // write/read at the same moment.
        File::put(self::path(), json_encode(array_merge(self::all(), $values), JSON_PRETTY_PRINT), true);
    }

    public static function lastRefreshedAt(): ?Carbon
    {
        $at = self::all()['last_refreshed_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    public static function refreshing(): ?array
    {
        $refreshing = self::all()['refreshing'] ?? null;

        if (!$refreshing) {
            return null;
        }

        $heartbeat = Carbon::parse($refreshing['heartbeat_at'] ?? $refreshing['started_at']);

        if ($heartbeat->lt(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
            return null;
        }

        return $refreshing;
    }

    public static function isRefreshing(): bool
    {
        return self::refreshing() !== null;
    }
}
