<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\User;
use App\Notifications\ReceiptRejectedNotification;
use App\Services\OcrService;
use App\Services\Receipts\ReceiptChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptVerificationChecksTest extends TestCase
{
    use RefreshDatabase;

    private const MPESA = 'QA1B23CDEF Confirmed. Ksh18,400.00 paid to KISUMU HARDWARE on 1/11/26 at 1:38 PM';

    private User $owner;
    private User $editor;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Storage::fake('public');

        $this->owner = User::factory()->create(['role' => 'client']);
        $this->editor = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
    }

    private function fakeOcr(string $text, float $confidence = 0.95): void
    {
        $ocr = $this->createMock(OcrService::class);
        $ocr->method('extractText')->willReturn(['success' => true, 'text' => $text, 'confidence' => $confidence, 'source' => 'test-fixture']);
        $this->app->instance(OcrService::class, $ocr);
    }

    private function analyze(User $user): array
    {
        $response = $this->actingAs($user)
            ->post('/receipts/analyze', ['receipt' => UploadedFile::fake()->image('mpesa.jpg')], ['Accept' => 'application/json'])
            ->assertOk();

        return $response->json('expenses.0');
    }

    private function storeFrom(User $user, array $read, array $changes = []): void
    {
        $this->actingAs($user)->postJson('/receipts/store', array_merge([
            'title' => $read['title'],
            'amount' => $read['amount'],
            'expense_date' => $read['expense_date'],
            'time' => $read['time'],
            'recipient' => $read['recipient'],
            'payment_method' => $read['payment_method'],
            'reference_number' => $read['reference_number'],
            'category' => 'Materials',
            'project_id' => $this->project->id,
            'temp_path' => $read['temp_path'],
        ], $changes))->assertOk();
    }

    public function test_a_clear_receipt_saved_as_read_verifies_itself(): void
    {
        $this->fakeOcr(self::MPESA);
        $read = $this->analyze($this->owner);
        $this->storeFrom($this->owner, $read);

        $receipt = Receipt::sole();
        $this->assertSame('auto_verified', $receipt->verification_status);
        $this->assertSame('QA1B23CDEF', $receipt->extracted_receipt_id);
        $this->assertEquals(18400, (float) $receipt->extracted_amount);
        $this->assertNull($receipt->reviewed_by);
    }

    public function test_a_receipt_whose_amount_was_changed_waits_and_shows_the_difference(): void
    {
        $this->fakeOcr(self::MPESA);
        $read = $this->analyze($this->owner);
        $this->storeFrom($this->owner, $read, ['amount' => 20000]);

        $receipt = Receipt::sole();
        $this->assertSame('pending', $receipt->verification_status);
        // What the receipt says is kept, not what was typed.
        $this->assertEquals(18400, (float) $receipt->extracted_amount);

        $checks = app(ReceiptChecks::class)->check($receipt->load('expense'));
        $this->assertSame('differs', $checks['amount']);
        $this->assertTrue($checks['edited']);
        $this->assertContains('Amount differs from the expense', $checks['problems']);
    }

    public function test_an_unclear_reading_is_left_for_a_person(): void
    {
        $this->fakeOcr(self::MPESA, 0.5);
        $read = $this->analyze($this->owner);
        $this->storeFrom($this->owner, $read);

        $this->assertSame('pending', Receipt::sole()->verification_status);
    }

    public function test_a_payment_already_on_another_expense_is_flagged_and_not_auto_verified(): void
    {
        // Typed in by hand earlier, under another reference: same payee, amount and day.
        Expense::factory()->create([
            'user_id' => $this->owner->id,
            'project_id' => $this->project->id,
            'reference_number' => 'CASH-0001',
            'recipient' => 'Kisumu Hardware',
            'amount' => 18400,
            'expense_date' => '2026-11-01',
        ]);

        $this->fakeOcr(self::MPESA);
        $read = $this->analyze($this->editor);
        $this->storeFrom($this->editor, $read);

        $receipt = Receipt::sole();
        $this->assertSame('pending', $receipt->verification_status);
        $checks = app(ReceiptChecks::class)->check($receipt->load('expense'));
        $this->assertCount(1, $checks['duplicates']);
        $this->assertFalse($checks['edited']);
    }

    public function test_duplicates_are_found_by_reference_within_the_project_only(): void
    {
        $mine = Expense::factory()->create(['user_id' => $this->owner->id, 'project_id' => $this->project->id, 'reference_number' => 'QZ9Y87XWVU']);
        $twin = Expense::factory()->create(['user_id' => $this->editor->id, 'project_id' => $this->project->id, 'reference_number' => 'qz9y87xwvu']);
        $elsewhere = Expense::factory()->create(['user_id' => $this->owner->id, 'project_id' => Project::factory()->create()->id, 'reference_number' => 'QZ9Y87XWVU']);

        $found = app(ReceiptChecks::class)->duplicatesOf(collect([$mine]))->get($mine->id);

        $this->assertSame([$twin->id], $found->pluck('id')->all());
        $this->assertNotContains($elsewhere->id, $found->pluck('id')->all());
    }

    public function test_rejecting_needs_a_reason(): void
    {
        $receipt = $this->receiptBy($this->editor);

        $this->actingAs($this->owner)
            ->patchJson("/receipts/{$receipt->id}", ['verification_status' => 'rejected'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rejection_reason');
    }

    public function test_rejecting_records_who_and_why_and_tells_the_uploader(): void
    {
        Notification::fake();
        $receipt = $this->receiptBy($this->editor);

        $this->actingAs($this->owner)
            ->patch("/receipts/{$receipt->id}", ['verification_status' => 'rejected', 'rejection_reason' => 'Amount is cut off'])
            ->assertRedirect();

        $receipt->refresh();
        $this->assertSame('rejected', $receipt->verification_status);
        $this->assertSame('Amount is cut off', $receipt->rejection_reason);
        $this->assertSame($this->owner->id, $receipt->reviewed_by);
        $this->assertNotNull($receipt->reviewed_at);
        Notification::assertSentTo($this->editor, ReceiptRejectedNotification::class);
        Notification::assertNotSentTo($this->owner, ReceiptRejectedNotification::class);
    }

    public function test_putting_a_receipt_back_to_waiting_clears_the_review(): void
    {
        $receipt = $this->receiptBy($this->editor, ['verification_status' => 'rejected', 'rejection_reason' => 'Blurry', 'reviewed_by' => $this->owner->id, 'reviewed_at' => now()]);

        $this->actingAs($this->owner)->patch("/receipts/{$receipt->id}", ['verification_status' => 'pending'])->assertRedirect();

        $receipt->refresh();
        $this->assertNull($receipt->rejection_reason);
        $this->assertNull($receipt->reviewed_by);
    }

    public function test_the_review_queue_goes_through_waiting_receipts_oldest_first(): void
    {
        $first = $this->receiptBy($this->editor);
        $this->receiptBy($this->editor, ['verification_status' => 'verified']);
        $third = $this->receiptBy($this->editor);
        $strangers = Receipt::factory()->create(['expense_id' => Expense::factory()->create()->id]);

        $this->actingAs($this->owner)->get('/receipts/review')
            ->assertRedirect(route('receipts.show', ['receipt' => $first->id, 'review' => 1]));
        $this->actingAs($this->owner)->get('/receipts/review?after=' . $first->id)
            ->assertRedirect(route('receipts.show', ['receipt' => $third->id, 'review' => 1]));
        // Past the last one it comes round to the start again.
        $this->actingAs($this->owner)->get('/receipts/review?after=' . $third->id)
            ->assertRedirect(route('receipts.show', ['receipt' => $first->id, 'review' => 1]));

        $this->assertNotEquals($strangers->id, $first->id);
    }

    public function test_verifying_from_the_queue_moves_on_to_the_next(): void
    {
        $first = $this->receiptBy($this->editor);
        $second = $this->receiptBy($this->editor);

        $this->actingAs($this->owner)
            ->patch("/receipts/{$first->id}", ['verification_status' => 'verified', 'next' => true])
            ->assertRedirect(route('receipts.review', ['after' => $first->id]));

        $this->actingAs($this->owner)->get(route('receipts.review', ['after' => $first->id]))
            ->assertRedirect(route('receipts.show', ['receipt' => $second->id, 'review' => 1]));
    }

    public function test_an_empty_queue_goes_back_to_the_list(): void
    {
        $this->actingAs($this->owner)->get('/receipts/review')->assertRedirect(route('receipts.index'));
    }

    public function test_viewers_have_no_queue(): void
    {
        $viewer = User::factory()->create(['role' => 'client']);
        $this->project->users()->attach($viewer->id, ['role' => 'viewer']);
        $this->receiptBy($this->editor);

        $this->actingAs($viewer)->get('/receipts/review')->assertRedirect(route('receipts.index'));
    }

    public function test_the_receipt_page_and_list_carry_the_checks(): void
    {
        $receipt = $this->receiptBy($this->editor, ['extracted_amount' => 999]);

        $this->actingAs($this->owner)->get("/receipts/{$receipt->id}?review=1")
            ->assertOk()
            ->assertPage(fn ($page) => $page
                ->where('checks.amount', 'differs')
                ->where('review.remaining', 1)
                ->where('review.position', 1));

        $this->actingAs($this->owner)->get('/receipts')
            ->assertPage(fn ($page) => $page->where('receipts.0.checks.problems.0', 'Amount differs from the expense'));
    }

    private function receiptBy(User $user, array $attributes = []): Receipt
    {
        $expense = Expense::factory()->create(['user_id' => $user->id, 'project_id' => $this->project->id, 'amount' => 500]);

        return Receipt::factory()->create(['expense_id' => $expense->id] + $attributes);
    }
}
