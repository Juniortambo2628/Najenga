<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project's weekly report (docs/plan-drawings.md, step 4.3): the week's
 * facts per zone, worked out from the records, and Claude's write-up of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_reports', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_id', 'projects');
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            ForeignKeys::column($table, 'user_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'user_id', 'users', 'null');
            $table->date('week_start');
            $table->date('week_end');
            $table->json('facts');
            // { overall: string, zones: { "<zone id or none>": string } }
            $table->json('summary')->nullable();
            // facts | writing | written | failed
            $table->string('status', 10)->default('facts');
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('sent_to')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_reports');
    }
};
