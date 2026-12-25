<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cash handed from one staff user to another (typically so the receiver
     * can pay a doctor in cash after collecting through UPI/card). It moves
     * the organisation's cash between two drawers: not a loan, never repaid,
     * not revenue or expense. Plain table, no foreign keys.
     */
    public function up(): void
    {
        if (Schema::hasTable('cash_transfers')) {
            return;
        }

        Schema::create('cash_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_no', 30)->nullable();
            $table->unsignedBigInteger('from_user_id'); // hands over the cash, accepts
            $table->unsignedBigInteger('to_user_id');   // asks for and receives it
            $table->decimal('amount', 12, 2);
            $table->date('transfer_date');
            // REQUESTED | ACCEPTED | REJECTED | CANCELLED
            $table->string('status', 15)->default('REQUESTED');
            // Set when this asks for an accepted transfer to be sent back.
            $table->unsignedBigInteger('return_of_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['from_user_id', 'transfer_date']);
            $table->index(['to_user_id', 'transfer_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transfers');
    }
};
