<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;

/**
 * Test users (users.is_test_user) -- and an Admin who has switched on
 * "Sandbox view" -- work against a separate database, a periodic full copy
 * of production (see SandboxRefresher). Nothing they do reaches the
 * production database, so no production screen or report can ever show it,
 * and the accounts stay untouched without per-report filtering.
 *
 * activate() is called once per request by the SandboxMode middleware,
 * after authentication and page-access checks have run against production.
 * From then on the request's default connection is 'sandbox', and
 * everything that would leave the building is stopped:
 *   - WhatsApp (every Http:: call) gets a fake 503 "not sent" response;
 *   - mail goes to the log instead of Resend;
 *   - document numbers get a TST prefix (OfflineMode::prefix), so a PDF
 *     written to public/invoices can never overwrite a production one;
 *   - the file cache moves to its own folder, so cached settings read from
 *     the sandbox can never be served to production requests.
 *
 * Scheduled commands and queued work run without this middleware and so
 * always run on production.
 */
class Sandbox
{
    public const CONNECTION = 'sandbox';

    public const SESSION_VIEW_KEY = 'sandbox_view';

    private static bool $active = false;

    public static function isActive(): bool
    {
        return self::$active;
    }

    /** Sandbox database name set, and not (by mistake) production's. */
    public static function isConfigured(): bool
    {
        $sandbox = (string) config('database.connections.' . self::CONNECTION . '.database');
        $production = (string) config('database.connections.mysql.database');

        return $sandbox !== '' && strcasecmp($sandbox, $production) !== 0;
    }

    /** Should this user's request run on the sandbox? */
    public static function appliesTo(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->is_test_user) {
            return true;
        }

        return $user->role === 'Admin' && (bool) session(self::SESSION_VIEW_KEY, false);
    }

    /** Why the sandbox can't be used right now, or null if it can. */
    public static function unavailableReason(): ?string
    {
        if (!self::isConfigured()) {
            return 'The sandbox database is not set up yet (SANDBOX_DB_DATABASE in .env).';
        }

        if (SandboxState::isRefreshing()) {
            return 'The sandbox is being refreshed with a fresh copy of production data. Please try again in a few minutes.';
        }

        if (!SandboxState::lastRefreshedAt()) {
            return 'The sandbox has not been filled with data yet. An Admin must run "Refresh sandbox" first.';
        }

        return null;
    }

    public static function activate(): void
    {
        DB::setDefaultConnection(self::CONNECTION);
        config(['database.default' => self::CONNECTION]);

        // Own cache folder: MaintenanceSetting / WhatsappAutoSendSetting
        // cache values read from the database, and a sandbox copy of them
        // must never be served to production. The file store ignores
        // cache.prefix, so the path itself has to change.
        $cacheDir = storage_path('framework/cache/sandbox');
        config([
            'cache.stores.file.path' => $cacheDir,
            'cache.stores.file.lock_path' => $cacheDir,
        ]);
        Cache::forgetDriver();

        config(['mail.default' => 'log']);

        Http::fake([
            '*' => Http::response([
                'result' => false,
                'info' => 'Sandbox mode: message not sent.',
            ], 503),
        ]);

        self::$active = true;

        self::bindAuthenticatedUser();

        View::share('sandboxActive', true);
        View::share('sandboxRefreshedAt', SandboxState::lastRefreshedAt());
    }

    /**
     * The logged-in user was loaded from production before the switch. Point
     * that model at the sandbox, so any save() on it (cash in hand, profile)
     * lands in the sandbox, and make sure their row exists there -- a user
     * flagged as a tester after the last refresh isn't in the copy yet.
     */
    private static function bindAuthenticatedUser(): void
    {
        $user = Auth::user();

        if (!$user) {
            return;
        }

        $sandbox = DB::connection(self::CONNECTION);

        if (!$sandbox->table('users')->where('id', $user->id)->exists()) {

            $row = (array) DB::connection('mysql')->table('users')->where('id', $user->id)->first();

            if ($row) {
                // Legacy '0000-00-00' dates in users rows are rejected
                // under strict mode -- relax it for this one insert only.
                $mode = $sandbox->selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
                $sandbox->statement("SET SESSION sql_mode = ''");

                try {
                    $sandbox->table('users')->insert($row);
                } finally {
                    $sandbox->statement('SET SESSION sql_mode = ' . $sandbox->getPdo()->quote($mode));
                }
            }
        }

        $user->setConnection(self::CONNECTION);
    }
}
