<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Test users work in the sandbox database only -- see App\Support\Sandbox.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_test_user')) {
            return;
        }

        // Some users rows carry date_of_birth = '0000-00-00', which blocks
        // any ALTER TABLE on this table under the default strict sql_mode
        // (same workaround as the cash_in_hand migrations).
        $originalSqlMode = DB::selectOne('SELECT @@SESSION.sql_mode as mode')->mode;

        DB::statement("SET SESSION sql_mode = ''");

        try {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_test_user')->default(false)->after('role');
            });
        } finally {
            DB::statement("SET SESSION sql_mode = '{$originalSqlMode}'");
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'is_test_user')) {
            return;
        }

        $originalSqlMode = DB::selectOne('SELECT @@SESSION.sql_mode as mode')->mode;

        DB::statement("SET SESSION sql_mode = ''");

        try {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_test_user');
            });
        } finally {
            DB::statement("SET SESSION sql_mode = '{$originalSqlMode}'");
        }
    }
};
