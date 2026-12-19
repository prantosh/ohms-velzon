<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post-report ("late") discount editing on diagnostic invoices.
 *
 *  - invoice_discount_permissions: an Admin UNLOCKS one invoice (OPEN) so a
 *    user may add/modify the per-item discounts even after the report is
 *    confirmed. Saving consumes it (USED); an Admin may REVOKE an open one.
 *  - invoice_discount_adjustments: append-only record of every such save with
 *    before/after line values and invoice totals.
 *
 * No foreign keys on purpose (invoices / invoice_details engines differ
 * between local and production).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('invoice_discount_permissions')) {
            Schema::create('invoice_discount_permissions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id')->index();
                $table->string('invoice_no', 50)->index();
                $table->string('status', 10)->default('OPEN')->index(); // OPEN | USED | REVOKED
                $table->string('reason', 500);
                $table->unsignedBigInteger('granted_by');
                $table->timestamp('granted_at')->nullable();
                $table->unsignedBigInteger('used_by')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->unsignedBigInteger('revoked_by')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('invoice_discount_adjustments')) {
            Schema::create('invoice_discount_adjustments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id')->index();
                $table->string('invoice_no', 50)->index();
                $table->unsignedBigInteger('permission_id')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable(); // authorised user who approved the discount
                $table->decimal('discount_before', 12, 2);
                $table->decimal('discount_after', 12, 2);
                $table->decimal('total_before', 12, 2);
                $table->decimal('total_after', 12, 2);
                $table->decimal('due_before', 12, 2);
                $table->decimal('due_after', 12, 2);
                $table->json('lines_before');   // [{id, additional_discount_percent, additional_discount_amount, amount}]
                $table->json('lines_after');
                $table->string('remarks', 500);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_discount_adjustments');
        Schema::dropIfExists('invoice_discount_permissions');
    }
};
