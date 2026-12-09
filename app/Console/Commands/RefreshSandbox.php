<?php

namespace App\Console\Commands;

use App\Services\SandboxRefresher;
use App\Support\SandboxState;
use Illuminate\Console\Command;
use Throwable;

/**
 * Same as the "Refresh sandbox" button on the Admin Test Sandbox page, for
 * servers with shell access or a cron entry. Not scheduled: refreshing
 * wipes test activity (after saving it as CSV), so it runs only on demand.
 */
class RefreshSandbox extends Command
{
    protected $signature = 'sandbox:refresh';

    protected $description = 'Replace the test sandbox database with a fresh copy of production (test activity is saved as CSV first)';

    public function handle(SandboxRefresher $refresher): int
    {
        try {
            $refresher->begin();
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info('Refreshing sandbox from production...');

        if (!$refresher->run()) {
            $this->error('Refresh failed: ' . (SandboxState::all()['last_error'] ?? 'unknown error'));
            return self::FAILURE;
        }

        $exported = SandboxState::all()['last_export'] ?? [];

        $this->info('Done.' . ($exported ? ' Test activity saved: ' . implode(', ', $exported) : ''));

        return self::SUCCESS;
    }
}
