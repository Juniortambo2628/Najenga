<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use App\Http\Page;

Route::get('/health', function () {
    $checks = ['app' => true, 'db' => false, 'cache' => false, 'storage_writable' => false];
    try { DB::select('select 1'); $checks['db'] = true; } catch (\Throwable $e) {}
    try { Cache::put('health_probe', 1, 5); $checks['cache'] = Cache::get('health_probe') === 1; } catch (\Throwable $e) {}
    $checks['storage_writable'] = is_writable(storage_path('logs'));
    $ok = ! in_array(false, $checks, true);
    return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks, 'time' => now()->toIso8601String()], $ok ? 200 : 503);
})->name('health');

// The public pages live in the OKJT kit app (frontend/, @okjt/site). Laravel
// serves its index.html for them; route() names are used by the app (routes.json).
Route::get('/', \App\Http\Controllers\SpaController::class)->name('home');
Route::get('/for-homeowners', \App\Http\Controllers\SpaController::class)->name('journey.homeowners');
Route::get('/for-contractors', \App\Http\Controllers\SpaController::class)->name('journey.contractors');
Route::get('/privacy', \App\Http\Controllers\SpaController::class)->name('privacy');
Route::get('/terms', \App\Http\Controllers\SpaController::class)->name('terms');

Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->middleware(['auth', 'verified'])->name('dashboard');

// /home was merged into /dashboard in Phase 2.7H. Keep old bookmarks and
// any external link alive instead of stranding them on a 404. Declared
// outside the auth group so the redirect fires for signed-out visitors too,
// and /dashboard then sends them on to /login as usual.
//
// Deliberately not Route::redirect(): that builds its Location through
// UrlGenerator::toRoute($route, $params, absolute: false), which yields the
// path-absolute "/dashboard". Resolved against a request under a subdirectory
// that lands on the host root and 404s. url() keeps the install base.
Route::get('/home', fn () => redirect()->to(url('/dashboard'), 301));

// The link in an invitation email. Works signed out: guests sign in or up
// first and join right after (App\Listeners\AcceptPendingInvitation).
Route::get('/invitations/{invitation}/accept', [\App\Http\Controllers\ProjectInvitationController::class, 'accept'])
    ->middleware('signed')
    ->name('invitations.accept');

// Accept / Decline from an invite email: signed, so it works signed out.
Route::get('/events/{event}/respond/{user}/{response}', [\App\Http\Controllers\EventController::class, 'respondLink'])
    ->middleware('signed')
    ->name('events.respond-link');

