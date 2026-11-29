<?php

namespace Tests\Feature;

use App\Support\Migrations\ForeignKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The first production run of the receipts migration added its columns and
 * then failed on the foreign key, and MySQL keeps columns added before a
 * failure. Running it again must finish the job, not fail on the columns.
 */
class ReviewColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_29_000001_add_review_columns_to_receipts_table.php');
    }

    public function test_it_runs_again_over_a_half_applied_table(): void
    {
        $this->assertTrue(Schema::hasColumn('receipts', 'rejection_reason'));

        // Already applied: running it again changes nothing and doesn't fail.
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('receipts', ['rejection_reason', 'reviewed_by', 'reviewed_at']));
        $this->assertTrue(ForeignKeys::exists('receipts', 'reviewed_by'));
    }

    public function test_it_rolls_back_and_applies_again(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('receipts', 'reviewed_by'));

        $this->migration()->up();
        $this->assertTrue(ForeignKeys::exists('receipts', 'reviewed_by'));
    }
}
