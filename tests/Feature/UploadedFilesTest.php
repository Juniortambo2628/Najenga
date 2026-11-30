<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Expense;
use App\Models\FloorPlan;
use App\Models\Photo;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/** Using a PDF or image already on the server instead of a second copy. */
class UploadedFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
    }

    private function photo(?Project $project = null): Photo
    {
        $photo = Photo::factory()->create(['project_id' => ($project ?? $this->project)->id, 'title' => 'Receipt photo', 'mime_type' => 'image/jpeg']);
        $photo->addMedia(UploadedFile::fake()->image('receipt.jpg', 600, 800))->toMediaCollection('photos', 'public');

        return $photo;
    }

    private function document(string $mime = 'application/pdf'): Document
    {
        $doc = Document::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Invoice', 'mime_type' => $mime]);
        $file = $mime === 'application/pdf' ? UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF") : UploadedFile::fake()->image('plan.png', 800, 600);
        $doc->addMedia($file)->toMediaCollection('files', 'public');

        return $doc;
    }

    public function test_the_projects_pdfs_and_images_are_listed_for_its_members_only(): void
    {
        $this->photo();
        $this->document();
        $stranger = User::factory()->create(['role' => 'client']);

        $files = $this->actingAs($this->owner)->getJson("/projects/{$this->project->id}/uploaded-files")->assertOk()->json('files');
        $this->assertEqualsCanonicalizing(['photo', 'document'], array_column($files, 'kind'));

        $this->actingAs($stranger)->getJson("/projects/{$this->project->id}/uploaded-files")->assertForbidden();
    }

    public function test_a_receipt_can_be_a_photo_already_uploaded_without_a_copy(): void
    {
        $photo = $this->photo();
        $expense = Expense::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id]);
        $mediaBefore = Media::count();

        $this->actingAs($this->owner)->postJson("/expenses/{$expense->id}/receipt/uploaded", ['kind' => 'photo', 'id' => $photo->id])
            ->assertOk()->assertJsonPath('success', true);

        $expense->refresh();
        $this->assertSame(Media::count(), $mediaBefore);
        $this->assertSame($photo->getFirstMedia('photos')->id, $expense->receiptMedia()->id);
        $this->assertNotEmpty($expense->receipt_url);
        $this->assertNotNull($expense->receipt()->first());
    }

    public function test_a_receipt_cannot_be_another_projects_file(): void
    {
        $other = Project::factory()->create(['client_id' => $this->owner->id]);
        $photo = $this->photo($other);
        $expense = Expense::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id]);

        $this->actingAs($this->owner)->postJson("/expenses/{$expense->id}/receipt/uploaded", ['kind' => 'photo', 'id' => $photo->id])->assertStatus(422);
        $this->assertNull($expense->fresh()->receipt_media_id);
    }

    public function test_uploading_a_receipt_replaces_a_picked_one(): void
    {
        $photo = $this->photo();
        $expense = Expense::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'receipt_media_id' => $photo->getFirstMedia('photos')->id]);

        $this->actingAs($this->owner)->delete("/expenses/{$expense->id}/receipt");

        $this->assertNull($expense->fresh()->receipt_media_id);
        $this->assertNotNull($photo->fresh()->getFirstMedia('photos'), 'the photo keeps its file');
    }

    public function test_a_floor_plan_can_be_an_image_already_uploaded_used_in_place(): void
    {
        $doc = $this->document('image/png');
        $photo = $this->photo();
        $mediaBefore = Media::count();

        $this->actingAs($this->owner)->post('/floor-plans', ['project_id' => $this->project->id, 'title' => 'Ground', 'document_id' => $doc->id, 'width' => 800, 'height' => 600])->assertRedirect();
        $this->actingAs($this->owner)->post('/floor-plans', ['project_id' => $this->project->id, 'title' => 'First', 'photo_id' => $photo->id, 'width' => 600, 'height' => 800])->assertRedirect();

        $this->assertSame($mediaBefore, Media::count());
        $ground = FloorPlan::where('title', 'Ground')->first();
        $this->assertSame($doc->getFirstMedia('files')->id, $ground->imageMedia()->id);
        $this->assertNotNull($ground->image_url);
        $this->assertSame('image/png', $ground->imageFile()[1]);
        $this->assertSame($photo->getFirstMedia('photos')->id, FloorPlan::where('title', 'First')->first()->imageMedia()->id);
    }

    public function test_a_pdf_document_needs_its_page_drawn(): void
    {
        $doc = $this->document('application/pdf');

        $this->actingAs($this->owner)->post('/floor-plans', ['project_id' => $this->project->id, 'title' => 'Ground', 'document_id' => $doc->id])
            ->assertSessionHasErrors('document_id');
        $this->assertSame(0, FloorPlan::count());
    }

    public function test_a_document_already_in_the_project_is_not_uploaded_again(): void
    {
        $file = UploadedFile::fake()->createWithContent('invoice.pdf', '%PDF-1.4 same bytes');

        $this->actingAs($this->owner)->post('/documents', ['project_id' => $this->project->id, 'documents' => [$file]]);
        $this->actingAs($this->owner)->post('/documents', ['project_id' => $this->project->id, 'documents' => [UploadedFile::fake()->createWithContent('invoice (1).pdf', '%PDF-1.4 same bytes')]])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'already in this project'));

        $this->assertSame(1, Document::where('project_id', $this->project->id)->count());
    }

    public function test_the_expense_sheet_reads_an_uploaded_file_in_place(): void
    {
        $ocr = $this->createMock(\App\Services\OcrService::class);
        $ocr->method('extractText')->willReturn([
            'success' => true,
            'text' => 'QA1B23CDEF Confirmed. Ksh4,350.00 paid to KAMAU HARDWARE. on 5/11/26 at 10:02 AM. New M-PESA balance is Ksh12,000.00. Transaction cost, Ksh0.00.',
            'source' => 'test-fixture',
        ]);
        $this->app->instance(\App\Services\OcrService::class, $ocr);
        $photo = $this->photo();
        $before = Media::count();

        $this->actingAs($this->owner)->postJson('/receipts/analyze-uploaded', ['project_id' => $this->project->id, 'kind' => 'photo', 'id' => $photo->id])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('extracted.amount', 4350)
            ->assertJsonPath('extracted.reference_number', 'QA1B23CDEF');
        $this->assertSame($before, Media::count());

        // Another project's file, or a stranger: no.
        $other = $this->photo(Project::factory()->create());
        $this->actingAs($this->owner)->postJson('/receipts/analyze-uploaded', ['project_id' => $this->project->id, 'kind' => 'photo', 'id' => $other->id])->assertStatus(422);
        $this->actingAs(User::factory()->create(['role' => 'client']))
            ->postJson('/receipts/analyze-uploaded', ['project_id' => $this->project->id, 'kind' => 'photo', 'id' => $photo->id])->assertForbidden();
    }

    public function test_receipt_verification_reads_project_files_and_saves_them_without_copies(): void
    {
        $ocr = $this->createMock(\App\Services\OcrService::class);
        $ocr->method('extractText')->willReturn([
            'success' => true,
            'text' => 'QA1B23CDEF Confirmed. Ksh4,350.00 paid to KAMAU HARDWARE. on 5/11/26 at 10:02 AM. New M-PESA balance is Ksh12,000.00. Transaction cost, Ksh0.00.',
            'source' => 'test-fixture',
        ]);
        $this->app->instance(\App\Services\OcrService::class, $ocr);
        $photo = $this->photo();
        $before = Media::count();

        $result = $this->actingAs($this->owner)->postJson('/receipts/analyze-uploaded-bulk', [
            'project_id' => $this->project->id,
            'files' => [['kind' => 'photo', 'id' => $photo->id]],
        ])->assertOk()->json('results.0');
        $this->assertTrue($result['success']);
        $expense = $result['expenses'][0];
        $this->assertNull($expense['temp_path']);
        $this->assertSame(['kind' => 'photo', 'id' => $photo->id, 'part' => 0], $expense['media']);

        $this->actingAs($this->owner)->postJson('/receipts/store-bulk', ['expenses' => [[
            'title' => 'Kamau Hardware',
            'amount' => $expense['amount'],
            'expense_date' => $expense['expense_date'],
            'reference_number' => $expense['reference_number'],
            'project_id' => $this->project->id,
            'media' => $expense['media'],
        ]]])->assertOk()->assertJsonPath('count', 1);

        $saved = Expense::where('reference_number', 'QA1B23CDEF')->firstOrFail();
        $this->assertSame($photo->getFirstMedia('photos')->id, $saved->receipt_media_id);
        $this->assertSame($before, Media::count());
        $this->assertNotNull($saved->receipt()->first());
        $this->assertSame(4350.0, (float) $saved->receipt()->first()->extracted_amount);

        // A file needs its project, and another project's file is no receipt here.
        $this->actingAs($this->owner)->postJson('/receipts/store', [
            'title' => 'X', 'expense_date' => '2026-11-05', 'media' => ['kind' => 'photo', 'id' => $photo->id],
        ])->assertJsonValidationErrors('project_id');
        $other = $this->photo(Project::factory()->create());
        $this->actingAs($this->owner)->postJson('/receipts/analyze-uploaded-bulk', [
            'project_id' => $this->project->id,
            'files' => [['kind' => 'photo', 'id' => $other->id]],
        ])->assertOk()->assertJsonPath('results.0.success', false);
    }
}
