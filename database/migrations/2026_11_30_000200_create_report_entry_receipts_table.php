<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        // Pending report-entry receipts, batched into one hourly digest mail per user.
        // No FKs (project convention for safe production migrations).
        Schema::create('report_entry_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('kind', 30);
            $table->unsignedBigInteger('report_id');
            $table->string('invoice_no', 50)->nullable();
            $table->string('patient')->nullable();
            $table->text('items')->nullable();
            $table->string('action', 10);
            $table->longText('fields');
            $table->string('hash', 64);
            $table->timestamp('entered_at');
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('report_entry_receipts');
    }
};
