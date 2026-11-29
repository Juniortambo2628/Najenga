<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ProjectTimeline;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A milestone's stage payment, released by the project's client once every
 * checkpoint is signed off. It becomes an expense in the milestone's project
 * and zone (docs/plan-drawings.md, step 1.7).
 */
class StagePaymentController extends Controller
{
    public function release(Request $request, ProjectTimeline $timeline)
    {
        $project = $timeline->project;
        abort_unless($project && (int) $project->client_id === (int) $request->user()->id, 403, 'Only the project\'s client releases a stage payment.');

        if ($blocker = $timeline->paymentBlocker()) {
            return redirect()->back()->with('error', $blocker);
        }

        DB::transaction(function () use ($timeline, $project, $request) {
            $expense = Expense::create([
                'project_id' => $project->id,
                'zone_id' => $timeline->zone_id,
                'user_id' => $request->user()->id,
                'title' => "Stage payment: {$timeline->title}",
                'description' => 'Released when every checkpoint of the milestone was signed off.',
                'amount' => $timeline->payment_amount,
                'currency' => $project->currency ?? 'KES',
                'category' => 'General',
                'purpose' => 'Stage payment',
                'expense_date' => now(config('app.display_timezone'))->toDateString(),
                'status' => 'approved',
            ]);

            $timeline->forceFill([
                'payment_released_at' => now(),
                'payment_released_by' => $request->user()->id,
                'payment_expense_id' => $expense->id,
            ])->save();
        });

        ActivityLogger::log('timeline.payment_released', sprintf('Released the stage payment for "%s"', $timeline->title), $timeline);

        return redirect()->back()->with('success', 'Payment released. It is in the expenses now.');
    }
}
