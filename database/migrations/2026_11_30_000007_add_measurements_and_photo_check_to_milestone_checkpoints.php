<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A checkpoint's measurement against the drawing, and Claude's check of its
 * photo (docs/plan-drawings.md, phase 4): the drawn value and tolerance, what
 * was measured, and what Claude made of the photo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('milestone_checkpoints', function (Blueprint $table) {
            $table->unsignedInteger('expected_mm')->nullable();
            $table->unsignedInteger('tolerance_mm')->nullable();
            $table->unsignedInteger('measured_mm')->nullable();
            // idle | checking | checked | failed
            $table->string('photo_check_status', 10)->default('idle');
            // looks_right | doubt | cannot_tell
            $table->string('photo_check_verdict', 12)->nullable();
            $table->text('photo_check_note')->nullable();
            $table->timestamp('photo_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('milestone_checkpoints', function (Blueprint $table) {
            $table->dropColumn(['expected_mm', 'tolerance_mm', 'measured_mm', 'photo_check_status', 'photo_check_verdict', 'photo_check_note', 'photo_checked_at']);
        });
    }
};
