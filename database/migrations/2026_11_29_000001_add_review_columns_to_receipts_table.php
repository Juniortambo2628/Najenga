<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who checked a receipt, when, and why it was rejected.
 *
 * Safe to run again: the first production run (2026-11-29) added the columns
 * and then failed on the foreign key (reviewed_by was bigint, users.id isn't),
 * and MySQL keeps columns added before a failure. So each step is done only
 * if it's missing, and reviewed_by is brought to users.id's type first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            if (! Schema::hasColumn('receipts', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('verification_status');
            }
            if (! Schema::hasColumn('receipts', 'reviewed_by')) {
                ForeignKeys::column($table, 'reviewed_by', 'users')->nullable()->after('rejection_reason');
            }
            if (! Schema::hasColumn('receipts', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }
        });

        ForeignKeys::align('receipts', 'reviewed_by', 'users');

        if (! ForeignKeys::exists('receipts', 'reviewed_by')) {
            Schema::table('receipts', fn (Blueprint $table) => ForeignKeys::constrain($table, 'reviewed_by', 'users', 'null'));
        }
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            if (ForeignKeys::exists('receipts', 'reviewed_by')) {
                $table->dropForeign(['reviewed_by']);
            }
        });
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn(array_values(array_filter(
                ['rejection_reason', 'reviewed_by', 'reviewed_at'],
                fn ($column) => Schema::hasColumn('receipts', $column),
            )));
        });
    }
};
