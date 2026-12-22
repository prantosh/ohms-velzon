<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp booking chatbot storage. No foreign keys on purpose (production
 * tables are MyISAM -- see invoice_details errno 150 history).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chat_sessions')) Schema::create('chat_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 20)->default('whatsapp');
            $table->string('mobile', 20);            // 10-digit national number
            $table->string('state', 40)->default('start');
            $table->json('context')->nullable();     // choices made so far
            $table->boolean('handed_off')->default(false); // staff has taken over; bot stays silent
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['channel', 'mobile']);
        });

        if (!Schema::hasTable('chat_messages')) Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('chat_session_id')->nullable()->index();
            $table->string('channel', 20)->default('whatsapp');
            $table->string('mobile', 20)->index();
            $table->string('direction', 3);          // in | out
            $table->string('message_type', 30)->nullable(); // text | list_reply | button_reply | ...
            $table->text('body')->nullable();
            $table->string('reply_id', 100)->nullable();    // chosen list/button id
            $table->string('whatsapp_message_id', 150)->nullable()->unique(); // inbound de-duplication
            $table->longText('payload')->nullable(); // raw webhook JSON
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_sessions');
    }
};
