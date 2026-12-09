<?php

namespace App\Services;

use App\Support\Sandbox;
use App\Support\SandboxState;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Replaces the sandbox database with a full copy of production.
 *
 * Copying runs inside MySQL (INSERT ... SELECT across the two databases on
 * the same server) -- no dump file, no shell access needed. Each table is
 * dropped and recreated from production's own SHOW CREATE TABLE, so
 * indexes, foreign keys and AUTO_INCREMENT counters match exactly, and a
 * table added by a later migration is picked up without changing this.
 *
 * Production is only ever READ, and read with READ COMMITTED: under
 * MySQL's default REPEATABLE READ, INSERT ... SELECT puts shared locks on
 * every source row, which would hold up new invoices while a big table is
 * being copied. If the server logs statements in STATEMENT format (where
 * that isn't allowed) the rows are copied in chunks through PHP instead.
 *
 * Before the old copy is dropped, everything created IN the sandbox since
 * the last refresh (rows above the recorded baseline ids) is saved as CSV
 * under storage/app/sandbox/exports, so a refresh never silently loses
 * test results.
 */
class SandboxRefresher
{
    /** Tables whose sandbox-made rows are exported before a refresh. */
    private const EXPORT_TABLES = [
        'invoices',
        'invoice_details',
        'daily_transactions',
        'doctor_payables',
        'doctor_appointments',
    ];

    private const CHUNK = 1000;

    /**
     * Marks the sandbox as refreshing (test users are blocked from this
     * moment). Throws if it can't start.
     */
    public function begin(?int $startedBy = null): void
    {
        if (!Sandbox::isConfigured()) {
            throw new RuntimeException('SANDBOX_DB_DATABASE is not set (or is the same as the production database).');
        }

        if (SandboxState::isRefreshing()) {
            throw new RuntimeException('A sandbox refresh is already running.');
        }

        SandboxState::merge([
            'refreshing' => [
                'started_at' => now()->toDateTimeString(),
                'heartbeat_at' => now()->toDateTimeString(),
                'started_by' => $startedBy,
                'done' => 0,
                'total' => 0,
                'table' => null,
                'step' => 'Starting',
            ],
        ]);
    }

    /**
     * Runs the export + copy. Call begin() first. Never throws: the outcome
     * is recorded in SandboxState (last_refreshed_at or last_error).
     */
    public function run(): bool
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        try {
            $sandbox = DB::connection(Sandbox::CONNECTION);
            $production = DB::connection('mysql');

            $this->step('Saving test activity');
            $exported = $this->exportSandboxActivity($sandbox);

            $this->copyAll($production, $sandbox);

            SandboxState::merge([
                'refreshing' => null,
                'last_refreshed_at' => now()->toDateTimeString(),
                'last_error' => null,
                'last_export' => $exported,
                'baseline' => $this->baseline($sandbox),
            ]);

            Log::info('Sandbox refreshed from production', ['exported' => $exported]);

            return true;

        } catch (Throwable $e) {

            SandboxState::merge([
                'refreshing' => null,
                'last_error' => now()->toDateTimeString() . ' -- ' . $e->getMessage(),
            ]);

            Log::error('Sandbox refresh failed', ['message' => $e->getMessage()]);

            return false;
        }
    }

    private function copyAll(Connection $production, Connection $sandbox): void
    {
        $productionDb = (string) $production->getDatabaseName();

        $tables = $this->baseTables($production);

        if (empty($tables)) {
            throw new RuntimeException('Production has no tables to copy -- stopping.');
        }

        // Session settings for the copy: no FK ordering problems while
        // tables are recreated one by one; keep id 0 rows as 0; don't let
        // strict mode reject legacy zero dates that production already
        // holds (it was imported from a dump); read production unlocked.
        $sandbox->statement('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $sandbox->statement("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $sandbox->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $binlog = $sandbox->selectOne('SELECT @@log_bin AS log_bin, @@binlog_format AS fmt');
        $serverSideCopy = !$binlog->log_bin || strtoupper((string) $binlog->fmt) !== 'STATEMENT';

        try {
            // Tables that exist only in the sandbox (dropped from
            // production since) go, so the copy is exact.
            foreach (array_diff($this->baseTables($sandbox), $tables) as $orphan) {
                $sandbox->statement('DROP TABLE IF EXISTS ' . $this->q($orphan));
            }

            $total = count($tables);

            foreach (array_values($tables) as $i => $table) {

                $this->progress($i, $total, $table);

                $create = (array) $production->selectOne('SHOW CREATE TABLE ' . $this->q($table));

                $sandbox->statement('DROP TABLE IF EXISTS ' . $this->q($table));
                $sandbox->statement($create['Create Table']);

                $columns = $this->copyableColumns($production, $productionDb, $table);

                if ($serverSideCopy) {
                    $list = implode(', ', array_map([$this, 'q'], $columns));

                    $sandbox->statement(
                        'INSERT INTO ' . $this->q($table) . " ({$list}) SELECT {$list} FROM "
                        . $this->q($productionDb) . '.' . $this->q($table)
                    );
                } else {
                    $this->copyInChunks($production, $sandbox, $table, $columns);
                }
            }

            $this->progress($total, $total, null);

        } finally {
            $sandbox->statement('SET SESSION FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function copyInChunks(Connection $production, Connection $sandbox, string $table, array $columns): void
    {
        $primary = collect($production->select('SHOW KEYS FROM ' . $this->q($table) . " WHERE Key_name = 'PRIMARY'"))
            ->pluck('Column_name')
            ->all();

        $query = $production->table($table)->select($columns);

        $write = function ($rows) use ($sandbox, $table) {
            $sandbox->table($table)->insert(
                $rows->map(fn ($row) => (array) $row)->all()
            );
            $this->heartbeat();
        };

        if (count($primary) === 1) {
            $query->chunkById(self::CHUNK, $write, $primary[0]);
            return;
        }

        $offset = 0;

        do {
            $rows = (clone $query)->offset($offset)->limit(self::CHUNK)->get();

            if ($rows->isNotEmpty()) {
                $write($rows);
            }

            $offset += self::CHUNK;

        } while ($rows->count() === self::CHUNK);
    }

    /**
     * Saves rows created in the sandbox since the last refresh as CSV files.
     * Returns the file names written.
     */
    private function exportSandboxActivity(Connection $sandbox): array
    {
        $baseline = SandboxState::all()['baseline'] ?? null;

        if (!$baseline) {
            return [];
        }

        $existing = $this->baseTables($sandbox);
        $stamp = now()->format('Y-m-d_His');
        $written = [];

        File::ensureDirectoryExists(SandboxState::exportsDir());

        foreach (self::EXPORT_TABLES as $table) {

            if (!in_array($table, $existing, true) || !array_key_exists($table, $baseline)) {
                continue;
            }

            $rows = $sandbox->table($table)
                ->where('id', '>', (int) $baseline[$table])
                ->orderBy('id')
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $name = "sandbox-activity_{$stamp}_{$table}.csv";
            $handle = fopen(SandboxState::exportsDir() . DIRECTORY_SEPARATOR . $name, 'w');

            fputcsv($handle, array_keys((array) $rows->first()));

            foreach ($rows as $row) {
                fputcsv($handle, array_map(
                    fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v),
                    (array) $row
                ));
            }

            fclose($handle);

            $written[] = $name;
        }

        return $written;
    }

    /** Highest id per exported table, right after the copy. */
    private function baseline(Connection $sandbox): array
    {
        $existing = $this->baseTables($sandbox);
        $baseline = [];

        foreach (self::EXPORT_TABLES as $table) {
            if (in_array($table, $existing, true)) {
                $baseline[$table] = (int) $sandbox->table($table)->max('id');
            }
        }

        return $baseline;
    }

    private function baseTables(Connection $connection): array
    {
        return array_map(
            fn ($row) => array_values((array) $row)[0],
            $connection->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
        );
    }

    /** Every column except true generated (VIRTUAL/STORED) columns. */
    private function copyableColumns(Connection $production, string $database, string $table): array
    {
        return array_map(
            fn ($row) => $row->COLUMN_NAME,
            $production->select(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
                   AND EXTRA NOT LIKE '%VIRTUAL GENERATED%'
                   AND EXTRA NOT LIKE '%STORED GENERATED%'
                 ORDER BY ORDINAL_POSITION",
                [$database, $table]
            )
        );
    }

    private function q(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    private function step(string $step): void
    {
        $this->updateRefreshing(['step' => $step]);
    }

    private function progress(int $done, int $total, ?string $table): void
    {
        $this->updateRefreshing([
            'step' => $table ? 'Copying tables' : 'Finishing',
            'done' => $done,
            'total' => $total,
            'table' => $table,
        ]);
    }

    private function heartbeat(): void
    {
        $this->updateRefreshing([]);
    }

    private function updateRefreshing(array $values): void
    {
        $refreshing = SandboxState::all()['refreshing'] ?? [];

        SandboxState::merge([
            'refreshing' => array_merge($refreshing, $values, [
                'heartbeat_at' => now()->toDateTimeString(),
            ]),
        ]);
    }
}
