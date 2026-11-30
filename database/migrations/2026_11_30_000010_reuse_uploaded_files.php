<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Using a file already on the server instead of a second copy: a receipt can
 * be a photo or document already uploaded (expenses.receipt_media_id), a
 * floor plan can be a photo of a paper plan already uploaded
 * (floor_plans.photo_id), and a document uploaded twice is noticed
 * (documents.content_hash), as photos already are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            ForeignKeys::column($table, 'receipt_media_id', 'media')->nullable();
            ForeignKeys::constrain($table, 'receipt_media_id', 'media', 'null');
        });
        Schema::table('floor_plans', function (Blueprint $table) {
            ForeignKeys::column($table, 'photo_id', 'photos')->nullable();
            ForeignKeys::constrain($table, 'photo_id', 'photos', 'null');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->string('content_hash', 64)->nullable();
            $table->index(['project_id', 'content_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['receipt_media_id']);
            $table->dropColumn('receipt_media_id');
        });
        Schema::table('floor_plans', function (Blueprint $table) {
            $table->dropForeign(['photo_id']);
            $table->dropColumn('photo_id');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'content_hash']);
            $table->dropColumn('content_hash');
        });
    }
};
