<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {

    public function up(): void
    {
        // One USG template can serve several studies. No FK (house rule);
        // usg_report_templates.item_code_sub stays as the first/primary study.
        // Re-runnable: a failed earlier attempt may have left the table behind.
        if (!Schema::hasTable('usg_report_template_studies')) {
        Schema::create('usg_report_template_studies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->string('item_code_sub', 30);
            $table->unique(['template_id', 'item_code_sub'], 'urts_template_study_unique');
            $table->index('item_code_sub');
        });
        }

        DB::statement(
            'INSERT INTO usg_report_template_studies (template_id, item_code_sub)
             SELECT id, item_code_sub FROM usg_report_templates
             WHERE NOT EXISTS (SELECT 1 FROM usg_report_template_studies x
                 WHERE x.template_id = usg_report_templates.id AND x.item_code_sub = usg_report_templates.item_code_sub)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('usg_report_template_studies');
    }
};