Route::middleware(['auth', 'verified'])->group(function () {
    // Projects
    Route::get('/overview', [\App\Http\Controllers\ProjectController::class, 'overview'])->name('overview');
    Route::get('/projects', [\App\Http\Controllers\ProjectController::class, 'index'])->name('projects');
    Route::get('/projects/create', [\App\Http\Controllers\ProjectController::class, 'create'])->name('projects.create');
    Route::post('/projects', [\App\Http\Controllers\ProjectController::class, 'store'])->name('projects.store');
    Route::get('/projects/{project}', [\App\Http\Controllers\ProjectController::class, 'show'])->name('projects.show');
    Route::get('/projects/{project}/edit', [\App\Http\Controllers\ProjectController::class, 'edit'])->name('projects.edit');
    Route::patch('/projects/{project}', [\App\Http\Controllers\ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [\App\Http\Controllers\ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::get('/projects/{project}/users', [\App\Http\Controllers\ProjectController::class, 'users'])->name('projects.users');

    // Project Sharing
    Route::delete('/projects/{project}/share/{user}', [\App\Http\Controllers\ProjectMemberController::class, 'destroy'])->name('projects.share.destroy');
    Route::get('/projects/{project}/members', [\App\Http\Controllers\ProjectMemberController::class, 'index'])->name('projects.members');
    Route::patch('/projects/{project}/members/{user}', [\App\Http\Controllers\ProjectMemberController::class, 'update'])->name('projects.members.update');
    Route::delete('/projects/{project}/members/{user}', [\App\Http\Controllers\ProjectMemberController::class, 'destroy'])->name('projects.members.destroy');
    // The dashboard tour: finished or skipped, for this account.
    Route::post('/tour/complete', [\App\Http\Controllers\TourController::class, 'complete'])->name('tour.complete');

    // Who is online (Phase 14.1): a heartbeat every 20s per visible tab, plus page changes.
    Route::post('/presence/heartbeat', [\App\Http\Controllers\PresenceController::class, 'heartbeat'])->middleware('throttle:30,1')->name('presence.heartbeat');

    // Version history (Phase 13.4)
    Route::get('/history', [\App\Http\Controllers\HistoryController::class, 'index'])->name('history.index');
    Route::get('/history/{type}/{id}', [\App\Http\Controllers\HistoryController::class, 'record'])->whereNumber('id')->name('history.record');
    Route::post('/history/versions/{revision}/restore', [\App\Http\Controllers\HistoryController::class, 'restore'])->name('history.restore');
    Route::get('/projects/{project}/history', [\App\Http\Controllers\HistoryController::class, 'project'])->name('projects.history');

    Route::post('/projects/{project}/invitations', [\App\Http\Controllers\ProjectInvitationController::class, 'store'])->name('projects.invitations.store');
    Route::post('/projects/{project}/invitations/{invitation}/resend', [\App\Http\Controllers\ProjectInvitationController::class, 'resend'])->name('projects.invitations.resend');
    Route::delete('/projects/{project}/invitations/{invitation}', [\App\Http\Controllers\ProjectInvitationController::class, 'destroy'])->name('projects.invitations.destroy');

    // Expenses
    Route::get('/expenses', [\App\Http\Controllers\ExpenseController::class, 'index'])->name('expenses');
    Route::get('/expenses/create', [\App\Http\Controllers\ExpenseController::class, 'create'])->name('expenses.create');
    Route::post('/expenses', [\App\Http\Controllers\ExpenseController::class, 'store'])->name('expenses.store');
    Route::post('/expenses/batch', [\App\Http\Controllers\ExpenseController::class, 'batchStore'])->name('expenses.batch');
    Route::delete('/expenses/batch', [\App\Http\Controllers\ExpenseController::class, 'batchDestroy'])->name('expenses.batchDestroy');
    Route::patch('/expenses/batch/project', [\App\Http\Controllers\ExpenseController::class, 'batchAssignProject'])->name('expenses.batchAssignProject');
    Route::get('/expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'show'])->name('expenses.show');
    Route::get('/expenses/{expense}/edit', [\App\Http\Controllers\ExpenseController::class, 'edit'])->name('expenses.edit');
    Route::patch('/expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'update'])->name('expenses.update');
    Route::delete('/expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'destroy'])->name('expenses.destroy');
    Route::post('/expenses/{expense}/receipt', [\App\Http\Controllers\ExpenseController::class, 'uploadReceipt'])->name('expenses.receipt.upload');
    Route::delete('/expenses/{expense}/receipt', [\App\Http\Controllers\ExpenseController::class, 'removeReceipt'])->name('expenses.receipt.remove');
    Route::post('/expenses/{expense}/receipt/uploaded', [\App\Http\Controllers\ExpenseController::class, 'useUploadedReceipt'])->name('expenses.receipt.uploaded');
    // PDFs and images already uploaded to a project, to use instead of a second copy
    Route::get('/projects/{project}/uploaded-files', [\App\Http\Controllers\UploadedFileController::class, 'index'])->name('projects.uploaded-files');

    // Photos
    Route::get('/photos', [\App\Http\Controllers\PhotoController::class, 'index'])->name('photos');
    Route::get('/photos/create', [\App\Http\Controllers\PhotoController::class, 'create'])->name('photos.create');
    Route::post('/photos', [\App\Http\Controllers\PhotoController::class, 'store'])->name('photos.store');
    Route::post('/photos/resolve-dates', [\App\Http\Controllers\PhotoController::class, 'resolveDates'])->name('photos.resolveDates');
    Route::get('/photos/{photo}', [\App\Http\Controllers\PhotoController::class, 'show'])->name('photos.show');
    Route::get('/photos/{photo}/edit', [\App\Http\Controllers\PhotoController::class, 'edit'])->name('photos.edit');
    Route::patch('/photos/{photo}', [\App\Http\Controllers\PhotoController::class, 'update'])->name('photos.update');
    Route::delete('/photos/batch', [\App\Http\Controllers\PhotoController::class, 'batchDestroy'])->name('photos.batchDestroy');
    Route::post('/photos/download', [\App\Http\Controllers\PhotoController::class, 'download'])->name('photos.download');
    Route::delete('/photos/{photo}', [\App\Http\Controllers\PhotoController::class, 'destroy'])->name('photos.destroy');

    // Documents
    Route::get('/documents', [\App\Http\Controllers\DocumentController::class, 'index'])->name('documents');
    Route::get('/documents/create', [\App\Http\Controllers\DocumentController::class, 'create'])->name('documents.create');
    Route::post('/documents', [\App\Http\Controllers\DocumentController::class, 'store'])->name('documents.store');
    Route::get('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'show'])->name('documents.show');
    Route::get('/documents/{document}/edit', [\App\Http\Controllers\DocumentController::class, 'edit'])->name('documents.edit');
    Route::patch('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'update'])->name('documents.update');
    Route::delete('/documents/batch', [\App\Http\Controllers\DocumentController::class, 'batchDestroy'])->name('documents.batchDestroy');
    Route::post('/documents/download', [\App\Http\Controllers\DocumentController::class, 'download'])->name('documents.download');
    Route::delete('/documents/{document}', [\App\Http\Controllers\DocumentController::class, 'destroy'])->name('documents.destroy');
    Route::patch('/documents/{document}/move', [\App\Http\Controllers\DocumentController::class, 'move'])->name('documents.move');

    // Folders
    Route::post('/folders', [\App\Http\Controllers\FolderController::class, 'store'])->name('folders.store');
    Route::patch('/folders/{folder}', [\App\Http\Controllers\FolderController::class, 'update'])->name('folders.update');
    Route::delete('/folders/{folder}', [\App\Http\Controllers\FolderController::class, 'destroy'])->name('folders.destroy');

    // Timeline
    Route::get('/timeline', [\App\Http\Controllers\ProjectTimelineController::class, 'index'])->name('timeline');
    Route::get('/timeline/create', [\App\Http\Controllers\ProjectTimelineController::class, 'create'])->name('timeline.create');
    Route::post('/timelines', [\App\Http\Controllers\ProjectTimelineController::class, 'store'])->name('timelines.store');
    Route::get('/timeline/{timeline}', [\App\Http\Controllers\ProjectTimelineController::class, 'show'])->name('timeline.show');
    Route::get('/timeline/{timeline}/edit', [\App\Http\Controllers\ProjectTimelineController::class, 'edit'])->name('timeline.edit');
    Route::patch('/timelines/{timeline}', [\App\Http\Controllers\ProjectTimelineController::class, 'update'])->name('timelines.update');
    Route::delete('/timelines/{timeline}', [\App\Http\Controllers\ProjectTimelineController::class, 'destroy'])->name('timelines.destroy');

    // A milestone's checkpoints (docs/plan-drawings.md, step 1.4)
    Route::post('/timelines/{timeline}/checkpoints', [\App\Http\Controllers\CheckpointController::class, 'store'])->name('checkpoints.store');
    Route::patch('/checkpoints/{checkpoint}', [\App\Http\Controllers\CheckpointController::class, 'update'])->name('checkpoints.update');
    Route::post('/checkpoints/{checkpoint}/complete', [\App\Http\Controllers\CheckpointController::class, 'complete'])->name('checkpoints.complete');
    Route::post('/checkpoints/{checkpoint}/reopen', [\App\Http\Controllers\CheckpointController::class, 'reopen'])->name('checkpoints.reopen');
    Route::post('/checkpoints/{checkpoint}/sign-off', [\App\Http\Controllers\CheckpointController::class, 'signOff'])->name('checkpoints.sign-off');
    Route::post('/checkpoints/{checkpoint}/check-photo', [\App\Http\Controllers\CheckpointController::class, 'checkPhoto'])->name('checkpoints.check-photo');
    Route::delete('/checkpoints/{checkpoint}', [\App\Http\Controllers\CheckpointController::class, 'destroy'])->name('checkpoints.destroy');

    // A milestone's stage payment, released by the client (step 1.7)
    Route::post('/timelines/{timeline}/release-payment', [\App\Http\Controllers\StagePaymentController::class, 'release'])->name('timelines.release-payment');

    // Floor plans: the plan's rooms as zones (docs/plan-drawings.md, phase 2)
    Route::get('/floor-plans', [\App\Http\Controllers\FloorPlanController::class, 'index'])->name('floor-plans.index');
    Route::post('/floor-plans', [\App\Http\Controllers\FloorPlanController::class, 'store'])->name('floor-plans.store');
    Route::get('/floor-plans/{floorPlan}', [\App\Http\Controllers\FloorPlanController::class, 'show'])->name('floor-plans.show');
    Route::patch('/floor-plans/{floorPlan}', [\App\Http\Controllers\FloorPlanController::class, 'update'])->name('floor-plans.update');
    Route::get('/floor-plans/{floorPlan}/3d', [\App\Http\Controllers\FloorPlanController::class, 'view3d'])->name('floor-plans.3d');
    Route::post('/floor-plans/{floorPlan}/read', [\App\Http\Controllers\FloorPlanController::class, 'read'])->name('floor-plans.read');
    Route::delete('/floor-plans/{floorPlan}', [\App\Http\Controllers\FloorPlanController::class, 'destroy'])->name('floor-plans.destroy');
    Route::post('/floor-plans/{floorPlan}/pins', [\App\Http\Controllers\PlanPinController::class, 'store'])->name('plan-pins.store');
    Route::patch('/plan-pins/{planPin}', [\App\Http\Controllers\PlanPinController::class, 'update'])->name('plan-pins.update');
    Route::delete('/plan-pins/{planPin}', [\App\Http\Controllers\PlanPinController::class, 'destroy'])->name('plan-pins.destroy');

    // Weekly reports (docs/plan-drawings.md, step 4.3)
    Route::get('/reports', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.index');
    Route::post('/reports', [\App\Http\Controllers\ReportController::class, 'store'])->name('reports.store');
    Route::get('/reports/{report}', [\App\Http\Controllers\ReportController::class, 'show'])->name('reports.show');
    Route::post('/reports/{report}/send', [\App\Http\Controllers\ReportController::class, 'send'])->name('reports.send');
    Route::patch('/projects/{project}/weekly-reports', [\App\Http\Controllers\ReportController::class, 'automatic'])->name('reports.automatic');

    // Zones: a project's parts (docs/plan-drawings.md, phase 1)
    Route::get('/zones', [\App\Http\Controllers\ZoneController::class, 'index'])->name('zones.index');
    Route::post('/zones', [\App\Http\Controllers\ZoneController::class, 'store'])->name('zones.store');
    Route::get('/zones/{zone}', [\App\Http\Controllers\ZoneController::class, 'show'])->name('zones.show');
    Route::patch('/zones/{zone}', [\App\Http\Controllers\ZoneController::class, 'update'])->name('zones.update');
    Route::delete('/zones/{zone}', [\App\Http\Controllers\ZoneController::class, 'destroy'])->name('zones.destroy');

    // Users (Admin only)
    Route::middleware('admin')->group(function () {
        Route::get('/users', [\App\Http\Controllers\UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [\App\Http\Controllers\UserController::class, 'create'])->name('users.create');
        Route::post('/users', [\App\Http\Controllers\UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}', [\App\Http\Controllers\UserController::class, 'show'])->name('users.show');
        Route::get('/users/{user}/edit', [\App\Http\Controllers\UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [\App\Http\Controllers\UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [\App\Http\Controllers\UserController::class, 'destroy'])->name('users.destroy');
    });

    // Annotations
    Route::get('/annotations', [\App\Http\Controllers\AnnotationController::class, 'index'])->name('annotations.index');
    Route::post('/annotations', [\App\Http\Controllers\AnnotationController::class, 'store'])->name('annotations.store');
    Route::patch('/annotations/{annotation}', [\App\Http\Controllers\AnnotationController::class, 'update'])->name('annotations.update');
    Route::delete('/annotations/{annotation}', [\App\Http\Controllers\AnnotationController::class, 'destroy'])->name('annotations.destroy');

    // Comments
    Route::get('/comments', [\App\Http\Controllers\CommentController::class, 'index'])->name('comments.index');
    Route::post('/comments', [\App\Http\Controllers\CommentController::class, 'store'])->name('comments.store');
    Route::patch('/comments/{comment}', [\App\Http\Controllers\CommentController::class, 'update'])->name('comments.update');
    Route::delete('/comments/{comment}', [\App\Http\Controllers\CommentController::class, 'destroy'])->name('comments.destroy');

    // Messaging
    Route::get('/conversations', [\App\Http\Controllers\ConversationController::class, 'index'])->name('conversations');
    Route::post('/conversations', [\App\Http\Controllers\ConversationController::class, 'store'])->name('conversations.store');
    Route::delete('/conversations/{conversation}', [\App\Http\Controllers\ConversationController::class, 'destroy'])->name('conversations.destroy');
    Route::post('/conversations/{conversation}/leave', [\App\Http\Controllers\ConversationController::class, 'leave'])->name('conversations.leave');
    Route::get('/conversations/{conversation}/messages', [\App\Http\Controllers\MessageController::class, 'index'])->name('conversations.messages');
    Route::post('/conversations/{conversation}/messages', [\App\Http\Controllers\MessageController::class, 'store'])->name('conversations.messages.store');
    Route::patch('/conversations/{conversation}/messages/{message}', [\App\Http\Controllers\MessageController::class, 'update'])->name('conversations.messages.update');
    Route::delete('/conversations/{conversation}/messages/{message}', [\App\Http\Controllers\MessageController::class, 'destroy'])->name('conversations.messages.destroy');

    // Notifications
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.markAsRead');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.markAllAsRead');

    // Receipts
    Route::get('/receipt-verification', [\App\Http\Controllers\ReceiptController::class, 'verification'])->name('receipt.verification');
    Route::get('/receipts', [\App\Http\Controllers\ReceiptController::class, 'index'])->name('receipts.index');
    Route::get('/receipts/review', [\App\Http\Controllers\ReceiptController::class, 'review'])->name('receipts.review');
    Route::get('/receipts/match', [\App\Http\Controllers\ReceiptController::class, 'match'])->name('receipts.match');
    Route::get('/receipts/{receipt}', [\App\Http\Controllers\ReceiptController::class, 'show'])->name('receipts.show');
    Route::get('/receipts/{receipt}/edit', [\App\Http\Controllers\ReceiptController::class, 'edit'])->name('receipts.edit');
    Route::patch('/receipts/{receipt}', [\App\Http\Controllers\ReceiptController::class, 'update'])->name('receipts.update');
    Route::delete('/receipts/{receipt}', [\App\Http\Controllers\ReceiptController::class, 'destroy'])->name('receipts.destroy');
    Route::post('/receipts/{receipt}/read-again', [\App\Http\Controllers\ReceiptController::class, 'readAgain'])->name('receipts.read-again');
    Route::post('/receipts/analyze', [\App\Http\Controllers\ReceiptController::class, 'analyze'])->name('receipts.analyze');
    Route::post('/receipts/analyze-uploaded', [\App\Http\Controllers\ReceiptController::class, 'analyzeUploaded'])->name('receipts.analyze-uploaded');
    Route::post('/receipts/analyze-uploaded-bulk', [\App\Http\Controllers\ReceiptController::class, 'analyzeUploadedBulk'])->name('receipts.analyze-uploaded-bulk');
    Route::post('/receipts/analyze-bulk', [\App\Http\Controllers\ReceiptController::class, 'analyzeBulk'])->name('receipts.analyze-bulk');
    Route::post('/receipts/store', [\App\Http\Controllers\ReceiptController::class, 'store'])->name('receipts.store');
    Route::post('/receipts/store-bulk', [\App\Http\Controllers\ReceiptController::class, 'storeBulk'])->name('receipts.store-bulk');
    Route::post('/receipts/file-document', [\App\Http\Controllers\ReceiptController::class, 'fileDocument'])->name('receipts.file-document');

    // The shared to-do list, and the to-dos found in uploads
    Route::get('/tasks', [\App\Http\Controllers\TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [\App\Http\Controllers\TaskController::class, 'store'])->name('tasks.store');
    Route::patch('/tasks/{task}', [\App\Http\Controllers\TaskController::class, 'update'])->name('tasks.update');
    Route::post('/tasks/{task}/toggle', [\App\Http\Controllers\TaskController::class, 'toggle'])->name('tasks.toggle');
    Route::delete('/tasks/{task}', [\App\Http\Controllers\TaskController::class, 'destroy'])->name('tasks.destroy');
    Route::post('/task-suggestions/{suggestion}/accept', [\App\Http\Controllers\TaskSuggestionController::class, 'accept'])->name('task-suggestions.accept');
    Route::post('/task-suggestions/{suggestion}/dismiss', [\App\Http\Controllers\TaskSuggestionController::class, 'dismiss'])->name('task-suggestions.dismiss');

    // The calendar: meetings, site visits, flights, to-dos when due, timeline phases
    Route::get('/calendar', [\App\Http\Controllers\CalendarController::class, 'index'])->name('calendar.index');
    Route::post('/events', [\App\Http\Controllers\EventController::class, 'store'])->name('events.store');
    Route::patch('/events/{event}', [\App\Http\Controllers\EventController::class, 'update'])->name('events.update');
    Route::delete('/events/{event}', [\App\Http\Controllers\EventController::class, 'destroy'])->name('events.destroy');
    Route::post('/events/{event}/respond', [\App\Http\Controllers\EventController::class, 'respond'])->name('events.respond');
    Route::get('/events/{event}/ics', [\App\Http\Controllers\EventController::class, 'ics'])->name('events.ics');

    // Other pages
    Route::get('/activity-logs', [\App\Http\Controllers\ActivityLogController::class, 'index'])->name('activity.logs');
    // The main /whatsapp page is a user-visible activity feed of what came
    // in and out via WhatsApp; each user sees their own, admins see everyone.
    Route::get('/whatsapp', [\App\Http\Controllers\WhatsAppActivityController::class, 'index'])->name('whatsapp');
    Route::delete('/whatsapp/activity/{log}', [\App\Http\Controllers\WhatsAppActivityController::class, 'destroy'])->name('whatsapp.activity.destroy');
    Route::post('/whatsapp/activity/{log}/reclassify', [\App\Http\Controllers\WhatsAppActivityController::class, 'reclassify'])->name('whatsapp.activity.reclassify');
    Route::post('/whatsapp/test-connection', [\App\Http\Controllers\WhatsAppController::class, 'testConnection'])->name('whatsapp.test-connection');
    Route::patch('/whatsapp/settings', [\App\Http\Controllers\WhatsAppController::class, 'updateSettings'])->name('whatsapp.settings.update');
    Route::middleware('admin')->group(function () {
        Route::get('/whatsapp/settings', [\App\Http\Controllers\WhatsAppSettingsController::class, 'index'])->name('whatsapp.settings');
        Route::post('/whatsapp/settings/test-send', [\App\Http\Controllers\WhatsAppSettingsController::class, 'testSend'])->name('whatsapp.test-send');
    });
    Route::get('/messages', fn() => \App\Http\Page::render('Messages'))->name('messages');
    Route::get('/analytics', [\App\Http\Controllers\AnalyticsController::class, 'index'])->name('analytics');

    // Full-text search (MeiliSearch)
    Route::get('/search', [\App\Http\Controllers\SearchController::class, 'index'])->name('search');
    Route::get('/api/search/live', [\App\Http\Controllers\SearchController::class, 'live'])->name('search.live');

    // Private files (auth-gated). Public assets are served directly from
    // the /storage symlink by the web server without hitting Laravel.
    Route::get('/private-files/{path}', [\App\Http\Controllers\StorageController::class, 'show'])->where('path', '.*')->name('private.file');
});

// Outside the auth group on purpose: signed-out requests must reach the
// controller and get a 403 asset response, not an HTML login redirect.
Route::get('/storage/{path}', [\App\Http\Controllers\StorageController::class, 'show'])->where('path', '.*')->name('storage.show');

Route::middleware('auth')->group(function () {
    // Settings: account, security, connections, preferences. /profile was
    // its old address; links to it still land here.
    Route::get('/settings', [ProfileController::class, 'edit'])->name('settings');
    Route::patch('/settings/preferences', [ProfileController::class, 'updatePreferences'])->name('settings.preferences');
    Route::get('/profile', fn () => redirect()->to(url('/settings')))->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/login-notifications', [ProfileController::class, 'toggleLoginNotifications'])->name('profile.login-notifications');
    Route::get('/profile/two-factor', [ProfileController::class, 'twoFactor'])->name('profile.two-factor');
Route::get('/profile/passkeys', [ProfileController::class, 'passkeys'])->name('profile.passkeys');
Route::post('/profile/whatsapp/send-code', [ProfileController::class, 'sendWhatsAppCode'])->middleware('throttle:3,1')->name('profile.whatsapp.send-code');
Route::post('/profile/whatsapp/verify', [ProfileController::class, 'verifyWhatsAppCode'])->middleware('throttle:6,1')->name('profile.whatsapp.verify');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Google Calendar, both ways (Settings → Google Calendar).
    Route::get('/settings/google/connect', [\App\Http\Controllers\GoogleCalendarController::class, 'connect'])->name('settings.google.connect');
    Route::get('/settings/google/callback', [\App\Http\Controllers\GoogleCalendarController::class, 'callback'])->name('settings.google.callback');
    Route::delete('/settings/google', [\App\Http\Controllers\GoogleCalendarController::class, 'disconnect'])->name('settings.google.disconnect');

    // WhatsApp number linking: verify the number already on the profile
    // above, or link a new one end-to-end (enter number, confirm code).
    Route::post('/profile/whatsapp/link/send-code', [\App\Http\Controllers\WhatsAppLinkController::class, 'sendCode'])->name('profile.whatsapp.link.send-code');
    Route::post('/profile/whatsapp/link/verify', [\App\Http\Controllers\WhatsAppLinkController::class, 'verifyCode'])->name('profile.whatsapp.link.verify');
    Route::delete('/profile/whatsapp', [\App\Http\Controllers\WhatsAppLinkController::class, 'unlink'])->name('profile.whatsapp.unlink');
});

require __DIR__.'/auth.php';
