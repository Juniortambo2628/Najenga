<?php

use App\Support\Migrations\ForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A milestone's stage payment: its amount, and when the project's client
 * released it (once every checkpoint is signed off), as the expense it became
 * (docs/plan-drawings.md, step 1.7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_timelines', function (Blueprint $table) {
            $table->decimal('payment_amount', 15, 2)->nullable();
            $table->timestamp('payment_released_at')->nullable();
            ForeignKeys::column($table, 'payment_released_by', 'users')->nullable();
            ForeignKeys::constrain($table, 'payment_released_by', 'users', 'null');
            ForeignKeys::column($table, 'payment_expense_id', 'expenses')->nullable();
            ForeignKeys::constrain($table, 'payment_expense_id', 'expenses', 'null');
        });
    }

    public function down(): void
    {
        Schema::table('project_timelines', function (Blueprint $table) {
            $table->dropForeign(['payment_released_by']);
            $table->dropForeign(['payment_expense_id']);
            $table->dropColumn(['payment_amount', 'payment_released_at', 'payment_released_by', 'payment_expense_id']);
        });
    }
};
