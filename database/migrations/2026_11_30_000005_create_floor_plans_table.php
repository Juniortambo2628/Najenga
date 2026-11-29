<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project's floor plans (docs/plan-drawings.md, phase 2): the plan as an
 * image (a PDF's first page, or a photo of a paper plan), and its rooms as
 * shapes on it, each optionally one of the project's zones. Claude can read
 * the rooms from the image; people correct them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('floor_plans', function (Blueprint $table) {
            $table->id();
            ForeignKeys::column($table, 'project_id', 'projects');
            ForeignKeys::constrain($table, 'project_id', 'projects', 'cascade');
            ForeignKeys::column($table, 'document_id', 'documents')->nullable();
            ForeignKeys::constrain($table, 'document_id', 'documents', 'null');
            ForeignKeys::column($table, 'user_id', 'users')->nullable();
            ForeignKeys::constrain($table, 'user_id', 'users', 'null');
            $table->string('title', 191);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            // [{ key, name, zone_id, area_m2, outline: [[x, y], ...] }], x and y from 0 to 1
            $table->json('rooms')->nullable();
            // idle | reading | read | failed
            $table->string('read_status', 10)->default('idle');
            $table->text('read_error')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['project_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('floor_plans');
    }
};
