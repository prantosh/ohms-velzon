<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a failed / not-delivered WhatsApp log row as resent (by whom, when),
 * so the report's Resend button cannot be used twice for the same message.
 * No foreign keys (whatsapp_message_logs is MyISAM).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('whatsapp_message_logs', 'resent_at')) {
            Schema::table('whatsapp_message_logs', function (Blueprint $table) {
                $table->timestamp('resent_at')->nullable();
            });
        }

        if (!Schema::hasColumn('whatsapp_message_logs', 'resent_by')) {
            Schema::table('whatsapp_message_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('resent_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('whatsapp_message_logs', function (Blueprint $table) {
            foreach (['resent_at', 'resent_by'] as $column) {
                if (Schema::hasColumn('whatsapp_message_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
