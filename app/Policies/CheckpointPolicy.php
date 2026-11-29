<?php

namespace App\Policies;

use App\Models\MilestoneCheckpoint;
use App\Models\User;
use App\Support\ProjectRole;

/**
 * A checkpoint is its milestone's: owners and editors add, mark done and
 * remove them. Only the project's client (the homeowner) signs one off.
 */
class CheckpointPolicy
{
    public function update(User $user, MilestoneCheckpoint $checkpoint): bool
    {
        return ProjectRole::canEdit($checkpoint->milestone?->project?->roleFor($user));
    }

    public function delete(User $user, MilestoneCheckpoint $checkpoint): bool
    {
        return $this->update($user, $checkpoint);
    }

    public function signOff(User $user, MilestoneCheckpoint $checkpoint): bool
    {
        $project = $checkpoint->milestone?->project;

        return $project !== null && (int) $project->client_id === (int) $user->id;
    }
}
