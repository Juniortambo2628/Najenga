<?php

namespace Tests\Feature;

use App\Jobs\DetectTasksInDocument;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskSuggestion;
use App\Models\User;
use App\Notifications\MentionedNotification;
use App\Notifications\TaskAssignedNotification;
use App\Services\OcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TasksTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $editor;
    private User $viewer;
    private User $stranger;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'client', 'first_name' => 'Olive', 'last_name' => 'Owner']);
        $this->editor = User::factory()->create(['role' => 'client', 'first_name' => 'Eddie', 'last_name' => 'Editor']);
        $this->viewer = User::factory()->create(['role' => 'client']);
        $this->stranger = User::factory()->create(['role' => 'client']);
        $this->project = Project::factory()->create(['client_id' => $this->owner->id]);
        $this->project->users()->attach($this->editor->id, ['role' => 'editor']);
        $this->project->users()->attach($this->viewer->id, ['role' => 'viewer']);
    }

    private function task(array $attributes = []): Task
    {
        return Task::create($attributes + ['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Order cement']);
    }

    public function test_the_list_shows_the_projects_to_dos_and_who_is_on_it(): void
    {
        $this->task(['due_on' => '2026-12-01', 'due_time' => '09:00']);
        Task::create(['project_id' => Project::factory()->create()->id, 'title' => 'Not ours']);

        $this->actingAs($this->viewer)->get('/tasks')
            ->assertOk()
            ->assertPage(fn ($page) => $page->component('Tasks/Index')
                ->has('tasks', 1)
                ->where('tasks.0.title', 'Order cement')
                ->where('tasks.0.due_on', '2026-12-01')
                ->where('tasks.0.due_time', '09:00')
                ->where('tasks.0.can.update', false)
                ->has('members.' . $this->project->id, 3));
    }

    public function test_the_projects_owner_may_change_and_tick_off_its_to_dos(): void
    {
        $this->task();

        $this->actingAs($this->owner)->get('/tasks')
            ->assertPage(fn ($page) => $page->where('tasks.0.can.update', true)->where('tasks.0.can.complete', true));
    }

    public function test_an_editor_adds_a_to_do_and_the_assignee_is_told(): void
    {
        Notification::fake();

        $this->actingAs($this->editor)->post('/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Book the crane',
            'due_on' => '2026-12-03',
            'due_time' => '14:30',
            'assignee_id' => $this->owner->id,
        ])->assertRedirect()->assertSessionHasNoErrors();


        $task = Task::sole();
        $this->assertSame('Book the crane', $task->title);
        $this->assertSame($this->editor->id, $task->user_id);
        Notification::assertSentTo($this->owner, TaskAssignedNotification::class);
    }

    public function test_assigning_yourself_tells_nobody(): void
    {
        Notification::fake();
        $this->actingAs($this->editor)->post('/tasks', ['project_id' => $this->project->id, 'title' => 'Mine', 'assignee_id' => $this->editor->id]);

        Notification::assertNothingSent();
    }

    public function test_only_people_on_the_project_can_be_given_a_to_do(): void
    {
        $this->actingAs($this->owner)
            ->post('/tasks', ['project_id' => $this->project->id, 'title' => 'X', 'assignee_id' => $this->stranger->id])
            ->assertSessionHasErrors('assignee_id');
    }

    public function test_a_time_needs_a_day(): void
    {
        $this->actingAs($this->owner)
            ->post('/tasks', ['project_id' => $this->project->id, 'title' => 'X', 'due_time' => '10:00'])
            ->assertSessionHasErrors('due_on');
    }

    public function test_viewers_and_strangers_cannot_add_or_change_to_dos(): void
    {
        $this->actingAs($this->viewer)->post('/tasks', ['project_id' => $this->project->id, 'title' => 'X'])->assertForbidden();
        $this->actingAs($this->stranger)->post('/tasks', ['project_id' => $this->project->id, 'title' => 'X'])->assertForbidden();

        $task = $this->task();
        $this->actingAs($this->viewer)->patch("/tasks/{$task->id}", ['title' => 'Y'])->assertForbidden();
        $this->actingAs($this->viewer)->delete("/tasks/{$task->id}")->assertForbidden();
        $this->actingAs($this->stranger)->post("/tasks/{$task->id}/toggle")->assertForbidden();
    }

    public function test_the_assignee_ticks_it_off_even_with_view_only_access(): void
    {
        $task = $this->task(['assignee_id' => $this->viewer->id]);

        $this->actingAs($this->viewer)->post("/tasks/{$task->id}/toggle")->assertRedirect();

        $task->refresh();
        $this->assertSame('done', $task->status);
        $this->assertSame($this->viewer->id, $task->completed_by);
        $this->assertNotNull($task->completed_at);

        $this->actingAs($this->viewer)->post("/tasks/{$task->id}/toggle");
        $this->assertSame('open', $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_by);
    }

    public function test_changing_the_assignee_tells_the_new_one_only(): void
    {
        Notification::fake();
        $task = $this->task(['assignee_id' => $this->editor->id]);

        $this->actingAs($this->owner)->patch("/tasks/{$task->id}", ['title' => 'Order cement', 'assignee_id' => $this->editor->id]);
        Notification::assertNothingSent();

        $this->actingAs($this->owner)->patch("/tasks/{$task->id}", ['title' => 'Order cement', 'assignee_id' => $this->viewer->id]);
        Notification::assertSentTo($this->viewer, TaskAssignedNotification::class);
    }

    public function test_people_mentioned_in_a_to_dos_notes_are_told_once(): void
    {
        Notification::fake();
        $notes = "@[Eddie Editor]({$this->editor->id}) please confirm with @[Nobody](999999)";

        $this->actingAs($this->owner)->post('/tasks', ['project_id' => $this->project->id, 'title' => 'Order cement', 'notes' => $notes]);
        Notification::assertSentToTimes($this->editor, MentionedNotification::class, 1);

        $task = Task::sole();
        $this->actingAs($this->owner)->patch("/tasks/{$task->id}", ['title' => 'Order cement', 'notes' => $notes . ' today']);
        Notification::assertSentToTimes($this->editor, MentionedNotification::class, 1);
    }

    public function test_comments_on_a_to_do_and_mentions_in_comments(): void
    {
        Notification::fake();
        $task = $this->task();

        $this->actingAs($this->viewer)->postJson('/comments', [
            'commentable_type' => 'task',
            'commentable_id' => $task->id,
            'body' => "Done? @[Olive Owner]({$this->owner->id})",
        ])->assertCreated();

        $this->assertSame(1, Comment::where('commentable_type', Task::class)->count());
        Notification::assertSentTo($this->owner, MentionedNotification::class, fn ($n) => str_contains($n->url, 'task=' . $task->id));

        $this->actingAs($this->stranger)->postJson('/comments', [
            'commentable_type' => 'task', 'commentable_id' => $task->id, 'body' => 'hi',
        ])->assertForbidden();
    }

    public function test_a_suggestion_becomes_a_to_do(): void
    {
        $suggestion = TaskSuggestion::create([
            'user_id' => $this->editor->id, 'project_id' => $this->project->id, 'kind' => 'quote',
            'title' => 'Decide on the quotation from Bamburi', 'due_on' => '2026-12-15', 'fingerprint' => 'a',
        ]);

        $this->actingAs($this->owner)->post("/task-suggestions/{$suggestion->id}/accept", ['assignee_id' => $this->editor->id])->assertRedirect();

        $task = Task::sole();
        $this->assertSame('Decide on the quotation from Bamburi', $task->title);
        $this->assertSame('2026-12-15', $task->due_on->toDateString());
        $this->assertSame('quote', $task->source);
        $this->assertSame($this->editor->id, $task->assignee_id);
        $this->assertSame('accepted', $suggestion->fresh()->status);
        $this->assertSame($task->id, $suggestion->fresh()->task_id);

        // Dealt with: it can't be added twice.
        $this->actingAs($this->owner)->post("/task-suggestions/{$suggestion->id}/accept")->assertStatus(409);
    }

    public function test_a_suggestion_without_a_project_needs_one(): void
    {
        $suggestion = TaskSuggestion::create(['user_id' => $this->editor->id, 'kind' => 'deadline', 'title' => 'Submit BQ', 'fingerprint' => 'b']);

        $this->actingAs($this->editor)->post("/task-suggestions/{$suggestion->id}/accept")->assertSessionHasErrors('project_id');
        $this->actingAs($this->editor)->post("/task-suggestions/{$suggestion->id}/accept", ['project_id' => $this->project->id])->assertRedirect();
        $this->assertSame($this->project->id, Task::sole()->project_id);
    }

    public function test_dismissing_and_who_may_act_on_a_suggestion(): void
    {
        $suggestion = TaskSuggestion::create(['user_id' => $this->editor->id, 'project_id' => $this->project->id, 'kind' => 'deadline', 'title' => 'Submit BQ', 'fingerprint' => 'c']);

        $this->actingAs($this->viewer)->post("/task-suggestions/{$suggestion->id}/dismiss")->assertForbidden();
        $this->actingAs($this->stranger)->post("/task-suggestions/{$suggestion->id}/dismiss")->assertForbidden();
        $this->actingAs($this->editor)->post("/task-suggestions/{$suggestion->id}/dismiss")->assertRedirect();

        $this->assertSame('dismissed', $suggestion->fresh()->status);
        $this->assertSame(0, Task::count());
    }

    public function test_reading_a_flight_ticket_suggests_the_flight(): void
    {
        Storage::fake();
        $this->fakeOcr("Kenya Airways e-Ticket\nBooking Reference: X7K2PQ\nFriday 31 July 2099\nFlight KQ 610 NBO - MBA Departs 18:00\nTotal Paid: KES 35,100");

        $response = $this->actingAs($this->editor)
            ->post('/receipts/analyze', ['receipt' => UploadedFile::fake()->image('ticket.jpg'), 'project_id' => $this->project->id], ['Accept' => 'application/json'])
            ->assertOk();

        $response->assertJsonPath('kind', 'flight')
            ->assertJsonPath('suggestions.0.title', 'Flight KQ 610 NBO → MBA')
            ->assertJsonPath('suggestions.0.due_on', '2099-07-31')
            ->assertJsonPath('suggestions.0.due_time', '18:00')
            ->assertJsonPath('suggestions.0.project_id', $this->project->id);

        // Read again: still one suggestion.
        $this->actingAs($this->editor)->post('/receipts/analyze', ['receipt' => UploadedFile::fake()->image('ticket.jpg')], ['Accept' => 'application/json']);
        $this->assertSame(1, TaskSuggestion::count());
    }

    public function test_a_flight_already_gone_is_not_suggested(): void
    {
        Storage::fake();
        $this->fakeOcr("Kenya Airways e-Ticket\nBooking Reference: X7K2PQ\nFriday 31 July 2020\nFlight KQ 610 NBO - MBA Departs 18:00\nTotal Paid: KES 35,100");

        $this->actingAs($this->editor)
            ->post('/receipts/analyze', ['receipt' => UploadedFile::fake()->image('ticket.jpg')], ['Accept' => 'application/json'])
            ->assertJsonCount(0, 'suggestions');
    }

    public function test_an_uploaded_letter_suggests_its_site_meeting(): void
    {
        Storage::fake();
        Storage::fake('public');
        $this->fakeOcr('The engineer will hold a site meeting at the Karen site on Tuesday 14th July 2099 at 10:30 am.');

        $this->actingAs($this->owner)->post('/documents', [
            'project_id' => $this->project->id,
            'documents' => [UploadedFile::fake()->createWithContent('letter.pdf', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF")],
        ])->assertRedirect()->assertSessionHasNoErrors();


        $suggestion = TaskSuggestion::sole();
        $this->assertSame('meeting', $suggestion->kind);
        $this->assertTrue($suggestion->as_event);
        $this->assertSame($this->project->id, $suggestion->project_id);
        $this->assertSame(Document::sole()->getMorphClass(), $suggestion->sourceable_type);
        $this->assertSame('2099-07-14', $suggestion->due_on->toDateString());
    }

    public function test_an_uploaded_spreadsheet_programme_suggests_its_rows(): void
    {
        Storage::fake();
        Storage::fake('public');
        $path = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        \Tests\Unit\DocumentTextTest::makeXlsx($path, [['Task', 'Due date'], ['Order roofing sheets', ['date' => 73050]]]); // 2099-12-31

        $this->actingAs($this->owner)->post('/documents', [
            'project_id' => $this->project->id,
            'documents' => [new UploadedFile($path, 'Programme.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)],
        ])->assertRedirect()->assertSessionHasNoErrors();
        @unlink($path);

        $suggestion = TaskSuggestion::sole();
        $this->assertSame('Order roofing sheets', $suggestion->title);
        $this->assertSame('2099-12-31', $suggestion->due_on->toDateString());
        $this->assertSame('Programme', $suggestion->source_label);
    }

    public function test_only_readable_files_are_read(): void
    {
        $this->assertTrue(DetectTasksInDocument::readable('application/pdf'));
        $this->assertTrue(DetectTasksInDocument::readable('image/png'));
        $this->assertTrue(DetectTasksInDocument::readable(null, 'minutes.docx'));
        $this->assertFalse(DetectTasksInDocument::readable('application/vnd.ms-excel', 'old.xls'));
    }

    public function test_a_jambojet_ticket_suggests_each_flight_and_old_uploads_can_be_read_again(): void
    {
        // The Jambojet itinerary's layout: the flight number below its date past
        // blank lines, the airports in columns.
        $this->fakeOcr(<<<'TXT'
        Booking Reference / PNR X68FYC
           Nairobi (JKIA) to Kisumu
          Wednesday 02, December 2099

          14:00                                    15:00
          NBO                                      1h                                          KIS
           1D                                    Non-stop
          Smart
                                                Flight : JM8654
        TXT);

        $this->actingAs($this->owner)->post('/documents', [
            'project_id' => $this->project->id,
            'documents' => [UploadedFile::fake()->image('ticket.png', 600, 800)],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $suggestion = TaskSuggestion::sole();
        $this->assertSame('Flight JM 8654 NBO → KIS', $suggestion->title);
        $this->assertSame(['2099-12-02', '14:00'], [$suggestion->due_on->toDateString(), substr($suggestion->due_time, 0, 5)]);
        $this->assertTrue($suggestion->as_event);

        // A ticket uploaded before the reader knew this layout: read again by the command, once.
        TaskSuggestion::query()->delete();
        $this->artisan('tasks:scan-documents', ['--days' => 7])->assertSuccessful();
        $this->artisan('tasks:scan-documents', ['--days' => 7])->assertSuccessful();
        $this->assertSame(1, TaskSuggestion::count());
    }

    private const COLUMN_TICKET = <<<'TXT'
        Booking Reference / PNR TEIK8R
           Nairobi (JKIA) to Kisumu
          Thursday 03, December 2099

          06:00                                    07:00
          NBO                                      1h                                          KIS
           1D                                    Non-stop
          Basic
                                                Flight : JM8650
        TXT;

    public function test_a_ticket_kept_as_an_expenses_receipt_suggests_its_flight(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->fakeOcr(self::COLUMN_TICKET);
        $expense = \App\Models\Expense::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Flights to Kisumu']);

        $this->actingAs($this->owner)->postJson("/expenses/{$expense->id}/receipt", [
            'receipt' => UploadedFile::fake()->image('ticket.jpg', 600, 800),
        ])->assertOk();

        $suggestion = TaskSuggestion::sole();
        $this->assertSame('Flight JM 8650 NBO → KIS', $suggestion->title);
        $this->assertSame($this->project->id, $suggestion->project_id);
        $this->assertSame($this->owner->id, $suggestion->user_id);
    }

    public function test_uploading_a_document_again_reads_it_again(): void
    {
        $this->fakeOcr('Nothing to do in here.');
        $image = UploadedFile::fake()->image('ticket.png', 600, 800);
        $bytes = file_get_contents($image->getRealPath());
        $upload = fn () => UploadedFile::fake()->createWithContent('ticket.png', $bytes);
        $this->actingAs($this->owner)->post('/documents', ['project_id' => $this->project->id, 'documents' => [$upload()]])->assertSessionHasNoErrors();
        $this->assertSame(0, TaskSuggestion::count());

        // The same file again, once the reader knows its layout: no second copy, but its flight.
        $this->fakeOcr(self::COLUMN_TICKET);
        $this->actingAs($this->owner)->post('/documents', ['project_id' => $this->project->id, 'documents' => [$upload()]])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\Document::count());
        $this->assertSame('Flight JM 8650 NBO → KIS', TaskSuggestion::sole()->title);
    }

    public function test_the_scan_reads_receipts_as_well_as_documents(): void
    {
        $this->fakeOcr('');
        $expense = \App\Models\Expense::factory()->create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Flights to Kisumu']);
        \App\Models\Receipt::create(['expense_id' => $expense->id, 'filename' => 'ticket.pdf', 'original_name' => 'Jambojet itinerary.pdf', 'file_path' => 'x', 'file_size' => 1, 'mime_type' => 'application/pdf', 'extracted_text' => self::COLUMN_TICKET, 'verification_status' => 'pending']);

        $this->artisan('tasks:scan-documents', ['--dry' => true])->expectsOutputToContain('Flights to Kisumu')->assertSuccessful();
        $this->assertSame(0, TaskSuggestion::count());

        $this->artisan('tasks:scan-documents')->expectsOutputToContain('1 to-do waiting in Suggested')->assertSuccessful();
        $this->artisan('tasks:scan-documents')->assertSuccessful();
        $suggestion = TaskSuggestion::sole();
        $this->assertSame('Flight JM 8650 NBO → KIS', $suggestion->title);
        $this->assertSame('Jambojet itinerary.pdf', $suggestion->source_label);
        $this->assertSame($this->owner->id, $suggestion->user_id);
    }

    private function fakeOcr(string $text): void
    {
        $ocr = $this->createMock(OcrService::class);
        $ocr->method('extractText')->willReturn(['success' => true, 'text' => $text, 'confidence' => 0.95, 'source' => 'test-fixture']);
        $this->app->instance(OcrService::class, $ocr);
    }
}
